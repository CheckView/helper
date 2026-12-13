<?php
/**
 * Checkview_Woo_Automated_Testing class
 *
 * @since 1.0.0
 *
 * @package CheckView
 * @subpackage CheckView/includes/woocommercehelper
 */

/**
 * Sets up WooCommerce for CheckView automated testing.
 *
 * Modifies hooks, manages testing product, manages customer account,
 * handles email recipients, etc.
 */
class Checkview_Woo_Automated_Testing {
	/**
	 * Priority at which `checkview_stamp_order_meta` is registered on
	 * `woocommerce_new_order` (and via the adapter on
	 * `woocommerce_after_order_object_save`).
	 *
	 * Why strictly less than 200: Mailchimp for WooCommerce registers
	 * `MailChimp_Service::handleOrderCreate` on
	 * `woocommerce_new_order @ priority 200`. For other addons (Shippo's
	 * WC webhooks, Mailchimp's order-meta readers, etc) to see the
	 * `checkview_test_id` meta when they run on the same hook, our
	 * stamping function MUST run first. This priority is also the
	 * "early enough" requirement for `woocommerce_after_order_object_save`
	 * so the meta lands before WC enqueues any `order.updated` webhook
	 * for the same save.
	 *
	 * DO NOT change to a value ≥ 200 without first auditing every addon
	 * registered on `woocommerce_new_order` for downstream meta reads.
	 *
	 * @since 2.0.34
	 *
	 * @var int
	 */
	const STAMP_PRIORITY = 1;

	/**
	 * Slug the test product is created with.
	 *
	 * @since 2.6.2
	 */
	const TEST_PRODUCT_SLUG = 'checkview-testing-product';

	/**
	 * WooCommerce's own class that alerts the store's phones (the WooCommerce
	 * mobile app) about a new order. Since WooCommerce 10.7.
	 *
	 * @since 2.6.8
	 */
	const WOO_PUSH_TRIGGER = 'Automattic\\WooCommerce\\Internal\\PushNotifications\\Triggers\\NewOrderNotificationTrigger';

	/**
	 * Plugin name.
	 *
	 * @since 1.0.0
	 * @access private
	 *
	 * @var string $plugin_name The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * Plugin version.
	 *
	 * @since 1.0.0
	 * @access private
	 *
	 * @var string $version The current version of this plugin.
	 */
	private $version;

	/**
	 * Loader.
	 *
	 * @since 1.0.0
	 * @access private
	 *
	 * @var bool/class $loader The hooks loader of this plugin.
	 */
	private $loader;

	/**
	 * Per-request answers to "does this parent order carry this test's id",
	 * keyed by parent order id. Set to true as soon as an order is seen with,
	 * or given, this test's stamp; a stamp cannot be removed within the request.
	 *
	 * @since 2.6.2
	 *
	 * @var array<int, bool>
	 */
	private $parent_is_test_order = array();

	/**
	 * Runs of the two order hooks in progress, by hook name, with the
	 * WooCommerce phone alert callbacks each one took off (`held`) or gave
	 * back (`restored`). Same shape as `$myworks_held_callbacks`.
	 *
	 * @since 2.6.8
	 *
	 * @var array<string, array<int, array{held: array, restored: array}>>
	 */
	private $held_push_callbacks = array();

	/**
	 * Per-request memo: parent order id => whether it carries this test's
	 * suppression record (`CheckView::META_SUPPRESS_INTEGRATIONS`).
	 *
	 * @since 2.6.5
	 *
	 * @var array<int, bool>
	 */
	private $parent_has_suppression = array();

	/**
	 * Per-request memo for the always-on sub-order inheritance: parent order
	 * id => array( test id or '', whether the parent carries a matching
	 * suppression record ).
	 *
	 * @since 2.6.5
	 *
	 * @var array<int, array{0: string, 1: bool}>
	 */
	private $parent_test_stamp = array();

	/**
	 * Whether this request registered the test-mode order stampers
	 * (`checkview_test_mode()`: a Woo checkout test, front end).
	 *
	 * @since 2.6.5
	 *
	 * @var bool
	 */
	private $test_stampers_registered = false;

	/**
	 * Per-request memo of the live CheckView test order ids for the
	 * ShipStation export switch (null until first asked).
	 *
	 * @since 2.6.7
	 *
	 * @var array<int, true>|null
	 */
	private $shipstation_test_order_ids = null;

	/**
	 * MyWorks Sync callbacks moved on or off an order hook while it runs:
	 * hook name => stack with one entry per run of the hook (a hook can run
	 * inside itself). `held` lists the callbacks taken off for a test order,
	 * `restored` the ones put back for a real order that runs inside a test
	 * order's run. Each callback is array( callback, priority, accepted args ).
	 *
	 * @since 2.6.7
	 *
	 * @var array<string, array<int, array{held: array, restored: array}>>
	 */
	private $myworks_held_callbacks = array();

	/**
	 * Constructor.
	 *
	 * Initiates class properties, adds hooks.
	 *
	 * @since 1.0.0
	 *
	 * @param string           $plugin_name The name of this plugin.
	 * @param string           $version The version of this plugin.
	 * @param Checkview_Loader $loader Loads the hooks.
	 */
	public function __construct( $plugin_name, $version, $loader ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
		$this->loader      = $loader;

		if ( $this->loader ) {
			// The test product is no longer created on every Woo site: CheckView
			// creates it, as a draft, the first time it needs it (product list or
			// set-status). This one-time pass drafts the published product older
			// helpers created on sites that never run Woo tests.
			$this->loader->add_action(
				'admin_init',
				$this,
				'checkview_maybe_draft_legacy_test_product',
				200
			);

			$this->loader->add_action(
				'trashed_post',
				$this,
				'checkview_trash_product_option',
				20
			);

			// Hook into after_delete_post to delete the option when the product is permanently deleted.
			$this->loader->add_action(
				'after_delete_post',
				$this,
				'checkview_after_delete_product'
			);
			// The product list is cached for 12 hours. Refresh it when a product
			// or variation is saved (created, renamed, published, trashed,
			// restored) or permanently deleted. WooCommerce skips save_post when
			// a save changes only product data, so its own hooks are needed too.
			$save_hooks = array(
				'save_post_product',
				'save_post_product_variation',
				'woocommerce_update_product',
				'woocommerce_update_product_variation',
			);
			foreach ( $save_hooks as $save_hook ) {
				$this->loader->add_action(
					$save_hook,
					$this,
					'checkview_clear_products_cache'
				);
			}
			$this->loader->add_action(
				'after_delete_post',
				$this,
				'checkview_clear_products_cache_on_delete',
				10,
				2
			);
			// The list is built in a CheckView REST request, which reads
			// WooCommerce's own cache of a product's variations from the store
			// WooCommerce does not clear on an object-cache site.
			$this->loader->add_action(
				'woocommerce_delete_product_transients',
				$this,
				'checkview_clear_woo_children_cache'
			);
			// The list also carries stock status.
			$this->loader->add_action(
				'woocommerce_product_set_stock_status',
				$this,
				'checkview_clear_products_cache'
			);
			$this->loader->add_action(
				'woocommerce_variation_set_stock_status',
				$this,
				'checkview_clear_products_cache'
			);
			// Stock syncs that write the meta directly skip the two hooks above.
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $meta_hook ) {
				$this->loader->add_action(
					$meta_hook,
					$this,
					'checkview_clear_products_cache_on_stock_meta',
					10,
					3
				);
			}
			$this->loader->add_action(
				'template_redirect',
				$this,
				'checkview_empty_woocommerce_cart_if_parameter',
			);

			$this->loader->add_action(
				'wp_head',
				$this,
				'checkview_no_index_for_test_product',
			);

			$this->loader->add_filter(
				'query_loop_block_query_vars',
				$this,
				'checkview_hide_test_product_from_block_query',
			);

			$this->loader->add_filter(
				'qi_addons_for_elementor_filter_query_params',
				$this,
				'checkview_hide_test_product_from_qi_addons_query',
				10,
				2
			);

			$this->loader->add_filter(
				'wpseo_exclude_from_sitemap_by_post_ids',
				$this,
				'checkview_seo_hide_product_from_sitemap',
			);

			$this->loader->add_filter(
				'wp_sitemaps_posts_query_args',
				$this,
				'checkview_hide_product_from_sitemap',
			);

			// Jetpack passes ($should_publicize, $post); with the loader's default of
			// one argument the callback was called without $post.
			$this->loader->add_filter(
				'publicize_should_publicize_published_post',
				$this,
				'checkview_seo_hide_product_from_jetpack',
				10,
				2
			);

			$this->loader->add_filter(
				'woocommerce_webhook_should_deliver',
				$this,
				'checkview_filter_webhooks',
				10,
				3
			);

			// Mailchimp for WooCommerce DOES expose a per-order suppression
			// filter: `mailchimp_handle_or_queue()` gates EVERY Single_Order
			// enqueue on `mailchimp_should_push_order` (bootstrap.php, present
			// in 6.1 — verified against the wp.org 6.1 zip AND a live 6.1
			// install; PR #223 concluded otherwise from a grep against the
			// wrong plugin folder name, `mailchimp-woocommerce` instead of
			// `mailchimp-for-woocommerce`). This single choke point covers the
			// classic checkout, the Blocks/Store API checkout, REST/admin
			// order saves, and the catch-up sync — including the
			// Blocks-checkout enqueue that the init-time hook sweep in
			// `checkview_mailchimp_killswitch` cannot reach (static callbacks
			// registered on `woocommerce_blocks_loaded`; Freshdesk #24669
			// follow-up). Registered always-on, like the webhook filter above,
			// because the enqueue can also happen outside the test request;
			// the callback engages only for stamped test orders whose test
			// asked to hold back integrations (option still set, or the
			// order's suppression record).
			$this->loader->add_filter(
				'mailchimp_should_push_order',
				$this,
				'checkview_mailchimp_should_push_order'
			);

			// Order-sync plugins that the webhook filter cannot reach. All
			// three are registered always-on and do nothing for a real
			// customer order.
			//
			// WooCommerce AvaTax records a paid order with Avalara from
			// `process_paid_order()` and asks this filter first (checked in
			// 3.10.1).
			$this->loader->add_filter(
				'wc_avatax_record_order_calculation',
				$this,
				'checkview_avatax_record_order_calculation',
				PHP_INT_MAX,
				2
			);

			// ShipStation for WooCommerce pulls orders on its own schedule and
			// asks this filter once per order, in both the legacy export and
			// the `wc-shipstation/v1/orders` REST route (checked in 5.4.2).
			$this->loader->add_filter(
				'woocommerce_shipstation_export_order',
				$this,
				'checkview_shipstation_export_order',
				PHP_INT_MAX,
				2
			);

			// MyWorks Sync for QuickBooks Online has no switch, so its
			// callbacks are taken off the order hook while that hook runs for
			// a test order. `init @ 99`: after MyWorks has registered its
			// callbacks (at plugin load) and before any order hook can run.
			$this->loader->add_action(
				'init',
				$this,
				'checkview_guard_myworks_order_hooks',
				99,
				0
			);

			// WooCommerce's phone alert for a new order (WooCommerce mobile app)
			// has no per-order switch either, so it is taken off the order
			// hooks the same way. `init @ 99`: WooCommerce registers it on
			// `init @ 10`.
			$this->loader->add_action(
				'init',
				$this,
				'checkview_guard_woo_push_alerts',
				99,
				0
			);

			// MailerLite for WooCommerce kill-switch: strips the plugin's
			// cart/checkout/order hook callbacks for the current test request.
			// Registered always-on (NOT inside checkview_test_mode, which skips
			// is_admin()) because the plugin pushes the checkout email to
			// MailerLite from an admin-ajax.php request
			// (`woo_mailerlite_set_cart_email`). The callback gates itself on
			// the test ID + `disable_*_<uuid>` options. `init @ 99` runs after
			// `checkview_init_current_test` (`init @ 10`) and after the plugin
			// registers its hooks (`plugins_loaded @ 12`).
			$this->loader->add_action(
				'init',
				$this,
				'checkview_mailerlite_killswitch',
				99,
				0
			);

			// Kit (ConvertKit) for WooCommerce kill-switch: strips the
			// plugin's order and abandoned-cart callbacks for the current test
			// request, the same way and with the same gate as MailerLite
			// above (its abandoned-cart email is stored from an admin-ajax
			// request). Kit builds those objects on `woocommerce_init`, which
			// runs before `init @ 99`.
			$this->loader->add_action(
				'init',
				$this,
				'checkview_kit_killswitch',
				99,
				0
			);

			// Kit backstop for requests the kill-switch never sees (a payment
			// gateway callback that marks the order paid, an admin edit):
			// Kit's own per-order opt-in switch (checked in 2.2.6). Purchase
			// data has no switch; `checkview_stamp_suppression()` sets Kit's
			// own "already sent" record on the test order instead.
			$this->loader->add_filter(
				'convertkit_for_woocommerce_order_should_opt_in_customer',
				$this,
				'checkview_kit_should_opt_in_customer',
				PHP_INT_MAX,
				2
			);

			// MailerLite order-sync backstop for requests the kill-switch never
			// sees (gateway callbacks, cron, admin edits after the test ends).
			// Stamps the plugin's own `order_sent` short-circuit transient on
			// test orders. Runs after `checkview_stamp_order_meta`
			// (STAMP_PRIORITY) on order creation/save, and before the plugin's
			// `handleOrderStatusChanged` (priority 10) on its trigger hooks.
			$checkview_mailerlite_order_hooks = array(
				'woocommerce_new_order'               => self::STAMP_PRIORITY + 1,
				'woocommerce_after_order_object_save' => self::STAMP_PRIORITY + 1,
				'woocommerce_order_status_changed'    => 1,
				'woocommerce_saved_order_items'       => 1,
				'woocommerce_order_status_completed'  => 1,
			);
			foreach ( $checkview_mailerlite_order_hooks as $hook_name => $priority ) {
				$this->loader->add_action(
					$hook_name,
					$this,
					'checkview_mailerlite_block_order_sync',
					$priority,
					1
				);
			}

			// Hide CheckView test orders from the WooCommerce REST API so
			// pull-based integrations (Shippo et al.) that poll
			// `GET /wc/v3/orders` with store API keys never ingest them. The
			// webhook filter above only covers push deliveries; nothing else
			// hid test orders from a REST pull, and the cleanup cron runs up
			// to an hour later, so a poll in between would pick up the
			// synthetic order. Registered always-on (NOT behind the is_bot()
			// gate in checkview_test_mode) because a Shippo poll is a
			// separate, non-bot request.
			//
			// Hook: the WC orders REST controller fires
			// `woocommerce_rest_orders_prepare_object_query` in
			// prepare_objects_query() (verified in WC source, since WC 4.5) —
			// this is the load-bearing one. We ALSO register the generic
			// `woocommerce_rest_shop_order_object_query` as a cross-version
			// fallback; whichever fires, the callback only appends to
			// post__not_in (idempotent), so registering both is safe.
			$this->loader->add_filter(
				'woocommerce_rest_orders_prepare_object_query',
				$this,
				'checkview_exclude_test_orders_from_rest',
				10,
				2
			);
			$this->loader->add_filter(
				'woocommerce_rest_shop_order_object_query',
				$this,
				'checkview_exclude_test_orders_from_rest',
				10,
				2
			);

			// Single-order reads (`GET /wc/v3/orders/<id>`): the list guard
			// above stops a poller discovering a test order, but a subscriber
			// that is sent an order id (an `action.*` webhook, a stale queue)
			// would fetch it here. Answers 404 for a test order whose test
			// asked to hold back integrations. Always-on for the same reason.
			$this->loader->add_filter(
				'rest_pre_dispatch',
				$this,
				'checkview_hide_suppressed_test_order_from_rest',
				10,
				3
			);

			// Sub-orders a plugin creates for a test order from a background
			// job (marketplace vendor orders, order splitting) run with no
			// CheckView test in the request, so the test-mode stampers never
			// see them. Copy the parent's stamp and suppression record before
			// the first write, so the sub-order's own `order.created` is held
			// back too. The parent's stamp is the proof of ownership.
			$this->loader->add_action(
				'woocommerce_before_order_object_save',
				$this,
				'checkview_inherit_suppression_from_parent',
				self::STAMP_PRIORITY,
				1
			);

			// Hide the test product from the unauthenticated Store API. The
			// product's `product_visibility` terms are correct — the shop
			// archive is clean and `?catalog_visibility=visible` excludes it —
			// but Store API only builds the `product_visibility` tax_query when
			// the request supplies a `catalog_visibility` param, so a request
			// without one applies NO visibility filtering at all and returns
			// hidden products. Verified in WC 10.9.4,
			// StoreApi/Utilities/ProductQuery::prepare_objects_query().
			//
			// Registered always-on (NOT behind the is_bot() gate in
			// checkview_test_mode) because a third-party Store API poll is not a
			// bot request — same reasoning as the orders REST guard above.
			//
			// Via rest_pre_dispatch rather than a bare pre_get_posts: Store API
			// exposes no query-args filter to hook (ProductQuery has one
			// apply_filters, for pricing; the Products route has none), so
			// pre_get_posts is the only seam — and it must be attached for this
			// request only, never globally on customer front-end traffic.
			$this->loader->add_filter(
				'rest_pre_dispatch',
				$this,
				'checkview_maybe_hide_test_product_from_store_api',
				10,
				3
			);

			// PHP_INT_MAX so the test sees the final recipient list: a store
			// snippet that adds or changes the recipient at a normal priority
			// runs first, and cannot add a real address after the test inbox.
			$this->loader->add_filter(
				'woocommerce_email_recipient_new_order',
				$this,
				'checkview_filter_admin_emails',
				PHP_INT_MAX,
				3
			);

			$this->loader->add_filter(
				'woocommerce_email_recipient_failed_order',
				$this,
				'checkview_filter_admin_emails',
				PHP_INT_MAX,
				3
			);

			// MVP scope: customer_completed_order. Other WC email types
			// (processing, on-hold, refunds, invoices, subscriptions) are
			// deferred to follow-up PRs based on customer demand. Priority
			// matches the existing two filters above for consistency.
			$this->loader->add_filter(
				'woocommerce_email_recipient_customer_completed_order',
				$this,
				'checkview_filter_admin_emails',
				PHP_INT_MAX,
				3
			);

			// Reply-To injection on WC email headers — defends against MTA
			// variance (Postmark sees CHECKVIEW_TEST_EMAIL in ReplyTo even if customer
			// MTA strips it from To). Single filter for all WC emails;
			// callback gates on $email->id matching MVP scope.
			$this->loader->add_filter(
				'woocommerce_email_headers',
				$this,
				'checkview_inject_reply_to_headers',
				10,
				3
			);
			$this->loader->add_action(
				'checkview_delete_orders_action',
				$this,
				'checkview_delete_orders',
				10,
				1
			);

			$this->loader->add_filter(
				'woocommerce_can_reduce_order_stock',
				$this,
				'checkview_maybe_not_reduce_stock',
				10,
				2
			);

			$this->loader->add_filter(
				'woocommerce_prevent_adjust_line_item_product_stock',
				$this,
				'checkview_woocommerce_prevent_adjust_line_item_product_stock',
				10,
				3
			);
		}

		$this->checkview_test_mode();
	}


	/**
	 * Deletes the stored Woo Product ID option.
	 *
	 * @param int $post_id The ID of the post being deleted.
	 */
	public function checkview_after_delete_product( $post_id ) {
		$product_id = get_option( 'checkview_woo_product_id' );

		if ( $product_id && (int) $post_id === (int) $product_id ) {
			// Delete the option storing the product ID if the deleted post is the test product.
			delete_option( 'checkview_woo_product_id' );
		}
	}

	/**
	 * Clears the cached product list so CheckView sees a product or stock change
	 * right away.
	 *
	 * @since 2.6.2
	 *
	 * @return void
	 */
	public function checkview_clear_products_cache() {
		checkview_delete_transient_everywhere( 'checkview_store_products_transient' );
	}

	/**
	 * Clears the cached product list when a product or variation is permanently deleted.
	 *
	 * @since 2.6.2
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    The deleted post.
	 * @return void
	 */
	public function checkview_clear_products_cache_on_delete( $post_id, $post = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( $post instanceof \WP_Post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			$this->checkview_clear_products_cache();
		}
	}

	/**
	 * Clears the cached product list when a stock status or product image is
	 * written as post meta.
	 *
	 * @since 2.6.2
	 *
	 * @param int|array $meta_id   Meta ID, or IDs when deleting.
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	public function checkview_clear_products_cache_on_stock_meta( $meta_id, $object_id, $meta_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( '_stock_status' === $meta_key ) {
			$this->checkview_clear_products_cache();
			return;
		}
		// The list carries each product's image, which can be set without a save.
		if ( '_thumbnail_id' === $meta_key && 'product' === get_post_type( $object_id ) ) {
			$this->checkview_clear_products_cache();
		}
	}

	/**
	 * Clears WooCommerce's cached list of a product's variations from both
	 * transient stores, when WooCommerce clears it from one.
	 *
	 * WooCommerce keeps `wc_product_children_<id>` for 30 days and clears it
	 * with `delete_transient()`. CheckView's REST requests read the copy that
	 * call does not reach on an object-cache site (see
	 * `checkview_delete_transient_everywhere()`), so the product list kept
	 * missing a new variation.
	 *
	 * @since 2.6.2
	 *
	 * @param int $post_id Product ID; 0 when WooCommerce clears store-wide caches only.
	 * @return void
	 */
	public function checkview_clear_woo_children_cache( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id > 0 ) {
			checkview_delete_transient_everywhere( 'wc_product_children_' . $post_id );
		}
	}

	/**
	 * Untrashes CheckView Test product if it was accidentally trashed.
	 *
	 * @param int $post_id The ID of the post being trashed.
	 */
	public function checkview_trash_product_option( $post_id ) {
		// Check if the trashed post is the test product.
		$product_id = get_option( 'checkview_woo_product_id' );

		if ( (int) $post_id === (int) $product_id ) {
			// If the product being trashed matches the stored product ID, untrash it.
			wp_untrash_post( $product_id );
		}
	}
	/**
	 * Clears the WooCommerce cart.
	 *
	 * Test-only behaviour: the CheckView bot appends `?checkview_empty_cart=true`
	 * to reset its cart between checkout runs. This handler is hooked on
	 * `template_redirect` for every front-end request, so it must be gated on
	 * `is_bot()` — otherwise any shopper who follows a crafted product/shop link
	 * carrying the parameter has their cart silently emptied.
	 *
	 * @return void
	 */
	public function checkview_empty_woocommerce_cart_if_parameter() {
		if ( ! CheckView::is_bot() ) {
			return;
		}

		// Check if WooCommerce is active.
		if ( class_exists( 'WooCommerce' ) ) {
			// Check if the parameter exists in the URL.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CheckView test param; gated on is_bot() above.
			if ( isset( $_GET['checkview_empty_cart'] ) && 'true' === $_GET['checkview_empty_cart'] && ( is_product() || is_shop() ) ) {
				// Get WooCommerce cart instance.
				$woocommerce_instance = WC();
				// Check if the cart is not empty.
				if ( ! $woocommerce_instance->cart->is_empty() ) {
					// Clear the cart.
					$woocommerce_instance->cart->empty_cart();
				}
			}
		}
	}
	/**
	 * Retrieves active/enabled payment gateways.
	 *
	 * @return array
	 */
	public static function get_active_payment_gateways() {
		$active_gateways  = array();
		$payment_gateways = WC_Payment_Gateways::instance()->payment_gateways();
		foreach ( $payment_gateways as $gateway ) {
			if ( 'yes' === $gateway->settings['enabled'] ) {
				$active_gateways[ $gateway->id ] = $gateway->title;
			}

			if ( 'yes' === $gateway->enabled ) {
				$active_gateways[ $gateway->id ] = $gateway->title;
			}
		}
		return $active_gateways;
	}

	/**
	 * Gets the CheckView test product.
	 *
	 * If the testing product is trashed, it untrash it, then return it.
	 *
	 * @return WC_Product/bool
	 */
	public static function checkview_get_test_product() {
		$product_id = get_option( 'checkview_woo_product_id' );
		if ( $product_id ) {
			try {
				$product = new WC_Product( $product_id );

				// In case WC_Product returns a new customer with an ID of 0 if
				// one could not be found with the given ID.
				if ( is_a( $product, 'WC_Product' ) && 0 !== $product->get_id() ) {
					return $product;
				}
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			} catch ( \Exception $e ) {
				// Check if any product with the title "CheckView Testing Product" exists.
				// The given test product was not valid, so we should fallback to the
				// default response if one was not found in the first place.
			}
		}

		$existing_product = wc_get_products(
			array(
				'name'   => 'CheckView Testing Product',
				'status' => array( 'trash', 'publish', 'draft' ),
				'limit'  => 1,
				'return' => 'objects',
			)
		);

		if ( ! empty( $existing_product ) ) {
			// If the product already exists (published or trashed), save its ID to options and return it.
			$product = $existing_product[0];

			// If the product is in the trash, restore it.
			if ( $product->get_status() === 'trash' ) {
				wp_untrash_post( $product->get_id() );
			}

			update_option( 'checkview_woo_product_id', $product->get_id(), true );
			return $product;
		}
		return false;
	}

	/**
	 * Creates the CheckView testing product.
	 *
	 * Kept for callers of the old instance method; see
	 * `checkview_ensure_test_product()`.
	 *
	 * @return WC_Product|false
	 */
	public function checkview_create_test_product() {
		return self::checkview_ensure_test_product();
	}

	/**
	 * Returns the CheckView test product, creating it as a draft if missing.
	 *
	 * Created as a draft so it never shows on a store that does not run Woo
	 * tests. CheckView publishes it through set-status right before each Woo
	 * setup and test run.
	 *
	 * @since 2.6.2
	 *
	 * @param bool $created Set to true when this call created the product.
	 * @return WC_Product|false
	 */
	public static function checkview_ensure_test_product( &$created = false ) {
		$created = false;
		$product = self::checkview_get_test_product();
		if ( $product ) {
			return $product;
		}

		// Parallel runs can all find no product at once; only one may create it,
		// or each makes a draft with the same slug and publishing one renames it.
		$lock = 'checkview_test_product_creating';
		if ( (int) get_option( $lock, 0 ) < time() - MINUTE_IN_SECONDS ) {
			delete_option( $lock );
		}
		if ( ! add_option( $lock, time(), '', false ) ) {
			for ( $attempt = 0; $attempt < 10 && ! $product; $attempt++ ) {
				usleep( 500000 );
				// Without a persistent object cache, this request still holds the
				// missing option and the empty product query from its first look.
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_set_posts_last_changed();
				$product = self::checkview_get_test_product();
			}
			return $product;
		}

		try {
			$product = new WC_Product();
			$product->set_status( 'draft' );
			// Set explicitly: WordPress only generates a slug on publish, and the
			// product list reports this product's URL while it is still a draft.
			$product->set_slug( self::TEST_PRODUCT_SLUG );
			$product->set_name( 'CheckView Testing Product' );
			$product->set_short_description( 'An example product for automated testing.' );
			$product->set_description( 'This is a placeholder product used for automatically testing your WooCommerce store. It\'s designed to be hidden from all customers.' );
			$product->set_regular_price( '1.00' );
			$product->set_price( '1.00' );
			$product->set_stock_status( 'instock' );
			$product->set_stock_quantity( 5 );
			$product->set_catalog_visibility( 'hidden' );
			// Set weight and dimensions.
			$product->set_weight( '1' ); // 1 ounce in pounds.
			$product->set_length( '1' ); // Length in store units (e.g., inches, cm).
			$product->set_width( '1' ); // Width in store units (e.g., inches, cm).
			$product->set_height( '1' ); // Height in store units (e.g., inches, cm).
			// This filter is added here to prevent the WCAT test product from being publicized on creation.
			add_filter( 'publicize_should_publicize_published_post', '__return_false' );

			$product_id = $product->save();
			if ( ! $product_id ) {
				Checkview_Admin_Logs::add( 'api-logs', 'Failed to create the CheckView test product.' );
				return false;
			}
			update_option( 'checkview_woo_product_id', $product_id, true );
			checkview_delete_transient_everywhere( 'checkview_store_products_transient' );
			Checkview_Admin_Logs::add( 'api-logs', 'Created the CheckView test product [' . $product_id . '] as a draft.' );
			$created = true;
		} finally {
			delete_option( $lock );
		}

		return $product;
	}

	/**
	 * Returns the test product's normal permalink, even while it is a draft.
	 *
	 * For a draft, `get_permalink()` returns `/?post_type=product&p=ID`. CheckView
	 * stores and visits the published URL, so build it as if published.
	 *
	 * @since 2.6.2
	 *
	 * @param int $product_id Product ID.
	 * @return string|false
	 */
	public static function checkview_test_product_permalink( $product_id ) {
		$post = get_post( $product_id );
		if ( ! $post ) {
			return false;
		}
		if ( in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			$post              = clone $post;
			$post->post_status = 'publish';
			if ( '' === $post->post_name ) {
				$post->post_name = self::TEST_PRODUCT_SLUG;
			}
		}
		return get_permalink( $post );
	}

	/**
	 * Records that CheckView just published the test product for a run.
	 *
	 * @since 2.6.2
	 *
	 * @return void
	 */
	public static function checkview_mark_test_product_published() {
		update_option( 'checkview_test_product_published_at', time(), false );
	}

	/**
	 * Publishes a drafted test product when a CheckView Woo test reaches the site.
	 *
	 * CheckView publishes the product through set-status before each run, and
	 * the SaaS ignores a failed call. Runs only for signed CheckView Woo test
	 * requests, and never creates the product.
	 *
	 * @since 2.6.2
	 *
	 * @return void
	 */
	public static function checkview_publish_test_product_for_run() {
		$product_id = (int) get_option( 'checkview_woo_product_id' );
		if ( ! $product_id || 'draft' !== get_post_status( $product_id ) ) {
			return;
		}
		if ( checkview_update_woocommerce_product_status( $product_id, 'publish' ) ) {
			self::checkview_mark_test_product_published();
			Checkview_Admin_Logs::add( 'ip-logs', 'Published the drafted test product [' . $product_id . '] for a Woo test.' );
		}
	}

	/**
	 * Drafts the published test product that older helpers created on every
	 * WooCommerce site, once.
	 *
	 * Safe for stores that do run Woo tests: CheckView publishes the product
	 * before each setup and test run. Skipped, and retried later, if CheckView
	 * published it in the last 30 minutes, so a run in progress keeps it.
	 *
	 * @since 2.6.2
	 *
	 * @return void
	 */
	public function checkview_maybe_draft_legacy_test_product() {
		if ( get_option( 'checkview_test_product_draft_done' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Look up the published product only: checkview_get_test_product() would
		// untrash one the store owner trashed.
		$product_id = (int) get_option( 'checkview_woo_product_id' );
		if ( ! $product_id || 'publish' !== get_post_status( $product_id ) ) {
			$product_ids = wc_get_products(
				array(
					'name'   => 'CheckView Testing Product',
					'status' => 'publish',
					'limit'  => 1,
					'return' => 'ids',
				)
			);
			$product_id  = ! empty( $product_ids ) ? (int) $product_ids[0] : 0;
		}

		if ( $product_id ) {
			// A run started under an older helper never recorded its publish, so
			// wait 30 minutes from the first look before drafting.
			$published_at = (int) get_option( 'checkview_test_product_published_at', 0 );
			if ( ! $published_at ) {
				self::checkview_mark_test_product_published();
				return;
			}
			if ( time() - $published_at < 30 * MINUTE_IN_SECONDS ) {
				return;
			}
			if ( ! checkview_update_woocommerce_product_status( $product_id, 'draft' ) ) {
				Checkview_Admin_Logs::add( 'api-logs', 'Could not draft the test product [' . $product_id . ']; retrying in 30 minutes.' );
				self::checkview_mark_test_product_published();
				return;
			}
			Checkview_Admin_Logs::add( 'api-logs', 'Drafted the test product [' . $product_id . '] that an older helper published.' );
		}

		update_option( 'checkview_test_product_draft_done', '1', true );
	}

	/**
	 * Hides testing product from sitemap.
	 *
	 * @param array $excluded_posts_ids Post IDs to be excluded.
	 *
	 * @return array[]
	 */
	public function checkview_seo_hide_product_from_sitemap( $excluded_posts_ids = array() ) {
		$product_id = get_option( 'checkview_woo_product_id' );

		if ( $product_id ) {
			array_push( $excluded_posts_ids, $product_id );
		}

		return $excluded_posts_ids;
	}

	/**
	 * Hides testing product from sitemap.
	 *
	 * @param array $args Query args.
	 *
	 * @return array
	 */
	public function checkview_hide_product_from_sitemap( $args ) {
		$product_id = get_option( 'checkview_woo_product_id' );

		if ( $product_id ) {
			$args['post__not_in']   = isset( $args['post__not_in'] ) ? $args['post__not_in'] : array();
			$args['post__not_in'][] = $product_id;
		}

		return $args;
	}

	/**
	 * Hides testing product from Jetpack.
	 *
	 * @param bool     $should_publicize Publicized or not.
	 * @param \WP_Post $post WordPress post object.
	 *
	 * @return bool|array
	 */
	public function checkview_seo_hide_product_from_jetpack( $should_publicize, $post = null ) {
		if ( $post instanceof \WP_Post ) {
			$product_id = (int) get_option( 'checkview_woo_product_id' );

			// The option is stored as a string, so compare as integers.
			if ( $product_id && $product_id === (int) $post->ID ) {
				return false;
			}
		}

		return $should_publicize;
	}

	/**
	 * Excludes the CheckView test product from Query Loop block queries.
	 *
	 * The editor preview is not affected by this filter.
	 *
	 * @param array $query_args WP_Query arguments for the Query Loop block.
	 * @return array
	 */
	public function checkview_hide_test_product_from_block_query( $query_args ) {
		$product_id = get_option( 'checkview_woo_product_id' );
		if ( empty( $product_id ) ) {
			return $query_args;
		}

		$existing                     = $query_args['post__not_in'] ?? array();
		$query_args['post__not_in']   = wp_parse_id_list( $existing );
		$query_args['post__not_in'][] = (int) $product_id;

		return $query_args;
	}

	/**
	 * Excludes the CheckView test product from Qi Addons for Elementor queries
	 * (Product Slider, Product List, etc.).
	 *
	 * @param array $args  WP_Query arguments built by qi_addons_for_elementor_get_query_params().
	 * @param array $atts  Widget shortcode attributes.
	 * @return array
	 */
	public function checkview_hide_test_product_from_qi_addons_query( $args, $atts ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( ! isset( $args['post_type'] ) || 'product' !== $args['post_type'] ) {
			return $args;
		}

		$product_id = get_option( 'checkview_woo_product_id' );
		if ( empty( $product_id ) ) {
			return $args;
		}

		$existing               = $args['post__not_in'] ?? array();
		$args['post__not_in']   = wp_parse_id_list( $existing );
		$args['post__not_in'][] = (int) $product_id;

		return $args;
	}

	/**
	 * Attaches the Store API product exclusion to this request only.
	 *
	 * Runs on `rest_pre_dispatch` for every REST request, matches the Store API
	 * product-listing routes, and only then registers the `pre_get_posts`
	 * callback — so no global query filter is added to ordinary front-end
	 * traffic. Returns `$result` untouched; this is a filter purely for its
	 * position in the request lifecycle.
	 *
	 * Matches `/wc/store/vN/products` and `/wc/store/vN/products/collection-data`.
	 * The version is matched loosely so a future Store API v2 is covered.
	 * `collection-data` is included because it derives its price range and
	 * counts from a real WP_Query whose generated SQL becomes a subquery
	 * (ProductQueryFilters), so the test product otherwise drags the store's
	 * price-filter minimum down to its own price. Single-product reads
	 * (`/products/<id>`) are deliberately not matched — a direct fetch by ID is
	 * not a listing leak, and hiding it would only turn a known ID into a 404.
	 *
	 * @since 2.3.1
	 *
	 * @param mixed            $result  Dispatch result, passed through unchanged.
	 * @param \WP_REST_Server  $server  REST server instance (unused).
	 * @param \WP_REST_Request $request The REST request being dispatched.
	 * @return mixed The unmodified `$result`.
	 */
	public function checkview_maybe_hide_test_product_from_store_api( $result, $server, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}

		/*
		 * The version segment is OPTIONAL and the match is case-insensitive.
		 * Both matter:
		 *
		 *   - WooCommerce registers every Store API route TWICE, once under
		 *     `wc/store/v1` and once under the bare `wc/store` namespace
		 *     (StoreApi/RoutesController.php:99-100). `/wc/store/products` is
		 *     therefore a live, unauthenticated route serving the same handler,
		 *     and a version-requiring pattern misses it entirely.
		 *   - `WP_REST_Server::dispatch()` matches routes case-insensitively
		 *     (`preg_match( '@^' . $route . '$@i', $path )`) but never calls
		 *     `set_route()`, so `$request->get_route()` returns the caller's
		 *     path verbatim — `/wc/store/v1/Products` dispatches fine and would
		 *     slip past a case-sensitive pattern.
		 */
		if ( ! preg_match( '#^/wc/store/(?:v\d+/)?products(?:/collection-data)?/?$#i', (string) $request->get_route() ) ) {
			return $result;
		}

		if ( empty( get_option( 'checkview_woo_product_id' ) ) ) {
			return $result;
		}

		add_filter( 'posts_where', array( $this, 'checkview_exclude_test_product_from_store_api_query' ), 10, 2 );

		return $result;
	}

	/**
	 * Excludes the CheckView test product from a Store API product query by
	 * appending an explicit `ID != x` clause to the WHERE.
	 *
	 * Only ever hooked for the duration of a matched Store API request by
	 * `checkview_maybe_hide_test_product_from_store_api()`. Left registered for
	 * the rest of that request on purpose: the collection-data endpoint builds
	 * several WP_Query instances and each one needs the exclusion.
	 *
	 * Why a WHERE clause and not `post__not_in`: `WP_Query::get_posts()`
	 * resolves post-ID restrictions through an if/elseif chain —
	 * `p` then `post__in` then `post__not_in` (class-wp-query.php:2131-2140).
	 * Store API maps its own `include` request param straight into `post__in`
	 * (StoreApi/Utilities/ProductQuery.php:32) and writes it again for
	 * `on_sale=true` (:199), so ANY request carrying `include` would have made
	 * `post__not_in` unreachable and the test product would have been returned.
	 * An appended WHERE clause is additive and cannot be superseded that way.
	 *
	 * `post_type` is read as an array because Store API widens it to
	 * `array( 'product', 'product_variation' )` whenever a `sku` or `slug`
	 * param is present (ProductQuery.php:47-49) — the test product's slug is
	 * deterministic, so a string comparison here would have let
	 * `?slug=checkview-testing-product` through.
	 *
	 * The clause also propagates to `/products/collection-data`, which derives
	 * its price range and counts from `$query->request` (ProductQueryFilters).
	 *
	 * @since 2.3.1
	 *
	 * @param string    $where WHERE clause of the query.
	 * @param \WP_Query $query The query being prepared.
	 * @return string Possibly modified WHERE clause.
	 */
	public function checkview_exclude_test_product_from_store_api_query( $where, $query = null ) {
		global $wpdb;

		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return $where;
		}

		if ( ! in_array( 'product', (array) $query->get( 'post_type' ), true ) ) {
			return $where;
		}

		$product_id = (int) get_option( 'checkview_woo_product_id' );
		if ( $product_id <= 0 ) {
			return $where;
		}

		$clause = $wpdb->prepare( " AND {$wpdb->posts}.ID != %d ", $product_id );

		// Idempotent: collection-data runs this several times per request and
		// `prepare()` output is deterministic for a given id.
		if ( false !== strpos( $where, $clause ) ) {
			return $where;
		}

		return $where . $clause;
	}

	/**
	 * Adds no index meta tag for test product.
	 */
	public function checkview_no_index_for_test_product() {
		$product_id = get_option( 'checkview_woo_product_id' );
		if ( ! empty( $product_id ) && 0 !== $product_id && is_single( $product_id ) ) {
			echo '<meta name="robots" content="noindex, nofollow"/>';
		}
	}

	/**
	 * Options being read without their forced value right now: option name
	 * to nesting depth.
	 *
	 * @var array<string,int>
	 */
	private static $unforced_option_reads = array();

	/**
	 * Forces a value on an option for this request without letting it be saved.
	 *
	 * An `option_{$option}` filter changes what every reader gets. A plugin
	 * that reads the option, edits one key and saves the whole value back
	 * (WooCommerce Stripe does, from several storefront paths) would write the
	 * forced value to the database, where it outlives the test: a live store
	 * was left in Stripe test mode this way. So every save of the option in
	 * this request first gets the stored value put back by `$restore`.
	 *
	 * @since 2.6.6
	 *
	 * @param string   $option  Option name.
	 * @param callable $force   Gets the option's value, returns the forced one.
	 * @param callable $restore Gets the value being saved and the value the
	 *                          option has without `$force` (other plugins'
	 *                          filters still applied), returns the value to
	 *                          save. Not called when the option does not exist:
	 *                          `$force` never ran then.
	 * @return void
	 */
	public static function checkview_force_option_for_request( $option, $force, $restore ) {
		add_filter(
			'option_' . $option,
			function ( $value ) use ( $option, $force ) {
				if ( ! empty( self::$unforced_option_reads[ $option ] ) ) {
					return $value;
				}

				return call_user_func( $force, $value );
			}
		);

		$unforce = function ( $value ) use ( $option, $restore ) {
			$missing = new stdClass();

			self::$unforced_option_reads[ $option ] = ( self::$unforced_option_reads[ $option ] ?? 0 ) + 1;
			try {
				$stored = get_option( $option, $missing );
			} finally {
				--self::$unforced_option_reads[ $option ];
			}

			// WordPress skips `option_` filters for an option that does not
			// exist, so nothing was forced on what is being saved.
			if ( $stored === $missing ) {
				return $value;
			}

			return call_user_func( $restore, $value, $stored );
		};

		// As late as a filter can ask to run, on both filters WordPress
		// applies before a save: the option's own, then the one for all options.
		add_filter( 'pre_update_option_' . $option, $unforce, PHP_INT_MAX );
		add_filter(
			'pre_update_option',
			function ( $value, $name ) use ( $option, $unforce ) {
				return $name === $option ? $unforce( $value ) : $value;
			},
			PHP_INT_MAX,
			2
		);
	}

	/**
	 * Stripe settings as a test request reads them: in test mode.
	 *
	 * @since 2.6.6
	 *
	 * @param mixed $value Stored Stripe settings.
	 * @return array
	 */
	public static function checkview_force_stripe_test_mode( $value ) {
		Checkview_Admin_Logs::add( 'ip-logs', 'Setting Woo test mode to true for hook [option_woocommerce_stripe_settings].' );

		if ( ! is_array( $value ) ) {
			$value = array();
		}

		$value['testmode'] = 'yes';

		return $value;
	}

	/**
	 * Puts the stored Stripe mode back into Stripe settings about to be saved.
	 *
	 * @since 2.6.6
	 *
	 * @param mixed $value  Settings being saved.
	 * @param mixed $stored Settings the store has without the forced mode.
	 * @return mixed Settings to save.
	 */
	public static function checkview_restore_stripe_test_mode( $value, $stored ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$before = $value;

		if ( is_array( $stored ) && array_key_exists( 'testmode', $stored ) ) {
			$value['testmode'] = $stored['testmode'];
		} else {
			unset( $value['testmode'] );
		}

		if ( $value !== $before ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'Stripe settings were saved during a test request; kept the stored Stripe mode.' );
		}

		return $value;
	}

	/**
	 * Turnstile's skipped payment methods as a test request reads them: with
	 * `checkview` in the list.
	 *
	 * The plugin checks for a token and throws before calling
	 * cfturnstile_check(), where the cfturnstile_whitelisted filter lives.
	 * `checkview` in this list makes it skip validation entirely. Since 2.0.30.
	 *
	 * @since 2.6.6
	 *
	 * @param mixed $methods Stored methods.
	 * @return array
	 */
	public static function checkview_force_turnstile_payment_methods( $methods ) {
		if ( ! is_array( $methods ) ) {
			$methods = array();
		}

		if ( ! in_array( 'checkview', $methods, true ) ) {
			$methods[] = 'checkview';
			Checkview_Admin_Logs::add( 'ip-logs', 'Added checkview to turnstile skipped payment methods list.' );
		}

		return $methods;
	}

	/**
	 * Takes `checkview` back out of Turnstile's skipped payment methods about
	 * to be saved, unless the stored list already had it.
	 *
	 * @since 2.6.6
	 *
	 * @param mixed $value  Methods being saved.
	 * @param mixed $stored Methods the store has without the forced entry.
	 * @return mixed Methods to save.
	 */
	public static function checkview_restore_turnstile_payment_methods( $value, $stored ) {
		if ( ! is_array( $value ) || ( is_array( $stored ) && in_array( 'checkview', $stored, true ) ) ) {
			return $value;
		}

		$was_list = array_keys( $value ) === array_keys( array_values( $value ) );
		$value    = array_filter(
			$value,
			static function ( $method ) {
				return 'checkview' !== $method;
			}
		);

		return $was_list ? array_values( $value ) : $value;
	}

	/**
	 * Sets up additional hooks for CheckView test submissions.
	 *
	 * @return void
	 */
	public function checkview_test_mode() {
		$is_bot = CheckView::is_bot();

		if ( ! $is_bot ) {
			return;
		}

		$test_type          = CheckView::test_type();
		$woo_checkout_types = array( 'full_checkout', 'woo_checkout' );

		if ( ! in_array( $test_type, $woo_checkout_types, true ) ) {
			return;
		}

		Checkview_Admin_Logs::add( 'ip-logs', 'Running Woo checkout hooks, detected test type [' . $test_type . '].' );

		if ( ! is_admin() && class_exists( 'WooCommerce' ) ) {
			add_action( 'wp_loaded', array( __CLASS__, 'checkview_publish_test_product_for_run' ) );

			// Use Stripe test mode for this request. Forced on what code reads,
			// never on what gets saved: see checkview_force_option_for_request().
			self::checkview_force_option_for_request(
				'woocommerce_stripe_settings',
				array( __CLASS__, 'checkview_force_stripe_test_mode' ),
				array( __CLASS__, 'checkview_restore_stripe_test_mode' )
			);

			// Turn test mode on for stripe payments.
			add_filter(
				'wc_stripe_mode',
				function ( $mode ) {
					Checkview_Admin_Logs::add( 'ip-logs', 'Setting Woo test mode to true for hook [wc_stripe_mode].' );

					$mode = 'test';

					return $mode;
				}
			);

			// Load payment gateway.
			require_once CHECKVIEW_INC_DIR . 'woocommercehelper/class-checkview-payment-gateway.php';

			// Add fake payment gateway for checkview tests.
			$this->loader->add_filter(
				'woocommerce_payment_gateways',
				$this,
				'checkview_add_payment_gateway',
				11,
				1
			);

			// Registers WooCommerce Blocks integration.
			$this->loader->add_action(
				'woocommerce_blocks_loaded',
				$this,
				'checkview_woocommerce_block_support',
			);

			add_filter(
				'cfturnstile_whitelisted',
				'__return_true',
				999
			);

			// Bypass Simple Cloudflare Turnstile for block checkout: see
			// checkview_force_turnstile_payment_methods().
			self::checkview_force_option_for_request(
				'cfturnstile_selected_payment_methods',
				array( __CLASS__, 'checkview_force_turnstile_payment_methods' ),
				array( __CLASS__, 'checkview_restore_turnstile_payment_methods' )
			);

			// Make the test product visible in the catalog.
			add_filter(
				'woocommerce_product_is_visible',
				function ( bool $visible, $product_id ) {
					$product = $this->checkview_get_test_product();

					if ( ! $product ) {
						return false;
					}

					$is_visible = $product_id === $product->get_id() ? true : $visible;

					if ( $is_visible ) {
						Checkview_Admin_Logs::add( 'ip-logs', 'Setting Woo test product visibility to true.' );

						return true;
					}

					return false;
				},
				9999,
				2
			);

			// H1 split (replaces the old combined `checkview_add_custom_fields_after_purchase`):
			// - `checkview_stamp_order_meta` runs early on `woocommerce_new_order @ priority STAMP_PRIORITY`
			// so the order meta is in place BEFORE any addon's hook on the same event fires
			// (e.g. Mailchimp for WooCommerce hooks `handleOrderCreate` at priority 200, so we
			// stamp at priority 1).
			// - `checkview_stamp_order_meta_from_save` runs on every order save
			// (`woocommerce_after_order_object_save @ STAMP_PRIORITY`) so WC Block Checkout
			// drafts get their meta BEFORE any `order.updated@checkout-draft` webhook fires.
			// - `checkview_schedule_order_cleanup` keeps the existing `woocommerce_order_status_changed`
			// registration so order deletion is scheduled after the order has its final status.
			// - `checkview_complete_test_deferred` runs at `shutdown` so per-test options stay alive
			// for the entire request — addons firing later in the request (Mailchimp's filter,
			// any `woocommerce_webhook_should_deliver` filter) can still read the option to
			// decide whether to suppress.
			$this->loader->add_action(
				'woocommerce_new_order',
				$this,
				'checkview_stamp_order_meta',
				self::STAMP_PRIORITY,
				1
			);

			// Stores that require an account create a real customer during
			// the test checkout. Stamp it so the order clean-up and the daily
			// test-user sweep can prove it is ours before deleting it.
			$this->loader->add_action(
				'woocommerce_created_customer',
				$this,
				'checkview_stamp_test_customer',
				10,
				1
			);

			// Also stamp on every order save so WC Block Checkout drafts get
			// their `checkview_test_id` meta BEFORE any
			// `order.updated@checkout-draft` webhook is enqueued for Shippo
			// et al. `woocommerce_after_order_object_save` fires from
			// `WC_Abstract_Order::save()` on EVERY save and resolves per
			// `$object_type`, so it covers WC_Order (not refunds) on both
			// HPOS and legacy stores. Reentrancy from our own `$order->save()`
			// call inside the stamper is bounded by the static `$in_progress`
			// guard and the existing first-wins meta check.
			$this->loader->add_action(
				'woocommerce_after_order_object_save',
				$this,
				'checkview_stamp_order_meta_from_save',
				self::STAMP_PRIORITY,
				1
			);

			// Stamps a new checkout order on the object before WC writes it,
			// so the meta is stored by the same insert and is already there
			// when `woocommerce_new_order` fires.
			$this->loader->add_action(
				'woocommerce_before_order_object_save',
				$this,
				'checkview_stamp_new_order_object',
				self::STAMP_PRIORITY,
				1
			);
			$this->test_stampers_registered = true;

			$this->loader->add_action(
				'woocommerce_order_status_changed',
				$this,
				'checkview_schedule_order_cleanup',
				10,
				3
			);

			$this->loader->add_action(
				'shutdown',
				$this,
				'checkview_complete_test_deferred',
				10,
				0
			);

			// Mailchimp kill-switch: strips MC's hook callbacks for the
			// current test request (service instances AND the Blocks-checkout
			// integration classes) so its order/cart/customer handlers never
			// fire. Works alongside the always-on
			// `mailchimp_should_push_order` gate registered above, which
			// blocks any Single_Order enqueue the sweep can't reach.
			//
			// Hooked on `init @ 99` — runs AFTER
			// `checkview_init_current_test` (`init @ 10`) defines CHECKVIEW_TEST_ID
			// and writes the `disable_*_<uuid>` options, AFTER the Blocks
			// integration registers its static callbacks
			// (`woocommerce_blocks_loaded`, fires during WooCommerce's
			// `plugins_loaded`), and BEFORE any WC order event
			// (`woocommerce_init`, `woocommerce_new_order`, etc).
			if ( class_exists( 'MailChimp_WooCommerce' ) ) {
				$this->loader->add_action(
					'init',
					$this,
					'checkview_mailchimp_killswitch',
					99,
					0
				);
			}
		} else {
			Checkview_Admin_Logs::add( 'ip-logs', 'No Woo hooks were ran (WooCommerce was not found or client is requesting admin area).' );
		}
	}

	/**
	 * Returns false.
	 *
	 * @param bool $activate Wether to activate or not.
	 * @return bool
	 */
	public function checkview_return_false( $activate ) {
		$activate = false;
		return $activate;
	}
	/**
	 * Overwrites order email recipients.
	 *
	 * @param string   $recipient Recipient.
	 * @param WC_Order $order WooCommerce order.
	 * @param Email    $email WooCommerce Email object.
	 * @return string
	 */
	public function checkview_filter_admin_emails( $recipient, $order, $email ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.

		$payment_method  = ( \is_object( $order ) && \method_exists( $order, 'get_payment_method' ) ) ? $order->get_payment_method() : false;
		$payment_made_by = is_object( $order ) ? $order->get_meta( 'payment_made_by' ) : '';
		$is_test_order   = 'checkview' === $payment_method || 'checkview' === $payment_made_by || checkview_get_test_id();

		// The SaaS IP allowlist is read only for a request that could be a
		// CheckView test, so a shopper's order email never waits on it.
		if ( ! $is_test_order && CheckView::may_be_test() ) {
			$visitor_ip    = checkview_get_visitor_ip();
			$cv_bot_ip     = checkview_get_api_ip();
			$is_test_order = is_array( $cv_bot_ip ) && in_array( $visitor_ip, $cv_bot_ip, true );
		}

		if ( $is_test_order ) {
			// WooCommerce drops addresses that fail is_email() after this filter
			// and skips the email when none is left (WC_Email::send_notification).
			// When the store's recipient is blank or invalid, leave it so the
			// test fails as a real order would, instead of sending to the test inbox.
			$valid_recipients = array_filter( array_map( 'trim', explode( ',', (string) $recipient ) ), 'is_email' );
			if ( checkview_guard_unaddressed_email() && empty( $valid_recipients ) ) {
				// Say when another filter changed the stored recipient, so a
				// store snippet that blanks it for test orders is easy to spot.
				// Counts only: the address itself is not logged.
				$configured = ( is_object( $email ) && isset( $email->recipient ) && is_scalar( $email->recipient ) ) ? (string) $email->recipient : null;
				$changed    = '';
				if ( null !== $configured && $configured !== (string) $recipient ) {
					$stored  = count( array_filter( array_map( 'trim', explode( ',', $configured ) ), 'is_email' ) );
					$changed = ' (another filter changed the stored recipient: ' . $stored . ' valid stored, 0 after filters)';
				}
				checkview_log_no_recipients( 'WooCommerce ' . ( is_object( $email ) && isset( $email->id ) ? $email->id : 'email' ) . $changed, $recipient );
				return $recipient;
			}

			// New: append-mode — deliver to BOTH real recipient and test inbox.
			if ( checkview_should_allow_original_recipients() && defined( 'CHECKVIEW_TEST_EMAIL' ) ) {
				return checkview_append_test_email_string( $recipient );
			}

			if ( defined( 'CHECKVIEW_DISABLE_EMAIL_RECEIPT' ) ) {
				if ( defined( 'CHECKVIEW_TEST_EMAIL' ) ) {
					$recipient = $recipient . ', ' . CHECKVIEW_TEST_EMAIL;
				} else {
					$recipient = $recipient . ', ' . CHECKVIEW_EMAIL;
				}
			} elseif ( defined( 'CHECKVIEW_TEST_EMAIL' ) ) {
				return CHECKVIEW_TEST_EMAIL;
			} else {
				return CHECKVIEW_EMAIL;
			}
		}

		return $recipient;
	}

	/**
	 * Injects Reply-To: CHECKVIEW_TEST_EMAIL into WC email headers when append-mode
	 * is active for one of the MVP-scoped email types. Defends against MTA
	 * variance — Postmark sees CHECKVIEW_TEST_EMAIL in the ReplyTo header even
	 * if the customer's MTA strips it from To.
	 *
	 * Gated on email_id matching MVP scope (new_order, failed_order,
	 * customer_completed_order). Other WC email types pass through unchanged.
	 *
	 * @param string|array $headers Existing email headers.
	 * @param string       $email_id WC email type identifier (e.g. 'new_order').
	 * @param object       $email WC email object.
	 *
	 * @return string|array Headers with Reply-To injected (or unchanged).
	 */
	public function checkview_inject_reply_to_headers( $headers, $email_id, $email ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		$mvp_email_ids = array( 'new_order', 'failed_order', 'customer_completed_order' );
		if ( ! in_array( $email_id, $mvp_email_ids, true ) ) {
			return $headers;
		}
		return checkview_inject_reply_to_header( $headers );
	}

	/**
	 * Stops delivery of WooCommerce webhooks for active CheckView test orders.
	 *
	 * H3 rewrite: previously branched on `'order.'` and `'subscription.'`
	 * topic prefixes and gated on `payment_method/payment_made_by === 'checkview'`
	 * with `defined('CHECKVIEW_DISABLE_WEBHOOKS')`. The new design delegates to
	 * `checkview_is_suppressible_test_order()` which implements the unified safety
	 * invariant (UUID order meta + the test asked for suppression: per-test
	 * option still set, or the order's `CheckView::META_SUPPRESS_INTEGRATIONS`
	 * record) — gateway-agnostic.
	 *
	 * Branches: `action.*` topics on order hooks and `order.*` /
	 * `subscription.*` go through the order predicate; `customer.*` through
	 * `checkview_is_suppressible_test_customer()` (never `wc_get_order()`, a
	 * customer id is not an order id); everything else (`product.*`,
	 * `coupon.*`, other `customer.*`) only during the live test request. The
	 * kill switch turns all of them off.
	 *
	 * WooCommerce runs this filter once, in the request that fires the topic;
	 * the async delivery and its retries do not call it again.
	 *
	 * @param bool   $should_deliver Delivery status.
	 * @param object $webhook_object Webhook object.
	 * @param mixed  $arg Resource ID for the webhook topic (typically an order
	 *                    ID for order/subscription topics; can arrive as int
	 *                    or numeric string depending on caller).
	 * @return bool
	 */
	public function checkview_filter_webhooks( $should_deliver, $webhook_object, $arg ) {
		// Incident kill switch: every branch below delivers as WooCommerce would.
		if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return $should_deliver;
		}

		$topic = $webhook_object->get_topic();

		// Custom `action.<hook>` topics on order hooks: the payload is the
		// hook's first argument, the order id, which the subscriber then
		// looks up. An order object is always checked; an id only for hooks
		// known to pass an order first, because on HPOS stores an order id
		// can equal an unrelated post or comment id.
		// Falls through otherwise, so the live-test gate at the end still
		// holds back every `action.*` topic during the test request.
		// WooCommerce subscribes to the second segment of the topic, even
		// when the topic has a suffix (`action.<hook>.<suffix>`).
		$topic_parts = explode( '.', (string) $topic );
		if ( 'action' === $topic_parts[0] && isset( $topic_parts[1] )
			&& ( $arg instanceof WC_Order || $this->checkview_is_order_action_hook( $topic_parts[1] ) ) ) {
			if ( ! empty( $arg ) && checkview_is_suppressible_test_order( $arg ) ) {
				return false;
			}
		}

		// Order-scoped topics: `order.*`, `subscription.*`. $arg is an order
		// (or subscription, which WC stores as an order). The canonical
		// path: resolve order, check `checkview_is_suppressible_test_order` for
		// the meta + options invariants.
		if ( ! empty( $arg ) && (
			0 === strpos( (string) $topic, 'order.' )
			|| 0 === strpos( (string) $topic, 'subscription.' )
		) ) {
			$order = wc_get_order( $arg );
			if ( $order && checkview_is_suppressible_test_order( $order ) ) {
				return false;
			}

			// The test's own order, in the test request, on the save that is
			// about to stamp it: `order.updated` fires inside the data store's
			// update, before `woocommerce_after_order_object_save` stamps an
			// existing order (a pending order the checkout reuses), so the
			// order carries no test id yet.
			if ( $order && defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID
				&& checkview_test_suppression_requested( CHECKVIEW_TEST_ID )
				&& $this->checkview_is_test_checkout_order( $order ) ) {
				return false;
			}

			// `order.deleted` topic: by the time WC dispatches this webhook,
			// `wc_get_order($arg)` returns false because the order has been
			// removed from the DB by `checkview_delete_orders`. Without this
			// branch the suppression check above falls through and the
			// deletion event reaches Shippo et al. for an order they never
			// got an `order.created` for (we suppressed that earlier).
			// `checkview_delete_orders` sets a short transient before
			// deleting each of OUR test orders whose test asked to hold back
			// integrations; if that transient is present, the deletion was
			// driven by us and should be suppressed downstream.
			//
			// CRITICAL: scope this to the `order.deleted` topic specifically.
			// Other order.* topics (created/updated) can also have `! $order`
			// at AS-delivery time — e.g. when the SaaS-side
			// `/store/deleteorders` REST call wipes the order between WC
			// enqueueing `order.created` and AS dequeueing it. For toggle-OFF
			// tests we WANT those deliveries to attempt (WC will build a 404
			// payload, but at minimum Shippo's webhook receiver sees the
			// event fire). Suppressing them here silenced legitimate
			// toggle-OFF deliveries — a regression vs pre-PR baseline.
			if ( ! $order && 'order.deleted' === $topic ) {
				if ( get_transient( 'cv_deleted_test_order_' . (int) $arg ) ) {
					return false;
				}
			}

			return $should_deliver;
		}

		// A customer a test created (account-required checkout): held back
		// for as long as the user exists, not only during the test request.
		// A later request can save the customer (an order completed by a
		// background job updates the paying customer) after the per-test
		// options are gone.
		if ( 0 === strpos( (string) $topic, 'customer.' ) && checkview_is_suppressible_test_customer( $arg ) ) {
			return false;
		}

		// Non-order-scoped topics (`customer.*`, `product.*`, `coupon.*`):
		// $arg is NOT an order ID, so the meta-based check above doesn't
		// apply. But these CAN fire during a CheckView test — e.g. WC fires
		// `customer.created` when the checkout creates a guest-account for
		// the test's synthetic email. If we just passed through (PR #203
		// did), those webhooks ship the test customer/product/coupon to
		// Shippo/Mailchimp/etc.
		//
		// Gate them on CHECKVIEW_TEST_ID being defined AND the same option pair
		// `checkview_is_suppressible_test_order` uses. If the request is a
		// CheckView test with active suppression, drop the delivery.
		// Otherwise pass through (real-customer customer/product/coupon
		// events deliver normally — they don't have CHECKVIEW_TEST_ID defined).
		if ( defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID && checkview_test_suppression_requested( CHECKVIEW_TEST_ID ) ) {
			return false;
		}

		return $should_deliver;
	}

	/**
	 * Excludes CheckView test orders from WooCommerce REST API list queries,
	 * so pull-based store integrations (Shippo, and any consumer of
	 * `GET /wc/v3/orders` via REST API keys) never ingest them.
	 *
	 * Why this is needed: the webhook filter (`checkview_filter_webhooks`)
	 * only covers `woocommerce_webhook_should_deliver` (push) deliveries.
	 * Shippo's WooCommerce integration PULLS orders from the REST API on its
	 * own schedule, and the cleanup cron deletes the test order up to an hour
	 * later — so a poll in that window ingested the synthetic order
	 * (Freshdesk #24669 / nicholaslodge.com).
	 *
	 * Marker, NOT predicate: this matches the durable CheckView marker
	 * (`payment_method = 'checkview'` or `payment_made_by = 'checkview'` meta)
	 * rather than `checkview_is_suppressible_test_order()`, so lists hide every
	 * test order, whatever the test's Disable Actions setting (unchanged since
	 * 2.2.2). The marker is stamped at order creation
	 * (`checkview_stamp_order_meta`, `woocommerce_new_order @ STAMP_PRIORITY`)
	 * and persists until the cleanup cron deletes the order. Single-order
	 * reads are handled by `checkview_hide_suppressed_test_order_from_rest`.
	 *
	 * Blast radius: only orders bearing the CheckView marker are ever
	 * excluded — real customer orders never match. CheckView's own order reads
	 * use the `checkview/v1/store/order` namespace (direct `wc_get_order`), not
	 * `wc/v3`, so this never affects test assertions. The incident kill switch
	 * (`cv_suppression_kill_switch`) disables it.
	 *
	 * ID-based exclusion (not a negative `meta_query`/`payment_method` filter)
	 * because `wc_get_orders()` exposes no negative match for those. Both
	 * `post__not_in` (legacy WP_Query path) and `exclude` (HPOS WC_Order_Query
	 * path) are set, since the controller uses a different query object per
	 * backend. The CheckView order set is tiny and short-lived, so the
	 * pre-query is cheap.
	 *
	 * @since 2.2.2
	 *
	 * @param array            $args    `wc_get_orders()` args built by the REST controller.
	 * @param \WP_REST_Request $request The REST request (unused).
	 * @return array Modified query args.
	 */
	public function checkview_exclude_test_orders_from_rest( $args, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return $args;
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $args;
		}

		$ids = $this->checkview_get_test_order_ids();
		if ( empty( $ids ) ) {
			return $args;
		}

		// Set BOTH exclusion keys: the orders REST controller runs WP_Query on
		// legacy storage (honours `post__not_in`) but `new WC_Order_Query()` on
		// HPOS (honours the WC-native `exclude`; verified the controller branches
		// this way). Setting both makes the exclusion work on either backend —
		// the key the active backend ignores is harmless.
		foreach ( array( 'post__not_in', 'exclude' ) as $exclude_key ) {
			$existing             = ( isset( $args[ $exclude_key ] ) && is_array( $args[ $exclude_key ] ) ) ? $args[ $exclude_key ] : array();
			$args[ $exclude_key ] = array_values( array_unique( array_merge( $existing, $ids ) ) );
		}

		// `?include=<id>`: WP_Query ignores `post__not_in` once `post__in` is
		// set, so drop the test ids from the include list itself. An include
		// list left empty would mean "no restriction", so it becomes an id no
		// order has (PHP_INT_MAX survives absint and array_filter, unlike 0),
		// as the request asked only for test orders.
		foreach ( array( 'post__in', 'include' ) as $include_key ) {
			if ( empty( $args[ $include_key ] ) || ! is_array( $args[ $include_key ] ) ) {
				continue;
			}
			$kept                 = array_values( array_diff( array_map( 'intval', $args[ $include_key ] ), $ids ) );
			$args[ $include_key ] = $kept ? $kept : array( PHP_INT_MAX );
		}

		return $args;
	}

	/**
	 * Returns the IDs of CheckView test orders currently in the store,
	 * identified by the durable marker set at order creation. Uses two queries
	 * because WooCommerce offers no single query that ORs a meta key with the
	 * `payment_method` property. Both return the small, short-lived set of
	 * live test orders.
	 *
	 * `payment_method` has no index of its own on HPOS stores, so a caller
	 * that runs often (the ShipStation export switch, once per page of every
	 * poll) passes `$created_after` to keep both queries inside the recent
	 * orders. A test order older than that is no longer returned to that
	 * caller, the same degraded mode as the cap below.
	 *
	 * @since 2.2.2
	 * @since 2.6.7 Added `$created_after`.
	 *
	 * @param int $created_after Optional. Only orders created after this Unix
	 *                           timestamp. 0 (default) for no lower bound.
	 * @return int[] Order IDs (may be empty).
	 */
	private function checkview_get_test_order_ids( $created_after = 0 ) {
		$recent = $created_after > 0 ? array( 'date_created' => '>' . (int) $created_after ) : array();

		// Bounded, not `limit => -1`: live test orders number a handful (each
		// deleted within ~15s–1h). A cap keeps this per-REST-request query cheap
		// and avoids an unbounded scan if the cleanup cron ever lags; any excess
		// beyond the cap would be stale garbage and is a tolerable degraded mode.
		$by_meta = wc_get_orders(
			$recent + array(
				'limit'        => 500,
				'type'         => 'shop_order',
				'meta_key'     => 'payment_made_by', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => 'checkview',       // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '=',
				'return'       => 'ids',
			)
		);
		if ( is_wp_error( $by_meta ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'REST order exclusion: wc_get_orders(payment_made_by) failed: ' . $by_meta->get_error_message() );
			$by_meta = array();
		}

		$by_gateway = wc_get_orders(
			$recent + array(
				'limit'          => 500,
				'type'           => 'shop_order',
				'payment_method' => 'checkview',
				'return'         => 'ids',
			)
		);
		if ( is_wp_error( $by_gateway ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'REST order exclusion: wc_get_orders(payment_method) failed: ' . $by_gateway->get_error_message() );
			$by_gateway = array();
		}

		$ids = array_map( 'intval', array_merge( (array) $by_meta, (array) $by_gateway ) );

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Mailchimp kill-switch — strips MC for WC's hook callbacks for the
	 * current CheckView test request.
	 *
	 * History: PR #203 gated Mailchimp solely via the
	 * `mailchimp_should_push_order` filter; PR #223 removed that filter after
	 * concluding it doesn't exist in MC 6.1 (a grep against the wrong plugin
	 * folder name — it exists, in `mailchimp_handle_or_queue()`) and replaced
	 * it with this hook sweep. The sweep alone still leaked (Freshdesk #24669
	 * follow-up): the WC Blocks / Store API checkout enqueues a
	 * `Single_Order` push from
	 * `Mailchimp_Woocommerce_Newsletter_Blocks_Integration::order_processed`,
	 * a STATIC callback on `woocommerce_store_api_checkout_update_order_from_request`
	 * — no `MailChimp_Service` instance involved, so the instance-only sweep
	 * never matched it and every Blocks-checkout test order synced to
	 * Mailchimp (~15s delayed Action Scheduler job). Current design: this
	 * sweep now also removes the Blocks integration classes' callbacks
	 * (instance and static), and the always-on
	 * `checkview_mailchimp_should_push_order` filter backstops any enqueue
	 * path the sweep can't see.
	 *
	 * We additionally filter `mailchimp_allowed_to_use_cookie => false`, which
	 * IS a real MC filter and blocks the browser-side tracking-cookie path.
	 *
	 * Option gate (mirrors `checkview_is_suppressible_test_order`): only engage when
	 * the SaaS sent `disable_actions=true` or `disable_webhooks=true` for this
	 * test, so tests that intentionally exercise the integration are untouched.
	 * Honors the incident kill switch (`cv_suppression_kill_switch`). Only
	 * engages when CHECKVIEW_TEST_ID is defined — real customer requests never reach
	 * this branch.
	 *
	 * @since 2.0.34
	 *
	 * @return void
	 */
	public function checkview_mailchimp_killswitch() {
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return;
		}
		if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return;
		}
		if ( ! checkview_test_suppression_requested( CHECKVIEW_TEST_ID ) ) {
			return;
		}

		// Real MC filter — blocks the browser-side tracking-cookie path.
		add_filter( 'mailchimp_allowed_to_use_cookie', '__return_false', PHP_INT_MAX );

		// Order/cart/customer sync — remove MailChimp_Service's callbacks (the
		// `mailchimp_is_configured` / `mailchimp_carts_disabled` filters are
		// no-ops in MC for WC; see docblock).
		$this->checkview_remove_mailchimp_service_hooks();
	}

	/**
	 * Removes every registered hook callback whose object is a
	 * `MailChimp_Service` instance, neutralising Mailchimp for WooCommerce's
	 * order/cart/customer sync for the current (CheckView test) request.
	 *
	 * Storage- and option-agnostic: depends only on the public class name
	 * `MailChimp_Service`. Uses each discovered callback with the public
	 * `remove_action()` (correct internal bookkeeping; collect-then-remove so
	 * `$wp_filter` is never mutated mid-iteration). No-op — logged with a zero
	 * count — if the class is absent or renamed, so version drift surfaces in
	 * the logs instead of as a silent leak. Safe at `init @ 99`: none of the
	 * targeted hooks have fired yet (nesting level 0).
	 *
	 * @since 2.2.2
	 *
	 * @return void
	 */
	private function checkview_remove_mailchimp_service_hooks() {
		if ( ! class_exists( 'MailChimp_Service' ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'Mailchimp kill-switch: MailChimp_Service class not found; nothing to remove.' );
			return;
		}

		// MC4WP routes order/cart/customer SYNC through MailChimp_Service, but
		// the checkout newsletter and SMS-consent opt-in capture run on separate
		// handler classes. Neutralise all three. A renamed/absent class simply
		// doesn't match (guarded by class_exists), which surfaces via the
		// removal count logged below rather than as a silent leak.
		$mc_newsletter = class_exists( 'MailChimp_Newsletter' );
		$mc_sms        = class_exists( 'MailChimp_Sms_Consent' );

		// The WC Blocks / Store API checkout path registers STATIC callbacks
		// (`array( 'Class', 'method' )`) on
		// `woocommerce_store_api_checkout_update_order_from_request` /
		// `woocommerce_store_api_checkout_order_processed` (blocks/newsletter.php,
		// on `woocommerce_blocks_loaded`) plus an instance callback for cart
		// capture — none of which are `MailChimp_Service` instances, so the
		// instance sweep below misses them. Match these classes by name for
		// both static and instance callbacks.
		$mc_blocks_classes = array(
			'Mailchimp_Woocommerce_Newsletter_Blocks_Integration',
			'Mailchimp_Woocommerce_Sms_Blocks_Integration',
		);

		global $wp_filter;
		$targets = array();

		foreach ( $wp_filter as $hook_name => $hook ) {
			if ( ! ( $hook instanceof WP_Hook ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn  = isset( $cb['function'] ) ? $cb['function'] : null;
					$obj = ( is_array( $fn ) && isset( $fn[0] ) && is_object( $fn[0] ) ) ? $fn[0] : null;

					$is_target = $obj && (
						$obj instanceof MailChimp_Service
						|| ( $mc_newsletter && $obj instanceof MailChimp_Newsletter )
						|| ( $mc_sms && $obj instanceof MailChimp_Sms_Consent )
						|| in_array( get_class( $obj ), $mc_blocks_classes, true )
					);

					// Static `array( 'Class', 'method' )` callbacks.
					if ( ! $is_target && is_array( $fn ) && isset( $fn[0] ) && is_string( $fn[0] ) ) {
						$is_target = in_array( ltrim( $fn[0], '\\' ), $mc_blocks_classes, true );
					}

					// Static `'Class::method'` string callbacks.
					if ( ! $is_target && is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
						$is_target = in_array( ltrim( strtok( $fn, ':' ), '\\' ), $mc_blocks_classes, true );
					}

					if ( $is_target ) {
						$targets[] = array( $hook_name, $fn, $priority );
					}
				}
			}
		}

		foreach ( $targets as $target ) {
			remove_action( $target[0], $target[1], $target[2] );
		}

		Checkview_Admin_Logs::add(
			'ip-logs',
			'Mailchimp kill-switch: removed ' . count( $targets ) . ' MailChimp_Service hook callback(s) for test [' . CHECKVIEW_TEST_ID . '].'
		);
	}

	/**
	 * Blocks Mailchimp for WooCommerce from enqueueing a `Single_Order` push
	 * job for CheckView test orders.
	 *
	 * Hooked always-on to `mailchimp_should_push_order`, which
	 * `mailchimp_handle_or_queue()` applies to EVERY `Single_Order` enqueue
	 * regardless of origin (classic checkout, Blocks/Store API checkout,
	 * REST/admin order save, catch-up sync). Returning `false` aborts the
	 * enqueue; any other value falls through unchanged.
	 *
	 * Per-order gating via `checkview_is_suppressible_test_order()` — same invariant
	 * as the WooCommerce webhook filter: the order must carry a valid
	 * `checkview_test_id` stamp AND its test must have asked to hold back
	 * integrations (per-test `disable_*_<uuid>` option still set, or the
	 * order's `CheckView::META_SUPPRESS_INTEGRATIONS`). Real customer orders
	 * always fall through.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $order_id Order ID being considered for push, or false if
	 *                        another filter already blocked it.
	 * @return mixed False to block the push, the incoming value otherwise.
	 */
	public function checkview_mailchimp_should_push_order( $order_id ) {
		if ( false === $order_id || ! function_exists( 'checkview_is_suppressible_test_order' ) ) {
			return $order_id;
		}

		if ( checkview_is_suppressible_test_order( $order_id ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'Mailchimp kill-switch: blocked Single_Order enqueue for test order [' . (int) $order_id . '].'
			);
			return false;
		}

		return $order_id;
	}

	/**
	 * Keeps WooCommerce AvaTax from recording a CheckView test order with
	 * Avalara.
	 *
	 * AvaTax records a paid order from `process_paid_order()`
	 * (`woocommerce_payment_complete`, the on-hold/failed to processing
	 * transitions and any change to `completed`) and voids it only when the
	 * order is cancelled, never when it is deleted. A test order is deleted,
	 * so a recorded one would stay in Avalara. All of those paths ask
	 * `wc_avatax_record_order_calculation` first (checked in 3.10.1). The tax
	 * estimate at checkout is not affected.
	 *
	 * Same gate as the webhook filter
	 * (`checkview_is_suppressible_test_order()`): a real customer order
	 * always falls through.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $record Whether AvaTax should record the order.
	 * @param mixed $order  The order (AvaTax passes a WC_Order).
	 * @return mixed False for a test order, the incoming value otherwise.
	 */
	public function checkview_avatax_record_order_calculation( $record, $order = null ) {
		if ( ! $record || empty( $order ) || ! function_exists( 'checkview_is_suppressible_test_order' ) ) {
			return $record;
		}

		if ( checkview_is_suppressible_test_order( $order ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'AvaTax: kept test order [' . ( is_object( $order ) && method_exists( $order, 'get_id' ) ? (int) $order->get_id() : (int) $order ) . '] out of Avalara.'
			);
			return false;
		}

		return $record;
	}

	/**
	 * Keeps CheckView test orders out of ShipStation.
	 *
	 * ShipStation for WooCommerce pulls orders on its own schedule (the
	 * legacy export and the `wc-shipstation/v1/orders` REST route) and asks
	 * `woocommerce_shipstation_export_order` once per order id (checked in
	 * 5.4.2). A poll that lands while a test order exists would import it.
	 *
	 * Marker, not predicate, like the WooCommerce REST list guard
	 * (`checkview_exclude_test_orders_from_rest`): every order carrying the
	 * CheckView marker is skipped, whatever the test's Disable Actions
	 * setting. The ids are looked up once per request, on the first order the
	 * export asks about, so a page of real orders costs two small queries and
	 * no order loads. The lookup only reads orders created in the last week
	 * (a test order is deleted within the hour), because ShipStation asks on
	 * every page of every poll. The incident kill switch turns it off.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $export   Whether ShipStation should export the order.
	 * @param mixed $order_id Order id.
	 * @return mixed False for a test order, the incoming value otherwise.
	 */
	public function checkview_shipstation_export_order( $export, $order_id = 0 ) {
		if ( ! $export || ! is_numeric( $order_id ) || ! function_exists( 'wc_get_orders' ) ) {
			return $export;
		}
		if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return $export;
		}

		if ( null === $this->shipstation_test_order_ids ) {
			$this->shipstation_test_order_ids = array_fill_keys( $this->checkview_get_test_order_ids( time() - WEEK_IN_SECONDS ), true );
		}

		if ( isset( $this->shipstation_test_order_ids[ (int) $order_id ] ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'ShipStation: kept test order [' . (int) $order_id . '] out of the export.'
			);
			return false;
		}

		return $export;
	}

	/**
	 * Registers the guard that keeps MyWorks Sync for QuickBooks Online from
	 * pushing or queueing a CheckView test order when the order is placed or
	 * paid.
	 *
	 * MyWorks (checked in 3.0.3) has no per-order switch. Its admin object
	 * handles `woocommerce_payment_complete` (payment push),
	 * `woocommerce_thankyou` (order push) and, in admin requests,
	 * `woocommerce_order_status_<status>` for the statuses the store picked.
	 * Each handler either pushes to QuickBooks at once or adds the order to
	 * the plugin's queue.
	 *
	 * The guard wraps each of those hooks that MyWorks is registered on in
	 * this request: a callback at the earliest priority takes the MyWorks
	 * callbacks off the hook when it is running for a test order, and one at
	 * the latest priority puts them back, so the next order in the same
	 * request is handled as usual. Nothing changes for a real customer order.
	 *
	 * Not covered: a scheduled MyWorks sync that looks for orders it missed
	 * and runs while the test order still exists.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function checkview_guard_myworks_order_hooks() {
		if ( ! class_exists( 'MyWorks_WC_QBO_Sync_Admin', false ) ) {
			return;
		}

		global $wp_filter;
		$guarded = 0;
		foreach ( array_keys( (array) $wp_filter ) as $hook ) {
			$hook = (string) $hook;
			if ( 'woocommerce_payment_complete' !== $hook && 'woocommerce_thankyou' !== $hook
				&& 0 !== strpos( $hook, 'woocommerce_order_status_' ) ) {
				continue;
			}
			if ( ! $this->checkview_callbacks_on( $hook, 'MyWorks_WC_QBO_Sync_Admin' ) ) {
				continue;
			}
			add_action( $hook, array( $this, 'checkview_myworks_hold_for_test_order' ), PHP_INT_MIN, 1 );
			add_action( $hook, array( $this, 'checkview_myworks_release' ), PHP_INT_MAX, 0 );
			++$guarded;
		}

		// MyWorks is active but none of its order callbacks were found (a
		// later version may register them elsewhere or later): say so in the
		// log of a test request, where it matters.
		if ( 0 === $guarded && defined( 'CHECKVIEW_TEST_ID' ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'MyWorks Sync: no order callbacks found to guard for test [' . CHECKVIEW_TEST_ID . ']. Test orders may reach QuickBooks.'
			);
		}
	}

	/**
	 * Lists the callbacks objects of a class have on a hook.
	 *
	 * @since 2.6.7
	 * @since 2.6.8 Takes the class; was MyWorks Sync only.
	 *
	 * @param string $hook       Hook name.
	 * @param string $class_name Class of the callbacks' object.
	 * @return array<int, array{0: callable, 1: int, 2: int}> Each entry is
	 *         array( callback, priority, accepted args ).
	 */
	private function checkview_callbacks_on( $hook, $class_name ) {
		global $wp_filter;
		$found = array();

		if ( ! isset( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
			return $found;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn = isset( $cb['function'] ) ? $cb['function'] : null;
				if ( is_array( $fn ) && isset( $fn[0] ) && $fn[0] instanceof $class_name ) {
					$found[] = array( $fn, $priority, isset( $cb['accepted_args'] ) ? (int) $cb['accepted_args'] : 1 );
				}
			}
		}

		return $found;
	}

	/**
	 * Takes the MyWorks Sync callbacks off the running order hook when it is
	 * running for a CheckView test order.
	 *
	 * Runs first on the hook (`PHP_INT_MIN`) and always records one entry
	 * for the run, so `checkview_myworks_release()` pairs with it when the
	 * hook runs inside itself (a parent order completing its sub-orders).
	 * A real order that runs inside a test order's run gets the callbacks
	 * back for its own run. The same holds after a run that never reached
	 * its release (a callback threw): the entry stays, and each later real
	 * order still gets the callbacks for its run.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $order Order id (every guarded hook passes it first).
	 * @return void
	 */
	public function checkview_myworks_hold_for_test_order( $order = 0 ) {
		$hook  = current_filter();
		$entry = array(
			'held'     => array(),
			'restored' => array(),
		);

		if ( ! empty( $order ) && function_exists( 'checkview_is_suppressible_test_order' )
			&& checkview_is_suppressible_test_order( $order ) ) {
			$entry['held'] = $this->checkview_callbacks_on( $hook, 'MyWorks_WC_QBO_Sync_Admin' );
			foreach ( $entry['held'] as $callback ) {
				remove_action( $hook, $callback[0], $callback[1] );
			}
			if ( $entry['held'] ) {
				Checkview_Admin_Logs::add(
					'ip-logs',
					'MyWorks Sync: held ' . count( $entry['held'] ) . ' callback(s) on ' . $hook . ' for test order [' . ( is_object( $order ) && method_exists( $order, 'get_id' ) ? (int) $order->get_id() : (int) $order ) . '].'
				);
			}
		} elseif ( ! empty( $this->myworks_held_callbacks[ $hook ] ) ) {
			// Not a test order, inside a run that holds callbacks: give them
			// back for this run.
			foreach ( $this->myworks_held_callbacks[ $hook ] as $outer ) {
				foreach ( $outer['held'] as $callback ) {
					add_action( $hook, $callback[0], $callback[1], $callback[2] );
					$entry['restored'][] = $callback;
				}
			}
		}

		$this->myworks_held_callbacks[ $hook ][] = $entry;
	}

	/**
	 * Undoes what `checkview_myworks_hold_for_test_order()` did for this run
	 * of the hook. Runs last on the hook (`PHP_INT_MAX`).
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function checkview_myworks_release() {
		$hook = current_filter();
		if ( empty( $this->myworks_held_callbacks[ $hook ] ) ) {
			return;
		}

		$entry = array_pop( $this->myworks_held_callbacks[ $hook ] );
		foreach ( $entry['held'] as $callback ) {
			add_action( $hook, $callback[0], $callback[1], $callback[2] );
		}
		foreach ( $entry['restored'] as $callback ) {
			remove_action( $hook, $callback[0], $callback[1] );
		}
	}

	/**
	 * Registers the guard that keeps WooCommerce from sending a "new order"
	 * alert to the store's phones for a CheckView test order.
	 *
	 * WooCommerce sends these itself to every phone with the WooCommerce
	 * mobile app (`NewOrderNotificationTrigger`, checked in 11.3.2) when an
	 * order is created with, or moves to, a paid or on-hold status. CheckView
	 * deletes the order soon after, so the alert leads to an order that is
	 * not there. There is no per-order switch.
	 *
	 * On both order hooks a callback at the earliest priority takes the alert
	 * off while the hook runs for a test order, and one at the latest priority
	 * puts it back. Nothing changes for a real customer order.
	 *
	 * Not covered: alerts WordPress.com sends on its own from Jetpack's order
	 * sync (WooCommerce before 10.7, or with this feature switched off).
	 *
	 * @since 2.6.8
	 *
	 * @return void
	 */
	public function checkview_guard_woo_push_alerts() {
		if ( ! class_exists( self::WOO_PUSH_TRIGGER, false ) ) {
			return;
		}

		foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed' ) as $hook ) {
			add_action( $hook, array( $this, 'checkview_hold_woo_push_alert' ), PHP_INT_MIN, 4 );
			add_action( $hook, array( $this, 'checkview_release_woo_push_alert' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * Takes WooCommerce's phone alert off the running order hook when it is
	 * running for a CheckView test order.
	 *
	 * Marker, not predicate, like the ShipStation guard: a test order never
	 * alerts the merchant, whatever the test's Disable Actions setting, just
	 * as its "new order" email goes to CheckView instead of the store.
	 *
	 * Always records one entry for the run, so a run inside another run of
	 * the same hook (a plugin that creates or completes a second order) is
	 * handled on its own: a real order inside a test order's run gets the
	 * alert back for its run only. The same holds after a run that never
	 * reached its release (a callback threw).
	 *
	 * @since 2.6.8
	 *
	 * @param mixed ...$args Hook arguments. The order is the last one:
	 *                       `( id, order )` or `( id, from, to, order )`.
	 * @return void
	 */
	public function checkview_hold_woo_push_alert( ...$args ) {
		$hook  = current_filter();
		$order = end( $args );
		$entry = array(
			'held'     => array(),
			'restored' => array(),
		);

		if ( $this->checkview_is_marked_test_order( $order ) && get_option( 'cv_suppression_kill_switch' ) !== 'true' ) {
			$entry['held'] = $this->checkview_callbacks_on( $hook, self::WOO_PUSH_TRIGGER );
			foreach ( $entry['held'] as $callback ) {
				remove_action( $hook, $callback[0], $callback[1] );
			}
			if ( $entry['held'] ) {
				Checkview_Admin_Logs::add(
					'ip-logs',
					'WooCommerce app: no phone alert for test order [' . (int) $order->get_id() . '] on ' . $hook . '.'
				);
			}
		} elseif ( ! empty( $this->held_push_callbacks[ $hook ] ) ) {
			foreach ( $this->held_push_callbacks[ $hook ] as $outer ) {
				foreach ( $outer['held'] as $callback ) {
					add_action( $hook, $callback[0], $callback[1], $callback[2] );
					$entry['restored'][] = $callback;
				}
			}
		}

		$this->held_push_callbacks[ $hook ][] = $entry;
	}

	/**
	 * Undoes what `checkview_hold_woo_push_alert()` did for this run of the
	 * hook. Runs last on the hook (`PHP_INT_MAX`).
	 *
	 * @since 2.6.8
	 *
	 * @return void
	 */
	public function checkview_release_woo_push_alert() {
		$hook = current_filter();
		if ( empty( $this->held_push_callbacks[ $hook ] ) ) {
			return;
		}

		$entry = array_pop( $this->held_push_callbacks[ $hook ] );
		foreach ( $entry['held'] as $callback ) {
			add_action( $hook, $callback[0], $callback[1], $callback[2] );
		}
		foreach ( $entry['restored'] as $callback ) {
			remove_action( $hook, $callback[0], $callback[1] );
		}
	}

	/**
	 * Whether an order object is a CheckView test order, in any request: paid
	 * with the CheckView gateway, or carrying one of CheckView's marks (a
	 * sub-order made later by another plugin only has the test id). In the
	 * test's own request the order counts before it is marked.
	 *
	 * Reads the object only, no query for a real order outside a test.
	 *
	 * @since 2.6.8
	 *
	 * @param mixed $order Order object.
	 * @return bool
	 */
	private function checkview_is_marked_test_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		// The validator logs an empty id, and a real order never has one.
		$test_id = (string) $order->get_meta( CheckView::PARAM_TEST_ID );

		return 'checkview' === $order->get_payment_method( 'edit' )
			|| 'checkview' === $order->get_meta( 'payment_made_by' )
			|| ( '' !== $test_id && checkview_is_valid_uuid( $test_id ) )
			|| ( defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID && $this->checkview_is_test_checkout_order( $order ) );
	}

	/**
	 * MailerLite for WooCommerce kill-switch — strips the plugin's hook
	 * callbacks for the current CheckView test request.
	 *
	 * MailerLite for WooCommerce (`woo-mailerlite`, verified against 3.1.26)
	 * exposes no per-order or per-request suppression filter. It pushes test
	 * data to MailerLite from:
	 *   - `WooMailerLiteService::setCartEmail` (admin-ajax
	 *     `woo_mailerlite_set_cart_email`, fired as soon as the checkout email
	 *     is typed) and `handleCheckoutPage`, both calling `sendCart()`;
	 *   - `WooMailerLiteService::handleCartUpdated` (cart table writes that
	 *     feed `sendCart()`);
	 *   - `WooMailerLiteOrderController::handleOrderStatusChanged`
	 *     (`syncOrder()`, creates the customer/subscriber);
	 *   - `WooMailerLitePluginController` / `WooMailerLitePublic` (checkout
	 *     checkbox, public JS that calls the AJAX endpoint, universal.js
	 *     tracking).
	 * All are instance callbacks registered via the plugin's loader on
	 * `plugins_loaded @ 12`, so an instance sweep at `init @ 99` removes them
	 * before any cart, checkout, AJAX or order event fires.
	 *
	 * Option gate mirrors `checkview_mailchimp_killswitch`: only engages when
	 * the SaaS sent `disable_actions=true` or `disable_webhooks=true` for this
	 * test. Honors `cv_suppression_kill_switch`.
	 *
	 * Test ID source: `CHECKVIEW_TEST_ID` when defined. On admin-ajax requests only,
	 * falls back to `checkview_get_test_id()` (referer/cookie), because the
	 * checkout AJAX call may not carry the signed-request header that
	 * `CheckView::is_bot()` requires. A forged cookie only works while a real
	 * test's `disable_*_<uuid>` option is active, and only suppresses
	 * MailerLite for that visitor's own request.
	 *
	 * @since 2.5.2
	 *
	 * @return void
	 */
	public function checkview_mailerlite_killswitch() {
		if ( ! class_exists( 'WooMailerLite' ) ) {
			return;
		}

		$test_id = $this->checkview_mailerlite_suppressed_test_id();
		if ( ! $test_id ) {
			return;
		}

		$removed = $this->checkview_remove_hooks_by_instance(
			array(
				'WooMailerLiteService',
				'WooMailerLiteOrderController',
				'WooMailerLitePluginController',
				'WooMailerLitePublic',
			)
		);

		Checkview_Admin_Logs::add(
			'ip-logs',
			'MailerLite kill-switch: removed ' . $removed . ' woo-mailerlite hook callback(s) for test [' . $test_id . '].'
		);
	}

	/**
	 * Returns the active CheckView test ID when MailerLite should be
	 * suppressed for the current request, false otherwise.
	 *
	 * @since 2.5.2
	 *
	 * @return string|false
	 */
	private function checkview_mailerlite_suppressed_test_id() {
		if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return false;
		}

		$test_id = false;
		if ( defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID ) {
			$test_id = CHECKVIEW_TEST_ID;
		} elseif ( wp_doing_ajax() && function_exists( 'checkview_get_test_id' ) ) {
			$test_id = checkview_get_test_id();
		}

		if ( ! $test_id ) {
			return false;
		}

		return checkview_test_suppression_requested( $test_id ) ? $test_id : false;
	}

	/**
	 * Removes every registered hook callback whose object is an instance of
	 * one of the given classes. Collect-then-remove so `$wp_filter` is never
	 * mutated mid-iteration. Absent classes are skipped.
	 *
	 * @since 2.5.2
	 *
	 * @param string[] $class_names Class names to match.
	 * @return int Number of callbacks removed.
	 */
	private function checkview_remove_hooks_by_instance( array $class_names ) {
		$class_names = array_values( array_filter( $class_names, 'class_exists' ) );
		if ( empty( $class_names ) ) {
			return 0;
		}

		global $wp_filter;
		$targets = array();

		foreach ( $wp_filter as $hook_name => $hook ) {
			if ( ! ( $hook instanceof WP_Hook ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = isset( $cb['function'] ) ? $cb['function'] : null;
					if ( ! is_array( $fn ) || ! isset( $fn[0] ) || ! is_object( $fn[0] ) ) {
						continue;
					}
					foreach ( $class_names as $class_name ) {
						if ( $fn[0] instanceof $class_name ) {
							$targets[] = array( $hook_name, $fn, $priority );
							break;
						}
					}
				}
			}
		}

		foreach ( $targets as $target ) {
			remove_action( $target[0], $target[1], $target[2] );
		}

		return count( $targets );
	}

	/**
	 * Blocks MailerLite for WooCommerce from syncing CheckView test orders.
	 *
	 * `WooMailerLiteOrderController::handleOrderStatusChanged` returns early
	 * when the transient `woo_mailerlite_order_sent:<order_id>` is set (the
	 * plugin's own dedupe, written via `WooMailerLiteCache`). Setting it for
	 * test orders covers status changes outside the test request (gateway
	 * callbacks, cron, admin edits), which the per-request kill-switch never
	 * sees. Stamped while the test is still active (order creation/save), so
	 * the block outlives `checkview_complete_test()` deleting the
	 * `disable_*_<uuid>` options.
	 *
	 * Relies on an internal plugin key. If MailerLite renames it, this fails
	 * open (orders sync, no error).
	 *
	 * @since 2.5.2
	 *
	 * @param int|WC_Order $order Order ID or order object, depending on hook.
	 * @return void
	 */
	public function checkview_mailerlite_block_order_sync( $order ) {
		if ( ! class_exists( 'WooMailerLite' ) || ! function_exists( 'checkview_is_suppressible_test_order' ) ) {
			return;
		}
		// Cleanup cron deletes test orders; deletion fires save hooks.
		if ( doing_action( 'checkview_delete_orders_action' ) ) {
			return;
		}

		// Cheap meta check first: `woocommerce_after_order_object_save` fires
		// on every save of every order, real customers included.
		if ( ! checkview_is_suppressible_test_order( $order ) ) {
			return;
		}

		$order_id  = is_object( $order ) ? (int) $order->get_id() : (int) $order;
		$transient = 'woo_mailerlite_order_sent:' . $order_id;
		if ( get_transient( $transient ) ) {
			return;
		}

		set_transient( $transient, true, DAY_IN_SECONDS );

		Checkview_Admin_Logs::add(
			'ip-logs',
			'MailerLite kill-switch: blocked order sync for test order [' . $order_id . '].'
		);
	}

	/**
	 * Kit (ConvertKit) for WooCommerce kill-switch: strips the plugin's order
	 * and abandoned-cart callbacks for the current CheckView test request.
	 *
	 * Kit for WooCommerce (checked in 2.2.6) sends to Kit from:
	 *   - `CKWC_Order`: `maybe_subscribe_customer` (adds the customer to a
	 *     form, tag or sequence when the order reaches the store's chosen
	 *     status) and `send_purchase_data_action` (records the order as a
	 *     purchase, which also creates the subscriber), both on order hooks;
	 *   - `CKWC_Abandoned_Cart`: stores the checkout email in the session from
	 *     admin-ajax `ckwc_abandoned_cart_email` (a scheduled job later tags
	 *     every session email as an abandoned cart) and removes that tag
	 *     through the API when the order is placed.
	 * Neither has a per-request switch, so their callbacks are removed, as for
	 * MailerLite. Same gate as `checkview_mailerlite_killswitch()`, including
	 * its admin-ajax fallback to the referrer or cookie test id and the limits
	 * described there.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function checkview_kit_killswitch() {
		if ( ! class_exists( 'CKWC_Order', false ) && ! class_exists( 'CKWC_Abandoned_Cart', false ) ) {
			return;
		}

		$test_id = $this->checkview_mailerlite_suppressed_test_id();
		if ( ! $test_id ) {
			return;
		}

		$removed = $this->checkview_remove_hooks_by_instance( array( 'CKWC_Order', 'CKWC_Abandoned_Cart' ) );
		if ( $removed ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'Kit kill-switch: removed ' . $removed . ' Kit for WooCommerce hook callback(s) for test [' . $test_id . '].'
			);
		}
	}

	/**
	 * Keeps a CheckView test order's customer off the store's Kit list.
	 *
	 * Kit for WooCommerce asks this filter before it subscribes the customer
	 * of an order, in any request (checked in 2.2.6). Same gate as the webhook
	 * filter (`checkview_is_suppressible_test_order()`): a real customer order
	 * always falls through.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $opt_in   Whether Kit should subscribe the customer.
	 * @param mixed $order_id Order id.
	 * @return mixed False for a test order, the incoming value otherwise.
	 */
	public function checkview_kit_should_opt_in_customer( $opt_in, $order_id = 0 ) {
		if ( ! $opt_in || empty( $order_id ) || ! function_exists( 'checkview_is_suppressible_test_order' ) ) {
			return $opt_in;
		}

		if ( checkview_is_suppressible_test_order( $order_id ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'Kit: kept the customer of test order [' . (int) $order_id . '] off the Kit list.'
			);
			return false;
		}

		return $opt_in;
	}

	/**
	 * Marks a test order as already sent to Kit, so Kit for WooCommerce never
	 * records it as a purchase.
	 *
	 * Kit sends purchase data when the order reaches the store's chosen status
	 * and has no switch for it. Its `purchase_data_sent()` skips an order when
	 * `'yes' === $order->get_meta( 'ckwc_purchase_data_sent', true )` and
	 * `$order->meta_exists( 'ckwc_purchase_data_id' )` (checked in 2.2.6), so
	 * the id's value does not matter. Kit itself writes the pair with id 0 for
	 * an order it skips. Written with the suppression record (here and for a
	 * sub-order in `checkview_inherit_suppression_from_parent()`), so the
	 * order carries it from its first save. That also covers a status change
	 * in a later request (a gateway callback) and Kit's "sync past orders"
	 * tool, which selects orders without the record.
	 *
	 * Relies on Kit's own meta keys. If Kit renames them, this fails open
	 * (the purchase is sent, no error).
	 *
	 * @since 2.6.7
	 *
	 * @param WC_Order $order Test order, its meta not yet saved.
	 * @return void
	 */
	private function checkview_kit_mark_purchase_sent( $order ) {
		if ( ! class_exists( 'CKWC_Order', false ) || get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
			return;
		}
		if ( 'yes' === $order->get_meta( 'ckwc_purchase_data_sent' ) ) {
			return;
		}

		$order->update_meta_data( 'ckwc_purchase_data_sent', 'yes' );
		$order->update_meta_data( 'ckwc_purchase_data_id', '0' );
	}

	/**
	 * Adds CheckView dummy payment gateway to Woo.
	 *
	 * @param string[] $methods Methods to add payments.
	 * @return string[]
	 */
	public function checkview_add_payment_gateway( $methods ) {
		$gateway = 'Checkview_Payment_Gateway';

		Checkview_Admin_Logs::add( 'ip-logs', 'Adding Woo payment gateway [' . $gateway . '].' );

		$methods[] = $gateway;

		return $methods;
	}

	/**
	 * Declares Block Payment Gateway compatibility.
	 *
	 * @return void
	 */
	public function checkview_woocommerce_block_support() {
		if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			// Load block payment gateway.
			require_once CHECKVIEW_INC_DIR . 'woocommercehelper/class-checkview-blocks-payment-gateway.php';
			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function ( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
					Checkview_Admin_Logs::add( 'ip-logs', 'Added Woo Blocks payment gateway.' );

					$payment_method_registry->register( new Checkview_Blocks_Payment_Gateway() );
				}
			);
		}
	}


	/**
	 * Deletes one CheckView test order and, optionally, its test customer.
	 *
	 * Called by the per-order wp-cron event scheduled in
	 * `checkview_schedule_delete_orders` (one hour after the order), by the
	 * `store/deleteorders` REST endpoint, and by the daily test-user sweep
	 * (which deletes the customer itself). The order is deleted only if it
	 * carries the `payment_made_by=checkview` marker or was paid with the
	 * `checkview` gateway. The customer goes through
	 * `checkview_delete_test_customer()`, which refuses anyone a CheckView
	 * test did not create.
	 *
	 * Before deleting an order whose test asked to hold back integrations
	 * we set a short transient `cv_deleted_test_order_<id>=1`, which is read by
	 * `checkview_filter_webhooks` to suppress the resulting
	 * `order.deleted` webhook — otherwise Shippo et al. receive a
	 * deletion event for an order they never got `order.created` for
	 * (we suppressed that earlier during the test).
	 *
	 * @param int  $order_id        WooCommerce order ID.
	 * @param bool $delete_customer Also delete the order's test customer.
	 * @return int Number of orders deleted (0 or 1).
	 */
	public static function checkview_delete_orders( $order_id = 0, $delete_customer = true ) {
		$order_id = (int) $order_id;

		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			Checkview_Admin_Logs::add( 'cron-logs', 'Skipped CheckView order deletion: no order id, or WooCommerce not loaded.' );
			return 0;
		}

		$order_object = wc_get_order( $order_id );

		if ( ! $order_object ) {
			Checkview_Admin_Logs::add( 'cron-logs', 'CheckView order [' . $order_id . '] not found.' );
			return 0;
		}

		if ( 'checkview' !== $order_object->get_meta( 'payment_made_by' ) && 'checkview' !== $order_object->get_payment_method() ) {
			Checkview_Admin_Logs::add( 'cron-logs', 'Did not delete order [' . $order_id . ']: it has no CheckView marker.' );
			return 0;
		}

		try {
			$customer_id = (int) $order_object->get_customer_id();

			// Mark this order as a CheckView-driven deletion so
			// the WC webhook filter can suppress the resulting
			// `order.deleted` event (on HPOS the order is gone by
			// then, so the filter has no other way to identify it).
			// Only for orders whose test asked to hold back
			// integrations, so a test with Disable Actions off
			// still delivers it on every storage backend. The
			// filter runs once, in this request; the TTL only has
			// to outlast the delete.
			$test_id = (string) $order_object->get_meta( CheckView::PARAM_TEST_ID );
			if ( '' !== $test_id && $order_object->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) === $test_id ) {
				set_transient( 'cv_deleted_test_order_' . $order_id, 1, HOUR_IN_SECONDS );
			}

			$order_object->delete( true );
			$order_object = null;

			// `delete()` reports success even when a plugin vetoed it
			// (`woocommerce_pre_delete_order`, `pre_delete_post`).
			if ( wc_get_order( $order_id ) ) {
				Checkview_Admin_Logs::add( 'cron-logs', 'Failed to delete CheckView order [' . $order_id . ']: it still exists.' );
				return 0;
			}

			checkview_delete_transient_everywhere( 'checkview_store_orders_transient' );
			Checkview_Admin_Logs::add( 'cron-logs', 'Deleted CheckView order [' . $order_id . '].' );
		} catch ( \Exception $e ) {
			Checkview_Admin_Logs::add( 'cron-logs', 'Failed to delete CheckView order [' . $order_id . '] from the database.' );
			return 0;
		}

		if ( $delete_customer && $customer_id > 0 ) {
			checkview_delete_test_customer( $customer_id );
		}

		return 1;
	}

	/**
	 * Stamps `payment_made_by` and `checkview_test_id` meta onto a newly-created
	 * WooCommerce order if the current request is a CheckView test.
	 *
	 * H1 (round 7): split out from the original combined
	 * `checkview_add_custom_fields_after_purchase`. This function ONLY stamps
	 * meta; it does NOT call `checkview_complete_test()` or schedule cleanup.
	 *
	 * Hooked on TWO actions, both at STAMP_PRIORITY:
	 *   - `woocommerce_new_order` — the original H1 hook, fires when a Woo
	 *     order transitions out of draft (classic checkout, REST orders).
	 *   - `woocommerce_after_order_object_save` (via the adapter
	 *     `checkview_stamp_order_meta_from_save`) — fires on EVERY order
	 *     save including Block Checkout draft creation. Catches the
	 *     `order.updated@checkout-draft` webhook events that the
	 *     `woocommerce_new_order`-only registration missed.
	 *
	 * Priority MUST stay strictly less than 200 because Mailchimp for
	 * WooCommerce hooks `MailChimp_Service::handleOrderCreate @ 200` on
	 * `woocommerce_new_order` and reads the order's `checkview_test_id`
	 * meta during `onOrderSave`. If we stamped later, Mailchimp's check
	 * would see an unstamped order and silently push to its audience.
	 * (The kill-switch via `mailchimp_is_configured` filter on `init @ 99`
	 * also disables that handler when the suppress option is set, but the
	 * STAMP_PRIORITY invariant matters whenever the toggle is OFF and
	 * Mailchimp legitimately runs — it still needs to see the meta to
	 * write the correct attribution.)
	 *
	 * Round-7 hardening: the original function trusted `$_COOKIE['checkview_test_id']`
	 * alone — a real customer with a stale 110-min cookie would have had their
	 * order incorrectly stamped. This version uses the per-request `CHECKVIEW_TEST_ID`
	 * constant (defined by `checkview_init_current_test()` after `is_bot()`
	 * passes IP whitelist + query param validation), which cannot leak to a
	 * real customer's request.
	 *
	 * Round-9 hardening: includes a `wc_get_order` guard for sites where
	 * WC isn't loaded.
	 *
	 * Idempotent with first-wins policy: if the order already has a
	 * `checkview_test_id` meta from a prior request (e.g. failed-payment retry),
	 * we keep the original stamp instead of overwriting. Preserves the original
	 * test association.
	 *
	 * Only stamps the test's own order (see `checkview_is_test_checkout_order`).
	 * Another plugin can save or create a real order during the bot's request
	 * (a subscription renewal, a status sync, inline WP-Cron); stamping it
	 * would let the order clean-up delete it. New checkout orders are stamped
	 * earlier, by `checkview_stamp_new_order_object`.
	 *
	 * @since 2.0.34
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public function checkview_stamp_order_meta( $order_id ) {
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return; // Not a CheckView test request.
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return; // WC not loaded; bail safely.
		}
		// Don't stamp orders that are being torn down by the cleanup cron —
		// `$order->delete()` fires save() hooks during the delete sequence,
		// which would re-stamp + re-save a half-deleted order.
		if ( doing_action( 'checkview_delete_orders_action' ) ) {
			return;
		}
		// Reentrancy guard — `$order->save()` below fires
		// `woocommerce_after_order_object_save` which re-enters via the
		// `checkview_stamp_order_meta_from_save` adapter. The meta-present
		// idempotency check catches the loop, but make the guard explicit
		// so future refactors can't reintroduce recursion. `try/finally`
		// guarantees release even if `wc_get_order()` or `$order->save()`
		// throws.
		static $in_progress = array();
		if ( isset( $in_progress[ $order_id ] ) ) {
			return;
		}
		$in_progress[ $order_id ] = true;
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			// Idempotency guard — first-wins on `checkview_test_id`. Keeps the
			// original test association on failed-payment retries where the
			// same order is touched twice.
			$stamp = $order->get_meta( CheckView::PARAM_TEST_ID );
			if ( $stamp ) {
				if ( CHECKVIEW_TEST_ID === $stamp ) {
					$this->parent_is_test_order[ (int) $order->get_id() ] = true;
					// Stamped earlier without the suppression record (its
					// request had no options yet): add it now, so it does not
					// depend on the options outliving this request.
					if ( CHECKVIEW_TEST_ID !== $order->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) && $this->checkview_stamp_suppression( $order ) ) {
						$order->save();
					}
				}
				return;
			}

			if ( ! $this->checkview_is_test_checkout_order( $order ) ) {
				// On the CPT store a `save_post` callback can load the order
				// before `create()` has written its props; it is not known yet.
				if ( $order->get_created_via( 'edit' ) || $order->get_payment_method( 'edit' ) ) {
					$this->checkview_log_order_not_stamped( $order->get_id() );
				}
				return;
			}

			$order->update_meta_data( 'payment_made_by', 'checkview' );
			$order->update_meta_data( CheckView::PARAM_TEST_ID, CHECKVIEW_TEST_ID );
			$this->checkview_stamp_suppression( $order );
			// Before the save: hooks it fires may re-save this order's sub-orders.
			$this->parent_is_test_order[ (int) $order->get_id() ] = true;
			$order->save();

			Checkview_Admin_Logs::add( 'ip-logs', 'Stamped CheckView meta on order [' . $order->get_id() . '] for test [' . CHECKVIEW_TEST_ID . '].' );
		} finally {
			unset( $in_progress[ $order_id ] );
		}
	}

	/**
	 * Adapter for `woocommerce_after_order_object_save` — that hook passes
	 * the order object; our canonical stamper takes an order ID. Hook fires
	 * on every order save (HPOS + legacy), so this resolves to a no-op
	 * outside CheckView test requests via the stamper's CHECKVIEW_TEST_ID guard.
	 *
	 * The action name is `woocommerce_after_<object_type>_object_save` and
	 * resolves to `woocommerce_after_order_object_save` for WC_Order only —
	 * refunds (`object_type=order_refund`) fire a different action and are
	 * NOT stamped by this adapter.
	 *
	 * @param mixed $order Order object passed by WC. Should be a WC_Order
	 *                     instance, but we defensively check.
	 *
	 * @return void
	 */
	public function checkview_stamp_order_meta_from_save( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}
		$this->checkview_stamp_order_meta( $order->get_id() );
	}

	/**
	 * Stamps a new order on the object, before its first save, when it is the
	 * test's checkout order: created by the classic checkout (`checkout`) or
	 * the Store API (`store-api`, including the Block Checkout draft, which is
	 * created before any billing email is filled in), or otherwise the test's
	 * own by `checkview_is_test_checkout_order`.
	 *
	 * Both order stores write the object's meta inside `create()`, before
	 * `woocommerce_new_order` fires, so no second save is needed.
	 *
	 * @since 2.6.2
	 *
	 * @param mixed $order Order object passed by WC.
	 * @return void
	 */
	public function checkview_stamp_new_order_object( $order ) {
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return;
		}
		if ( ! $order instanceof WC_Order || $order->get_id() ) {
			return;
		}
		if ( $order->get_meta( CheckView::PARAM_TEST_ID ) ) {
			return;
		}
		$created_via = (string) $order->get_created_via( 'edit' );
		if ( ! in_array( $created_via, array( 'checkout', 'store-api' ), true ) && ! $this->checkview_is_test_checkout_order( $order ) ) {
			return;
		}

		$order->update_meta_data( 'payment_made_by', 'checkview' );
		$order->update_meta_data( CheckView::PARAM_TEST_ID, CHECKVIEW_TEST_ID );
		$this->checkview_stamp_suppression( $order );

		Checkview_Admin_Logs::add( 'ip-logs', 'Stamped CheckView meta on new order (created via [' . $created_via . '], status [' . ( $order->get_status( 'edit' ) ? $order->get_status( 'edit' ) : 'pending' ) . ']) for test [' . CHECKVIEW_TEST_ID . '].' );
	}

	/**
	 * Records on a test order, alongside its test id, that the test asked to
	 * hold back integrations, so `checkview_is_suppressible_test_order()`
	 * still suppresses the order's webhooks and integration syncs after the
	 * per-test options are deleted. Without it, any later save of the order
	 * by another request (a plugin's Action Scheduler job, WP-Cron) before
	 * the order is deleted fired `order.updated` to every webhook
	 * subscriber with the full order (a store's order-management system
	 * imported a test order through its `order.updated` webhook).
	 *
	 * Recorded when the test's options are set, or when the order's parent
	 * (a sub-order a marketplace or order-splitting plugin creates) already
	 * carries the record for this test, so a sub-order made after the
	 * options are gone inherits it.
	 *
	 * Called only for the test's own order, with the meta not yet saved; the
	 * caller's write stores it.
	 *
	 * @since 2.6.5
	 *
	 * @param WC_Order $order Order stamped with `CHECKVIEW_TEST_ID`.
	 * @return bool Whether the record was added.
	 */
	private function checkview_stamp_suppression( $order ) {
		// Written even while the kill switch is on: the switch is checked
		// where suppression is read, so turning it off restores suppression.
		$requested = checkview_test_suppression_requested( CHECKVIEW_TEST_ID );

		if ( ! $requested ) {
			$parent_id = (int) $order->get_parent_id( 'edit' );
			if ( $parent_id > 0 && $parent_id !== (int) $order->get_id() ) {
				if ( ! isset( $this->parent_has_suppression[ $parent_id ] ) ) {
					$parent = wc_get_order( $parent_id );

					$this->parent_has_suppression[ $parent_id ] = $parent
						&& CHECKVIEW_TEST_ID === $parent->get_meta( CheckView::PARAM_TEST_ID )
						&& CHECKVIEW_TEST_ID === $parent->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS );
				}
				$requested = $this->parent_has_suppression[ $parent_id ];
			}
		}

		if ( ! $requested ) {
			return false;
		}
		$order->update_meta_data( CheckView::META_SUPPRESS_INTEGRATIONS, CHECKVIEW_TEST_ID );
		$this->checkview_kit_mark_purchase_sent( $order );

		// The test's customer (account-required checkout), when it was
		// stamped before the options were set and so has no record yet.
		$customer_id = (int) $order->get_customer_id( 'edit' );
		if ( $customer_id > 0 && CHECKVIEW_TEST_ID === get_user_meta( $customer_id, CheckView::META_TEST_USER, true ) ) {
			add_user_meta( $customer_id, CheckView::META_SUPPRESS_INTEGRATIONS, CHECKVIEW_TEST_ID, true );
		}
		return true;
	}

	/**
	 * Copies a test order's stamp and suppression record onto a sub-order
	 * created outside the test request (a background job), before the write,
	 * so `woocommerce_new_order` and its `order.created` webhook already see
	 * them.
	 *
	 * When the parent carries a valid test id (the proof the sub-order is a
	 * test's), the stamp is copied; the record is copied too when the parent
	 * has a matching `CheckView::META_SUPPRESS_INTEGRATIONS`. Also for an
	 * existing order given that parent on this save, and for a sub-order a
	 * plugin already copied the parent's test id onto. In that test's own
	 * front-end request the test-mode stampers handle sub-orders instead.
	 * Kit's purchase record goes with the suppression record, also when only
	 * that is missing (see `checkview_kit_mark_purchase_sent()`).
	 *
	 * @since 2.6.5
	 *
	 * @param mixed $order Order object passed by WC.
	 * @return void
	 */
	public function checkview_inherit_suppression_from_parent( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// A new order, or an existing one being given a parent on this save.
		if ( $order->get_id() && ! array_key_exists( 'parent_id', (array) $order->get_changes() ) ) {
			return;
		}
		$parent_id = (int) $order->get_parent_id( 'edit' );
		if ( $parent_id <= 0 || $parent_id === (int) $order->get_id() ) {
			return;
		}

		if ( ! isset( $this->parent_test_stamp[ $parent_id ] ) ) {
			$parent  = wc_get_order( $parent_id );
			$test_id = $parent ? (string) $parent->get_meta( CheckView::PARAM_TEST_ID ) : '';
			if ( '' !== $test_id && ! checkview_is_valid_uuid( $test_id ) ) {
				$test_id = '';
			}

			$this->parent_test_stamp[ $parent_id ] = array(
				$test_id,
				'' !== $test_id && $parent->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) === $test_id,
			);
		}

		list( $test_id, $has_record ) = $this->parent_test_stamp[ $parent_id ];
		if ( '' === $test_id ) {
			return;
		}
		// That test's own front-end request: its test-mode stampers own the
		// sub-order. Another test's request (concurrent runs on one site), or
		// a request where they are not registered (admin-ajax), does not.
		if ( $this->test_stampers_registered && defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID === $test_id ) {
			return;
		}

		// A plugin may have copied the parent's meta onto the sub-order. Leave
		// another test's stamp alone; complete this test's.
		$child_test_id = (string) $order->get_meta( CheckView::PARAM_TEST_ID );
		if ( '' !== $child_test_id && $child_test_id !== $test_id ) {
			return;
		}
		$needs_stamp  = '' === $child_test_id;
		$needs_record = $has_record && $order->get_meta( CheckView::META_SUPPRESS_INTEGRATIONS ) !== $test_id;
		// Kit's "purchase already sent" record goes with the suppression
		// record, as in `checkview_stamp_suppression()`: purchase data has no
		// other switch.
		$needs_kit = $has_record && 'yes' !== $order->get_meta( 'ckwc_purchase_data_sent' );
		if ( ! $needs_stamp && ! $needs_record && ! $needs_kit ) {
			return;
		}

		if ( $needs_stamp ) {
			$order->update_meta_data( 'payment_made_by', 'checkview' );
			$order->update_meta_data( CheckView::PARAM_TEST_ID, $test_id );
		}
		if ( $needs_record ) {
			$order->update_meta_data( CheckView::META_SUPPRESS_INTEGRATIONS, $test_id );
		}
		if ( $needs_kit ) {
			$this->checkview_kit_mark_purchase_sent( $order );
		}

		$copied = array();
		if ( $needs_stamp ) {
			$copied[] = 'stamp';
		}
		if ( $needs_record ) {
			$copied[] = 'suppression record';
		}
		if ( ! $copied ) {
			// Only Kit's record was missing (written only when Kit is active).
			return;
		}
		Checkview_Admin_Logs::add( 'ip-logs', 'Copied CheckView ' . implode( ' and ', $copied ) . ' from test order [' . $parent_id . '] to sub-order for test [' . $test_id . '].' );
	}

	/**
	 * Whether a hook passes an order (id or object) as its first argument, so
	 * an `action.<hook>` webhook's payload is that order.
	 *
	 * @since 2.6.5
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	private function checkview_is_order_action_hook( $hook ) {
		$hooks = array(
			'woocommerce_new_order',
			'woocommerce_update_order',
			'woocommerce_payment_complete',
			'woocommerce_checkout_order_processed',
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_thankyou',
			'woocommerce_order_refunded',
			'woocommerce_order_partially_refunded',
			'woocommerce_order_fully_refunded',
			'woocommerce_pre_payment_complete',
			'woocommerce_cancelled_order',
			'woocommerce_order_edit_status',
			'woocommerce_saved_order_items',
			'woocommerce_before_delete_order',
			'woocommerce_delete_order',
			'woocommerce_trash_order',
		);
		if ( in_array( $hook, $hooks, true ) ) {
			return true;
		}

		// The status hooks (order_status_changed, one per status) and the
		// admin order actions (woocommerce_order_action_<action>).
		return 1 === preg_match( '/^woocommerce_order_(status|action)_[a-z0-9_-]+$/', $hook );
	}

	/**
	 * Answers 404 to a WooCommerce REST read of a single test order whose
	 * test asked to hold back integrations (`GET /wc/v{1,2,3}/orders/<id>`
	 * and its notes and refunds),
	 * with the same error WooCommerce gives for an unknown order. Lists are
	 * filtered by `checkview_exclude_test_orders_from_rest`. CheckView's own
	 * reads use the `checkview/v1` namespace and are not affected.
	 * WooCommerce builds `order.*` webhook payloads through the same route
	 * (as the webhook's owner), so each payload build costs one order lookup.
	 *
	 * @since 2.6.5
	 *
	 * @param mixed           $result  Response to send instead of dispatching, or null.
	 * @param WP_REST_Server  $server  Server instance (unused).
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function checkview_hide_suppressed_test_order_from_rest( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Hook signature.
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $result;
		}
		// The order and its sub-resources (notes, refunds). Case-insensitive,
		// as WP_REST_Server::dispatch() matches routes.
		if ( ! preg_match( '#^/wc/v[123]/orders/(\d+)(?:/.*)?$#i', (string) $request->get_route(), $matches ) ) {
			return $result;
		}
		// Runs before the route's permission check: leave anonymous requests
		// to WooCommerce's own 401, so they cannot probe for test orders.
		// Integrations authenticate (consumer key) before dispatch.
		if ( ! get_current_user_id() ) {
			return $result;
		}
		if ( ! function_exists( 'wc_get_order' ) || ! checkview_is_suppressible_test_order( (int) $matches[1] ) ) {
			return $result;
		}

		return new WP_Error( 'woocommerce_rest_shop_order_invalid_id', __( 'Invalid ID.', 'woocommerce' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own message.
	}

	/**
	 * Whether an order saved during a CheckView test request is the test's
	 * own order. True when any of these holds:
	 *   - it was paid with the CheckView gateway;
	 *   - its billing email is this test's inbox (`<test id>@test-mail.checkview.io`,
	 *     which generated checkout steps fill in);
	 *   - it is the order this visitor's checkout is working on (the Block
	 *     Checkout draft or the classic checkout's pending order in the
	 *     Woo session);
	 *   - its parent order carries this test's id (sub-orders that
	 *     marketplace or order-splitting plugins create for the checkout).
	 *
	 * @since 2.6.2
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	private function checkview_is_test_checkout_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		if ( 'checkview' === $order->get_payment_method( 'edit' ) ) {
			return true;
		}

		$billing_email = strtolower( trim( (string) $order->get_billing_email( 'edit' ) ) );
		if ( '' !== $billing_email && strtolower( CHECKVIEW_TEST_ID ) . '@test-mail.checkview.io' === $billing_email ) {
			return true;
		}

		$order_id = (int) $order->get_id();
		$session  = function_exists( 'WC' ) && WC() && isset( WC()->session ) ? WC()->session : null;
		if ( $order_id > 0 && $session ) {
			foreach ( array( 'store_api_draft_order', 'order_awaiting_payment' ) as $key ) {
				if ( (int) $session->get( $key, 0 ) === $order_id ) {
					return true;
				}
			}
		}

		$parent_id = (int) $order->get_parent_id( 'edit' );
		if ( $parent_id > 0 && $parent_id !== $order_id ) {
			if ( ! isset( $this->parent_is_test_order[ $parent_id ] ) ) {
				$parent = wc_get_order( $parent_id );

				$this->parent_is_test_order[ $parent_id ] = $parent && CHECKVIEW_TEST_ID === $parent->get_meta( CheckView::PARAM_TEST_ID );
			}
			if ( $this->parent_is_test_order[ $parent_id ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Logs, once per order per request, that an order saved during a test was
	 * not stamped because it is not the test's own.
	 *
	 * @since 2.6.2
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private function checkview_log_order_not_stamped( $order_id ) {
		static $logged = array();
		if ( isset( $logged[ $order_id ] ) ) {
			return;
		}
		$logged[ $order_id ] = true;
		Checkview_Admin_Logs::add( 'ip-logs', 'Not stamping order [' . $order_id . '] during test [' . CHECKVIEW_TEST_ID . ']: not the test checkout order.' );
	}

	/**
	 * Stamps the current test id onto a customer created during a CheckView
	 * test checkout (stores that require an account to check out).
	 *
	 * Same trust boundary as `checkview_stamp_order_meta`: only runs when the
	 * per-request `CHECKVIEW_TEST_ID` constant is defined. First wins.
	 *
	 * @since 2.6.2
	 *
	 * @param int $customer_id New customer's user id.
	 * @return void
	 */
	public function checkview_stamp_test_customer( $customer_id ) {
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return;
		}
		if ( doing_action( 'checkview_delete_orders_action' ) ) {
			return;
		}

		$customer_id = (int) $customer_id;
		if ( $customer_id <= 0 ) {
			return;
		}

		if ( add_user_meta( $customer_id, CheckView::META_TEST_USER, CHECKVIEW_TEST_ID, true ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'Stamped CheckView test id on customer [' . $customer_id . '] for test [' . CHECKVIEW_TEST_ID . '].' );
		}

		// Keeps the customer's `customer.*` webhooks held back after the
		// per-test options are gone (`checkview_is_suppressible_test_customer`).
		// Only on this test's own customer; unique, so a repeat is a no-op.
		if ( CHECKVIEW_TEST_ID === get_user_meta( $customer_id, CheckView::META_TEST_USER, true )
			&& checkview_test_suppression_requested( CHECKVIEW_TEST_ID ) ) {
			add_user_meta( $customer_id, CheckView::META_SUPPRESS_INTEGRATIONS, CHECKVIEW_TEST_ID, true );
		}
	}

	/**
	 * Schedules deletion of a CheckView test order at status-change time.
	 *
	 * H1 (round 7): split out from the original combined
	 * `checkview_add_custom_fields_after_purchase`. Preserves the existing
	 * `woocommerce_order_status_changed @ priority 10` registration so cleanup
	 * is scheduled after the order has its final status (matches pre-split
	 * behaviour for backwards compatibility).
	 *
	 * Verifies the order's `checkview_test_id` meta matches the current request's
	 * `CHECKVIEW_TEST_ID` to prevent incorrectly scheduling cleanup for orders that
	 * weren't stamped by THIS test (e.g. cross-test status changes during
	 * concurrent runs, or admin manual transitions on stale stamped orders).
	 *
	 * @since 2.0.34
	 *
	 * @param int    $order_id Order ID.
	 * @param string $old_status Order's old status.
	 * @param string $new_status Order's new status.
	 * @return void
	 */
	public function checkview_schedule_order_cleanup( $order_id, $old_status, $new_status ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return; // Not a test request.
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( CheckView::PARAM_TEST_ID ) !== CHECKVIEW_TEST_ID ) {
			return; // Not OUR test order.
		}

		checkview_schedule_delete_orders( $order_id );
	}

	/**
	 * Calls `checkview_complete_test()` at shutdown of the request that
	 * actually completes a test order, cleaning up per-test options + session.
	 *
	 * Why gated on completion `did_action`:
	 *   The previous unconditional behavior fired `checkview_complete_test`
	 *   at the shutdown of EVERY test-bearing request — including the very
	 *   first navigation that wrote the `disable_webhooks_<uuid>` /
	 *   `disable_actions_<uuid>` options. That immediately deleted them.
	 *   Subsequent navigations re-wrote and re-deleted them, and the
	 *   order-creating `wc-ajax=checkout` / `/wc/store/v1/checkout` POST
	 *   (which does NOT carry the `?disable_*` query params — Playwright
	 *   only injects on `isNavigationRequest`) found no options to read,
	 *   so suppression no-op'd and webhooks fired to Shippo with the
	 *   404 "Invalid ID" payload (because `checkview_delete_orders` had
	 *   already wiped the order by the time WC built the webhook payload).
	 *
	 *   Gating on completion `did_action()` preserves the options across
	 *   intermediate test navigations, then cleans up only on the request
	 *   that placed the order.
	 *
	 * Form helpers (CF7, GF, NF, WPForms, FluentForms, WSF, Formidable,
	 * Forminator, Everest) call `checkview_complete_test()` synchronously
	 * inside their submission hooks and don't depend on this shutdown path
	 * — gating to Woo completion actions doesn't affect form-test cleanup.
	 *
	 * Known leak: tests that abort before any completion action fires
	 * (Playwright crash, early assert failure, payment/validation error
	 * before `woocommerce_new_order`) leave the per-test options behind.
	 * UUIDs are unique per run so leaked options never affect later
	 * tests; growth is bounded by abort rate. A follow-up should add an
	 * hourly wp-cron sweep keyed on a sibling `_t` timestamp option.
	 *
	 * Long-lived worker note: `did_action()` is request-scoped — it counts
	 * fires within the current PHP request. PHP-FPM / mod_php / Apache
	 * tear down between requests, so each test-bearing request has its
	 * own counter starting at zero. WP-CLI long-running commands or
	 * Roadrunner-style workers would see accumulated counts from prior
	 * iterations, but CheckView's test traffic only ever hits web-style
	 * request lifecycles.
	 *
	 * @since 2.0.34
	 *
	 * @return void
	 */
	public function checkview_complete_test_deferred() {
		if ( ! defined( 'CHECKVIEW_TEST_ID' ) || ! CHECKVIEW_TEST_ID ) {
			return; // Not a test request — don't delete options with empty key.
		}

		$completion_fired = did_action( 'woocommerce_new_order' )
			|| did_action( 'woocommerce_thankyou' )
			|| did_action( 'woocommerce_checkout_order_processed' )
			|| did_action( 'woocommerce_store_api_checkout_order_processed' )
			|| did_action( 'woocommerce_rest_insert_shop_order_object' );

		if ( ! $completion_fired ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'Shutdown cleanup skipped for ' . CHECKVIEW_TEST_ID . ' — no order completion this request'
			);
			return;
		}

		checkview_complete_test( CHECKVIEW_TEST_ID );
	}

	/**
	 * Prevents reduction of stock for CheckView orders.
	 *
	 * @since 1.5.2
	 *
	 * @param bool     $reduce_stock Reduce stock or not.
	 * @param WP_Order $order WooCommerce order object.
	 * @return bool
	 */
	public static function checkview_maybe_not_reduce_stock( $reduce_stock, $order ) {
		if ( $reduce_stock && is_object( $order ) && $order->get_billing_email() ) {
			$billing_email = $order->get_billing_email();

			if ( preg_match( '/store[\+]guest[\-](\d+)[\@]checkview.io/', $billing_email ) || preg_match( '/store[\+](\d+)[\@]checkview.io/', $billing_email ) ) {
				$reduce_stock = false;
			}

			$payment_method  = ( \is_object( $order ) && \method_exists( $order, 'get_payment_method' ) ) ? $order->get_payment_method() : false;
			$payment_made_by = $order->get_meta( 'payment_made_by' );
			if ( ( $payment_method && 'checkview' === $payment_method ) || ( 'checkview' === $payment_made_by ) ) {
				$reduce_stock = false;
			}
		}

		return $reduce_stock;
	}

	/**
	 * Prevents adjustment of stock for CheckView orders.
	 *
	 * @param bool          $prevent Prevent adjustment of stock.
	 * @param WC_Order_Item $item Item in order.
	 * @param int           $quantity Quaniity of item.
	 */
	public function checkview_woocommerce_prevent_adjust_line_item_product_stock( $prevent, $item, $quantity ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		// Get order.
		$order         = $item->get_order();
		$billing_email = $order->get_billing_email();

		if ( preg_match( '/store[\+]guest[\-](\d+)[\@]checkview.io/', $billing_email ) || preg_match( '/store[\+](\d+)[\@]checkview.io/', $billing_email ) ) {
			$prevent = true;
		}

		$payment_method  = ( \is_object( $order ) && \method_exists( $order, 'get_payment_method' ) ) ? $order->get_payment_method() : false;
		$payment_made_by = $order->get_meta( 'payment_made_by' );
		if ( ( $payment_method && 'checkview' === $payment_method ) || ( 'checkview' === $payment_made_by ) ) {
			$prevent = true;
		}

		return $prevent;
	}

	/**
	 * Emails suppression for Woo orders.
	 *
	 * @param [array] $args mail args.
	 * @return array
	 */
	public function checkview_filter_wp_mail( $args ) {
		// Suppress all order-related notifications except for new orders.
		if ( strpos( $args['subject'], 'order' ) !== false && ! strpos( $args['subject'], 'New order' ) ) {
			$args['to'] = ''; // Return empty array to suppress email.
		}
		return $args;
	}//end checkview_filter_wp_mail()
}
