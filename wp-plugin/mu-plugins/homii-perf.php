<?php
/**
 * Plugin Name: Homii – rendimiento portada
 * Description: Quita recursos que la portada no usa (mejora PageSpeed).
 */
defined('ABSPATH') || exit;
add_action('wp_enqueue_scripts', function () {
    if (is_admin() || !is_front_page()) {
        return;
    }
    wp_dequeue_script('comment-reply');
    wp_dequeue_style('wc-blocks-style');
}, 100);

/*
 * El JS se carga al primer toque/scroll (LiteSpeed "retrasar JS"). Hasta entonces el slider
 * muestra fija la primera diapositiva en vez de la animación solo-CSS (que dejaba la 2.ª en blanco).
 */
add_action('wp_head', function () {
    if (!is_front_page()) {
        return;
    }
    echo '<style id="homii-perf-hero">'
        . '[data-id="7c44335d"]:not(.slider-js-ready) [data-id="449e66ea"]>a{animation:none!important}'
        . '[data-id="7c44335d"]:not(.slider-js-ready) [data-id="449e66ea"]>a:nth-child(1){opacity:1;visibility:visible;z-index:2}'
        . '[data-id="7c44335d"]:not(.slider-js-ready) [data-id="449e66ea"]>a:nth-child(n+2){opacity:0;visibility:hidden;z-index:1}'
        . '[data-id="7c44335d"]:not(.slider-js-ready) [data-id="432df8e7"],[data-id="7c44335d"]:not(.slider-js-ready) [data-id="128082f4"]{animation:none!important;transform:none}'
        . '[data-id="7c44335d"]:not(.slider-js-ready) [data-id="2c38bcfe"],[data-id="7c44335d"]:not(.slider-js-ready) [data-id="2ad170ed"]{animation:none!important}'
        . '</style>';
}, 99);
