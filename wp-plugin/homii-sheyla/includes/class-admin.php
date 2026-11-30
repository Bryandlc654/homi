<?php
defined('ABSPATH') || exit;

/** Página WooCommerce → Sheyla y caja "Factura Sheyla" en el pedido. */
final class Homii_Sheyla_Admin
{
    const SLUG = 'homii-sheyla';

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_init', [__CLASS__, 'registrar_ajustes']);
        add_action('admin_post_homii_sheyla_accion', [__CLASS__, 'accion']);
        add_action('add_meta_boxes', [__CLASS__, 'meta_box']);
        add_filter('plugin_action_links_' . plugin_basename(HOMII_SHEYLA_FILE), function ($links) {
            array_unshift($links, '<a href="' . esc_url(self::url()) . '">Ajustes</a>');
            return $links;
        });
    }

    public static function url(array $args = [])
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public static function menu()
    {
        add_submenu_page('woocommerce', 'Sheyla', 'Sheyla', 'manage_woocommerce', self::SLUG, [__CLASS__, 'pagina']);
    }

    public static function registrar_ajustes()
    {
        register_setting('homii_sheyla', HOMII_SHEYLA_OPT, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanear'],
        ]);
    }

    public static function sanear($in)
    {
        $old = homii_sheyla_opt();
        $in = (array) $in;
        $out = $old;

        $key = trim((string) ($in['api_key'] ?? ''));
        if ($key !== '') { // vacío = conservar la clave guardada
            $out['api_key'] = sanitize_text_field($key);
        }
        foreach (['auto_facturar', 'sync_activo', 'sync_precios', 'sync_stock'] as $k) {
            $out[$k] = !empty($in[$k]) ? 'yes' : 'no';
        }
        $validos = array_keys(wc_get_order_statuses());
        $out['estados'] = array_values(array_filter(array_map(function ($s) {
            return preg_replace('/^wc-/', '', sanitize_key($s));
        }, (array) ($in['estados'] ?? [])), function ($s) use ($validos) {
            return in_array('wc-' . $s, $validos, true);
        }));
        $out['formas'] = [];
        foreach ((array) ($in['formas'] ?? []) as $gw => $id) {
            if ((int) $id > 0) {
                $out['formas'][sanitize_key($gw)] = (int) $id;
            }
        }
        $out['forma_default']   = absint($in['forma_default'] ?? 0);
        $out['tarjeta_nombre']  = sanitize_text_field($in['tarjeta_nombre'] ?? '');
        $out['tarjeta_banco']   = sanitize_text_field($in['tarjeta_banco'] ?? '');
        $out['envio_codigo']    = sanitize_text_field($in['envio_codigo'] ?? '');
        $out['sync_minutos']    = max(5, absint($in['sync_minutos'] ?? 15));
        $out['importar_estado'] = ($in['importar_estado'] ?? '') === 'publish' ? 'publish' : 'draft';
        $prefijo = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($in['prefijo_ref'] ?? ''));
        $out['prefijo_ref'] = $prefijo !== '' ? $prefijo : 'HOMII-';
        return $out;
    }

    /* ---------- Acciones (botones) ---------- */

    public static function accion()
    {
        $que = sanitize_key($_REQUEST['que'] ?? '');
        $order_id = absint($_REQUEST['order_id'] ?? 0);
        check_admin_referer('homii_sheyla_' . $que . ($order_id ? '_' . $order_id : ''));
        if (!current_user_can($order_id ? 'edit_shop_orders' : 'manage_woocommerce')) {
            wp_die('Sin permiso.');
        }

        $aviso = '';
        $tipo = 'success';
        switch ($que) {
            case 'probar':
                $r = Homii_Sheyla_Api::get('/v1/salud');
                if (!is_wp_error($r)) {
                    Homii_Sheyla_Api::formas_pago(true);
                    $aviso = sprintf('Conectado. Base: %s · agente %s · hora de la empresa %s%s', $r['base'] ?? '', $r['agente'] ?? '', $r['hora_empresa'] ?? '', Homii_Sheyla_Api::es_prueba() ? ' · CLAVE DE PRUEBAS' : '');
                }
                break;
            case 'sincronizar':
                $r = Homii_Sheyla_Productos::sincronizar();
                $r = $r['error'] ? new WP_Error('sync', $r['error']) : $r;
                if (!is_wp_error($r)) {
                    $aviso = sprintf('Sincronizado: %d productos leídos de Sheyla, %d emparejados por SKU, %d actualizados.', $r['leidos'], $r['emparejados'], $r['actualizados']);
                }
                break;
            case 'importar':
                as_enqueue_async_action(Homii_Sheyla_Productos::HOOK_IMPORT, [], HOMII_SHEYLA_GROUP);
                $r = true;
                $aviso = 'Importación en curso. Recarga esta página en un minuto para ver el resultado.';
                break;
            case 'registrar_avisos':
                $r = Homii_Sheyla_Avisos::registrar();
                if (!is_wp_error($r)) {
                    $aviso = 'Avisos registrados en ' . ($r['url'] ?? '');
                }
                break;
            case 'probar_avisos':
                $r = Homii_Sheyla_Api::request('POST', '/v1/avisos/prueba', new stdClass());
                if (!is_wp_error($r)) {
                    $aviso = !empty($r['entregado']) ? 'Aviso de prueba entregado (HTTP ' . (int) $r['estado_http'] . ').' : 'No se entregó: ' . ($r['error'] ?? 'HTTP ' . (int) ($r['estado_http'] ?? 0));
                    $tipo = !empty($r['entregado']) ? 'success' : 'error';
                }
                break;
            case 'facturar':
                $r = Homii_Sheyla_Facturacion::procesar($order_id);
                $aviso = 'Factura creada.';
                break;
            case 'refrescar':
                $order = wc_get_order($order_id);
                $r = $order ? Homii_Sheyla_Facturacion::refrescar_sri($order) : new WP_Error('no_existe', 'Pedido no encontrado.');
                $aviso = 'Estado SRI actualizado.';
                break;
            case 'ride':
                $order = wc_get_order($order_id);
                if ($order) {
                    Homii_Sheyla_Checkout::enviar_ride($order); // termina la petición
                }
                $r = new WP_Error('no_existe', 'Pedido no encontrado.');
                break;
            default:
                $r = new WP_Error('accion', 'Acción desconocida.');
        }

        if (is_wp_error($r)) {
            $aviso = $r->get_error_message() . ' (' . $r->get_error_code() . ')';
            $tipo = 'error';
        }
        set_transient('homii_sheyla_aviso_' . get_current_user_id(), ['tipo' => $tipo, 'texto' => $aviso], 60);

        $volver = $order_id ? wp_get_referer() : self::url();
        wp_safe_redirect($volver ?: self::url());
        exit;
    }

    private static function boton($que, $texto, $order_id = 0, $clase = 'button')
    {
        $url = wp_nonce_url(
            add_query_arg(array_filter(['action' => 'homii_sheyla_accion', 'que' => $que, 'order_id' => $order_id]), admin_url('admin-post.php')),
            'homii_sheyla_' . $que . ($order_id ? '_' . $order_id : '')
        );
        return sprintf('<a class="%s" href="%s">%s</a>', esc_attr($clase), esc_url($url), esc_html($texto));
    }

    private static function mostrar_aviso()
    {
        $k = 'homii_sheyla_aviso_' . get_current_user_id();
        $a = get_transient($k);
        if ($a) {
            delete_transient($k);
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($a['tipo']), esc_html($a['texto']));
        }
    }

    /* ---------- Página de ajustes ---------- */

    public static function pagina()
    {
        $o = homii_sheyla_opt();
        $n = HOMII_SHEYLA_OPT;
        $tiene_clave = Homii_Sheyla_Api::key() !== '';
        $formas = $tiene_clave ? Homii_Sheyla_Api::formas_pago() : [];
        $contado = is_wp_error($formas) ? [] : array_filter($formas, function ($f) {
            return ($f['tipo'] ?? '') === 'contado' && empty($f['tarjeta_control']) && ($f['clase'] ?? '') !== 'cheque' && strtoupper($f['nombre']) !== 'MIXTO';
        });
        $gateways = WC()->payment_gateways()->payment_gateways();
        $sync = get_option(Homii_Sheyla_Productos::OPT_ESTADO);
        $imp = get_option('homii_sheyla_ultima_importacion');
        $secreto = get_option(Homii_Sheyla_Avisos::OPT_SECRETO);

        $select_forma = function ($name, $valor) use ($contado) {
            $h = '<select name="' . esc_attr($name) . '"><option value="0">— Sin asignar —</option>';
            foreach ($contado as $f) {
                $h .= sprintf('<option value="%d"%s>%s (%s)</option>', (int) $f['id'], selected((int) $valor, (int) $f['id'], false), esc_html($f['nombre']), esc_html($f['clase']));
            }
            return $h . '</select>';
        };
        ?>
        <div class="wrap">
            <h1>Sheyla – facturación electrónica e inventario</h1>
            <?php self::mostrar_aviso(); ?>
            <?php if (Homii_Sheyla_Api::es_prueba()) : ?>
                <div class="notice notice-warning"><p><strong>Clave de pruebas (shy_test_).</strong> Sheyla valida y calcula todo pero <em>no guarda</em> las facturas ni las envía al SRI. Cambia a una clave <code>shy_live_</code> para producción.</p></div>
            <?php endif; ?>
            <?php if (is_wp_error($formas)) : ?>
                <div class="notice notice-error"><p>No se pudo leer Sheyla: <?php echo esc_html($formas->get_error_message()); ?></p></div>
            <?php endif; ?>

            <p>
                <?php echo self::boton('probar', 'Probar conexión'); ?>
                <?php echo self::boton('sincronizar', 'Sincronizar stock y precios ahora'); ?>
                <?php echo self::boton('importar', 'Importar productos nuevos de Sheyla'); ?>
                <?php echo self::boton('registrar_avisos', $secreto ? 'Volver a registrar avisos' : 'Registrar avisos (webhooks)'); ?>
                <?php if ($secreto) {
                    echo self::boton('probar_avisos', 'Enviar aviso de prueba');
                } ?>
            </p>
            <p class="description">
                Última sincronización: <?php echo $sync ? esc_html(sprintf('%s – %d leídos, %d emparejados, %d actualizados %s', $sync['fecha'], $sync['leidos'], $sync['emparejados'], $sync['actualizados'], $sync['error'] ? '· ERROR: ' . $sync['error'] : '')) : 'nunca'; ?><br>
                Última importación: <?php echo $imp ? esc_html(sprintf('%s – %d creados, %d ya existían%s', $imp['fecha'], $imp['creados'], $imp['existentes'], $imp['errores'] ? ' · errores: ' . implode('; ', array_slice($imp['errores'], 0, 5)) : '')) : 'nunca'; ?><br>
                URL de avisos: <code><?php echo esc_html(Homii_Sheyla_Avisos::url()); ?></code> <?php echo $secreto ? '✔ registrada' : '(sin registrar)'; ?>
            </p>

            <form method="post" action="options.php">
                <?php settings_fields('homii_sheyla'); ?>
                <h2>Conexión</h2>
                <table class="form-table">
                    <tr><th>Clave de Sheyla API</th><td>
                        <?php if (defined('HOMII_SHEYLA_API_KEY')) : ?>
                            Definida en <code>wp-config.php</code> (HOMII_SHEYLA_API_KEY).
                        <?php else : ?>
                            <input type="password" name="<?php echo esc_attr($n); ?>[api_key]" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $tiene_clave ? esc_attr(substr($o['api_key'], 0, 9) . '…' . substr($o['api_key'], -4)) : 'shy_live_…'; ?>">
                            <p class="description">Déjalo vacío para conservar la clave guardada.</p>
                        <?php endif; ?>
                    </td></tr>
                </table>

                <h2>Facturación por pedido</h2>
                <table class="form-table">
                    <tr><th>Facturar automáticamente</th><td><label><input type="checkbox" name="<?php echo esc_attr($n); ?>[auto_facturar]" value="1" <?php checked($o['auto_facturar'], 'yes'); ?>> Crear la factura en Sheyla cuando el pedido pase a:</label><br>
                        <?php foreach (wc_get_order_statuses() as $slug => $label) :
                            $s = substr($slug, 3); ?>
                            <label style="margin-right:12px"><input type="checkbox" name="<?php echo esc_attr($n); ?>[estados][]" value="<?php echo esc_attr($s); ?>" <?php checked(in_array($s, (array) $o['estados'], true)); ?>> <?php echo esc_html($label); ?></label>
                        <?php endforeach; ?>
                    </td></tr>
                    <tr><th>Forma de pago por método</th><td>
                        <table class="widefat striped" style="max-width:720px"><thead><tr><th>Método de pago de WooCommerce</th><th>Forma de pago en Sheyla</th></tr></thead><tbody>
                        <?php foreach ($gateways as $gw) : ?>
                            <tr><td><?php echo esc_html($gw->get_method_title()); ?> <code><?php echo esc_html($gw->id); ?></code><?php echo $gw->enabled === 'yes' ? '' : ' <em>(desactivado)</em>'; ?></td>
                                <td><?php echo $select_forma($n . '[formas][' . $gw->id . ']', $o['formas'][$gw->id] ?? 0); // phpcs:ignore ?></td></tr>
                        <?php endforeach; ?>
                        <tr><td><strong>Cualquier otro método</strong></td><td><?php echo $select_forma($n . '[forma_default]', $o['forma_default']); // phpcs:ignore ?></td></tr>
                        </tbody></table>
                    </td></tr>
                    <tr><th>Datos de tarjeta</th><td>
                        Nombre de tarjeta <input type="text" name="<?php echo esc_attr($n); ?>[tarjeta_nombre]" value="<?php echo esc_attr($o['tarjeta_nombre']); ?>" class="small-text" style="width:140px">
                        Banco <input type="text" name="<?php echo esc_attr($n); ?>[tarjeta_banco]" value="<?php echo esc_attr($o['tarjeta_banco']); ?>" style="width:200px">
                        <p class="description">Solo para formas de pago de clase «tarjeta». El voucher es el ID de transacción de la pasarela.</p>
                    </td></tr>
                    <tr><th>Código del servicio de envío</th><td><input type="text" name="<?php echo esc_attr($n); ?>[envio_codigo]" value="<?php echo esc_attr($o['envio_codigo']); ?>" class="regular-text">
                        <p class="description">Código en Sheyla de un producto tipo servicio para cobrar el envío. Obligatorio si la tienda cobra envío.</p></td></tr>
                    <tr><th>Prefijo de referencia</th><td><input type="text" name="<?php echo esc_attr($n); ?>[prefijo_ref]" value="<?php echo esc_attr($o['prefijo_ref']); ?>" class="small-text" style="width:120px">
                        <p class="description">La referencia en Sheyla es prefijo + número de pedido (ej. HOMII-123). Evita duplicados en reintentos.</p></td></tr>
                </table>

                <h2>Stock y precios</h2>
                <p>Los productos se emparejan por <strong>SKU de WooCommerce = código en Sheyla</strong>.</p>
                <table class="form-table">
                    <tr><th>Sincronización automática</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr($n); ?>[sync_activo]" value="1" <?php checked($o['sync_activo'], 'yes'); ?>> Activa, cada</label>
                        <input type="number" min="5" name="<?php echo esc_attr($n); ?>[sync_minutos]" value="<?php echo (int) $o['sync_minutos']; ?>" class="small-text"> minutos<br>
                        <label><input type="checkbox" name="<?php echo esc_attr($n); ?>[sync_stock]" value="1" <?php checked($o['sync_stock'], 'yes'); ?>> Actualizar stock</label><br>
                        <label><input type="checkbox" name="<?php echo esc_attr($n); ?>[sync_precios]" value="1" <?php checked($o['sync_precios'], 'yes'); ?>> Actualizar precio normal con el PVP de Sheyla (no toca precios de oferta)</label>
                    </td></tr>
                    <tr><th>Productos importados</th><td><select name="<?php echo esc_attr($n); ?>[importar_estado]">
                        <option value="draft" <?php selected($o['importar_estado'], 'draft'); ?>>Borrador (revisar fotos y descripción antes de publicar)</option>
                        <option value="publish" <?php selected($o['importar_estado'], 'publish'); ?>>Publicado</option>
                    </select></td></tr>
                </table>
                <?php submit_button('Guardar cambios'); ?>
            </form>
        </div>
        <?php
    }

    /* ---------- Caja en el pedido ---------- */

    public static function meta_box()
    {
        $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        add_meta_box('homii-sheyla', 'Factura Sheyla', [__CLASS__, 'meta_box_html'], $screen, 'side', 'high');
    }

    public static function meta_box_html($post_or_order)
    {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
        if (!$order) {
            return;
        }
        self::mostrar_aviso();
        $id = (int) $order->get_meta('_sheyla_venta_id');
        $error = (string) $order->get_meta('_sheyla_error');
        $ident = Homii_Sheyla_Checkout::identificacion($order);
        echo '<p>Cliente: <strong>' . esc_html($ident !== '' ? $ident : 'CONSUMIDOR FINAL') . '</strong></p>';
        if ($id || $order->get_meta('_sheyla_numero')) {
            $prueba = $order->get_meta('_sheyla_prueba') === 'yes';
            printf('<p>Factura <strong>%s</strong>%s<br>SRI: %s%s</p>',
                esc_html((string) $order->get_meta('_sheyla_numero')),
                $prueba ? ' <em>(prueba, no guardada)</em>' : '',
                esc_html((string) $order->get_meta('_sheyla_sri_texto') ?: '—'),
                $order->get_meta('_sheyla_anulada') === 'yes' ? '<br><strong style="color:#b32d2e">ANULADA en Sheyla</strong>' : ''
            );
            if ($order->get_meta('_sheyla_observacion') && !Homii_Sheyla_Facturacion::autorizada($order)) {
                echo '<p style="color:#b32d2e">' . esc_html((string) $order->get_meta('_sheyla_observacion')) . '</p>';
            }
            if (!$prueba) {
                echo '<p>' . self::boton('refrescar', 'Actualizar estado SRI', $order->get_id(), 'button button-small') . ' ';
                if (Homii_Sheyla_Facturacion::autorizada($order)) {
                    echo self::boton('ride', 'Descargar RIDE', $order->get_id(), 'button button-small');
                }
                echo '</p>';
            }
        } else {
            if ($error) {
                echo '<p style="color:#b32d2e">' . esc_html($error) . '</p>';
            } else {
                echo '<p>Sin factura todavía.</p>';
            }
            echo '<p>' . self::boton('facturar', 'Facturar ahora', $order->get_id(), 'button button-primary') . '</p>';
        }
    }
}
