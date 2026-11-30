<?php
defined('ABSPATH') || exit;

/**
 * Crea la factura de venta en Sheyla (POST /v1/ventas) cuando un pedido llega a un estado configurado.
 * Corre en segundo plano (Action Scheduler) y reintenta con la misma referencia_externa, así nunca duplica.
 */
final class Homii_Sheyla_Facturacion
{
    const HOOK = 'homii_sheyla_facturar';
    const CONSUMIDOR_FINAL = '9999999999999';
    /** Minutos entre reintentos (como los de Sheyla). */
    const ESPERAS = [1, 5, 15, 60, 180, 360, 720, 1440];

    public static function init()
    {
        add_action('woocommerce_order_status_changed', [__CLASS__, 'on_status'], 20, 4);
        add_action(self::HOOK, [__CLASS__, 'procesar'], 10, 1);
    }

    public static function referencia(WC_Order $order)
    {
        return homii_sheyla_opt('prefijo_ref') . $order->get_id();
    }

    public static function on_status($order_id, $from, $to, $order)
    {
        if (homii_sheyla_opt('auto_facturar') !== 'yes') {
            return;
        }
        if (!in_array($to, (array) homii_sheyla_opt('estados'), true)) {
            return;
        }
        if ($order instanceof WC_Order && !$order->get_meta('_sheyla_venta_id')) {
            self::encolar($order_id);
        }
    }

    public static function encolar($order_id, $minutos = 0)
    {
        $args = ['order_id' => (int) $order_id];
        if (as_has_scheduled_action(self::HOOK, $args, HOMII_SHEYLA_GROUP)) {
            return;
        }
        if ($minutos > 0) {
            as_schedule_single_action(time() + $minutos * 60, self::HOOK, $args, HOMII_SHEYLA_GROUP);
        } else {
            as_enqueue_async_action(self::HOOK, $args, HOMII_SHEYLA_GROUP);
        }
    }

    /** Facturación (también se llama desde el botón "Facturar ahora"). Devuelve true o WP_Error. */
    public static function procesar($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order || $order instanceof WC_Order_Refund) {
            return new WP_Error('no_existe', 'El pedido no existe.');
        }
        if ($order->get_meta('_sheyla_venta_id')) {
            return true;
        }

        $lock = 'homii_sheyla_lock_' . $order->get_id();
        if (get_transient($lock)) {
            return new WP_Error('ocupado', 'La factura de este pedido ya se está enviando.');
        }
        set_transient($lock, 1, 3 * MINUTE_IN_SECONDS);

        try {
            $venta = self::armar_venta($order);
            if (is_wp_error($venta)) {
                self::fallo($order, $venta, false);
                return $venta;
            }

            $res = Homii_Sheyla_Api::request('POST', '/v1/ventas', $venta);
            if (is_wp_error($res) && $res->get_error_code() === 'confirmar_utilidad') {
                $venta['confirmar_sin_utilidad'] = true;
                $res = Homii_Sheyla_Api::request('POST', '/v1/ventas', $venta);
            }
            if (is_wp_error($res)) {
                $data = (array) $res->get_error_data();
                self::fallo($order, $res, !empty($data['reintentar']));
                return $res;
            }

            self::guardar($order, $res);
            return true;
        } finally {
            delete_transient($lock);
        }
    }

    public static function armar_venta(WC_Order $order)
    {
        $lineas = [];
        foreach ($order->get_items('line_item') as $item) {
            /** @var WC_Order_Item_Product $item */
            $qty = (float) $item->get_quantity() - abs((float) $order->get_qty_refunded_for_item($item->get_id()));
            if ($qty <= 0) {
                continue;
            }
            $product = $item->get_product();
            $sid = $product ? (int) $product->get_meta('_sheyla_id') : 0;
            $sku = $product ? trim((string) $product->get_sku()) : '';
            if (!$sid && $sku === '') {
                return new WP_Error('sin_codigo', sprintf('El producto «%s» no tiene SKU. El SKU debe ser el código del producto en Sheyla.', $item->get_name()));
            }
            $total = (float) $item->get_total() + (float) $item->get_total_tax();
            $linea = ['cantidad' => $qty, 'precio' => round($total / $qty, 2)];
            if ($sid) {
                $linea['producto_id'] = $sid;
            } else {
                $linea['codigo'] = $sku;
            }
            $lineas[] = $linea;
        }

        $envio = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        if ($envio > 0) {
            $codigo = trim((string) homii_sheyla_opt('envio_codigo'));
            if ($codigo === '') {
                return new WP_Error('sin_envio', 'El pedido cobra envío pero no hay un código de servicio de envío configurado en WooCommerce → Sheyla.');
            }
            $lineas[] = ['codigo' => $codigo, 'cantidad' => 1, 'precio' => round($envio, 2), 'nombre' => 'ENVIO: ' . $order->get_shipping_method()];
        }

        foreach ($order->get_fees() as $fee) {
            if (abs((float) $fee->get_total()) > 0.001) {
                return new WP_Error('cargo_no_soportado', sprintf('El cargo «%s» no se puede facturar automáticamente. Facture este pedido en Sheyla.', $fee->get_name()));
            }
        }

        if (!$lineas) {
            return new WP_Error('sin_lineas', 'El pedido no tiene productos para facturar.');
        }

        $pago = self::pago($order);
        if (is_wp_error($pago)) {
            return $pago;
        }

        return [
            'referencia_externa' => self::referencia($order),
            'cliente'            => self::cliente($order),
            'lineas'             => $lineas,
            'pagos'              => [$pago],
            'observacion'        => sprintf('Pedido web #%s', $order->get_order_number()),
        ];
    }

    private static function cliente(WC_Order $order)
    {
        $id = Homii_Sheyla_Checkout::identificacion($order);
        if ($id === '') {
            return ['identificacion' => self::CONSUMIDOR_FINAL];
        }
        $nombre = trim($order->get_billing_company()) ?: trim($order->get_formatted_billing_full_name());
        $estados = WC()->countries->get_states($order->get_billing_country());
        $provincia = $estados[$order->get_billing_state()] ?? $order->get_billing_state();
        $cliente = [
            'identificacion' => $id,
            'nombre'         => mb_strtoupper($nombre, 'UTF-8'),
            'direccion'      => mb_substr(trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()), 0, 250),
            'celular'        => mb_substr(preg_replace('/[^0-9+]/', '', (string) $order->get_billing_phone()), 0, 50),
            'email'          => (string) $order->get_billing_email(),
            'ciudad'         => mb_substr((string) $order->get_billing_city(), 0, 100),
            'provincia'      => mb_substr(html_entity_decode((string) $provincia), 0, 100),
        ];
        return array_filter($cliente, static function ($v) {
            return $v !== '';
        });
    }

    private static function pago(WC_Order $order)
    {
        $formas_map = (array) homii_sheyla_opt('formas');
        $gw = $order->get_payment_method();
        $forma_id = (int) ($formas_map[$gw] ?? 0) ?: (int) homii_sheyla_opt('forma_default');
        if (!$forma_id) {
            return new WP_Error('sin_forma_pago', sprintf('El método de pago «%s» no tiene forma de pago de Sheyla asignada.', $order->get_payment_method_title() ?: $gw));
        }

        $formas = Homii_Sheyla_Api::formas_pago();
        if (is_wp_error($formas)) {
            return $formas;
        }
        $forma = $formas[$forma_id] ?? null;
        if (!$forma) {
            return new WP_Error('forma_no_existe', sprintf('La forma de pago %d ya no existe en Sheyla.', $forma_id));
        }
        if (($forma['tipo'] ?? '') !== 'contado') {
            return new WP_Error('forma_no_contado', sprintf('La forma de pago «%s» no es de contado.', $forma['nombre']));
        }

        $pago = ['forma_pago_id' => $forma_id]; // un solo pago: el valor es el total de la factura
        $doc = (string) ($order->get_transaction_id() ?: $order->get_order_number());
        switch ($forma['clase'] ?? 'efectivo') {
            case 'banco':
                $pago['datos'] = ['documento' => mb_substr($doc, 0, 50)];
                break;
            case 'tarjeta':
                $pago['datos'] = array_filter([
                    'tarjeta'   => (string) homii_sheyla_opt('tarjeta_nombre'),
                    'banco'     => (string) homii_sheyla_opt('tarjeta_banco'),
                    'documento' => mb_substr($doc, 0, 50),
                    'titular'   => mb_strtoupper($order->get_formatted_billing_full_name(), 'UTF-8'),
                ]);
                break;
            case 'cheque':
                return new WP_Error('forma_cheque', 'Un pedido web no se puede facturar con cheque.');
        }
        return $pago;
    }

    private static function guardar(WC_Order $order, array $res)
    {
        $v = (array) ($res['venta'] ?? []);
        $prueba = !empty($res['prueba']);
        $order->update_meta_data('_sheyla_venta_id', (int) ($v['id'] ?? 0));
        $order->update_meta_data('_sheyla_numero', (string) ($v['numero'] ?? ''));
        $order->update_meta_data('_sheyla_total', (float) ($v['total'] ?? 0));
        $order->update_meta_data('_sheyla_sri_estado', (int) ($v['sri']['estado'] ?? 0));
        $order->update_meta_data('_sheyla_sri_texto', (string) ($v['sri']['texto'] ?? ''));
        $order->update_meta_data('_sheyla_prueba', $prueba ? 'yes' : 'no');
        $order->delete_meta_data('_sheyla_error');
        $order->delete_meta_data('_sheyla_intentos');

        $nota = sprintf(
            '%sFactura Sheyla %s creada (total %s). SRI: %s.',
            $prueba ? '[PRUEBA – no se guardó en Sheyla] ' : '',
            $v['numero'] ?? '',
            wc_format_decimal($v['total'] ?? 0, 2),
            $v['sri']['texto'] ?? '—'
        );
        if (!empty($res['repetida'])) {
            $nota .= ' (ya existía: reintento sin duplicar)';
        }
        if (isset($v['total']) && abs((float) $v['total'] - (float) $order->get_total()) > 0.01) {
            $nota .= sprintf(' ATENCIÓN: el total de la factura (%s) no coincide con el del pedido (%s).', wc_format_decimal($v['total'], 2), wc_format_decimal($order->get_total(), 2));
        }
        $order->add_order_note($nota);
        $order->save();
        homii_sheyla_log('Pedido ' . $order->get_id() . ': ' . $nota);
    }

    private static function fallo(WC_Order $order, WP_Error $e, $reintentar)
    {
        $data = (array) $e->get_error_data();
        $msg = $e->get_error_message() . (!empty($data['campo']) ? ' [' . $data['campo'] . ']' : '') . ' (' . $e->get_error_code() . ')';
        $intentos = (int) $order->get_meta('_sheyla_intentos');

        if ($reintentar && $intentos < count(self::ESPERAS)) {
            $espera = self::ESPERAS[$intentos];
            $order->update_meta_data('_sheyla_intentos', $intentos + 1);
            $order->update_meta_data('_sheyla_error', $msg . sprintf(' – se reintenta en %d min.', $espera));
            $order->save();
            if ($intentos === 0) {
                $order->add_order_note('Sheyla: no se pudo facturar todavía, se reintentará automáticamente. ' . $msg);
            }
            self::encolar($order->get_id(), $espera);
        } else {
            $order->update_meta_data('_sheyla_error', $msg);
            $order->delete_meta_data('_sheyla_intentos');
            $order->save();
            $order->add_order_note('Sheyla: no se pudo crear la factura. ' . $msg . ' Corrija el dato y use «Facturar ahora».');
        }
        homii_sheyla_log('Pedido ' . $order->get_id() . ': ' . $msg, 'error');
    }

    /** Actualiza el estado SRI consultando GET /v1/ventas/{id}. */
    public static function refrescar_sri(WC_Order $order)
    {
        $id = (int) $order->get_meta('_sheyla_venta_id');
        if (!$id || $order->get_meta('_sheyla_prueba') === 'yes') {
            return new WP_Error('sin_factura', 'El pedido no tiene una factura real en Sheyla.');
        }
        $res = Homii_Sheyla_Api::get('/v1/ventas/' . $id);
        if (is_wp_error($res)) {
            return $res;
        }
        $sri = (array) ($res['venta']['sri'] ?? []);
        self::aplicar_sri($order, $sri);
        $order->save();
        return true;
    }

    public static function aplicar_sri(WC_Order $order, array $sri)
    {
        if (isset($sri['estado'])) {
            $order->update_meta_data('_sheyla_sri_estado', (int) $sri['estado']);
        }
        if (!empty($sri['texto'])) {
            $order->update_meta_data('_sheyla_sri_texto', (string) $sri['texto']);
        }
        foreach (['clave_acceso', 'numero_autorizacion', 'fecha_autorizacion', 'observacion'] as $k) {
            if (!empty($sri[$k])) {
                $order->update_meta_data('_sheyla_' . $k, (string) $sri[$k]);
            }
        }
    }

    public static function autorizada(WC_Order $order)
    {
        return in_array((int) $order->get_meta('_sheyla_sri_estado'), [2, 6], true);
    }
}
