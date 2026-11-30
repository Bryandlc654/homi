<?php
/**
 * Plugin Name: Homii – Inicio de sesión y registro en páginas separadas
 * Description: /mi-cuenta-homii/ muestra solo el inicio de sesión; /crear-cuenta/ ([homii_registro]) solo el registro.
 *              El registro lo sigue procesando WooCommerce (WC_Form_Handler::process_registration).
 */
defined('ABSPATH') || exit;

const HOMII_REGISTRO_SLUG = 'crear-cuenta';

function homii_registro_url()
{
    $p = get_page_by_path(HOMII_REGISTRO_SLUG);
    return $p ? get_permalink($p) : home_url('/' . HOMII_REGISTRO_SLUG . '/');
}

function homii_es_registro()
{
    return is_page(HOMII_REGISTRO_SLUG);
}

/* ------------------------------------------------------------------
 * 1. Pantalla de inicio de sesión sin la columna de registro.
 *    Solo se "apaga" el registro mientras se dibuja este formulario:
 *    la opción global sigue en "yes", que WooCommerce exige para registrar.
 * ------------------------------------------------------------------ */
function homii_sin_registro_en_login()
{
    return 'no';
}
add_action('woocommerce_before_customer_login_form', function () {
    add_filter('pre_option_woocommerce_enable_myaccount_registration', 'homii_sin_registro_en_login');
}, 1);
add_action('woocommerce_after_customer_login_form', function () {
    remove_filter('pre_option_woocommerce_enable_myaccount_registration', 'homii_sin_registro_en_login');
}, 1);

add_action('woocommerce_login_form_end', function () {
    if (!function_exists('is_account_page') || !is_account_page() || homii_es_registro()) {
        return;
    }
    echo '<p class="homii-auth-switch">¿No tienes cuenta? <a href="' . esc_url(homii_registro_url()) . '">Crear cuenta</a></p>';
});

/* ------------------------------------------------------------------
 * 2. Página de registro: [homii_registro]
 * ------------------------------------------------------------------ */
add_shortcode('homii_registro', function () {
    if (!function_exists('WC')) {
        return '';
    }
    if (is_user_logged_in()) {
        return '<p>Ya iniciaste sesión. <a href="' . esc_url(wc_get_page_permalink('myaccount')) . '">Ir a mi cuenta</a></p>';
    }
    $login_url = wc_get_page_permalink('myaccount');
    ob_start();
    echo '<div class="woocommerce">';
    if (function_exists('woocommerce_output_all_notices')) {
        woocommerce_output_all_notices();
    }
    ?>
<div class="hacc-auth hacc-auth--registro">
  <aside class="hacc-auth__aside">
    <span class="hacc-eyebrow hacc-eyebrow--light">Únete a Homii</span>
    <h2>Crea tu cuenta</h2>
    <p>Regístrate en un minuto para comprar más rápido y seguir cada pedido.</p>
    <ul>
      <li><i class="hacc-ic hacc-ic--truck"></i><span><b>Seguimiento en tiempo real</b>Conoce dónde está tu pedido.</span></li>
      <li><i class="hacc-ic hacc-ic--bolt"></i><span><b>Compra más rápida</b>Tus direcciones guardadas.</span></li>
      <li><i class="hacc-ic hacc-ic--shield"></i><span><b>Garantía oficial</b>Historial de compras siempre a mano.</span></li>
    </ul>
    <a class="hacc-auth__track" href="<?php echo esc_url(home_url('/rastrea-tu-pedido/')); ?>">¿Solo quieres rastrear un pedido? <b>Rastrear sin iniciar sesión →</b></a>
  </aside>
  <div class="hacc-auth__main">
    <h2>Crear cuenta</h2>
    <form method="post" class="woocommerce-form woocommerce-form-register register" <?php do_action('woocommerce_register_form_tag'); ?>>
      <?php do_action('woocommerce_register_form_start'); ?>

      <?php if ('no' === get_option('woocommerce_registration_generate_username')) : ?>
        <p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
          <label for="reg_username">Nombre de usuario&nbsp;<span class="required" aria-hidden="true">*</span></label>
          <input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="username" id="reg_username" autocomplete="username" value="<?php echo !empty($_POST['username']) ? esc_attr(wp_unslash($_POST['username'])) : ''; // phpcs:ignore ?>" required aria-required="true" />
        </p>
      <?php endif; ?>

      <p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
        <label for="reg_email">Correo electrónico&nbsp;<span class="required" aria-hidden="true">*</span></label>
        <input type="email" class="woocommerce-Input woocommerce-Input--text input-text" name="email" id="reg_email" autocomplete="email" value="<?php echo !empty($_POST['email']) ? esc_attr(wp_unslash($_POST['email'])) : ''; // phpcs:ignore ?>" required aria-required="true" />
      </p>

      <?php if ('no' === get_option('woocommerce_registration_generate_password')) : ?>
        <p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
          <label for="reg_password">Contraseña&nbsp;<span class="required" aria-hidden="true">*</span></label>
          <input type="password" class="woocommerce-Input woocommerce-Input--text input-text" name="password" id="reg_password" autocomplete="new-password" required aria-required="true" />
        </p>
      <?php else : ?>
        <p>Te enviaremos a tu correo un enlace para crear tu contraseña.</p>
      <?php endif; ?>

      <?php do_action('woocommerce_register_form'); ?>

      <p class="woocommerce-form-row form-row">
        <?php wp_nonce_field('woocommerce-register', 'woocommerce-register-nonce'); ?>
        <button type="submit" class="woocommerce-Button woocommerce-button button woocommerce-form-register__submit" name="register" value="Registrarse">Crear cuenta</button>
      </p>

      <?php do_action('woocommerce_register_form_end'); ?>
      <p class="homii-auth-switch">¿Ya tienes cuenta? <a href="<?php echo esc_url($login_url); ?>">Inicia sesión</a></p>
    </form>
  </div>
</div>
    <?php
    echo '</div>';
    return ob_get_clean();
});

/* La página de registro usa los mismos estilos que "Mi cuenta" (se cargan cuando is_account_page()). */
add_filter('woocommerce_is_account_page', function ($is) {
    return $is || homii_es_registro();
});

/* Con sesión iniciada, /crear-cuenta/ lleva a Mi cuenta. */
add_action('template_redirect', function () {
    if (homii_es_registro() && is_user_logged_in() && function_exists('wc_get_page_permalink')) {
        wp_safe_redirect(wc_get_page_permalink('myaccount'));
        exit;
    }
});

/* Tras registrarse, ir al panel de Mi cuenta. */
add_filter('woocommerce_registration_redirect', function () {
    return wc_get_page_permalink('myaccount');
});

add_action('wp_head', function () {
    if (!function_exists('is_account_page') || !is_account_page()) {
        return;
    }
    echo '<style id="homii-cuenta">'
        . '.homii-auth-switch{margin:18px 0 0;text-align:center;font-size:14px;color:#4b5563}'
        . '.homii-auth-switch a{font-weight:700;color:var(--hc-t,#0f766e);text-decoration:none}'
        . '.homii-auth-switch a:hover{text-decoration:underline}'
        . '.hacc-auth--registro .woocommerce-form-register__submit{width:100%!important;height:52px!important;font-size:15px!important;border-radius:14px!important}'
        . '</style>';
}, 60);
