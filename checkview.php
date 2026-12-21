<?php
/**
 * CheckView plugin
 *
 * @link https://checkview.io
 *
 * @since 1.0.0
 * @package CheckView
 *
 * @wordpress-plugin
 * Plugin Name:       CheckView
 * Plugin URI:        https://checkview.io
 * Description:       CheckView is the #1 fully automated solution to test your WordPress forms and detect form problems fast.  Automatically test your WordPress forms to ensure you never miss a lead again.
 * Version:           2.6.12
 * Author:            CheckView
 * Author URI:        https://checkview.io/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Requires PHP:      8.0
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Current plugin version.
 *
 * Start at version 1.0.0 and use SemVer. Rename this for your plugin and
 * update it as you release new versions.
 *
 * @link https://semver.org
 */
define( 'CHECKVIEW_VERSION', '2.6.12' );

if ( ! defined( 'CHECKVIEW_BASE_DIR' ) ) {
	define( 'CHECKVIEW_BASE_DIR', plugin_basename( __FILE__ ) );
}

if ( ! defined( 'CHECKVIEW_PLUGIN_DIR' ) ) {
	define( 'CHECKVIEW_PLUGIN_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) );
}

if ( ! defined( 'CHECKVIEW_INC_DIR' ) ) {
	define( 'CHECKVIEW_INC_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) . 'includes/' );
}

if ( ! defined( 'CHECKVIEW_PUBLIC_DIR' ) ) {
	define( 'CHECKVIEW_PUBLIC_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) . 'public/' );
}

if ( ! defined( 'CHECKVIEW_ADMIN_DIR' ) ) {
	define( 'CHECKVIEW_ADMIN_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) . 'admin/' );
}

if ( ! defined( 'CHECKVIEW_ADMIN_ASSETS' ) ) {
	define( 'CHECKVIEW_ADMIN_ASSETS', trailingslashit( plugin_dir_url( __FILE__ ) ) . 'admin/assets/' );
}

if ( ! defined( 'CHECKVIEW_PUBLIC_ASSETS' ) ) {
	define( 'CHECKVIEW_PUBLIC_ASSETS', trailingslashit( plugin_dir_url( __FILE__ ) ) . 'public/assets/' );
}

if ( ! defined( 'CHECKVIEW_EMAIL' ) ) {
	define( 'CHECKVIEW_EMAIL', 'verify@test-mail.checkview.io' );
}

if ( ! defined( 'CHECKVIEW_URI' ) ) {
	define( 'CHECKVIEW_URI', trailingslashit( plugin_dir_url( __FILE__ ) ) );
}

/**
 * Invalidate OPcache recursively.
 *
 * @since 2.3.0
 *
 * @param string $reason Cache invalidation reasoning.
 *
 * @return void
 */
function checkview_invalidate_opcache( $reason = '' ) {
	if ( ! function_exists( 'opcache_invalidate' ) ) {
		return;
	}

	$reason = $reason ? $reason : 'unspecified';
	// Raw, as PHP compares it: WordPress slashes $_SERVER only after plugins_loaded, so
	// unslashing here would change a Windows path at one call site and not the other.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with an INI value, never stored or output.
	$script = isset( $_SERVER['SCRIPT_FILENAME'] ) ? (string) $_SERVER['SCRIPT_FILENAME'] : '';
	if ( 'cli' === PHP_SAPI && '' !== $script ) {
		// Under the CLI, PHP compares the script's real path, not the path as invoked.
		$real   = realpath( $script );
		$script = false !== $real ? $real : $script;
	}
	if ( ! checkview_opcache_api_allowed( (string) ini_get( 'opcache.restrict_api' ), $script ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Desired production debug logging.
		error_log( sprintf( '[CheckView] OPcache not invalidated: the host restricts the OPcache API (opcache.restrict_api) for this request (reason: %s)', $reason ) );
		return;
	}

	$dir   = plugin_dir_path( __FILE__ );
	$files = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
	);
	$count = 0;

	foreach ( $files as $file ) {
		if ( 'php' === $file->getExtension() ) {
			opcache_invalidate( $file->getRealPath(), true );
			++$count;
		}
	}

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Desired production debug logging.
	error_log( sprintf( '[CheckView] OPcache invalidated %d PHP files in %s (reason: %s)', $count, $dir, $reason ) );
}

/**
 * Whether this request may call the OPcache API.
 *
 * With opcache.restrict_api set, PHP allows the API only to requests whose
 * script path starts with that value (a plain byte prefix, not a directory
 * boundary), and answers every other call with a warning (one per file
 * invalidated). This applies the same test first.
 *
 * @since 2.6.4
 *
 * @param string $restrict_api The opcache.restrict_api setting ('' when unset).
 * @param string $script       The requested script's path as PHP sees it: the raw
 *                             SCRIPT_FILENAME, or its real path under the CLI.
 *
 * @return bool
 */
function checkview_opcache_api_allowed( $restrict_api, $script ) {
	if ( '' === $restrict_api ) {
		return true;
	}

	return '' !== $script && 0 === strpos( $script, $restrict_api );
}

/**
 * Handles CheckView activation.
 */
function checkview_activate() {
	// checkview-functions.php is normally loaded on plugins_loaded, which
	// hasn't fired yet during activation. Pull it in so the activator can
	// call checkview_dbdelta_or_query().
	require_once plugin_dir_path( __FILE__ ) . 'includes/checkview-functions.php';
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-checkview-activator.php';
	Checkview_Activator::activate();
	checkview_invalidate_opcache( 'plugin activation' );
}
register_activation_hook( __FILE__, 'checkview_activate' );

/**
 * Handles CheckView deactivation.
 */
function checkview_deactivate() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-checkview-deactivator.php';
	Checkview_Deactivator::deactivate();
}
register_deactivation_hook( __FILE__, 'checkview_deactivate' );

if ( ! function_exists( 'is_plugin_active' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

// Load CheckView Helper Plugins.
require plugin_dir_path( __FILE__ ) . 'includes/checkview-helper-functions.php';

// Load CheckView class.
require plugin_dir_path( __FILE__ ) . 'includes/class-checkview.php';

/**
 * Seed the suppression kill-switch option with autoload=yes.
 *
 * H8 incident-response escape hatch: ops can flip
 * `cv_suppression_kill_switch` to `'true'` via WP-CLI to bypass all
 * webhook/action suppression on a customer site, even on stamped test
 * orders. The option is read on every webhook delivery
 * (`checkview_is_suppressible_test_order`), so we want it autoloaded for cache-hit
 * reads instead of a DB query per webhook.
 *
 * Registers on `init` (priority 1) instead of `register_activation_hook`
 * because activation hooks only fire on (re)activation — existing customer
 * sites that auto-update would never run the seed. Init-hook seeding
 * self-heals on first request after deploy. Cost: one cached `get_option`
 * per request until seeded once, then no-ops cheaply forever.
 */
function checkview_seed_kill_switch() {
	if ( false === get_option( 'cv_suppression_kill_switch' ) ) {
		add_option( 'cv_suppression_kill_switch', 'false', '', 'yes' );
	}
}
add_action( 'init', 'checkview_seed_kill_switch', 1 );

/**
 * Initiates the main CheckView class.
 *
 * @since 1.0.0
 */
function checkview_run() {
	$plugin = CheckView::get_instance();
	$plugin->run();
}
add_action( 'plugins_loaded', 'checkview_run', 10 );

/**
 * Invalidate OPcache when the plugin version changes.
 *
 * Catches auto-updates and manual file uploads where
 * `register_activation_hook` does not fire.
 *
 * @since 2.3.0
 */
function checkview_maybe_invalidate_opcache() {
	$stored = get_option( 'checkview_version' );
	if ( CHECKVIEW_VERSION !== $stored ) {
		checkview_invalidate_opcache( sprintf( 'version change %s -> %s', $stored ? $stored : 'none', CHECKVIEW_VERSION ) );
		update_option( 'checkview_version', CHECKVIEW_VERSION );
	}
}
add_action( 'plugins_loaded', 'checkview_maybe_invalidate_opcache', 1 );

/**
 * Moves the helper's logs out of their old, guessable folder.
 *
 * One attempt per plugin version, the same way the OPcache invalidation
 * above catches auto-updates that never fire register_activation_hook.
 * Keyed on its own option because that hook has already brought
 * checkview_version up to date by the time this runs. Hooked on init rather
 * than plugins_loaded so a theme's checkview_get_logs_folder filter is
 * already registered.
 *
 * Stamped whether or not the attempt succeeded: this runs on every request,
 * so a folder that cannot be moved must not be retried, and reported, per
 * page view. The daily logs cron retries instead, which also covers a
 * rollback to an older version and back to this one.
 *
 * @since 2.4.1
 *
 * @return void
 */
function checkview_maybe_bootstrap_logs_folder() {
	if ( get_option( 'checkview_logs_folder_version' ) === CHECKVIEW_VERSION ) {
		return;
	}

	if ( ! class_exists( 'Checkview_Admin_Logs' ) ) {
		require_once CHECKVIEW_ADMIN_DIR . 'class-checkview-admin-logs.php';
	}

	Checkview_Admin_Logs::bootstrap_folder();

	update_option( 'checkview_logs_folder_version', CHECKVIEW_VERSION, true );
}
add_action( 'init', 'checkview_maybe_bootstrap_logs_folder', 1 );

/**
 * Removes the per-IP options an older helper left behind.
 *
 * Until 2.6.0 every test request stored an autoloaded option named after
 * the runner's IP with the value `checkview-saas`, read only by the hCaptcha
 * filter, and a failed test left it in place for good. Nothing reads it any
 * more. Keyed on its own flag rather than CHECKVIEW_VERSION because
 * development builds do not bump the version, and hooked on init like the
 * logs folder move so a dev build can verify it before a release. Stamped
 * only when the delete ran, so a database error retries on the next request.
 *
 * @since 2.6.0
 *
 * @return void
 */
function checkview_maybe_purge_saas_ip_options() {
	if ( get_option( 'checkview_saas_ip_options_purged' ) ) {
		return;
	}

	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of rows no options API call covers.
	$deleted = $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_value = 'checkview-saas'" );

	if ( false === $deleted ) {
		return;
	}

	if ( $deleted > 0 ) {
		wp_cache_delete( 'alloptions', 'options' );
	}

	update_option( 'checkview_saas_ip_options_purged', 1, true );
}
add_action( 'init', 'checkview_maybe_purge_saas_ip_options', 1 );

/**
 * Declares compatibility with WooCommerce high-performance order storage.
 *
 * @link https://woocommerce.com/document/high-performance-order-storage/
 */
function checkview_declare_hpos_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'checkview_declare_hpos_compat' );
