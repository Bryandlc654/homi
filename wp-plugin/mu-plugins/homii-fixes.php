<?php
/**
 * Plugin Name: Homii – correcciones de tienda
 * Description: Traducciones faltantes, checkout para Ecuador, oculta categorías/marcas sin productos, redes sin enlace y redirige páginas antiguas.
 * Version: 1.0.0
 */
defined('ABSPATH') || exit;

/* ------------------------------------------------------------------
 * 1. Textos en inglés de los widgets de Elementor Pro (no tienen traducción instalada).
 * ------------------------------------------------------------------ */
add_filter('gettext', function ($translation, $text, $domain) {
    if ($domain !== 'elementor-pro' && $domain !== 'woocommerce') {
        return $translation;
    }
    static $map = [
        'Cart Totals'                          => 'Total del carrito',
        'Update Cart'                          => 'Actualizar carrito',
        'Coupon code'                          => 'Código de cupón',
        'Apply coupon'                         => 'Aplicar cupón',
        'Proceed to Checkout'                  => 'Finalizar compra',
        'First Name'                           => 'Nombre',
        'Last Name'                            => 'Apellido',
        'Company Name'                         => 'Empresa',
        'Phone'                                => 'Teléfono',
        'Email Address'                        => 'Correo electrónico',
        'Street Address'                       => 'Dirección',
        'Town / City'                          => 'Ciudad',
        'Post Code'                            => 'Código postal',
        'Billing Details'                      => 'Datos de facturación',
        'Shipping Details'                     => 'Datos de envío',
        'Your Order'                           => 'Tu pedido',
        'Have a coupon?'                       => '¿Tienes un cupón?',
        'Click here to enter your coupon code' => 'Haz clic aquí para ingresar tu código',
        'Returning customer?'                  => '¿Ya tienes cuenta?',
        'Click here to login'                  => 'Inicia sesión aquí',
        'Search Results for: %s'               => 'Resultados para: %s',
    ];
    return $map[$text] ?? $translation;
}, 20, 3);

/* ------------------------------------------------------------------
 * 2. Búsqueda sin resultados: mensaje propio (la plantilla usa el de categoría vacía).
 * ------------------------------------------------------------------ */
add_action('template_redirect', function () {
    if (!is_search()) {
        return;
    }
    ob_start(function ($html) {
        $q = esc_html(get_search_query());
        return str_replace(
            ['Pronto tendremos productos aquí', 'Estamos actualizando esta categoría. Mientras tanto, mira todo nuestro catálogo.'],
            ['No encontramos resultados para «' . $q . '»', 'Prueba con otra palabra, revisa la ortografía o mira todo nuestro catálogo.'],
            $html
        );
    });
}, 1);

/* ------------------------------------------------------------------
 * 3. Checkout para Ecuador: código postal opcional y provincia sin preselección.
 * ------------------------------------------------------------------ */
add_filter('woocommerce_get_country_locale', function ($locale) {
    $locale['EC']['postcode'] = ['required' => false, 'hidden' => false, 'label' => 'Código postal (opcional)'];
    return $locale;
});
add_filter('default_checkout_billing_state', '__return_empty_string');
add_filter('default_checkout_shipping_state', '__return_empty_string');

/* ------------------------------------------------------------------
 * 4. Oculta enlaces a categorías, marcas y combinaciones sin productos
 *    (se vuelven a mostrar solos cuando se cargan productos).
 * ------------------------------------------------------------------ */
/**
 * Conteos de productos publicados por categoría (incluye subcategorías), por marca
 * y por combinación categoría+marca, con UNA sola consulta SQL.
 * (Antes se hacía un WP_Query por cada categoría, marca y combinación: con miles de
 * productos eran ~1.400 consultas y varios segundos por página.)
 */
function homii_fixes_counts()
{
    static $r = null;
    if ($r !== null) {
        return $r;
    }
    global $wpdb;
    $rows = $wpdb->get_results(
        "SELECT tr.object_id AS pid, tt.term_id AS tid, tt.taxonomy AS tax
           FROM {$wpdb->term_relationships} tr
           JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
           JOIN {$wpdb->posts} p ON p.ID = tr.object_id
          WHERE p.post_type = 'product' AND p.post_status = 'publish'
            AND tt.taxonomy IN ('product_cat', 'product_brand')"
    );
    $parent = [];
    $cats   = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
    $cats   = is_wp_error($cats) ? [] : $cats;
    foreach ($cats as $c) {
        $parent[(int) $c->term_id] = (int) $c->parent;
    }
    $prod = [];
    foreach ((array) $rows as $row) {
        $prod[(int) $row->pid][$row->tax][] = (int) $row->tid;
    }
    $cat = $brand = $pair = [];
    foreach ($prod as $p) {
        $mine = [];
        foreach ($p['product_cat'] ?? [] as $t) {
            for ($guard = 0; $t && $guard < 20; $guard++) {
                $mine[$t] = true;
                $t = $parent[$t] ?? 0;
            }
        }
        $bs = array_unique($p['product_brand'] ?? []);
        foreach ($bs as $b) {
            $brand[$b] = ($brand[$b] ?? 0) + 1;
        }
        foreach (array_keys($mine) as $c) {
            $cat[$c] = ($cat[$c] ?? 0) + 1;
            foreach ($bs as $b) {
                $pair[$c][$b] = ($pair[$c][$b] ?? 0) + 1;
            }
        }
    }
    return $r = ['cats' => $cats, 'cat' => $cat, 'brand' => $brand, 'pair' => $pair];
}

function homii_fixes_empty_selectors()
{
    $css = get_transient('homii_empty_links_css');
    if ($css !== false) {
        return $css;
    }
    $sel    = [];
    $n      = homii_fixes_counts();
    $cats   = $n['cats'];
    $brands = taxonomy_exists('product_brand') ? get_terms(['taxonomy' => 'product_brand', 'hide_empty' => false]) : [];
    $brands = is_wp_error($brands) ? [] : $brands;

    foreach ($cats as $c) {
        if (empty($n['cat'][$c->term_id])) {
            $sel[] = 'a[href*="/categoria-producto/' . $c->slug . '/"]';
            $sel[] = 'a[href*="product_cat=' . $c->slug . '"]';
            $sel[] = '.h-mega:has(> a[href*="/categoria-producto/' . $c->slug . '/"])';
            continue;
        }
        foreach ($brands as $b) {
            if (empty($n['pair'][$c->term_id][$b->term_id])) {
                $sel[] = 'a[href*="/categoria-producto/' . $c->slug . '/?product_brand=' . $b->slug . '"]';
            }
        }
    }
    foreach ($brands as $b) {
        if (empty($n['brand'][$b->term_id])) {
            $sel[] = 'a[href*="/tienda/?product_brand=' . $b->slug . '"]';
        }
    }
    $css = $sel ? implode(',', $sel) . '{display:none!important}' : '';
    set_transient('homii_empty_links_css', $css, DAY_IN_SECONDS);
    return $css;
}

function homii_fixes_flush_empty_css()
{
    delete_transient('homii_empty_links_css');
}
add_action('save_post_product', 'homii_fixes_flush_empty_css');
add_action('woocommerce_update_product', 'homii_fixes_flush_empty_css');
add_action('set_object_terms', 'homii_fixes_flush_empty_css');
add_action('trashed_post', 'homii_fixes_flush_empty_css');

add_action('wp_head', function () {
    $css = homii_fixes_empty_selectors();
    // Iconos de redes sin URL configurada.
    $css .= 'a.h-foot-social[href="#"],a.h-foot-social[href=""]{display:none!important}';
    echo '<style id="homii-fixes">' . $css . '</style>';
}, 50);

/* ------------------------------------------------------------------
 * 4b. Sidebar de categorías (popup Elementor #94) y menú:
 *     - conteos reales de productos publicados (incluye subcategorías),
 *     - oculta categorías vacías o que ya no existen,
 *     - animación de apertura/cierre más lenta y suave con fundido del fondo.
 * ------------------------------------------------------------------ */
function homii_fixes_cat_counts()
{
    $map = get_transient('homii_cat_counts');
    if ($map !== false) {
        return $map;
    }
    $map = [];
    $n   = homii_fixes_counts();
    foreach ($n['cats'] as $c) {
        $map[$c->slug] = (int) ($n['cat'][$c->term_id] ?? 0);
    }
    set_transient('homii_cat_counts', $map, DAY_IN_SECONDS);
    return $map;
}

function homii_fixes_flush_cat_counts()
{
    delete_transient('homii_cat_counts');
    delete_transient('homii_empty_links_css');
}
foreach (['save_post_product', 'woocommerce_update_product', 'set_object_terms', 'trashed_post', 'created_product_cat', 'edited_product_cat', 'delete_product_cat'] as $h) {
    add_action($h, 'homii_fixes_flush_cat_counts');
}

add_action('wp_head', function () {
    echo '<style id="homii-sidebar-anim">'
        . '#elementor-popup-modal-94 .dialog-widget-content.animated{animation-timing-function:cubic-bezier(.22,1,.36,1)!important}'
        . '#elementor-popup-modal-94{animation:homiiOverlayIn .8s ease both}'
        . '#elementor-popup-modal-94:has(.dialog-widget-content.reverse){animation:homiiOverlayOut .8s ease forwards}'
        . '@keyframes homiiOverlayIn{from{opacity:0}to{opacity:1}}'
        . '@keyframes homiiOverlayOut{from{opacity:1}to{opacity:0}}'
        . '@media (prefers-reduced-motion:reduce){#elementor-popup-modal-94,#elementor-popup-modal-94 .dialog-widget-content.animated{animation-duration:.01s!important}}'
        . '</style>';
}, 51);

add_action('wp_footer', function () {
    ?>
    <script id="homii-cat-filter">
    (function () {
        var counts = <?php echo wp_json_encode(homii_fixes_cat_counts()); ?>;
        function slugOf(a) {
            if (a.pathname.indexOf('/categoria-producto/') === -1) return null;
            var path = a.pathname.replace(/\/+$/, '').split('/');
            return { slug: path[path.length - 1], query: a.search };
        }
        function apply(root) {
            (root || document).querySelectorAll('a[href*="/categoria-producto/"]').forEach(function (a) {
                var s = slugOf(a);
                if (!s) return;
                var n = counts[s.slug];
                if (!n) {
                    a.style.setProperty('display', 'none', 'important');
                    var mega = a.parentElement && a.parentElement.classList.contains('h-mega') ? a.parentElement : null;
                    if (mega) mega.style.setProperty('display', 'none', 'important');
                    return;
                }
                if (!s.query) {
                    var c = a.querySelector('.h-side-count');
                    if (c) c.textContent = n;
                }
            });
        }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { apply(); });
        else apply();
        if (window.jQuery) jQuery(document).on('elementor/popup/show', function () { apply(); });
    })();
    </script>
    <?php
}, 99);

/* ------------------------------------------------------------------
 * 5. Páginas legales: título y diseño de Homii.
 * ------------------------------------------------------------------ */
const HOMII_LEGAL_SLUGS = ['politica-de-privacidad', 'terminos-y-condiciones', 'cambios-y-devoluciones'];

add_filter('the_content', function ($content) {
    if (!is_page(HOMII_LEGAL_SLUGS) || !in_the_loop() || !is_main_query()) {
        return $content;
    }
    return '<div class="homii-legal"><header class="homii-legal__hero"><span class="homii-legal__eyebrow">Información legal</span><h1>'
        . esc_html(get_the_title()) . '</h1></header><div class="homii-legal__body">' . $content . '</div>'
        . '<nav class="homii-legal__nav">'
        . '<a href="' . esc_url(home_url('/terminos-y-condiciones/')) . '">Términos y condiciones</a>'
        . '<a href="' . esc_url(home_url('/politica-de-privacidad/')) . '">Política de privacidad</a>'
        . '<a href="' . esc_url(home_url('/cambios-y-devoluciones/')) . '">Cambios y devoluciones</a>'
        . '</nav></div>';
}, 20);

add_action('wp_head', function () {
    if (!is_page(HOMII_LEGAL_SLUGS)) {
        return;
    }
    echo '<style id="homii-legal">'
        . '.homii-legal{max-width:860px;margin:0 auto;padding:40px 16px 72px;font-family:Poppins,system-ui,sans-serif;color:#374151;font-size:16px;line-height:1.7}'
        . '.homii-legal__hero{background:linear-gradient(135deg,#f0f9f8 0%,#fff 55%,#fff7ef 100%);border:1px solid #e5ecec;border-radius:24px;padding:32px;margin-bottom:32px}'
        . '.homii-legal__eyebrow{display:inline-block;font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#2c7a74;background:#e0f2f0;padding:6px 14px;border-radius:999px}'
        . '.homii-legal h1{font-family:Outfit,Poppins,sans-serif;font-size:clamp(28px,4vw,40px);font-weight:800;color:#111827;margin:14px 0 0;line-height:1.15}'
        . '.homii-legal__body h2{font-family:Outfit,Poppins,sans-serif;font-size:21px;font-weight:700;color:#111827;margin:32px 0 8px}'
        . '.homii-legal__body p,.homii-legal__body li{margin:0 0 12px}'
        . '.homii-legal__body ul,.homii-legal__body ol{padding-left:22px;margin:0 0 12px}'
        . '.homii-legal a{color:#2c7a74;font-weight:600}'
        . '.homii-legal__nav{display:flex;flex-wrap:wrap;gap:10px;margin-top:40px;padding-top:24px;border-top:1px solid #e5ecec}'
        . '.homii-legal__nav a{border:1px solid #d7e3e2;border-radius:999px;padding:8px 16px;text-decoration:none;font-size:14px}'
        . '</style>';
});

/* ------------------------------------------------------------------
 * 6. Páginas antiguas duplicadas → páginas oficiales de WooCommerce.
 * ------------------------------------------------------------------ */
add_action('template_redirect', function () {
    if (!is_404()) {
        return;
    }
    $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    $map = [
        'carrito'          => wc_get_cart_url(),
        'finalizar-compra' => wc_get_checkout_url(),
        'mi-cuenta'        => wc_get_page_permalink('myaccount'),
    ];
    if (isset($map[$path])) {
        wp_safe_redirect($map[$path], 301);
        exit;
    }
});

/* ------------------------------------------------------------------
 * 9. Tienda, categorías y marcas: 36 productos por página.
 *    Debe coincidir con "posts_per_page" del Collection Loop de la
 *    plantilla de archivo de productos (#275); si no, WordPress calcula
 *    mal el número de páginas y puede dar 404 en las últimas.
 * ------------------------------------------------------------------ */
const HOMII_PRODUCTOS_POR_PAGINA = 36;
add_filter('loop_shop_per_page', function () {
    return HOMII_PRODUCTOS_POR_PAGINA;
}, 20);

/* ------------------------------------------------------------------
 * 10. Grillas de productos en móvil: las columnas "1fr" no pueden ser más
 *     angostas que su contenido (títulos largos, imágenes), así que en
 *     pantallas chicas se ensanchaban, desbordaban y se superponían.
 *     minmax(0,1fr) + min-width:0 las obliga a repartir el ancho real.
 * ------------------------------------------------------------------ */
add_action('wp_head', function () {
    echo '<style id="homii-grid-movil">'
        . '.e-collection-loop-layout-base>*,.h-mini-grid>*,.e-collection-loop-item{min-width:0}'
        . '.h-card-img,.e-collection-loop-item img{max-width:100%;height:auto}'
        . '.h-card-title,.h-card-title a{overflow-wrap:anywhere;word-break:break-word}'
        // .h-card tiene ancho fijo (240px en móvil, 270px en tablet) pensado para los carruseles
        // de la portada; dentro de la grilla de tienda/categorías (#275, layout e-1327ec81-c271)
        // debe ocupar su columna, si no se sale de ella y se superpone con la de al lado.
        . '.elementor .e-1327ec81-c271 .h-card{width:100%!important;max-width:100%;min-width:0}'
        . '@media(max-width:1024px){.elementor .e-collection-loop-layout-base{grid-template-columns:repeat(3,minmax(0,1fr))!important}}'
        . '@media(max-width:767px){.elementor .e-collection-loop-layout-base{grid-template-columns:repeat(2,minmax(0,1fr))!important}'
        . '.elementor .h-mini-grid{grid-template-columns:repeat(2,minmax(0,1fr))!important}}'
        . '</style>';
}, 60);
