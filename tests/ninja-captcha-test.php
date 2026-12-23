<?php
/**
 * Tests that the Ninja Forms helper leaves Ninja Forms' built-in Turnstile
 * and hCaptcha out of the form during a test.
 *
 * Ninja Forms (3.16) prints the fields the browser gets from the
 * `ninja_forms_display_fields` filter with wp_json_encode(), then enqueues
 * `nf-cloudflare-turnstile` / `nf-hcaptcha` for a form that has one of those
 * fields. This checks that:
 *  - the helper hooks that filter (not `ninja_forms_form_fields`, which Ninja
 *    Forms core never applies) and a footer dequeue that runs before the
 *    footer scripts print;
 *  - only `turnstile` and `hcaptcha` fields are dropped, and the list stays a
 *    JSON array (sequential keys);
 *  - anything that is not a list of field arrays is passed through untouched;
 *  - the dequeue removes exactly Ninja Forms' two handles.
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

cv_t_check( 'the field filter is on ninja_forms_display_fields', array( array( 'checkview_remove_captcha_fields', 20 ) ) === cv_t_hooked( 'ninja_forms_display_fields' ) );
cv_t_check( 'nothing is hooked on ninja_forms_form_fields any more', array() === cv_t_hooked( 'ninja_forms_form_fields' ) );
cv_t_check( 'the dequeue runs on wp_print_footer_scripts before priority 10', array( array( 'checkview_dequeue_captcha_scripts', 1 ) ) === cv_t_hooked( 'wp_print_footer_scripts' ) );

/* ---- Field removal -------------------------------------------------------- */

$fields = array(
	array( 'id' => 1, 'type' => 'email' ),
	array( 'id' => 2, 'type' => 'turnstile' ),
	array( 'id' => 3, 'type' => 'recaptcha' ),
	array( 'id' => 4, 'type' => 'hcaptcha' ),
	array( 'id' => 5 ),
	array( 'id' => 6, 'type' => 'submit' ),
);
$out = $helper->checkview_remove_captcha_fields( $fields );

cv_t_check( 'turnstile and hcaptcha are dropped, the rest kept in order', array( 1, 3, 5, 6 ) === array_column( $out, 'id' ) );
cv_t_check( 'the result is still a list', array_keys( $out ) === range( 0, count( $out ) - 1 ) );
cv_t_check( 'the result encodes as a JSON array', '[' === substr( json_encode( $out ), 0, 1 ) );
cv_t_check( 'a form with no captcha is returned unchanged', array_slice( $fields, 0, 1 ) === $helper->checkview_remove_captcha_fields( array_slice( $fields, 0, 1 ) ) );
cv_t_check( 'an empty list stays empty', array() === $helper->checkview_remove_captcha_fields( array() ) );
cv_t_check( 'a form with only a captcha encodes as an empty JSON array', '[]' === json_encode( $helper->checkview_remove_captcha_fields( array( array( 'type' => 'turnstile' ) ) ) ) );
cv_t_check( 'a type in another case is not matched', 1 === count( $helper->checkview_remove_captcha_fields( array( array( 'type' => 'Turnstile' ) ) ) ) );
cv_t_check( 'a non-array value is passed through', 'x' === $helper->checkview_remove_captcha_fields( 'x' ) && null === $helper->checkview_remove_captcha_fields( null ) );
cv_t_check( 'a non-array entry is kept', array( 'raw' ) === $helper->checkview_remove_captcha_fields( array( 'raw' ) ) );

/* ---- Script dequeue ------------------------------------------------------- */

$helper->checkview_dequeue_captcha_scripts();
cv_t_check( 'exactly Ninja Forms\' two handles are dequeued', array( 'nf-cloudflare-turnstile', 'nf-hcaptcha' ) === $GLOBALS['cv_t_dequeued'] );

$GLOBALS['cv_t_done'] = true;
echo "\n" . ( $GLOBALS['cv_t_fail'] ? $GLOBALS['cv_t_fail'] . ' FAILED' : 'all passed' ) . "\n";
exit( $GLOBALS['cv_t_fail'] ? 1 : 0 );
