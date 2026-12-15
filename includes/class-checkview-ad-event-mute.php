<?php
/**
 * Checkview_Ad_Event_Mute class
 *
 * @since 2.6.7
 *
 * @package CheckView
 * @subpackage CheckView/includes
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Keeps a CheckView test from being reported to ad platforms by the site's
 * server.
 *
 * The test runner already blocks ad scripts in the browser. These plugins
 * also report from the server (Meta Conversions API and the like), which the
 * browser never sees: a test checkout was reported to Meta as a real
 * Purchase. Each plugin has its own switch for "do not report this request",
 * made for consent tools and crawlers. This class turns those switches on
 * for the requests of a test that runs with Disable Actions on.
 *
 * Checked against Facebook for WooCommerce 3.7.9, PixelYourSite 11.4.8 (and
 * 11.4.0 for the older hand-over path), Pinterest for WooCommerce 1.6.4,
 * Meta Pixel for WordPress 5.2.2 and Stape (gtm-server-side) 2.3.12.
 *
 * What is covered depends on the plugin's version:
 *   - Facebook for WooCommerce 3.3.0 and later: every Conversions API send.
 *     Before 3.3.0 the only switch turns the whole tracker off, so the
 *     test's pages also carry no Meta pixel.
 *   - PixelYourSite 11.4.8 and later: every server event of every pixel.
 *     Before 11.4.8: Meta events, the page events of Meta and OpenAI that
 *     it hands to a background request, and the OpenAI events its browser
 *     script posts for the server to send. An OpenAI event sent directly
 *     from the add-to-cart hook has no switch and is not covered.
 *   - Pinterest for WooCommerce 1.6.3 and later: every Conversions API
 *     event. Before 1.6.3 the only switch turns its tracking off, so the
 *     test's pages also carry no Pinterest tag.
 *   - Meta Pixel for WordPress: every Conversions API send from the test's
 *     requests, and the events it would hand to a background request of its
 *     own (which carries no CheckView signature) are not handed over.
 *   - Stape: its order webhooks, and the new customer it sends to Google Ads
 *     customer match. Events its Tag Manager container sends from the
 *     browser are the test runner's job and are not touched here.
 *
 * Only the requests of the test itself are covered. An event a plugin sends
 * later from a scheduled job is not. Nothing is held when the test id of a
 * signed request cannot be read (no parameter, referrer or cookie).
 *
 * Created only for a signed CheckView request (`CheckView::is_bot()`), so an
 * ordinary visitor never runs any of this.
 *
 * @since 2.6.7
 */
class Checkview_Ad_Event_Mute {

	/**
	 * How long the "this test holds back ad events" marker lives. A test is
	 * over well inside this.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	const MARKER_TTL = 7200;

	/**
	 * True once this request is known to belong to a test that holds back
	 * integrations. Never set back to false: the per-test options are deleted
	 * when the test completes, at `shutdown`, while the plugins are still
	 * sending.
	 *
	 * @since 2.6.7
	 *
	 * @var bool
	 */
	private $muted = false;

	/**
	 * Test id this request was muted for.
	 *
	 * @since 2.6.7
	 *
	 * @var string
	 */
	private $test_id = '';

	/**
	 * The test id read from the request (parameter, referrer or cookie), or ''
	 * when there is none. Null until the first read. Read once: a malformed
	 * id would otherwise write an "Invalid UUID" line on every ask. WordPress
	 * slashes the superglobals and rebuilds `$_REQUEST` after
	 * `plugins_loaded`, where the first read happens, but a UUID is not
	 * affected, so a later read could not differ.
	 *
	 * @since 2.6.7
	 *
	 * @var string|null
	 */
	private $request_test_id = null;

	/**
	 * Whether the "helper functions missing" line was written in this request.
	 *
	 * @since 2.6.7
	 *
	 * @var bool
	 */
	private $missing_reported = false;

	/**
	 * Plugins whose switch was used in this request (label => true).
	 *
	 * @since 2.6.7
	 *
	 * @var array<string, true>
	 */
	private $held = array();

	/**
	 * Adds the switches. Each callback decides when the plugin asks, because
	 * the plugins ask at different times (from `init` to `shutdown`).
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function register() {
		// Facebook for WooCommerce: every Conversions API send asks this first
		// (`send_api_event()`, since 3.3.0).
		add_filter( 'wc_facebook_is_crawler_request', array( $this, 'hold_facebook_for_woocommerce' ), PHP_INT_MAX );
		// Versions before 3.3.0 have no such switch: turn the whole tracker
		// off there. It asks once, when it is built on `init`.
		add_filter( 'facebook_for_woocommerce_integration_pixel_enabled', array( $this, 'facebook_for_woocommerce_pixel_enabled' ), PHP_INT_MAX );
		// Events the browser kept back until consent and then posts for the
		// server to send go straight to the API, past the switch above.
		add_action( 'wp_ajax_facebook_release_signals', array( $this, 'hold_facebook_release_signals' ), 1, 0 );
		add_action( 'wp_ajax_nopriv_facebook_release_signals', array( $this, 'hold_facebook_release_signals' ), 1, 0 );

		// PixelYourSite. Newer versions ask `pys_rest_skip_bot_events`
		// wherever server events are queued or sent (11.4.8 does; 11.4.0 does
		// not have it). Every version asks `pys_disable_server_event_filter`
		// right before a send in the same request.
		add_filter( 'pys_rest_skip_bot_events', array( $this, 'hold_pixelyoursite' ), PHP_INT_MAX );
		add_filter( 'pys_disable_server_event_filter', array( $this, 'hold_pixelyoursite' ), PHP_INT_MAX );
		// Versions without the first switch hand page events to a background
		// request of their own. That request carries no CheckView signature,
		// so it is not a test request and would send them. Stop the
		// hand-over in the test request.
		add_action( 'pys_send_server_event', array( $this, 'drop_pixelyoursite_hand_over' ), PHP_INT_MIN, 0 );
		add_action( 'pys_send_openai_server_event', array( $this, 'drop_pixelyoursite_hand_over' ), PHP_INT_MIN, 0 );
		// And their OpenAI endpoint for events the browser posts sends with
		// no check at all (11.4.8 answers a crawler the same way itself).
		add_action( 'wp_ajax_pys_openai_api_event', array( $this, 'hold_pixelyoursite_openai_ajax' ), 1, 0 );
		add_action( 'wp_ajax_nopriv_pys_openai_api_event', array( $this, 'hold_pixelyoursite_openai_ajax' ), 1, 0 );

		// Pinterest for WooCommerce: the Conversions API asks this for every
		// event (since 1.6.3) and the browser tag stays as it is.
		add_filter( 'woocommerce_pinterest_disable_conversions_api_user_consent', array( $this, 'hold_pinterest' ), PHP_INT_MAX );
		// Versions before 1.6.3 have no such switch: turn tracking off there.
		// It asks once, on `wp_loaded`.
		add_filter( 'woocommerce_pinterest_disable_tracking', array( $this, 'pinterest_tracking_disabled' ), PHP_INT_MAX );

		// Meta Pixel for WordPress: every Conversions API send goes through
		// one method that asks this first and sends nothing when it gets an
		// empty list (checked in 5.2.2). That covers the events its browser
		// script posts back to the server (consent release, Open Bridge).
		add_filter( 'before_conversions_api_event_sent', array( $this, 'hold_meta_pixel' ), PHP_INT_MAX );
		// The events of the page itself are handed to a background request
		// of its own, which carries no CheckView signature, so it is not a
		// test request and would send them. Stop the hand-over in the test
		// request, as for PixelYourSite above.
		add_action( 'send_server_events', array( $this, 'drop_meta_pixel_hand_over' ), PHP_INT_MIN, 0 );

		// Stape: every order webhook reads this address right before it sends
		// and sends nothing without one.
		add_filter( 'option_gtm_server_side_webhooks_container_url', array( $this, 'hold_stape_webhooks' ), PHP_INT_MAX );
		// Its Google Ads customer match has no such switch: the plugin can
		// read and keep the API key before this class exists. Take its
		// listener off the new order before it runs.
		add_action( 'woocommerce_new_order', array( $this, 'drop_stape_customer_match' ), PHP_INT_MIN, 0 );

		add_action( 'shutdown', array( $this, 'log_held' ), PHP_INT_MAX );

		// Decide now, not only when a plugin first asks. The test's
		// thank-you page, where Purchase is sent, comes after the test's
		// options are deleted and carries no setting in its URL: only the
		// marker can hold it. A store whose plugins send nothing on the
		// earlier pages (server-side PageView off) would otherwise never
		// get the marker written.
		$this->is_muted();
	}

	/**
	 * Whether this request belongs to a test that holds back integrations.
	 *
	 * True when the test's Disable Actions options are set, when this request
	 * carries the setting itself (the first request of a test asks before the
	 * options are written), or when an earlier request of the test left the
	 * marker (requests after the test completed, when the options are gone).
	 *
	 * @since 2.6.7
	 *
	 * @return bool
	 */
	public function is_muted() {
		if ( $this->muted ) {
			return true;
		}

		try {
			if ( get_option( 'cv_suppression_kill_switch' ) === 'true' ) {
				return false;
			}
			if ( ! function_exists( 'checkview_get_test_id' ) || ! function_exists( 'checkview_test_suppression_requested' ) ) {
				// Never intended on a signed request: the helper loads them
				// before this class. Say so once, or a load-order change would
				// silently let test events through again.
				$this->report_missing_helpers();
				return false;
			}

			if ( defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID ) {
				$test_id = CHECKVIEW_TEST_ID;
			} else {
				if ( null === $this->request_test_id ) {
					$this->request_test_id = (string) checkview_get_test_id();
				}
				$test_id = $this->request_test_id;
			}
			if ( ! $test_id ) {
				return false;
			}

			$marker    = 'checkview_mute_ad_events_' . $test_id;
			$requested = checkview_test_suppression_requested( $test_id ) || $this->request_asks_to_hold();

			if ( $requested ) {
				if ( ! get_transient( $marker ) ) {
					set_transient( $marker, 1, self::MARKER_TTL );
				}
			} elseif ( ! get_transient( $marker ) ) {
				return false;
			}

			$this->muted   = true;
			$this->test_id = (string) $test_id;

			return true;
		} catch ( \Throwable $e ) {
			// A fault here must never break the page: report as usual.
			return false;
		}
	}

	/**
	 * Writes one log line per request when the helper's own lookups are not
	 * loaded, so nothing can be held.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	private function report_missing_helpers() {
		if ( $this->missing_reported || ! class_exists( 'Checkview_Admin_Logs' ) ) {
			return;
		}
		$this->missing_reported = true;

		Checkview_Admin_Logs::add(
			'ip-logs',
			'Ad events: the helper functions were not loaded, so no server-side ad events were held in this request.'
		);
	}

	/**
	 * Whether this request itself carries Disable Actions (the runner adds
	 * the setting to the pages it opens).
	 *
	 * @since 2.6.7
	 *
	 * @return bool
	 */
	private function request_asks_to_hold() {
		foreach ( array( 'disable_actions', 'disable_webhooks' ) as $param ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag on a signed CheckView request; no nonce possible.
			if ( isset( $_REQUEST[ $param ] ) && 'true' === sanitize_text_field( wp_unslash( $_REQUEST[ $param ] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Facebook for WooCommerce: treat a held test request like a crawler, so
	 * nothing is sent to the Conversions API.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $is_crawler Whether the plugin already sees a crawler.
	 * @return mixed True for a held test request, the incoming value otherwise.
	 */
	public function hold_facebook_for_woocommerce( $is_crawler ) {
		if ( $is_crawler || ! $this->is_muted() ) {
			return $is_crawler;
		}

		$this->held['Facebook for WooCommerce'] = true;

		return true;
	}

	/**
	 * Facebook for WooCommerce: switch the tracker off for a held test
	 * request (the only switch in versions before 3.3.0).
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $enabled Whether the pixel is enabled.
	 * @return mixed False for a held test request, the incoming value otherwise.
	 */
	public function facebook_for_woocommerce_pixel_enabled( $enabled ) {
		// 3.3.0 and later are handled by the crawler switch, which leaves
		// the rest of the tracker as it is. A version that cannot be read is
		// left alone too.
		$version = '';
		foreach ( array( 'WC_Facebookcommerce::VERSION', 'WC_Facebookcommerce::PLUGIN_VERSION', 'WC_Facebook_Loader::PLUGIN_VERSION' ) as $constant ) {
			if ( defined( $constant ) ) {
				$version = (string) constant( $constant );
				break;
			}
		}
		if ( '' === $version || version_compare( $version, '3.3.0', '>=' ) ) {
			return $enabled;
		}

		if ( ! $enabled || ! $this->is_muted() ) {
			return $enabled;
		}

		$this->held['Facebook for WooCommerce'] = true;

		return false;
	}

	/**
	 * Facebook for WooCommerce: in a held test request, answer the browser's
	 * "send the events I kept back" call with a 403, as the plugin does itself
	 * for a browser that carries no signal-state cookie ("Missing signal
	 * state."), before the plugin's own handler runs. Its script
	 * (`FacebookSignals.release()`, read in 3.7.8 on a live store; the class
	 * is otherwise checked against 3.7.9) rejects any answer outside 2xx and
	 * clears its "releasing" flag, leaving its held state and queue as they
	 * were: only a successful answer sets it to released and sends the queued
	 * events to the pixel.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function hold_facebook_release_signals() {
		if ( ! $this->is_muted() ) {
			return;
		}

		$this->held['Facebook for WooCommerce'] = true;
		$this->log_held();

		wp_send_json_error( array( 'message' => 'Signals are held.' ), 403 );
	}

	/**
	 * PixelYourSite: skip server events for a held test request.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $skip Whether the plugin already skips them.
	 * @return mixed True for a held test request, the incoming value otherwise.
	 */
	public function hold_pixelyoursite( $skip ) {
		if ( $skip || ! $this->is_muted() ) {
			return $skip;
		}

		$this->held['PixelYourSite'] = true;

		return true;
	}

	/**
	 * PixelYourSite: in a held test request, stop its server events from
	 * being handed to a background request. Runs first on the hand-over
	 * action and takes every listener off it for the rest of this request.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function drop_pixelyoursite_hand_over() {
		if ( ! $this->is_muted() ) {
			return;
		}

		remove_all_actions( current_filter() );
		$this->held['PixelYourSite'] = true;
	}

	/**
	 * PixelYourSite: in a held test request, answer the browser's "send this
	 * OpenAI event from the server" call with the plugin's own success
	 * answer, before the plugin's handler runs and sends it.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function hold_pixelyoursite_openai_ajax() {
		if ( ! $this->is_muted() ) {
			return;
		}

		$this->held['PixelYourSite'] = true;
		$this->log_held();

		wp_send_json_success();
	}

	/**
	 * Pinterest for WooCommerce before 1.6.3: switch tracking off for a held
	 * test request (the only switch in those versions).
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $disabled Whether tracking is already off.
	 * @return mixed True for a held test request on an old version, the incoming value otherwise.
	 */
	public function pinterest_tracking_disabled( $disabled ) {
		// 1.6.3 and later are handled per event. A version that cannot be
		// read is left alone too.
		if ( ! defined( 'PINTEREST_FOR_WOOCOMMERCE_VERSION' )
			|| version_compare( (string) PINTEREST_FOR_WOOCOMMERCE_VERSION, '1.6.3', '>=' ) ) {
			return $disabled;
		}

		return $this->hold_pinterest( $disabled );
	}

	/**
	 * Pinterest for WooCommerce: no Conversions API events for a held test
	 * request.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $disabled Whether the plugin already holds them back.
	 * @return mixed True for a held test request, the incoming value otherwise.
	 */
	public function hold_pinterest( $disabled ) {
		if ( $disabled || ! $this->is_muted() ) {
			return $disabled;
		}

		$this->held['Pinterest for WooCommerce'] = true;

		return true;
	}

	/**
	 * Meta Pixel for WordPress: send no Conversions API events from a held
	 * test request.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $events The events about to be sent.
	 * @return mixed An empty list for a held test request, the incoming value
	 *               otherwise.
	 */
	public function hold_meta_pixel( $events ) {
		// The hook name has no plugin prefix: act only when Meta Pixel for
		// WordPress is the one asking (its send method lives in this class).
		if ( empty( $events ) || ! class_exists( 'FacebookPixelPlugin\\Core\\FacebookServerSideEvent', false ) || ! $this->is_muted() ) {
			return $events;
		}

		$this->held['Meta Pixel for WordPress'] = true;

		return array();
	}

	/**
	 * Meta Pixel for WordPress: in a held test request, stop its events from
	 * being handed to its background request. Runs first on the hand-over
	 * action and takes every listener off it for the rest of this request.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function drop_meta_pixel_hand_over() {
		// Unprefixed hook name, as above: leave it alone unless Meta Pixel for
		// WordPress is loaded (it builds its events with that class first).
		if ( ! class_exists( 'FacebookPixelPlugin\\Core\\FacebookServerSideEvent', false ) || ! $this->is_muted() ) {
			return;
		}

		remove_all_actions( current_filter() );
		$this->held['Meta Pixel for WordPress'] = true;
	}

	/**
	 * Stape: no address for its order webhooks in a held test request.
	 *
	 * @since 2.6.10
	 *
	 * @param mixed $url The stored webhook address.
	 * @return mixed An empty string for a held test request, the incoming
	 *               value otherwise.
	 */
	public function hold_stape_webhooks( $url ) {
		if ( empty( $url ) || ! $this->is_muted() ) {
			return $url;
		}

		$this->held['Stape'] = true;

		return '';
	}

	/**
	 * Stape: in a held test request, keep the test's customer out of Google
	 * Ads customer match. Runs first on the new order and takes the plugin's
	 * own listener (priority 10) off it.
	 *
	 * @since 2.6.10
	 *
	 * @return void
	 */
	public function drop_stape_customer_match() {
		// Already loaded when the plugin is active; never load it from here.
		if ( ! class_exists( 'GTM_Server_Side_API_Data_Manager_Ingest', false )
			|| ! is_callable( array( 'GTM_Server_Side_API_Data_Manager_Ingest', 'instance' ) )
			|| ! $this->is_muted() ) {
			return;
		}

		$listener = array( GTM_Server_Side_API_Data_Manager_Ingest::instance(), 'woocommerce_new_order' );
		// Without a key the plugin sends nothing, so nothing is held.
		if ( remove_action( 'woocommerce_new_order', $listener, 10 )
			&& get_option( 'gtm_server_side_field_cust_match_container_api_key' ) ) {
			$this->held['Stape'] = true;
		}
	}

	/**
	 * Writes one log line per request that held something back.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function log_held() {
		if ( empty( $this->held ) || ! class_exists( 'Checkview_Admin_Logs' ) ) {
			return;
		}

		Checkview_Admin_Logs::add(
			'ip-logs',
			'Ad events: held back server-side events of ' . implode( ', ', array_keys( $this->held ) ) . ' for test [' . $this->test_id . '].'
		);
		$this->held = array();
	}
}
