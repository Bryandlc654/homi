<?php
defined('ABSPATH') || exit;

/**
 * Stock y precios desde Sheyla hacia WooCommerce, e importación de productos.
 * Se empareja por SKU de WooCommerce = código de Sheyla (o por el meta _sheyla_id).
 */
final class Homii_Sheyla_Productos
{
    const HOOK_SYNC    = 'homii_sheyla_sync';
    const HOOK_IMPORT  = 'homii_sheyla_importar';
    const OPT_ESTADO   = 'homii_sheyla_ultimo_sync';

    public static function init()
    {
        add_action(self::HOOK_SYNC, [__CLASS__, 'sincronizar']);
        add_action(self::HOOK_IMPORT, [__CLASS__, 'importar']);
        add_action('action_scheduler_init', [__CLASS__, 'programar']);
        add_action('update_option_' . HOMII_SHEYLA_OPT, [__CLASS__, 'reprogramar']);
    }

    public static function programar()
    {
        $activo = homii_sheyla_opt('sync_activo') === 'yes' && Homii_Sheyla_Api::key() !== '';
        $hay = as_has_scheduled_action(self::HOOK_SYNC, [], HOMII_SHEYLA_GROUP);
        if ($activo && !$hay) {
            $min = max(5, (int) homii_sheyla_opt('sync_minutos'));
            as_schedule_recurring_action(time() + 60, $min * MINUTE_IN_SECONDS, self::HOOK_SYNC, [], HOMII_SHEYLA_GROUP);
        } elseif (!$activo && $hay) {
            as_unschedule_all_actions(self::HOOK_SYNC, [], HOMII_SHEYLA_GROUP);
        }
    }

    public static function reprogramar()
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK_SYNC, [], HOMII_SHEYLA_GROUP);
            self::programar();
        }
    }

    /** Busca el producto de WooCommerce que corresponde a un producto de Sheyla. */
    public static function buscar(array $sp)
    {
        $codigo = trim((string) ($sp['codigo'] ?? ''));
        $id = $codigo !== '' ? wc_get_product_id_by_sku($codigo) : 0;
        if (!$id && !empty($sp['id'])) {
            $ids = wc_get_products([
                'limit'      => 1,
                'return'     => 'ids',
                'type'       => ['simple', 'variation'],
                'status'     => ['publish', 'draft', 'private', 'pending'],
                'meta_key'   => '_sheyla_id',
                'meta_value' => (int) $sp['id'],
            ]);
            $id = $ids ? (int) $ids[0] : 0;
        }
        return $id ? wc_get_product($id) : null;
    }

    public static function sincronizar()
    {
        $precios = homii_sheyla_opt('sync_precios') === 'yes';
        $stock   = homii_sheyla_opt('sync_stock') === 'yes';
        $r = ['fecha' => current_time('mysql'), 'leidos' => 0, 'emparejados' => 0, 'actualizados' => 0, 'error' => ''];

        $n = Homii_Sheyla_Api::each('/v1/productos', 'productos', function ($sp) use ($precios, $stock, &$r) {
            $p = self::buscar($sp);
            if (!$p) {
                return;
            }
            $r['emparejados']++;
            $cambio = false;
            if ((int) $p->get_meta('_sheyla_id') !== (int) $sp['id']) {
                $p->update_meta_data('_sheyla_id', (int) $sp['id']);
                $cambio = true;
            }
            if ($precios && isset($sp['pvp'])) {
                $pvp = wc_format_decimal($sp['pvp'], wc_get_price_decimals());
                if ((float) $p->get_regular_price() !== (float) $pvp) {
                    $p->set_regular_price($pvp);
                    $cambio = true;
                }
            }
            if ($stock && ($sp['tipo'] ?? '') === 'fisico' && isset($sp['stock'])) {
                $qty = (int) floor((float) $sp['stock']);
                if (!$p->get_manage_stock() || (int) $p->get_stock_quantity() !== $qty) {
                    $p->set_manage_stock(true);
                    $p->set_stock_quantity($qty);
                    $cambio = true;
                }
            }
            if ($cambio) {
                $p->save();
                $r['actualizados']++;
            }
        });

        if (is_wp_error($n)) {
            $r['error'] = $n->get_error_message();
            homii_sheyla_log('Sincronización: ' . $r['error'], 'error');
        } else {
            $r['leidos'] = $n;
        }
        update_option(self::OPT_ESTADO, $r, false);
        return $r;
    }

    /** Crea en WooCommerce los productos de Sheyla que aún no existen. */
    public static function importar()
    {
        $estado = homii_sheyla_opt('importar_estado') === 'publish' ? 'publish' : 'draft';
        $r = ['fecha' => current_time('mysql'), 'creados' => 0, 'existentes' => 0, 'errores' => []];

        $n = Homii_Sheyla_Api::each('/v1/productos', 'productos', function ($sp) use ($estado, &$r) {
            if (self::buscar($sp)) {
                $r['existentes']++;
                return;
            }
            try {
                $p = new WC_Product_Simple();
                $p->set_name(wp_strip_all_tags((string) $sp['nombre']));
                $p->set_sku((string) $sp['codigo']);
                $p->set_status($estado);
                $p->set_regular_price(wc_format_decimal($sp['pvp'] ?? 0, wc_get_price_decimals()));
                if (($sp['tipo'] ?? '') === 'servicio') {
                    $p->set_virtual(true);
                } else {
                    $p->set_manage_stock(true);
                    $p->set_stock_quantity((int) floor((float) ($sp['stock'] ?? 0)));
                }
                if (!empty($sp['codigo_barras']) && method_exists($p, 'set_global_unique_id')) {
                    try {
                        $p->set_global_unique_id((string) $sp['codigo_barras']);
                    } catch (Exception $e) {
                        // Código de barras repetido o no válido como GTIN: se omite.
                    }
                }
                $p->update_meta_data('_sheyla_id', (int) $sp['id']);
                $p->save();
                $r['creados']++;
            } catch (Exception $e) {
                $r['errores'][] = $sp['codigo'] . ': ' . $e->getMessage();
            }
        });

        if (is_wp_error($n)) {
            $r['errores'][] = $n->get_error_message();
        }
        update_option('homii_sheyla_ultima_importacion', $r, false);
        homii_sheyla_log('Importación: ' . wp_json_encode($r));
        return $r;
    }
}
