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
define( 'HOUR_IN_SECONDS', 3600 );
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

$GLOBALS['cv_t_transients'] = array();
function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['cv_t_transients'][ $name ] = $value;
	return true;
}
function get_transient( $name ) {
	return $GLOBALS['cv_t_transients'][ $name ] ?? false;
}
function checkview_delete_transient_everywhere( $name ) {
	unset( $GLOBALS['cv_t_transients'][ $name ] );
}
function __( $text, $domain = 'default' ) {
	return $text;
}
class WP_Error {
	public $code;
	public $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code = $code;
		$this->data = $data;
	}
}
class WP_REST_Request {
	private $method;
	private $route;
	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public function get_method() {
		return $this->method;
	}
	public function get_route() {
		return $this->route;
	}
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
class WC_Order_Refund {
	public $parent_id;
	public function __construct( $parent_id ) {
		$this->parent_id = $parent_id;
	}
	public function get_parent_id() {
		return $this->parent_id;
	}
	public function get_meta( $key ) {
		return '';
	}
}
$GLOBALS['cv_t_refunds'] = array();
$GLOBALS['cv_t_user_id'] = 1;
function get_current_user_id() {
	return $GLOBALS['cv_t_user_id'];
}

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
			'customer_id'    => 0,
			'meta'           => array(),
		);
	}
	public $changes = array();
	public function get_changes() {
		return $this->changes;
	}
	public function set_parent_id( $id ) {
		$this->data['parent_id']    = $id;
		$this->changes['parent_id'] = $id;
	}
	public function get_customer_id( $context = 'view' ) {
		return $this->data['customer_id'];
	}
	public function delete( $force = false ) {
		unset( $GLOBALS['cv_t_db'][ $this->id ] );
		return true;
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
		// cv_t_other_request: a request that is not a CheckView test (a
		// background job). In production CHECKVIEW_TEST_ID is undefined there
		// and the test-mode stampers are not registered; the stub cannot
		// undefine the constant, so it skips the test-mode hooks instead. The
		// always-on hook still runs (and still sees the constant).
		$in_test = defined( 'CHECKVIEW_TEST_ID' ) && empty( $GLOBALS['cv_t_other_request'] );
		// woocommerce_before_order_object_save: the always-on hook, then the test-mode one.
		$woo->checkview_inherit_suppression_from_parent( $this );
		if ( $in_test ) {
			$woo->checkview_stamp_new_order_object( $this );
		}
		$is_new = ! $this->id;
		if ( $is_new ) {
			$this->id = $GLOBALS['cv_t_next_id']++;
		}
		$GLOBALS['cv_t_db'][ $this->id ] = $this->data;
		$this->changes                   = array();
		// woocommerce_update_order (an order.updated hook) fires inside the
		// data store's update, before woocommerce_after_order_object_save.
		if ( ! $is_new ) {
			$GLOBALS['cv_t_update_delivers'][ $this->id ][] = $woo->checkview_filter_webhooks( true, new CV_T_Webhook( 'order.updated' ), $this->id );
			$GLOBALS['cv_t_action_delivers'][ $this->id ][] = $woo->checkview_filter_webhooks( true, new CV_T_Webhook( 'action.woocommerce_update_order' ), $this->id );
		}
		if ( $in_test ) {
			if ( $is_new ) {
				$woo->checkview_stamp_order_meta( $this->id ); // woocommerce_new_order
			}
			$woo->checkview_stamp_order_meta_from_save( $this ); // woocommerce_after_order_object_save
		}
		return $this->id;
	}
}
/** Ids of orders carrying the CheckView marker (the list guard's two queries). */
function wc_get_orders( $query ) {
	$ids = array();
	foreach ( $GLOBALS['cv_t_db'] as $id => $row ) {
		if ( ( $row['meta']['payment_made_by'] ?? '' ) === 'checkview' || 'checkview' === $row['payment_method'] ) {
			$ids[] = $id;
		}
	}
	return $ids;
}
function wc_get_order( $id ) {
	if ( isset( $GLOBALS['cv_t_refunds'][ $id ] ) ) {
		return new WC_Order_Refund( $GLOBALS['cv_t_refunds'][ $id ] );
	}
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
function cv_t_get( $route, $method = 'GET' ) {
	return $GLOBALS['cv_t_woo']->checkview_hide_suppressed_test_order_from_rest( null, null, new WP_REST_Request( $method, $route ) );
}
function cv_t_stamp_logs() {
	return count( array_filter( Checkview_Admin_Logs::$lines, function ( $l ) {
		return 0 === strpos( $l, 'Stamped' ) || 0 === strpos( $l, 'Copied' );
	} ) );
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

/* ---- A sub-order a background job creates for a test order ------------ */
// Runs before CHECKVIEW_TEST_ID is defined below: the only section that is a
// true non-test request. Keep it above the define().

$bg_parent = cv_t_existing( array( 'meta' => array( 'checkview_test_id' => TEST_UUID, 'payment_made_by' => 'checkview', '_checkview_suppress_integrations' => TEST_UUID ) ) );
$bg_child  = ( new CV_T_Order( array( 'parent_id' => $bg_parent, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com', 'created_via' => 'marketplace' ) ) )->save();
cv_t_check( 'a background sub-order copies the parent\'s test id', TEST_UUID === cv_t_meta( $bg_child, 'checkview_test_id' ) );
cv_t_check( 'a background sub-order copies the parent\'s record', TEST_UUID === cv_t_meta( $bg_child, '_checkview_suppress_integrations' ) );
cv_t_check( 'a background sub-order is marked as CheckView\'s', 'checkview' === cv_t_meta( $bg_child, 'payment_made_by' ) );
cv_t_check( 'a background sub-order\'s order.created is held back', false === cv_t_delivers( 'order.created', $bg_child ) );

$bg_off_parent = cv_t_existing( array( 'meta' => array( 'checkview_test_id' => TEST_UUID, 'payment_made_by' => 'checkview' ) ) );
$bg_off_child  = ( new CV_T_Order( array( 'parent_id' => $bg_off_parent, 'payment_method' => 'stripe' ) ) )->save();
cv_t_check( 'a sub-order of a Disable Actions off test order copies the stamp', TEST_UUID === cv_t_meta( $bg_off_child, 'checkview_test_id' ) );
cv_t_check( 'but no record', null === cv_t_meta( $bg_off_child, '_checkview_suppress_integrations' ) );
cv_t_check( 'and its order.created delivers', true === cv_t_delivers( 'order.created', $bg_off_child ) );

// A plugin copied the parent's meta (test id, no record) onto the sub-order.
$bg_cloned = ( new CV_T_Order( array( 'parent_id' => $bg_parent, 'payment_method' => 'stripe', 'meta' => array( 'checkview_test_id' => TEST_UUID, 'payment_made_by' => 'checkview' ) ) ) )->save();
cv_t_check( 'a sub-order carrying the parent\'s test id gets the record', TEST_UUID === cv_t_meta( $bg_cloned, '_checkview_suppress_integrations' ) );
cv_t_check( 'its order.created is held back', false === cv_t_delivers( 'order.created', $bg_cloned ) );
$bg_foreign = ( new CV_T_Order( array( 'parent_id' => $bg_parent, 'payment_method' => 'stripe', 'meta' => array( 'checkview_test_id' => OTHER_UUID ) ) ) )->save();
cv_t_check( 'a sub-order carrying another test\'s id is left alone', null === cv_t_meta( $bg_foreign, '_checkview_suppress_integrations' ) && OTHER_UUID === cv_t_meta( $bg_foreign, 'checkview_test_id' ) );

$bg_real_child = ( new CV_T_Order( array( 'parent_id' => $plain, 'payment_method' => 'stripe' ) ) )->save();
cv_t_check( 'a sub-order of a real order copies nothing', null === cv_t_meta( $bg_real_child, 'checkview_test_id' ) );

/* ---- Disable Actions on: the order keeps suppression after the test ----- */

define( 'CHECKVIEW_TEST_ID', TEST_UUID );
// A Woo checkout test's front-end request registers the test-mode stampers.
$cv_t_stampers = new ReflectionProperty( 'Checkview_Woo_Automated_Testing', 'test_stampers_registered' );
if ( PHP_VERSION_ID < 80100 ) { // CI runs 8.0; deprecated (no effect) since 8.1.
	$cv_t_stampers->setAccessible( true );
}
$cv_t_stampers->setValue( $GLOBALS['cv_t_woo'], true );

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
$cv_t_stamps_before = cv_t_stamp_logs();
cv_t_save_elsewhere( $order_id );
cv_t_check( 'a save by another request runs no stamper', cv_t_stamp_logs() === $cv_t_stamps_before );
cv_t_check( 'the freshly loaded order still carries the record', TEST_UUID === cv_t_meta( $order_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'order.updated fired inside that save is held back', false === end( $GLOBALS['cv_t_update_delivers'][ $order_id ] ) );
cv_t_check( 'order.updated from a later save is still held back', false === cv_t_delivers( 'order.updated', $order_id ) );
cv_t_check( 'the real order\'s webhooks still deliver', true === cv_t_delivers( 'order.updated', $real_id ) );
cv_t_check( 'order.created from a later request is still held back', false === cv_t_delivers( 'order.created', (string) $order_id ) );
cv_t_check( 'the Mailchimp gate still blocks a later push', false === $GLOBALS['cv_t_woo']->checkview_mailchimp_should_push_order( $order_id ) );
cv_t_check( 'action.woocommerce_order_status_completed is held back', false === cv_t_delivers( 'action.woocommerce_order_status_completed', $order_id ) );
cv_t_check( 'action.woocommerce_payment_complete is held back', false === cv_t_delivers( 'action.woocommerce_payment_complete', (string) $order_id ) );
cv_t_check( 'an action hook not known to pass an order delivers', true === cv_t_delivers( 'action.woocommerce_order_note_added', $order_id ) );
cv_t_check( 'an order action for a real order delivers', true === cv_t_delivers( 'action.woocommerce_order_status_completed', $real_id ) );
$cv_t_resp = cv_t_get( '/wc/v3/orders/' . $order_id );
cv_t_check( 'GET /wc/v3/orders/<id> answers WooCommerce\'s 404 for the test order', $cv_t_resp instanceof WP_Error && 404 === $cv_t_resp->data['status'] && 'woocommerce_rest_shop_order_invalid_id' === $cv_t_resp->code );
$GLOBALS['cv_t_user_id'] = 0;
cv_t_check( 'an anonymous GET is left to WooCommerce\'s own permission check', null === cv_t_get( '/wc/v3/orders/' . $order_id ) );
$GLOBALS['cv_t_user_id'] = 1;
$GLOBALS['cv_t_refunds'][9001] = $order_id;
cv_t_check( 'order.updated passing a refund of the test order is held back', false === cv_t_delivers( 'order.updated', 9001 ) );
$GLOBALS['cv_t_refunds'][9002] = $real_id;
cv_t_check( 'order.updated passing a refund of a real order delivers', true === cv_t_delivers( 'order.updated', 9002 ) );
cv_t_check( 'subscription.updated for the test order is held back', false === cv_t_delivers( 'subscription.updated', $order_id ) );
cv_t_check( 'GET /wc/v2/orders/<id>/ is covered too', cv_t_get( '/wc/v2/orders/' . $order_id . '/' ) instanceof WP_Error );
cv_t_check( 'GET of a real order dispatches normally', null === cv_t_get( '/wc/v3/orders/' . $real_id ) );
cv_t_check( 'a write to the test order dispatches normally', null === cv_t_get( '/wc/v3/orders/' . $order_id, 'PUT' ) );
cv_t_check( 'the test order\'s notes answer 404', cv_t_get( '/wc/v3/orders/' . $order_id . '/notes' ) instanceof WP_Error );
cv_t_check( 'a real order\'s refunds dispatch normally', null === cv_t_get( '/wc/v3/orders/' . $real_id . '/refunds' ) );
cv_t_check( 'an action on any hook passing the test order object is held back', false === cv_t_delivers( 'action.some_plugin_order_hook', wc_get_order( $order_id ) ) );
cv_t_check( 'an action passing a real order object delivers', true === cv_t_delivers( 'action.some_plugin_order_hook', wc_get_order( $real_id ) ) );
cv_t_check( 'action.woocommerce_before_delete_order is held back', false === cv_t_delivers( 'action.woocommerce_before_delete_order', $order_id ) );
cv_t_check( 'action.woocommerce_order_action_send_invoice is held back', false === cv_t_delivers( 'action.woocommerce_order_action_send_invoice', $order_id ) );
cv_t_check( 'a case-variant route answers 404 too', cv_t_get( '/wc/v3/Orders/' . $order_id ) instanceof WP_Error );
cv_t_check( 'an action topic with a suffix is held back', false === cv_t_delivers( 'action.woocommerce_payment_complete.v2', $order_id ) );
$cv_t_list = $GLOBALS['cv_t_woo']->checkview_exclude_test_orders_from_rest( array( 'post__in' => array( $order_id, $real_id ) ), null );
cv_t_check( '?include= drops the test order and keeps the real one', array( $real_id ) === $cv_t_list['post__in'] );
$cv_t_list = $GLOBALS['cv_t_woo']->checkview_exclude_test_orders_from_rest( array( 'include' => array( $order_id ) ), null );
cv_t_check( '?include= of only test orders matches nothing', array( PHP_INT_MAX ) === $cv_t_list['include'] );
$cv_t_list = $GLOBALS['cv_t_woo']->checkview_exclude_test_orders_from_rest( array( 'post__in' => array() ), null );
cv_t_check( 'a list with an empty include gets no include restriction', array() === $cv_t_list['post__in'] );

$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch still turns suppression off', true === cv_t_delivers( 'order.updated', $order_id ) );
cv_t_check( 'the kill switch lets the action webhook through', true === cv_t_delivers( 'action.woocommerce_order_status_completed', $order_id ) );
cv_t_check( 'the kill switch lets the REST read through', null === cv_t_get( '/wc/v3/orders/' . $order_id ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );

/* ---- An order stamped on the after-save path also records it ------------ */

cv_t_test_started( TEST_UUID );
$pending_id = cv_t_existing( array( 'payment_method' => 'stripe', 'billing_email' => 'someone@example.com', 'created_via' => 'admin' ) );
WC()->session->data['order_awaiting_payment'] = $pending_id;
wc_get_order( $pending_id )->save();
cv_t_check( 'the session\'s pending order is stamped on save', TEST_UUID === cv_t_meta( $pending_id, 'checkview_test_id' ) );
cv_t_check( 'the session\'s pending order records the suppression', TEST_UUID === cv_t_meta( $pending_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'the order.updated fired by the stamping save itself is held back', false === $GLOBALS['cv_t_update_delivers'][ $pending_id ][0] );
cv_t_check( 'the action.woocommerce_update_order fired by that save is held back', false === $GLOBALS['cv_t_action_delivers'][ $pending_id ][0] );
cv_t_check( 'no order.updated for it was let through', ! in_array( true, $GLOBALS['cv_t_update_delivers'][ $pending_id ], true ) );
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
cv_t_check( 'no order.updated from those saves was let through', ! in_array( true, $GLOBALS['cv_t_update_delivers'][ $early_id ], true ) );
cv_t_check( 'and keeps the original test id', TEST_UUID === cv_t_meta( $early_id, 'checkview_test_id' ) );

/* ---- In the test's own request, after the options are gone, a sub-order
        inherits the record through the stamper's parent fallback ---------- */

$parent_id = ( new CV_T_Order() )->save();
cv_t_test_completed( TEST_UUID );
$child_id = ( new CV_T_Order( array( 'parent_id' => $parent_id, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com', 'created_via' => 'marketplace' ) ) )->save();
cv_t_check( 'the sub-order is stamped through its parent', TEST_UUID === cv_t_meta( $child_id, 'checkview_test_id' ) );
cv_t_check( 'the sub-order inherits the parent\'s record', TEST_UUID === cv_t_meta( $child_id, '_checkview_suppress_integrations' ) );
cv_t_check( 'the sub-order\'s later order.updated is held back', false === cv_t_delivers( 'order.updated', $child_id ) );

$plain_parent = ( new CV_T_Order() )->save(); // Options gone: stamped, no record.
$plain_child  = ( new CV_T_Order( array( 'parent_id' => $plain_parent, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com', 'created_via' => 'marketplace' ) ) )->save();
cv_t_check( 'a sub-order of a parent without the record gets none', null === cv_t_meta( $plain_child, '_checkview_suppress_integrations' ) );

/* ---- Another test's sub-orders, while this test's request runs -------- */

$other_parent = cv_t_existing( array( 'meta' => array( 'checkview_test_id' => OTHER_UUID, 'payment_made_by' => 'checkview', '_checkview_suppress_integrations' => OTHER_UUID ) ) );
$GLOBALS['cv_t_other_request'] = true; // A job for test B, inline in test A's request.
$other_child = ( new CV_T_Order( array( 'parent_id' => $other_parent, 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com' ) ) )->save();
$GLOBALS['cv_t_other_request'] = false;
cv_t_check( 'another test\'s sub-order copies that test\'s id', OTHER_UUID === cv_t_meta( $other_child, 'checkview_test_id' ) );
cv_t_check( 'another test\'s sub-order copies that test\'s record', OTHER_UUID === cv_t_meta( $other_child, '_checkview_suppress_integrations' ) );

// An existing order given a test parent on a later save.
$GLOBALS['cv_t_other_request'] = true;
$reparent = cv_t_existing( array( 'payment_method' => 'stripe', 'billing_email' => 'vendor@example.com' ) );
$cv_t_o   = wc_get_order( $reparent );
$cv_t_o->set_parent_id( $other_parent );
$cv_t_o->save();
$GLOBALS['cv_t_other_request'] = false;
cv_t_check( 'an order re-parented under a test order inherits its stamp', OTHER_UUID === cv_t_meta( $reparent, 'checkview_test_id' ) );
cv_t_check( 'and its record', OTHER_UUID === cv_t_meta( $reparent, '_checkview_suppress_integrations' ) );

// This test's own sub-order in a test request where the test-mode stampers
// are not registered (admin-ajax): the always-on hook stamps it.
$cv_t_prop = new ReflectionProperty( 'Checkview_Woo_Automated_Testing', 'test_stampers_registered' );
if ( PHP_VERSION_ID < 80100 ) {
	$cv_t_prop->setAccessible( true );
}
$cv_t_prop->setValue( $GLOBALS['cv_t_woo'], false );
$own_parent = cv_t_existing( array( 'meta' => array( 'checkview_test_id' => TEST_UUID, 'payment_made_by' => 'checkview', '_checkview_suppress_integrations' => TEST_UUID ) ) );
$GLOBALS['cv_t_other_request'] = true;
$ajax_child = ( new CV_T_Order( array( 'parent_id' => $own_parent, 'payment_method' => 'stripe' ) ) )->save();
$GLOBALS['cv_t_other_request'] = false;
$cv_t_prop->setValue( $GLOBALS['cv_t_woo'], true );
cv_t_check( 'without the test-mode stampers, the test\'s own sub-order is stamped', TEST_UUID === cv_t_meta( $ajax_child, 'checkview_test_id' ) && TEST_UUID === cv_t_meta( $ajax_child, '_checkview_suppress_integrations' ) );

$GLOBALS['cv_t_other_request'] = true;
$untouched = cv_t_existing( array( 'parent_id' => $other_parent, 'payment_method' => 'stripe' ) );
wc_get_order( $untouched )->save();
$GLOBALS['cv_t_other_request'] = false;
cv_t_check( 'an existing child saved without a parent change is left alone', null === cv_t_meta( $untouched, 'checkview_test_id' ) );

/* ---- Customers a test creates (account-required checkout) -------------- */

cv_t_test_started( TEST_UUID );
$GLOBALS['cv_t_woo']->checkview_stamp_test_customer( 501 );
cv_t_check( 'the test customer is stamped with the test id', TEST_UUID === get_user_meta( 501, '_checkview_test_user', true ) );
cv_t_check( 'the test customer records the suppression', TEST_UUID === get_user_meta( 501, '_checkview_suppress_integrations', true ) );
cv_t_check( 'customer.created is held back during the test', false === cv_t_delivers( 'customer.created', 501 ) );
$GLOBALS['cv_t_options']['cv_suppression_kill_switch'] = 'true';
cv_t_check( 'the kill switch lets customer.created through during the test', true === cv_t_delivers( 'customer.created', 501 ) );
cv_t_check( 'the kill switch lets product.updated through during the test', true === cv_t_delivers( 'product.updated', 77 ) );
unset( $GLOBALS['cv_t_options']['cv_suppression_kill_switch'] );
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

// Customer stamped before the options existed gets the record with its order's.
cv_t_test_started( TEST_UUID );
$late_order = ( new CV_T_Order( array( 'customer_id' => 502 ) ) )->save();
cv_t_check( 'a test customer gets the record when its order does', TEST_UUID === get_user_meta( 502, '_checkview_suppress_integrations', true ) );
$real_customer_order = ( new CV_T_Order( array( 'customer_id' => 503 ) ) )->save();
cv_t_check( 'a real customer on a test order gets no record', '' === get_user_meta( 503, '_checkview_suppress_integrations', true ) );
cv_t_test_completed( TEST_UUID );

/* ---- order.deleted at clean-up follows the test's setting -------------- */

Checkview_Woo_Automated_Testing::checkview_delete_orders( $late_order, false );
cv_t_check( 'a suppressed test order\'s deletion is marked', 1 === get_transient( 'cv_deleted_test_order_' . $late_order ) );
cv_t_check( 'its order.deleted is held back', false === cv_t_delivers( 'order.deleted', $late_order ) );
Checkview_Woo_Automated_Testing::checkview_delete_orders( $off_id, false );
cv_t_check( 'a Disable Actions off order\'s deletion is not marked', false === get_transient( 'cv_deleted_test_order_' . $off_id ) );
cv_t_check( 'its order.deleted delivers', true === cv_t_delivers( 'order.deleted', $off_id ) );

/* ---- Summary ------------------------------------------------------------ */

$GLOBALS['cv_t_done'] = true;
echo "\n$cv_t_count checks, $cv_t_failures failed\n";
exit( $cv_t_failures ? 1 : 0 );
