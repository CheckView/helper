<?php
/**
 * Tests that a test order whose test asked to hold back integrations stays
 * suppressed after the per-test options are deleted: a later save of the
 * order by another request must not deliver `order.*` webhooks.
 *
 * Self-contained: WordPress and WooCommerce are stubbed below, so this runs
 * with plain PHP (8.0+) from the plugin root:
 *
 *     php tests/order-integration-suppression-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with WordPress stubs; not shipped (see .distignore).

// Command line only: if a copy of this file reaches a site, a web request must not run it.
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'CHECKVIEW_INC_DIR', dirname( __DIR__ ) . '/includes/' );

const TEST_UUID  = '1b4e28ba-2fa1-4d3b-8c5e-6a1f0b3c9d2e';
const OTHER_UUID = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

/* ---- WordPress / WooCommerce stubs -------------------------------------- */

class Checkview_Admin_Logs {
	public static $lines = array();
	public static function add( $type, $line ) {
		self::$lines[] = $line;
	}
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	return true;
}
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	return true;
}
function doing_action( $hook = null ) {
	return false;
}
function is_wp_error( $thing ) {
	return false;
}

$GLOBALS['cv_t_options'] = array();
function get_option( $name, $default = false ) {
	return $GLOBALS['cv_t_options'][ $name ] ?? $default;
}

$GLOBALS['cv_t_user_meta'] = array();
function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['cv_t_user_meta'][ $user_id ][ $key ] ?? '';
}
function add_user_meta( $user_id, $key, $value, $unique = false ) {
	if ( $unique && isset( $GLOBALS['cv_t_user_meta'][ $user_id ][ $key ] ) ) {
		return false;
	}
	$GLOBALS['cv_t_user_meta'][ $user_id ][ $key ] = $value;
	return true;
}

$GLOBALS['cv_t_db']      = array();
$GLOBALS['cv_t_next_id'] = 100;

class WC_Order {}

/**
 * Enough of WC_Order for the stamper and the suppression check. save() runs
 * the helper's stamping hooks in the order WC_Abstract_Order::save() fires
 * them, and stores the object's meta with the write.
 */
class CV_T_Order extends WC_Order {
	public $id = 0;
	public $data;
	public function __construct( array $data = array(), $id = 0 ) {
		$this->id   = $id;
		$this->data = $data + array(
			'payment_method' => 'checkview',
			'billing_email'  => TEST_UUID . '@test-mail.checkview.io',
			'created_via'    => 'checkout',
			'status'         => 'processing',
			'parent_id'      => 0,
			'meta'           => array(),
		);
	}
	public function get_id() {
		return $this->id;
	}
	public function get_payment_method( $context = 'view' ) {
		return $this->data['payment_method'];
	}
	public function get_billing_email( $context = 'view' ) {
		return $this->data['billing_email'];
	}
	public function get_created_via( $context = 'view' ) {
		return $this->data['created_via'];
	}
	public function get_parent_id( $context = 'view' ) {
		return $this->data['parent_id'];
	}
	public function get_status( $context = 'view' ) {
		return $this->data['status'];
	}
	public function get_meta( $key ) {
		return $this->data['meta'][ $key ] ?? '';
	}
	public function update_meta_data( $key, $value ) {
		$this->data['meta'][ $key ] = $value;
	}
	public function save() {
		$woo = $GLOBALS['cv_t_woo'];
		// A request that is not the test's (a background job): CHECKVIEW_TEST_ID
		// is not defined there, so no stamper runs.
		$in_test = defined( 'CHECKVIEW_TEST_ID' ) && empty( $GLOBALS['cv_t_other_request'] );
		if ( $in_test ) {
			$woo->checkview_stamp_new_order_object( $this ); // woocommerce_before_order_object_save
		}
		$is_new = ! $this->id;
		if ( $is_new ) {
			$this->id = $GLOBALS['cv_t_next_id']++;
		}
		$GLOBALS['cv_t_db'][ $this->id ] = $this->data;
		if ( $in_test ) {
			if ( $is_new ) {
				$woo->checkview_stamp_order_meta( $this->id ); // woocommerce_new_order
			}
			$woo->checkview_stamp_order_meta_from_save( $this ); // woocommerce_after_order_object_save
		}
		return $this->id;
	}
}
function wc_get_order( $id ) {
	if ( ! isset( $GLOBALS['cv_t_db'][ $id ] ) ) {
		return false;
	}
	return new CV_T_Order( $GLOBALS['cv_t_db'][ $id ], $id );
}

class CV_T_Session {
	public $data = array();
	public function get( $key, $default = null ) {
		return $this->data[ $key ] ?? $default;
	}
}
class CV_T_WC {
	public $session;
}
$GLOBALS['cv_t_wc']          = new CV_T_WC();
$GLOBALS['cv_t_wc']->session = new CV_T_Session();
function WC() {
	return $GLOBALS['cv_t_wc'];
}

class CV_T_Webhook {
	private $topic;
	public function __construct( $topic ) {
		$this->topic = $topic;
	}
	public function get_topic() {
		return $this->topic;
	}
}

/* ---- Code under test ---------------------------------------------------- */

class CheckView {
	const PARAM_TEST_ID              = 'checkview_test_id';
	const META_TEST_USER             = '_checkview_test_user';
	const META_SUPPRESS_INTEGRATIONS = '_checkview_suppress_integrations';
}
require CHECKVIEW_INC_DIR . 'checkview-functions.php';
require CHECKVIEW_INC_DIR . 'woocommercehelper/class-checkview-woo-automated-testing.php';

$GLOBALS['cv_t_woo'] = ( new ReflectionClass( 'Checkview_Woo_Automated_Testing' ) )->newInstanceWithoutConstructor();

/* ---- Helpers ------------------------------------------------------------ */

$cv_t_failures = 0;
$cv_t_count    = 0;
function cv_t_check( $label, $ok ) {
	global $cv_t_failures, $cv_t_count;
	++$cv_t_count;
	if ( $ok ) {
		echo "ok   $label\n";
	} else {
		++$cv_t_failures;
		echo "FAIL $label\n";
	}
}
/** The options the test-init request writes for a test with Disable Actions on. */
function cv_t_test_started( $test_id ) {
	$GLOBALS['cv_t_options'][ 'disable_webhooks_' . $test_id ] = 'true';
	$GLOBALS['cv_t_options'][ 'disable_actions_' . $test_id ]  = 'true';
}
/** checkview_complete_test() at the end of the order-placing request. */
function cv_t_test_completed( $test_id ) {
	unset( $GLOBALS['cv_t_options'][ 'disable_webhooks_' . $test_id ], $GLOBALS['cv_t_options'][ 'disable_actions_' . $test_id ] );
}
/** Would WooCommerce deliver this webhook topic for the order? */
function cv_t_delivers( $topic, $order_id ) {
	return $GLOBALS['cv_t_woo']->checkview_filter_webhooks( true, new CV_T_Webhook( $topic ), $order_id );
}
function cv_t_meta( $id, $key ) {
	return $GLOBALS['cv_t_db'][ $id ]['meta'][ $key ] ?? null;
}
/** An order that already exists, saved before this request. */
function cv_t_existing( array $data ) {
	$id                        = $GLOBALS['cv_t_next_id']++;
	$GLOBALS['cv_t_db'][ $id ] = ( new CV_T_Order( $data ) )->data;
	return $id;
}
/** Loads and saves the order in a request that is not the test's. */
function cv_t_save_elsewhere( $id ) {
	$GLOBALS['cv_t_other_request'] = true;
	$order                         = wc_get_order( $id );
	$order->update_meta_data( '_some_plugin_synced', 'yes' );
	$order->save();
	$GLOBALS['cv_t_other_request'] = false;
}

/* ---- Pure predicate cases (no test request) ------------------------------ */

$plain = ( new CV_T_Order( array( 'payment_method' => 'stripe', 'billing_email' => 'shopper@example.com' ) ) )->save();
cv_t_check( 'a real order is never suppressible', false === checkview_is_suppressible_test_order( $plain ) );
cv_t_check( 'a real order\'s webhooks deliver', true === cv_t_delivers( 'order.updated', $plain ) );

$wrong = ( new CV_T_Order(
	array(
		'meta' => array(
			'checkview_test_id'                => TEST_UUID,
			'payment_made_by'                  => 'checkview',
			'_checkview_suppress_integrations' => OTHER_UUID,
		),
	)
) )->save();
cv_t_check( 'a suppress flag naming another test does not suppress', false === checkview_is_suppressible_test_order( $wrong ) );

$no_stamp = ( new CV_T_Order( array( 'meta' => array( '_checkview_suppress_integrations' => TEST_UUID ) ) ) )->save();
cv_t_check( 'a suppress flag without a test id does not suppress', false === checkview_is_suppressible_test_order( $no_stamp ) );

/* ---- Disable Actions on: the order keeps suppression after the test ----- */

define( 'CHECKVIEW_TEST_ID', TEST_UUID );

cv_t_test_started( TEST_UUID );
$order_id = ( new CV_T_Order() )->save();

cv_t_check( 'the test order is stamped with the test id', TEST_UUID === cv_t_meta( $order_id, 'checkview_test_id' ) );
cv_t_check( 'the test order records the suppression with the test id', TEST_UUID === cv_t_meta( $order_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'order.updated is held back during the test', false === cv_t_delivers( 'order.updated', $order_id ) );

// A real order the bot's request re-saves is not stamped at all.
$real_id = cv_t_existing( array( 'payment_method' => 'stripe', 'billing_email' => 'shopper@example.com' ) );
wc_get_order( $real_id )->save();
cv_t_check( 'a real order re-saved during the test gets no test id', null === cv_t_meta( $real_id, 'checkview_test_id' ) );
cv_t_check( 'a real order re-saved during the test gets no suppression record', null === cv_t_meta( $real_id, '_checkview_suppress_integrations' ) );

cv_t_test_completed( TEST_UUID );
cv_t_check( 'the per-test options are gone after the order-placing request', false === checkview_test_suppression_requested( TEST_UUID ) );
cv_t_check( 'the order is still suppressible after the options are gone', true === checkview_is_suppressible_test_order( $order_id ) );
cv_t_save_elsewhere( $order_id );
cv_t_check( 'a save by another request keeps the suppression record', TEST_UUID === cv_t_meta( $order_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'order.updated from a later save is still held back', false === cv_t_delivers( 'order.updated', $order_id ) );
cv_t_check( 'the real order\'s webhooks still deliver', true === cv_t_delivers( 'order.updated', $real_id ) );
cv_t_check( 'order.created from a later request is still held back', false === cv_t_delivers( 'order.created', (string) $order_id ) );
cv_t_check( 'the Mailchimp gate still blocks a later push', false === $GLOBALS['cv_t_woo']->checkview_mailchimp_should_push_order( $order_id ) );

$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch still turns suppression off', true === cv_t_delivers( 'order.updated', $order_id ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

/* ---- An order stamped on the after-save path also records it ------------ */

cv_t_test_started( TEST_UUID );
$pending_id = cv_t_existing( array( 'payment_method' => 'stripe', 'billing_email' => 'someone@example.com', 'created_via' => 'admin' ) );
WC()->session->data['order_awaiting_payment'] = $pending_id;
wc_get_order( $pending_id )->save();
cv_t_check( 'the session\'s pending order is stamped on save', TEST_UUID === cv_t_meta( $pending_id, 'checkview_test_id' ) );
cv_t_check( 'the session\'s pending order records the suppression', TEST_UUID === cv_t_meta( $pending_id, '_checkview_suppress_integrations' ) );
cv_t_test_completed( TEST_UUID );
WC()->session->data = array();
cv_t_check( 'its later order.updated is held back', false === cv_t_delivers( 'order.updated', $pending_id ) );

/* ---- Disable Actions off: nothing is recorded, webhooks deliver --------- */

$off_id = ( new CV_T_Order() )->save();
cv_t_check( 'a test without Disable Actions is still stamped', TEST_UUID === cv_t_meta( $off_id, 'checkview_test_id' ) );
cv_t_check( 'a test without Disable Actions records no suppression', null === cv_t_meta( $off_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'its order.updated delivers', true === cv_t_delivers( 'order.updated', $off_id ) );

/* ---- Stamped before the options existed: the record is added later ----- */

$early_id = ( new CV_T_Order() )->save();
cv_t_check( 'an order stamped without options has no record yet', null === cv_t_meta( $early_id, '_checkview_suppress_integrations' ) );
cv_t_test_started( TEST_UUID );
wc_get_order( $early_id )->save();
cv_t_check( 'its next save in the test request adds the record', TEST_UUID === cv_t_meta( $early_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'and keeps the original test id', TEST_UUID === cv_t_meta( $early_id, 'checkview_test_id' ) );

/* ---- A sub-order made after the options are gone inherits the record --- */

$parent_id = ( new CV_T_Order() )->save();
cv_t_test_completed( TEST_UUID );
$child_id = ( new CV_T_Order( array( 'parent_id' => $parent_id, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com', 'created_via' => 'marketplace' ) ) )->save();
cv_t_check( 'the sub-order is stamped through its parent', TEST_UUID === cv_t_meta( $child_id, 'checkview_test_id' ) );
cv_t_check( 'the sub-order inherits the parent\'s record', TEST_UUID === cv_t_meta( $child_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'the sub-order\'s later order.updated is held back', false === cv_t_delivers( 'order.updated', $child_id ) );

$plain_parent = ( new CV_T_Order() )->save(); // Options gone: stamped, no record.
$plain_child  = ( new CV_T_Order( array( 'parent_id' => $plain_parent, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com', 'created_via' => 'marketplace' ) ) )->save();
cv_t_check( 'a sub-order of a parent without the record gets none', null === cv_t_meta( $plain_child, '_checkview_suppress_integrations' ) );

/* ---- Customers a test creates (account-required checkout) -------------- */

cv_t_test_started( TEST_UUID );
$GLOBALS['cv_t_woo']->checkview_stamp_test_customer( 501 );
cv_t_check( 'the test customer is stamped with the test id', TEST_UUID === get_user_meta( 501, '_checkview_test_user', true ) );
cv_t_check( 'the test customer records the suppression', TEST_UUID === get_user_meta( 501, '_checkview_suppress_integrations', true ) );
cv_t_check( 'customer.created is held back during the test', false === cv_t_delivers( 'customer.created', 501 ) );
cv_t_test_completed( TEST_UUID );
cv_t_check( 'customer.updated from a later request is still held back', false === cv_t_delivers( 'customer.updated', '501' ) );
cv_t_check( 'customer.deleted at clean-up is held back', false === cv_t_delivers( 'customer.deleted', 501 ) );

$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch lets the customer webhook through', true === cv_t_delivers( 'customer.updated', 501 ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

$GLOBALS['cv_t_woo']->checkview_stamp_test_customer( 502 ); // Options gone: Disable Actions off.
cv_t_check( 'a test customer without Disable Actions records no suppression', '' === get_user_meta( 502, '_checkview_suppress_integrations', true ) );
cv_t_check( 'its customer.updated delivers', true === cv_t_delivers( 'customer.updated', 502 ) );
cv_t_check( 'a real customer\'s customer.updated delivers', true === cv_t_delivers( 'customer.updated', 503 ) );

$GLOBALS['cv_t_user_meta'][504] = array( '_checkview_suppress_integrations' => TEST_UUID );
cv_t_check( 'a user with the record but no test id is not held back', true === cv_t_delivers( 'customer.updated', 504 ) );

/* ---- Summary ------------------------------------------------------------ */

$GLOBALS['cv_t_done'] = true;
echo "\n$cv_t_count checks, $cv_t_failures failed\n";
exit( $cv_t_failures ? 1 : 0 );
