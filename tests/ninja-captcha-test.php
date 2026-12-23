<?php
/**
 * Tests that the Ninja Forms helper keeps Ninja Forms' built-in Turnstile and
 * hCaptcha widgets from rendering during a test.
 *
 * Ninja Forms (3.16) fills each field's `site_key` on
 * `ninja_forms_localize_field_settings_{type}` at priority 10, and its front
 * end renders the widget only when that key is set. It enqueues
 * `nf-cloudflare-turnstile` / `nf-hcaptcha` while it renders a form that has
 * one of those fields. This checks that:
 *  - the helper blanks `site_key` on both types' filters after Ninja Forms
 *    (the field itself stays in the form, so add-ons that read the field
 *    list are unaffected);
 *  - the helper no longer hooks `ninja_forms_form_fields`, which Ninja Forms
 *    core never applies;
 *  - a footer dequeue runs before the footer scripts print and removes
 *    exactly Ninja Forms' two handles;
 *  - anything that is not a settings array is passed through untouched.
 *
 * Self-contained: WordPress is stubbed below, so this runs with plain PHP
 * (8.0+) from the plugin root:
 *
 *     php tests/ninja-captcha-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with WordPress stubs; not shipped (see .distignore).

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'CHECKVIEW_INC_DIR', dirname( __DIR__ ) . '/includes/' );

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/* ---- WordPress and helper stubs ----------------------------------------- */

$GLOBALS['cv_t_hooks']    = array();
$GLOBALS['cv_t_dequeued'] = array();

class Checkview_Loader {
	public function __call( $name, $args ) {}
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['cv_t_hooks'][] = array( $hook, $callback, $priority );
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $callback, $priority, $args );
}
function wp_dequeue_script( $handle ) {
	$GLOBALS['cv_t_dequeued'][] = $handle;
}

require CHECKVIEW_INC_DIR . 'formhelpers/class-checkview-ninja-forms-helper.php';

$GLOBALS['cv_t_fail'] = 0;
function cv_t_check( $label, $ok ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) {
		++$GLOBALS['cv_t_fail'];
	}
}

/** The registrations of one hook, as [callback method, priority]. */
function cv_t_hooked( $hook ) {
	$found = array();
	foreach ( $GLOBALS['cv_t_hooks'] as $h ) {
		if ( $hook === $h[0] && is_array( $h[1] ) && $h[1][0] instanceof Checkview_Ninja_Forms_Helper ) {
			$found[] = array( $h[1][1], $h[2] );
		}
	}
	return $found;
}

/* ---- Hooks ---------------------------------------------------------------- */

$helper = $GLOBALS['checkview_ninjaforms_helper'];

foreach ( array( 'turnstile', 'hcaptcha' ) as $cv_t_type ) {
	cv_t_check( "the $cv_t_type site key is blanked after Ninja Forms fills it (priority 20)", array( array( 'checkview_blank_captcha_site_key', 20 ) ) === cv_t_hooked( 'ninja_forms_localize_field_settings_' . $cv_t_type ) );
}
cv_t_check( 'reCAPTCHA settings are not touched', array() === cv_t_hooked( 'ninja_forms_localize_field_settings_recaptcha' ) );
cv_t_check( 'nothing is hooked on ninja_forms_form_fields any more', array() === cv_t_hooked( 'ninja_forms_form_fields' ) );
cv_t_check( 'no field is removed from ninja_forms_display_fields', array() === cv_t_hooked( 'ninja_forms_display_fields' ) );
cv_t_check( 'the dequeue runs on wp_print_footer_scripts before priority 10', array( array( 'checkview_dequeue_captcha_scripts', 1 ) ) === cv_t_hooked( 'wp_print_footer_scripts' ) );

/* ---- Site key ------------------------------------------------------------- */

$settings = array(
	'id'       => 21,
	'type'     => 'turnstile',
	'site_key' => '0x4AAAAAAAexample',
	'theme'    => 'auto',
	'size'     => 'normal',
);
$out = $helper->checkview_blank_captcha_site_key( $settings );

cv_t_check( 'the site key is blanked', '' === $out['site_key'] );
cv_t_check( 'every other setting is kept', array_diff_key( $settings, array( 'site_key' => 1 ) ) === array_diff_key( $out, array( 'site_key' => 1 ) ) );
cv_t_check( 'settings with no site key get an empty one', array( 'type' => 'hcaptcha', 'site_key' => '' ) === $helper->checkview_blank_captcha_site_key( array( 'type' => 'hcaptcha' ) ) );
cv_t_check( 'a non-array value is passed through', 'x' === $helper->checkview_blank_captcha_site_key( 'x' ) && null === $helper->checkview_blank_captcha_site_key( null ) );

/* ---- Script dequeue ------------------------------------------------------- */

$helper->checkview_dequeue_captcha_scripts();
cv_t_check( 'exactly Ninja Forms\' two handles are dequeued', array( 'nf-cloudflare-turnstile', 'nf-hcaptcha' ) === $GLOBALS['cv_t_dequeued'] );

$GLOBALS['cv_t_done'] = true;
echo "\n" . ( $GLOBALS['cv_t_fail'] ? $GLOBALS['cv_t_fail'] . ' FAILED' : 'all passed' ) . "\n";
exit( $GLOBALS['cv_t_fail'] ? 1 : 0 );
