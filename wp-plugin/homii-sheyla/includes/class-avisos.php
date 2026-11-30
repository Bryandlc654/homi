<?php
defined('ABSPATH') || exit;

/**
 * Recibe los avisos (webhooks) de Sheyla API en /wp-json/homii-sheyla/v1/avisos
 * y actualiza el estado SRI de los pedidos.
 */
final class Homii_Sheyla_Avisos
{
    const OPT_SECRETO = 'homii_sheyla_whsec';
    const EVENTOS = ['venta.registrada', 'venta.autorizada', 'venta.no_autorizada', 'venta.anulada'];

    public static function init()
    {
        add_action('rest_api_init', function () {
            register_rest_route('homii-sheyla/v1', '/avisos', [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'recibir'],
                'permission_callback' => '__return_true', // se autentica con la firma HMAC
            ]);
        });
    }

    public static function url()
    {
        return rest_url('homii-sheyla/v1/avisos');
    }

    /** Registra la URL en Sheyla (PUT /v1/avisos) y guarda el secreto nuevo. */
    public static function registrar()
    {
        $res = Homii_Sheyla_Api::put('/v1/avisos', [
            'url'           => self::url(),
            'eventos'       => self::EVENTOS,
            'secreto_nuevo' => true,
        ]);
        if (is_wp_error($res)) {
            return $res;
        }
        $secreto = $res['aviso']['secreto'] ?? '';
        if ($secreto === '') {
            return new WP_Error('sin_secreto', 'Sheyla no devolvió el secreto de los avisos.');
        }
        update_option(self::OPT_SECRETO, $secreto, false);
        return $res['aviso'];
    }

    public static function firma_valida($cuerpo, $cabecera, $secreto)
    {
        $partes = [];
        foreach (explode(',', (string) $cabecera) as $p) {
            $kv = explode('=', trim($p), 2);
            if (count($kv) === 2) {
                $partes[$kv[0]] = $kv[1];
            }
        }
        if (empty($partes['t']) || empty($partes['v1']) || $secreto === '') {
            return false;
        }
        if (abs(time() - (int) $partes['t']) > 300) {
            return false;
        }
        $esperada = hash_hmac('sha256', $partes['t'] . '.' . $cuerpo, $secreto);
        return hash_equals($esperada, $partes['v1']);
    }

    public static function recibir(WP_REST_Request $req)
    {
        $cuerpo = $req->get_body();
        if (!self::firma_valida($cuerpo, $req->get_header('x_sheyla_firma'), (string) get_option(self::OPT_SECRETO, ''))) {
            return new WP_REST_Response(['ok' => false], 401);
        }
        $ev = json_decode($cuerpo, true);
        if (!is_array($ev) || empty($ev['id'])) {
            return new WP_REST_Response(['ok' => false], 400);
        }

        $visto = 'homii_sheyla_ev_' . md5((string) $ev['id']);
        if (get_transient($visto)) {
            return new WP_REST_Response(['ok' => true, 'repetido' => true], 200);
        }

        try {
            self::procesar($ev);
        } catch (Throwable $e) {
            homii_sheyla_log('Aviso ' . $ev['id'] . ': ' . $e->getMessage(), 'error');
            return new WP_REST_Response(['ok' => false], 500); // Sheyla reintenta
        }
        set_transient($visto, 1, 8 * DAY_IN_SECONDS);
        return new WP_REST_Response(['ok' => true], 200);
    }

    private static function procesar(array $ev)
    {
        $tipo = (string) ($ev['tipo'] ?? '');
        $d = (array) ($ev['datos'] ?? []);
        if (strpos($tipo, 'venta.') !== 0) {
            return; // otros tipos (o la prueba) se aceptan y se ignoran
        }
        $order = self::pedido($d);
        if (!$order) {
            return;
        }

        if (!empty($d['venta_id']) && !$order->get_meta('_sheyla_venta_id')) {
            $order->update_meta_data('_sheyla_venta_id', (int) $d['venta_id']);
            $order->update_meta_data('_sheyla_numero', (string) ($d['numero'] ?? ''));
            $order->update_meta_data('_sheyla_prueba', 'no');
            $order->delete_meta_data('_sheyla_error');
        }

        switch ($tipo) {
            case 'venta.autorizada':
                Homii_Sheyla_Facturacion::aplicar_sri($order, [
                    'estado'              => 2,
                    'texto'               => 'Autorizado',
                    'clave_acceso'        => $d['clave_acceso'] ?? '',
                    'numero_autorizacion' => $d['numero_autorizacion'] ?? '',
                    'fecha_autorizacion'  => $d['fecha_autorizacion'] ?? '',
                ]);
                $order->add_order_note(sprintf('SRI autorizó la factura %s.', $d['numero'] ?? ''));
                break;
            case 'venta.no_autorizada':
                Homii_Sheyla_Facturacion::aplicar_sri($order, [
                    'estado'      => 3,
                    'texto'       => 'No autorizado',
                    'observacion' => $d['observacion'] ?? '',
                ]);
                $order->add_order_note(sprintf('SRI NO autorizó la factura %s: %s', $d['numero'] ?? '', $d['observacion'] ?? ''));
                break;
            case 'venta.anulada':
                $order->update_meta_data('_sheyla_anulada', 'yes');
                $order->add_order_note(sprintf(
                    'La factura %s fue %s en Sheyla. Motivo: %s',
                    $d['numero'] ?? '',
                    !empty($d['eliminada']) ? 'eliminada' : 'anulada',
                    $d['motivo'] ?? '—'
                ));
                break;
            case 'venta.registrada':
                $order->add_order_note(sprintf('Sheyla confirmó la factura %s.', $d['numero'] ?? ''));
                break;
        }
        $order->save();
    }

    /** Pedido por referencia_externa (facturas de la tienda) o por id de venta. */
    private static function pedido(array $d)
    {
        $prefijo = (string) homii_sheyla_opt('prefijo_ref');
        $ref = (string) ($d['referencia_externa'] ?? '');
        if ($ref !== '' && $prefijo !== '' && strpos($ref, $prefijo) === 0) {
            $order = wc_get_order((int) substr($ref, strlen($prefijo)));
            if ($order instanceof WC_Order) {
                return $order;
            }
        }
        if (!empty($d['venta_id'])) {
            $ids = wc_get_orders(['limit' => 1, 'return' => 'ids', 'meta_key' => '_sheyla_venta_id', 'meta_value' => (int) $d['venta_id']]);
            return $ids ? wc_get_order($ids[0]) : null;
        }
        return null;
    }
}
