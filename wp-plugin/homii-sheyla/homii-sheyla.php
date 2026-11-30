<?php
/**
 * Plugin Name: Homii – Sheyla
 * Description: Conecta WooCommerce con Sheyla API: factura electrónica por pedido, sincronización de stock y precios, importación de productos y avisos del SRI.
 * Version: 1.0.0
 * Author: Iceberg Agency
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: homii-sheyla
 */

defined('ABSPATH') || exit;

define('HOMII_SHEYLA_VERSION', '1.0.0');
define('HOMII_SHEYLA_FILE', __FILE__);
define('HOMII_SHEYLA_DIR', __DIR__);

require_once HOMII_SHEYLA_DIR . '/includes/class-api.php';
require_once HOMII_SHEYLA_DIR . '/includes/class-facturacion.php';
require_once HOMII_SHEYLA_DIR . '/includes/class-productos.php';
require_once HOMII_SHEYLA_DIR . '/includes/class-avisos.php';
require_once HOMII_SHEYLA_DIR . '/includes/class-checkout.php';
require_once HOMII_SHEYLA_DIR . '/includes/class-admin.php';

const HOMII_SHEYLA_OPT   = 'homii_sheyla_settings';
const HOMII_SHEYLA_GROUP = 'homii-sheyla';

/** Ajustes con sus valores por defecto. */
function homii_sheyla_opt($key = null)
{
    $defaults = [
        'api_key'          => '',
        'auto_facturar'    => 'yes',
        'estados'          => ['completed'],
        'formas'           => [],   // gateway_id => forma_pago_id
        'forma_default'    => 0,
        'tarjeta_nombre'   => 'VISA',
        'tarjeta_banco'    => '',
        'envio_codigo'     => '',
        'sync_activo'      => 'yes',
        'sync_precios'     => 'yes',
        'sync_stock'       => 'yes',
        'sync_minutos'     => 15,
        'importar_estado'  => 'draft',
        'prefijo_ref'      => 'HOMII-',
    ];
    $opts = wp_parse_args((array) get_option(HOMII_SHEYLA_OPT, []), $defaults);
    return $key === null ? $opts : ($opts[$key] ?? null);
}

function homii_sheyla_log($msg, $level = 'info', array $context = [])
{
    if (function_exists('wc_get_logger')) {
        wc_get_logger()->log($level, $msg, array_merge(['source' => 'homii-sheyla'], $context));
    }
}

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', HOMII_SHEYLA_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    Homii_Sheyla_Facturacion::init();
    Homii_Sheyla_Productos::init();
    Homii_Sheyla_Avisos::init();
    Homii_Sheyla_Checkout::init();
    if (is_admin()) {
        Homii_Sheyla_Admin::init();
    }
});

register_deactivation_hook(__FILE__, function () {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions(Homii_Sheyla_Productos::HOOK_SYNC, [], HOMII_SHEYLA_GROUP);
    }
});
