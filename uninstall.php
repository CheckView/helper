<?php
/**
 * CheckView uninstallation
 *
 * @since 1.0.0
 *
 * @package Checkview
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Check if the current user has the necessary capability.
if ( ! current_user_can( 'manage_options' ) ) {
	die( esc_html__( 'You are not allowed to uninstall this plugin.', 'checkview' ) );
}

global $wpdb;
$checkview_options    = get_option( 'checkview_advance_options', array() );
$checkview_delete_all = ! empty( $checkview_options['checkview_delete_data'] ) ? $checkview_options['checkview_delete_data'] : '';

if ( $checkview_delete_all ) {
	delete_option( 'checkview_advance_options' );
	delete_option( 'checkview_log_options' );
	delete_option( 'checkview_logs_dir_key' ); // Written by 2.4.1 pre-release builds only.
	delete_option( 'checkview_logs_folder_version' );
	delete_option( 'checkview_test_product_published_at' );
	delete_option( 'checkview_test_product_draft_done' );
	delete_option( 'checkview_test_product_creating' );
	delete_option( 'checkview_saas_pk_last_good' );
	delete_option( 'checkview_saas_ip_address_last_good' );
	delete_option( 'checkview_fetch_lock_pk' );
	delete_option( 'checkview_fetch_lock_ip_address' );
	delete_option( 'checkview_saas_ip_address_seeded' );
	delete_option( 'checkview_saas_pk_seeded' );
	delete_site_option( 'checkview_admin_menu_title' );

	wp_clear_scheduled_hook( 'checkview_test_users_cleanup_cron' );
	wp_clear_scheduled_hook( 'checkview_saas_ip_refresh_cron' );
	// These events carry arguments, which wp_clear_scheduled_hook() would need.
	wp_unschedule_hook( 'checkview_gf_deferred_entry_delete' );
	wp_unschedule_hook( 'checkview_ff_deferred_entry_delete' );
	wp_unschedule_hook( 'checkview_nf_deferred_entry_delete' );
	foreach ( array( '_checkview_test_user', 'checkview_test_user_skipped', 'checkview_test_user_attempts' ) as $checkview_user_meta_key ) {
		delete_metadata( 'user', 0, $checkview_user_meta_key, '', true );
	}

	$checkview_tables = array( 'cv_entry', 'cv_entry_meta', 'cv_session', 'cv_used_nonces' );
	foreach ( $checkview_tables as $checkview_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $checkview_table ) );
	}

	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			'%' . $wpdb->esc_like( 'CF_TEST_' ) . '%'
		)
	);

	// Pending test-entry deletions (includes/checkview-entry-cleanup.php).
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'checkview_entry_cleanup_' ) . '%'
		)
	);
}
