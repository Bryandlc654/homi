<?php
/**
 * Plugin Name: Homii – Ocultar precios en la vitrina
 * Description: Oculta los precios de los productos en tienda, categorías, ficha, buscador, menús y portada.
 *              Se mantienen en carrito, checkout, Mi cuenta, correos y el panel (necesarios para cobrar y facturar).
 *              Para volver a mostrar los precios basta con borrar este archivo.
 */
defined('ABSPATH') || exit;

/** true cuando la petición actual debe mostrar la vitrina sin precios. */
function homii_precios_ocultos()
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (defined('WP_CLI') || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $cache = false;
    }
    if (wp_doing_ajax()) {
        // Solo el buscador en vivo es "vitrina"; el carrito AJAX conserva precios.
        $accion = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        return $cache = ($accion === 'homii_search_products');
    }
    if (is_admin()) {
        return $cache = false;
    }
    if (!did_action('wp')) {
        return false; // todavía no se sabe qué página es: no fijar caché
    }
    if (function_exists('is_cart') && (is_cart() || is_checkout() || is_account_page())) {
        return $cache = false;
    }
    return $cache = true;
}

function homii_precios_en_correo()
{
    return did_action('woocommerce_email_header') > did_action('woocommerce_email_footer');
}

// Precio estándar de WooCommerce (tarjetas, relacionados, buscador...).
add_filter('woocommerce_get_price_html', function ($html) {
    return (homii_precios_ocultos() && !homii_precios_en_correo()) ? '' : $html;
}, 999);

// wc_price(): lo usa la etiqueta dinámica "Product Price" de Elementor (tarjetas y menú del encabezado).
add_filter('wc_price', function ($html) {
    return (homii_precios_ocultos() && !homii_precios_en_correo()) ? '' : $html;
}, 999);

// Datos estructurados (Google): sin precio en la ficha.
add_filter('woocommerce_structured_data_product', function ($markup) {
    if (homii_precios_ocultos()) {
        unset($markup['offers']);
    }
    return $markup;
}, 999);

// Filtro de precios y orden por precio en la barra lateral de la tienda.
add_action('wp_head', function () {
    if (!homii_precios_ocultos()) {
        return;
    }
    echo '<style id="homii-precios">'
        . 'details.hflt__grp:has(.hflt__price){display:none!important}'
        . '.h-mini-price,.homii-search-item-price,.woocommerce-Price-amount{display:none!important}'
        // Precios escritos a mano en tarjetas y comparativas de la portada (Elementor)
        . '.h-card-price,.h-card-old,.h-vs-price,.h-card-badge{display:none!important}'
        // Banners de ofertas de la portada: precio, "Antes $", precio tachado (clases de estilo de Elementor)
        . '.e-7ef0ea1c-6a7e,.e-438324d1-2eb4,.e-43513017-cad2,.e-2ad3e581-f466,.e-5af8cfb-faff,.e-4827596f-3f8e{display:none!important}'
        // Píldoras "Ahorras $…", "-24%", "-21%", "-15% OFF": se oculta la píldora completa
        . '.elementor-element:has(>.e-fc77a7a-1c80),.elementor-element:has(>.e-37453c7b-3e3c),'
        . '.elementor-element:has(>.e-118050aa-d7fe),.elementor-element:has(>.e-2e6135f6-ee5d),'
        . '.elementor-element:has(>.h-tile-tag-text){display:none!important}'
        . '</style>';
}, 99);
add_action('wp_footer', function () {
    if (!homii_precios_ocultos()) {
        return;
    }
    // data-no-optimize / data-no-defer: que LiteSpeed no lo retrase hasta la primera interacción.
    echo "<script data-no-optimize=\"1\" data-no-defer=\"1\">document.querySelectorAll('.hflt__sort option[value=\"price\"],.hflt__sort option[value=\"price-desc\"]').forEach(function(o){o.remove()});</script>";
}, 99);
