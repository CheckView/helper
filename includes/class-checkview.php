<?php
/**
 * CheckView core: Checkview class
 *
 * @since 1.0.0
 *
 * @package Checkview
 * @subpackage Checkview/includes
 */

/**
 * Loads plugin dependencies and files, runs hooks.
 *
 * @since 1.0.0
 * @package Checkview
 * @subpackage Checkview/includes
 * @author Check View <support@checkview.io>
 */
class CheckView {

	/**
	 * Hook loader.
	 *
	 * @since 1.0.0
	 * @access protected
	 *
	 * @var Checkview_Loader $loader Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * Plugin name.
	 *
	 * @since 1.0.0
	 * @access protected
	 *
	 * @var string $plugin_name The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * Plugin version.
	 *
	 * @since 1.0.0
	 * @access protected
	 *
	 * @var string $version The current version of the plugin.
	 */
	protected $version;

	/**
	 * Class singleton.
	 *
	 * @since 1.0.0
	 * @access private
	 *
	 * @var CheckView $instance The instance of the class.
	 */

	private static $instance = null;

	/**
	 * Query parameter / cookie / meta key for the test ID.
	 */
	const PARAM_TEST_ID = 'checkview_test_id';

	/**
	 * Query parameter / cookie name for the test type.
	 */
	const PARAM_TEST_TYPE = 'checkview_test_type';

	/**
	 * User meta key stamped on a customer created by a CheckView test; holds
	 * the test id. Deliberately not the query parameter name, so nothing that
	 * copies request parameters into user meta can produce it.
	 */
	const META_TEST_USER = '_checkview_test_user';

	/**
	 * Order meta key stamped on a test order when its test asked to hold back
	 * integrations (`disable_webhooks` / `disable_actions`); holds the test id.
	 * Outlives the per-test options, which are deleted when the request that
	 * placed the order ends, so a later save of the order is still suppressed.
	 */
	const META_SUPPRESS_INTEGRATIONS = '_checkview_suppress_integrations';

	/**
	 * Determine if the `CHECKVIEW_DEV` constant is truthy.
	 *
	 * @return bool
	 */
	public static function is_checkview_dev(): bool {
		return defined( 'CHECKVIEW_DEV' ) && CHECKVIEW_DEV;
	}

	/**
	 * Constructor.
	 *
	 * Sets up class properties, loads dependencies, and hooks up functions.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		if ( defined( 'CHECKVIEW_VERSION' ) ) {
			$this->version = CHECKVIEW_VERSION;
		}

		$this->plugin_name = 'checkview';

		$this->load_dependencies();

		$this->loader->add_action( 'wp_enqueue_scripts', $this, 'dequeue_scripts', 20 );

		$this->define_admin_hooks();
	}

	/**
	 * Gets the instance of this class.
	 *
	 * Creates an instance of itself if there was not one found before returning.
	 *
	 * @since 1.0.0
	 *
	 * @return self Class instance
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new CheckView();
		}

		return self::$instance;
	}

	/**
	 * Extract a query parameter from a given URL.
	 *
	 * @param string $url URL.
	 * @param string $param Parameter's key.
	 *
	 * @return string|null Parameter's value,
	 */
	public static function get_param( string $url, string $param ): ?string {
		$params = array();
		parse_str( $url, $params );
		return sanitize_text_field( $params[ $param ] ?? '' );
	}

	/**
	 * Gets a query parameter from the current referrer.
	 *
	 * @param string $param Parameter's key.
	 *
	 * @return string|null Parameter's value, or null if not found.
	 */
	public static function get_referrer_param( string $param ): ?string {
		$referer = wp_get_raw_referer();
		if ( $referer ) {
			$query = wp_parse_url( $referer, PHP_URL_QUERY );
			if ( $query ) {
				return self::get_param( $query, $param );
			}
		}

		return null;
	}

	/**
	 * Gets the CheckView test ID from the current referrer URL.
	 *
	 * @return string|null Valid UUID test ID, or null.
	 */
	public static function get_referrer_test_id(): ?string {
		$test_id = self::get_referrer_param( self::PARAM_TEST_ID );
		return ( is_string( $test_id ) && checkview_is_valid_uuid( $test_id ) ) ? $test_id : null;
	}

	/**
	 * Gets the CheckView test type from the current referrer URL.
	 *
	 * @return string|null Test type (e.g. "form", "full_checkout"), or null.
	 */
	public static function get_referrer_test_type(): ?string {
		return self::get_referrer_param( self::PARAM_TEST_TYPE ) ?? null;
	}

	/**
	 * Determine if the request contains the query parameters necessary for detecting test type.
	 *
	 * Returns one of:
	 * - "form" - Supported form plugin tests.
	 * - "custom" - Custom tests.
	 * - "full_checkout" - WooCommerce full checkout tests.
	 * - "add_to_cart" - WooCommerce add-to-cart test.
	 * - false - If not set or invalid value.
	 *
	 * @return string|false Validated param value, or false.
	 */
	public static function test_type() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only CheckView test param from SaaS request; no nonce possible.
		$test_type = sanitize_text_field( wp_unslash( $_REQUEST[ self::PARAM_TEST_TYPE ] ?? '' ) );
		if ( ! empty( $test_type ) ) {
			return $test_type;
		}

		// Fallback: check the HTTP referer URL for test parameters.
		// Covers AJAX (admin-ajax.php) and REST API submissions (e.g. WS Form)
		// where the form page URL carries the test params but the POST body doesn't.
		$ref_test_type = self::get_referrer_test_type();
		if ( ! empty( $ref_test_type ) ) {
			return $ref_test_type;
		}

		// Fallback: plugin-set cookie persists test type across deep navigations
		// (e.g. WooCommerce redirects, multi-step forms) where URL params and
		// referer are both lost.
		$cv_test_id = checkview_get_test_id();
		if ( ! empty( $cv_test_id ) && isset( $_COOKIE[ self::PARAM_TEST_TYPE ] ) ) {
			$cookie_type = sanitize_text_field( wp_unslash( $_COOKIE[ self::PARAM_TEST_TYPE ] ) );
			if ( ! empty( $cookie_type ) ) {
				return $cookie_type;
			}
		}

		return false;
	}

	/**
	 * Determine if the current request is a CheckView bot.
	 *
	 * A request needs a test type and a verified origin. The test type and the
	 * signature come from the request itself, so they are checked first; the
	 * SaaS IP allowlist is read only when it can change the answer (signature
	 * not required, test type present, no valid signature) or for the log line.
	 * An ordinary visitor therefore never reads or downloads the allowlist.
	 *
	 * @since 2.6.2 Checks the test type and signature before the IP allowlist.
	 *
	 * @return bool
	 */
	public static function is_bot(): bool {
		$test_type = self::test_type();

		// Unforgeable per-request signal: the CheckView test runner attaches a
		// short-lived signed token (X-CheckView-Signature) that this verifies
		// cryptographically. Unlike the IP allowlist, it cannot be spoofed via
		// forwarding headers and survives proxies/CDNs intact.
		$sig_verified = $test_type ? self::is_request_signed() : false;

		/**
		 * Filter: when true (default), a valid CheckView request signature is
		 * REQUIRED and the (spoofable) IP allowlist is no longer sufficient on
		 * its own.
		 *
		 * When false: a request passes if it carries a valid signature OR
		 * matches the IP allowlist.
		 *
		 * @since 2.1.1
		 *
		 * @param bool $require_signed Whether a valid signature is mandatory.
		 */
		$require_signed = (bool) apply_filters( 'checkview_require_signed_request', true );

		// The allowlist only matters when the signature is optional, there is a
		// test type, and the signature did not already verify the request.
		$needs_ip_check = $test_type && ! $require_signed && ! $sig_verified;
		$ip_verified    = $needs_ip_check && self::is_ip_allowlisted();

		$verified = $require_signed ? $sig_verified : ( $sig_verified || $ip_verified );
		$result   = $test_type && $verified;

		// Only log during actual tests.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only CheckView test param from SaaS request; no nonce possible.
		if ( isset( $_REQUEST[ self::PARAM_TEST_ID ] ) && self::should_log_bot_check( $result ) ) {
			$visitor_ip = checkview_get_visitor_ip();
			$cv_bot_ip  = checkview_get_api_ip();
			$is_local   = checkview_is_local_environment();

			if ( ! $needs_ip_check ) {
				$ip_verified = $is_local || ( is_array( $cv_bot_ip ) && in_array( $visitor_ip, $cv_bot_ip, true ) );
			}

			if ( ! $test_type ) {
				$sig_verified = self::is_request_signed();
			}

			// Sanitize for logging: remove control chars, limit length.
			$sanitize = function ( $val, $max_len = 200 ) {
				$str = preg_replace( '/[\x00-\x1F\x7F]/', '', strval( $val ) );
				if ( null === $str ) {
					$str = '[sanitize error]';
				}

				return ( strlen( $str ) > $max_len ) ? substr( $str, 0, $max_len ) . '...' : $str;
			};

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only CheckView test param from SaaS request; no nonce possible.
			$test_id         = substr( sanitize_text_field( wp_unslash( $_REQUEST[ self::PARAM_TEST_ID ] ) ), 0, 36 );
			$safe_visitor_ip = $sanitize( $visitor_ip, 45 );

			// Collect IP headers.
			$headers = array();
			$cf      = $sanitize( isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '', 45 );
			$xff     = $sanitize( isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '', 100 );
			$xri     = $sanitize( isset( $_SERVER['HTTP_X_REAL_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) : '', 45 );
			$cli     = $sanitize( isset( $_SERVER['HTTP_CLIENT_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ) ) : '', 45 );
			$ra      = $sanitize( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '', 45 );

			if ( $cf ) {
				$headers[] = 'CF=[' . $cf . ']';
			}
			if ( $xff ) {
				$headers[] = 'XFF=[' . $xff . ']';
			}
			if ( $xri ) {
				$headers[] = 'XRI=[' . $xri . ']';
			}
			if ( $cli ) {
				$headers[] = 'CLI=[' . $cli . ']';
			}
			$headers[] = 'RA=[' . ( $ra ? $ra : 'not set' ) . ']';

			Checkview_Admin_Logs::add(
				'ip-logs',
				sprintf(
					'Bot check %s [%s]: detected=[%s], %s, ip_ok=[%s], sig_ok=[%s], mode=[%s], whitelist=[%d IPs]%s',
					$result ? 'PASSED' : 'FAILED',
					$test_id,
					$safe_visitor_ip ? $safe_visitor_ip : 'empty',
					implode( ', ', $headers ),
					$ip_verified ? 'yes' : 'no',
					$sig_verified ? 'yes' : 'no',
					$require_signed ? 'require-signed' : 'transitional',
					is_array( $cv_bot_ip ) ? count( $cv_bot_ip ) : 0,
					$is_local ? ', LOCAL_ENV' : ''
				)
			);
		}

		return $result;
	}

	/**
	 * Whether to write the bot-check line for this request.
	 *
	 * The runner signs every same-domain request, so a failed check without
	 * the signature header came from someone else, or from a host that strips
	 * the header. Those lines are throttled rather than dropped: they are the
	 * only evidence of a stripped header, but the query param alone is enough
	 * for anyone to trigger them.
	 *
	 * @since 2.4.3
	 *
	 * @param bool $passed Whether the bot check passed.
	 * @return bool
	 */
	private static function should_log_bot_check( bool $passed ): bool {
		if ( $passed || ! empty( $_SERVER['HTTP_X_CHECKVIEW_SIGNATURE'] ) ) {
			return true;
		}

		if ( get_transient( 'checkview_unsigned_bot_check_logged' ) ) {
			return false;
		}

		set_transient( 'checkview_unsigned_bot_check_logged', 1, 10 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Determines whether the current request carries a valid CheckView SaaS
	 * signature.
	 *
	 * The CheckView test runner attaches a short-lived RS256 JWT as the
	 * `X-CheckView-Signature` header on every same-domain request. The value
	 * cannot be forged by a client and passes through proxies/CDNs intact, so it
	 * authenticates the bot even where forwarding headers are spoofable. Reuses
	 * the exact validation the REST API already trusts (RS256 signature, site
	 * binding, and expiry) via checkview_validate_jwt_token().
	 *
	 * @since 2.1.1
	 *
	 * @return bool True when a valid signature is present, false otherwise.
	 */
	private static function is_request_signed(): bool {
		if ( empty( $_SERVER['HTTP_X_CHECKVIEW_SIGNATURE'] ) ) {
			return false;
		}

		if ( ! function_exists( 'checkview_validate_jwt_token' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JWT; validated by checkview_validate_jwt_token() below.
		$header = trim( wp_unslash( $_SERVER['HTTP_X_CHECKVIEW_SIGNATURE'] ) );
		if ( '' === $header ) {
			return false;
		}

		// checkview_validate_jwt_token() expects a "Bearer <jwt>" string.
		if ( 0 !== strpos( $header, 'Bearer ' ) ) {
			$header = 'Bearer ' . $header;
		}

		$nonce = checkview_validate_jwt_token( $header );

		// A non-empty string (the token's nonce) means the signature validated;
		// a WP_Error, false, or empty string means it did not.
		return is_string( $nonce ) && '' !== $nonce;
	}

	/**
	 * Whether the request carries a CheckView signature header at all.
	 *
	 * A presence check for callers that run before the helper has loaded what
	 * is_bot() needs, so they can skip that load for ordinary visitors.
	 * Presence is not validity: is_bot() decides that.
	 *
	 * @since 2.6.1
	 *
	 * @return bool
	 */
	public static function has_signature_header(): bool {
		return ! empty( $_SERVER['HTTP_X_CHECKVIEW_SIGNATURE'] );
	}

	/**
	 * Whether the visitor's IP is on the SaaS allowlist, or the site is local.
	 *
	 * Reads the allowlist, which may download it, so callers check the
	 * request's own signals first.
	 *
	 * @since 2.6.2
	 *
	 * @return bool
	 */
	private static function is_ip_allowlisted(): bool {
		if ( checkview_is_local_environment() ) {
			return true;
		}

		$cv_bot_ip  = checkview_get_api_ip();
		$visitor_ip = checkview_get_visitor_ip();

		return is_array( $cv_bot_ip ) && in_array( $visitor_ip, $cv_bot_ip, true );
	}

	/**
	 * Whether the request carries any sign of a CheckView test.
	 *
	 * True when the request has a test type (query, referrer or test cookie)
	 * or the signature header. Reads only the request, never the allowlist,
	 * so callers use it to skip the allowlist for ordinary visitors. False
	 * means is_bot() is false; true proves nothing, as is_bot() decides that.
	 *
	 * @since 2.6.2
	 *
	 * @return bool
	 */
	public static function may_be_test(): bool {
		return self::has_signature_header() || false !== self::test_type();
	}

	/**
	 * Keeps a test's response out of page caches.
	 *
	 * A test page differs from what ordinary visitors should receive, and a
	 * cache that ignores the query string would serve them that copy.
	 *
	 * @since 2.6.1
	 *
	 * @return void
	 */
	private static function disable_page_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress constant.
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();
	}

	/**
	 * Loads plugin dependencies.
	 *
	 * Loads WordPress Core dependenceis, vendor files, and CheckView classes.
	 * Additionally sets up more class properties, conditionally loads WooCommerce
	 * helper, adds admin plugin list action links, and initializes the API class.
	 *
	 * @since 1.0.0
	 * @access private
	 */
	private function load_dependencies() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/vendor/autoload.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/checkview-functions.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-checkview-loader.php';
		require_once plugin_dir_path( __DIR__ ) . 'admin/class-checkview-admin.php';
		require_once plugin_dir_path( __DIR__ ) . 'admin/class-checkview-admin-logs.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-checkview-fatal-capture.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-checkview-ad-event-mute.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-checkview-outbound-watch.php';
		require_once plugin_dir_path( __DIR__ ) . 'admin/settings/class-checkview-admin-settings.php';

		$this->loader = new Checkview_Loader();

		$woo_helper = '';

		if ( class_exists( 'WooCommerce' ) ) {
			require_once plugin_dir_path( __DIR__ ) . 'includes/woocommercehelper/class-checkview-woo-automated-testing.php';

			$woo_helper = new Checkview_Woo_Automated_Testing( $this->get_plugin_name(), $this->get_version(), $this->loader );
		}

		$this->loader->add_filter(
			'plugin_action_links_' . CHECKVIEW_BASE_DIR,
			$this,
			'checkview_settings_link'
		);

		// Require API class.
		require_once plugin_dir_path( __DIR__ ) . 'includes/API/class-checkview-api.php';

		// Initialize the plugin's API.
		$plugin_api = new CheckView_Api();

		// Hook our routes into WordPress.
		$this->loader->add_action(
			'rest_api_init',
			$plugin_api,
			'checkview_register_rest_route'
		);
	}

	/**
	 * Adds a "Settings" link to admin plugin list page.
	 *
	 * @since 1.0.0
	 *
	 * @param array $links The `href` value for settings pages.
	 * @return array Modified array of plugin action links with the "Settings" link included.
	 */
	public function checkview_settings_link( $links ) {
		$settings_link = '<a href="admin.php?page=checkview-options">' . esc_html__( 'Settings', 'checkview' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}
	/**
	 * Sets up admin classes and hooks.
	 *
	 * Initializes various admin classes and hooks up methods from those classes.
	 *
	 * @since 1.0.0
	 * @access private
	 */
	private function define_admin_hooks() {
		$plugin_admin    = new Checkview_Admin( $this->get_plugin_name(), $this->get_version() );
		$plugin_settings = new Checkview_Admin_Settings( $this->get_plugin_name(), $this->get_version() );
		$plugin_logs     = new Checkview_Admin_Logs();

		if ( is_admin() ) {
			// load backend hooks.
			$this->loader->add_action(
				'admin_post_checkview_admin_logs_settings',
				$plugin_logs,
				'checkview_admin_logs_settings_save'
			);
			$this->loader->add_filter(
				'admin_footer_text',
				$plugin_settings,
				'checkview_add_footer_admin'
			);
			$this->loader->add_action(
				'admin_post_checkview_admin_advance_settings',
				$plugin_settings,
				'checkview_admin_advance_settings_save'
			);

			$this->loader->add_action(
				'wp_ajax_checkview_update_cache',
				$plugin_settings,
				'checkview_update_cache'
			);

			$this->loader->add_action(
				'admin_enqueue_scripts',
				$plugin_admin,
				'enqueue_styles'
			);

			$this->loader->add_action(
				'admin_enqueue_scripts',
				$plugin_admin,
				'enqueue_scripts'
			);

			$this->loader->add_action(
				'admin_menu',
				$plugin_settings,
				'checkview_menu',
				220
			);

			$this->loader->add_action(
				'admin_notices',
				$plugin_settings,
				'checkview_admin_notices'
			);

			$this->loader->add_action(
				'save_post',
				$plugin_settings,
				'checkview_update_cache_non_ajax',
				11,
				3
			);
		}

		if ( self::is_bot() ) {
			self::disable_page_cache();

			// Server-side ad events (Meta Conversions API and the like) of
			// the test's own requests. Added now, not on `init`: the ad
			// plugins ask from `init` onwards.
			( new Checkview_Ad_Event_Mute() )->register();

			// Log which hosts the server calls while it handles the test's
			// requests. Watches only; changes no request.
			( new Checkview_Outbound_Watch() )->register();

			do_action( 'checkview_before_init_current_test' );

			$this->loader->add_action(
				'init',
				$plugin_admin,
				'checkview_init_current_test'
			);
		}

		$this->loader->add_action(
			'upgrader_process_complete',
			$this,
			'checkview_track_updates_notification',
			10,
			2,
		);
	}

	/**
	 * Whether Contact Form 7's built-in Cloudflare Turnstile (CF7 6.2+) is
	 * configured on this site.
	 *
	 * @since 2.6.9
	 *
	 * @return bool
	 */
	public static function is_cf7_turnstile_active(): bool {
		if ( ! class_exists( 'WPCF7_Turnstile' ) ) {
			return false;
		}

		$service = WPCF7_Turnstile::get_instance();

		return is_object( $service ) && method_exists( $service, 'is_active' ) && (bool) $service->is_active();
	}

	/**
	 * Sets up public classes and hooks.
	 *
	 * Initializes various public classes and hooks up methods from those classes.
	 *
	 * @since 1.0.0
	 * @access private
	 */
	public function dequeue_scripts() {
		if ( self::is_bot() ) {
			wp_dequeue_script( 'contact-form-7' );
			wp_dequeue_style( 'contact-form-7' );
			wp_dequeue_script( 'wpcf7-recaptcha' );
			wp_dequeue_style( 'wpcf7-recaptcha' );
			wp_dequeue_script( 'turnstile' );

			// Contact Form 7 6.2+ has its own Turnstile, enqueued as
			// 'cloudflare-turnstile' at priority 10. Left loaded, it can fail
			// the runner ("Verification failed") and keeps re-challenging
			// through the test. CF7's server-side check is already skipped for
			// test requests (wpcf7_skip_spam_check). The handle name is
			// generic, so it is dequeued only while CF7's Turnstile is active.
			$cf7_turnstile = self::is_cf7_turnstile_active();
			if ( $cf7_turnstile ) {
				wp_dequeue_script( 'cloudflare-turnstile' );
			}

			// Also dequeue turnstile in footer — Fluent Forms enqueues it
			// during template rendering, which runs after wp_enqueue_scripts.
			// CF7's reCAPTCHA is enqueued on wp_enqueue_scripts at priority
			// 20, the same priority as this method. Both plugins hook in on
			// plugins_loaded at 10, and checkview/ usually loads before
			// contact-form-7/ (not when CF7 is network-activated), so this
			// method can run first and the dequeue above then misses it. It is
			// a footer script, so the footer pass catches it either way (and
			// its google-recaptcha dependency with it).
			add_action(
				'wp_print_footer_scripts',
				function () use ( $cf7_turnstile ) {
					wp_dequeue_script( 'turnstile' );
					wp_dequeue_script( 'wpcf7-recaptcha' );
					if ( $cf7_turnstile ) {
						wp_dequeue_script( 'cloudflare-turnstile' );
					}
				},
				1
			);

			$this->loader->add_action(
				'pre_option_require_name_email',
				'',
				'checkview_whitelist_saas_ip_addresses'
			);
		}
	}
	/**
	 * Resets plugin cache if being updated.
	 *
	 * @param object $upgrader_object Class upgrader.
	 * @param array  $options Options.
	 * @return void
	 */
	public function checkview_track_updates_notification( $upgrader_object, $options ) {
		global $wpdb;

		// If an update has taken place and the updated type is plugins and the plugins element exists.
		if ( 'update' === $options['action'] && 'plugin' === $options['type'] && isset( $options['plugins'] ) ) {
			foreach ( $options['plugins'] as $plugin ) {
				if ( CHECKVIEW_BASE_DIR === $plugin ) {
					checkview_reset_cache( true );
					$cv_used_nonces = $wpdb->prefix . 'cv_used_nonces';

					$charset_collate = $wpdb->get_charset_collate();
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cv_used_nonces ) ) !== $cv_used_nonces ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table.
						$sql = "CREATE TABLE IF NOT EXISTS $cv_used_nonces (
								id BIGINT(20) NOT NULL AUTO_INCREMENT,
								nonce VARCHAR(255) NOT NULL,
								used_at DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
								PRIMARY KEY (id),
								UNIQUE KEY nonce (nonce)
							) $charset_collate;";
						checkview_dbdelta_or_query( $sql );
					}
				}
			}
		}
	}
	/**
	 * Hooks up the actions and filters stored in the loader.
	 *
	 * @since 1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * Gets the plugin name.
	 *
	 * @since 1.0.0
	 *
	 * @return string The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * Gets the loader.
	 *
	 * @since 1.0.0
	 *
	 * @return Checkview_Loader Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Gets the plugin version.
	 *
	 * @since 1.0.0
	 *
	 * @return string The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}
}
