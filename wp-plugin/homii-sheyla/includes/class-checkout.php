<?php
defined('ABSPATH') || exit;

/**
 * Campo "Cédula / RUC / Pasaporte" en el checkout (necesario para la factura electrónica)
 * y descarga del RIDE (PDF) para el cliente.
 */
final class Homii_Sheyla_Checkout
{
    const CAMPO = 'billing_identificacion';

    public static function init()
    {
        add_filter('woocommerce_billing_fields', [__CLASS__, 'campo'], 20);
        add_action('woocommerce_after_checkout_validation', [__CLASS__, 'validar'], 10, 2);
        add_filter('woocommerce_admin_billing_fields', [__CLASS__, 'campo_admin']);
        add_action('woocommerce_order_details_after_order_table', [__CLASS__, 'enlace_ride']);
        add_action('template_redirect', [__CLASS__, 'descargar_ride']);
    }

    public static function identificacion(WC_Order $order)
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $order->get_meta('_' . self::CAMPO)));
    }

    public static function campo($fields)
    {
        $fields[self::CAMPO] = [
            'label'       => 'Cédula / RUC / Pasaporte',
            'placeholder' => 'Para tu factura electrónica',
            'required'    => true,
            'class'       => ['form-row-wide'],
            'priority'    => 25,
            'maxlength'   => 15,
        ];
        return $fields;
    }

    public static function campo_admin($fields)
    {
        $fields['identificacion'] = ['label' => 'Cédula / RUC / Pasaporte', 'show' => true];
        return $fields;
    }

    public static function validar($data, $errors)
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($data[self::CAMPO] ?? '')));
        if ($v === '') {
            return; // WooCommerce ya avisa que es obligatorio
        }
        if (ctype_digit($v)) {
            $ok = (strlen($v) === 10 && self::cedula_valida($v)) || (strlen($v) === 13 && substr($v, -3) !== '000' && self::ruc_valido($v));
            if (!$ok) {
                $errors->add('validation', '<strong>Cédula / RUC</strong> no es válido. Revisa los dígitos.');
            }
        } elseif (strlen($v) < 5 || strlen($v) > 15) {
            $errors->add('validation', '<strong>Pasaporte</strong> debe tener entre 5 y 15 caracteres.');
        }
    }

    /** Dígito verificador módulo 10 de la cédula ecuatoriana. */
    public static function cedula_valida($c)
    {
        $prov = (int) substr($c, 0, 2);
        if (($prov < 1 || $prov > 24) && $prov !== 30) {
            return false;
        }
        if ((int) $c[2] > 5) {
            return false;
        }
        $suma = 0;
        for ($i = 0; $i < 9; $i++) {
            $n = (int) $c[$i] * ($i % 2 === 0 ? 2 : 1);
            $suma += $n > 9 ? $n - 9 : $n;
        }
        return ((10 - $suma % 10) % 10) === (int) $c[9];
    }

    /** RUC: persona natural (cédula + 001) o sociedades/públicas (3.er dígito 6 o 9). */
    public static function ruc_valido($r)
    {
        $tercero = (int) $r[2];
        if ($tercero < 6) {
            return self::cedula_valida(substr($r, 0, 10));
        }
        $prov = (int) substr($r, 0, 2);
        return ($prov >= 1 && $prov <= 24) || $prov === 30;
    }

    public static function enlace_ride($order)
    {
        if (!$order instanceof WC_Order || !Homii_Sheyla_Facturacion::autorizada($order) || $order->get_meta('_sheyla_anulada') === 'yes') {
            return;
        }
        $url = add_query_arg([
            'homii_sheyla_ride' => $order->get_id(),
            'key'               => $order->get_order_key(),
        ], home_url('/'));
        printf(
            '<p class="homii-sheyla-ride"><a class="button" href="%s">Descargar factura electrónica %s (PDF)</a></p>',
            esc_url($url),
            esc_html((string) $order->get_meta('_sheyla_numero'))
        );
    }

    /** ?homii_sheyla_ride={id}&key={order_key} — la clave del pedido es secreta y prueba que es el dueño. */
    public static function descargar_ride()
    {
        if (empty($_GET['homii_sheyla_ride'])) {
            return;
        }
        $order = wc_get_order(absint($_GET['homii_sheyla_ride']));
        $key = sanitize_text_field(wp_unslash($_GET['key'] ?? ''));
        $es_admin = current_user_can('edit_shop_orders');
        if (!$order || (!$es_admin && !hash_equals($order->get_order_key(), $key))) {
            wp_die('Factura no encontrada.', '', ['response' => 404]);
        }
        self::enviar_ride($order);
    }

    public static function enviar_ride(WC_Order $order)
    {
        $id = (int) $order->get_meta('_sheyla_venta_id');
        if (!$id || $order->get_meta('_sheyla_prueba') === 'yes') {
            wp_die('Este pedido no tiene factura en Sheyla.', '', ['response' => 404]);
        }
        $res = Homii_Sheyla_Api::get('/v1/ventas/' . $id . '/ride');
        if (is_wp_error($res) || empty($res['pdf_base64'])) {
            wp_die(is_wp_error($res) ? esc_html($res->get_error_message()) : 'No se pudo obtener el PDF.', '', ['response' => 502]);
        }
        $pdf = base64_decode($res['pdf_base64'], true);
        $nombre = sanitize_file_name($res['nombre'] ?? ('factura-' . $order->get_meta('_sheyla_numero') . '.pdf'));
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
        exit;
    }
}
