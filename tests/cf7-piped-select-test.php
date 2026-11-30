<?php
/**
 * Tests the Contact Form 7 piped select handling.
 *
 * With a pipe such as "Sales|sales@example.com", CF7 replaces the submitted
 * "Sales" with "sales@example.com" in its posted data, and its mail tags read
 * that data. The helper used to put "Sales" back into CF7's data, so a form
 * whose To field is [department] tried to send to "Sales" during a test. Since
 * 2.6.3 the helper leaves such an email unaddressed and the email test failed.
 *
 * This checks that the filter:
 *  - returns CF7's piped value unchanged, so the recipient resolves as it does
 *    for a real submission before CheckView redirects the email;
 *  - stores the exact cv_entry_meta value (a serialized array for a select,
 *    an entity-encoded string otherwise), for one and two piped fields, and
 *    when another filter reordered or added values;
 *  - keeps the submitted values for the CheckView entry, for single and
 *    multiple selects;
 *  - records nothing for an unpiped select or a drop-down left blank, and
 *    raises no PHP warning for the blank one;
 * and that a piped recipient now reaches the test inbox.
 *
 * Self-contained: WordPress and CF7 are stubbed below, so this runs with plain
 * PHP (8.0+) from the plugin root:
 *
 *     php tests/cf7-piped-select-test.php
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
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'CHECKVIEW_INC_DIR', dirname( __DIR__ ) . '/includes/' );
define( 'CHECKVIEW_TEST_EMAIL', 'run123@test-mail.checkview.io' );
const TEST_ID = '3f2b6a4e-1c9d-4e8f-9a7b-2d5c6e8f0a1b';

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

// Any PHP warning or notice fails the run (the blank drop-down case used to warn).
$GLOBALS['cv_t_php_errors'] = array();
set_error_handler(
	function ( $no, $str, $file, $line ) {
		$GLOBALS['cv_t_php_errors'][] = "$str at " . basename( $file ) . ":$line";
		return true;
	}
);

/* ---- WordPress and helper stubs ----------------------------------------- */

$GLOBALS['cv_t_options'] = array();

class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}
class Checkview_Loader {
	public function __call( $name, $args ) {}
}
class CheckView {
	const PARAM_TEST_ID = 'checkview_test_id';
	public static function may_be_test() {
		return true;
	}
	public static function get_referrer_test_id() {
		return '';
	}
}
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function remove_filter( ...$a ) {
	return false;
}
function remove_action( ...$a ) {
	return false;
}
function has_filter( ...$a ) {
	return false;
}
function has_action( ...$a ) {
	return false;
}
function apply_filters( $hook, $value, ...$a ) {
	return $value;
}
function do_action( ...$a ) {}
function is_admin() {
	return true;
}
function wp_doing_ajax() {
	return false;
}
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}
function wp_json_encode( $v ) {
	return json_encode( $v );
}
// Enough of WordPress's is_email() for the addresses used here.
function is_email( $email ) {
	return preg_match( '/^[^@\s]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/i', (string) $email ) ? $email : false;
}
function maybe_unserialize( $v ) {
	return $v;
}
function maybe_serialize( $v ) {
	return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v;
}
function did_action( ...$a ) {
	return false;
}
function checkview_get_test_id() {
	return TEST_ID;
}
function checkview_should_allow_original_recipients() {
	return false;
}

require CHECKVIEW_INC_DIR . 'checkview-functions.php';
require CHECKVIEW_INC_DIR . 'formhelpers/class-checkview-cf7-helper.php';

// A CF7 form tag, as far as the filter reads it.
function cv_t_tag( $name ) {
	$tag       = new stdClass();
	$tag->name = $name;
	return $tag;
}

function cv_t_new() {
	return ( new ReflectionClass( 'Checkview_Cf7_Helper' ) )->newInstanceWithoutConstructor();
}

/* ---- Assertions --------------------------------------------------------- */

$GLOBALS['cv_t_fail'] = 0;
$GLOBALS['cv_t_pass'] = 0;
function cv_t_check( $label, $ok ) {
	if ( $ok ) {
		++$GLOBALS['cv_t_pass'];
		echo "ok   $label\n";
	} else {
		++$GLOBALS['cv_t_fail'];
		echo "FAIL $label\n";
	}
}

// What CF7 6.2.6 passes to wpcf7_posted_data_select (submission.php): the
// submitted value, cast to an array ('' becomes []) and mapped through the pipes.
// The last column is the cv_entry_meta value the entry clone stores.
$cases = array(
	// label, $value (piped), $value_orig (submitted), stored meta value.
	array( 'single, piped', array( 'sales@example.com' ), 'Sales', 'a:1:{i:0;s:5:"Sales";}' ),
	array( 'single, no pipe', array( 'Sales' ), 'Sales', 'a:1:{i:0;s:5:"Sales";}' ),
	array( 'single, left blank', array(), '', 'a:0:{}' ),
	array( 'single, piped, label with an apostrophe', array( 'mens@example.com' ), "Men's wear", 'a:1:{i:0;s:10:"Men\'s wear";}' ),
	array( 'multiple, piped', array( 'sales@example.com', 'support@example.com' ), array( 'Sales', 'Support' ), 'a:2:{i:0;s:5:"Sales";i:1;s:7:"Support";}' ),
	array( 'multiple, one of two piped', array( 'sales@example.com', 'Other' ), array( 'Sales', 'Other' ), 'a:2:{i:0;s:5:"Sales";i:1;s:5:"Other";}' ),
	array( 'multiple, include_blank chosen with a piped one', array( '', 'sales@example.com' ), array( '', 'Sales' ), 'a:2:{i:0;s:0:"";i:1;s:5:"Sales";}' ),
	array( 'multiple, no pipe', array( 'A', 'B' ), array( 'A', 'B' ), 'a:2:{i:0;s:1:"A";i:1;s:1:"B";}' ),
	array( 'multiple, nothing chosen', array(), '', 'a:0:{}' ),
	// A lower-priority filter changed CF7's array: the entry records what the browser posted.
	array( 'another filter reordered the values', array( 'support@example.com', 'sales@example.com' ), array( 'Sales', 'Support' ), 'a:2:{i:0;s:5:"Sales";i:1;s:7:"Support";}' ),
	array( 'another filter added a value', array( 'sales@example.com', 'extra@example.com' ), 'Sales', 'a:1:{i:0;s:5:"Sales";}' ),
);

foreach ( $cases as list( $label, $value, $value_orig, $stored ) ) {
	$cf7    = cv_t_new();
	$result = $cf7->checkview_handled_cf7_piped_data( $value, $value_orig, cv_t_tag( 'dept' ) );
	cv_t_check( "$label: CF7 keeps its own (piped) value", $result === $value );
	cv_t_check( "$label: entry stores the submitted value", $cf7->checkview_cf7_entry_meta_value( 'dept', $result ) === $stored );
	cv_t_check( "$label: other fields are untouched", "O&#039;Brien" === $cf7->checkview_cf7_entry_meta_value( 'your-name', "O'Brien" ) );
}

// Two piped fields in one submission keep their own values.
$cf7 = cv_t_new();
$cf7->checkview_handled_cf7_piped_data( array( 'sales@example.com' ), 'Sales', cv_t_tag( 'dept' ) );
$cf7->checkview_handled_cf7_piped_data( array( 'eu@example.com' ), 'Europe', cv_t_tag( 'region' ) );
cv_t_check( 'two piped fields: dept', 'a:1:{i:0;s:5:"Sales";}' === $cf7->checkview_cf7_entry_meta_value( 'dept', array( 'sales@example.com' ) ) );
cv_t_check( 'two piped fields: region', 'a:1:{i:0;s:6:"Europe";}' === $cf7->checkview_cf7_entry_meta_value( 'region', array( 'eu@example.com' ) ) );

// Anything CF7 would not send through this filter is left alone and recorded nowhere.
$cf7 = cv_t_new();
foreach ( array(
	'non-array value'       => array( 'Sales', 'Sales' ),
	'nested submitted'      => array( array( 'a@example.com' ), array( array( 'A' ) ) ),
	'non-string submitted'  => array( array( 'a@example.com' ), null ),
) as $label => list( $value, $value_orig ) ) {
	cv_t_check( "$label: returned unchanged", $cf7->checkview_handled_cf7_piped_data( $value, $value_orig, cv_t_tag( 'dept' ) ) === $value );
}
cv_t_check( 'odd shapes: nothing recorded', 'raw' === $cf7->checkview_cf7_entry_meta_value( 'dept', 'raw' ) );
cv_t_check( 'tag without a name: returned unchanged', array( 'a@example.com' ) === $cf7->checkview_handled_cf7_piped_data( array( 'a@example.com' ), 'A', cv_t_tag( '' ) ) );

// The 2.6.3 failure: To is [dept] with "Sales|sales@example.com". CF7 builds
// the recipient from its posted data, which now keeps the piped address, so
// the test inbox gets the email instead of the email being left unaddressed.
$cf7       = cv_t_new();
$posted    = $cf7->checkview_handled_cf7_piped_data( array( 'sales@example.com' ), 'Sales', cv_t_tag( 'dept' ) );
$recipient = implode( ', ', (array) $posted ); // As wpcf7_flat_join() does.
$mail      = $cf7->checkview_inject_email( array( 'recipient' => $recipient, 'additional_headers' => '' ) );
cv_t_check( 'piped recipient: mail is sent to the test inbox', CHECKVIEW_TEST_EMAIL === $mail['recipient'] );
// Control: what the old filter produced ("Sales") is still left unaddressed by the guard.
$mail = $cf7->checkview_inject_email( array( 'recipient' => 'Sales', 'additional_headers' => '' ) );
cv_t_check( 'control: a label as recipient is still left unaddressed', CHECKVIEW_TEST_EMAIL !== $mail['recipient'] );

cv_t_check( 'no PHP warnings or notices', array() === $GLOBALS['cv_t_php_errors'] );
foreach ( $GLOBALS['cv_t_php_errors'] as $e ) {
	echo "     $e\n";
}

$GLOBALS['cv_t_done'] = true;
printf( "\n%d passed, %d failed\n", $GLOBALS['cv_t_pass'], $GLOBALS['cv_t_fail'] );
exit( $GLOBALS['cv_t_fail'] ? 1 : 0 );
