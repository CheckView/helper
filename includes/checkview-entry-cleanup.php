<?php
/**
 * Backstop for deleting test form entries.
 *
 * Gravity Forms, Fluent Forms and Ninja Forms tests leave a real entry in the
 * form plugin. The helper deletes it about 15 minutes later through a one-off
 * WP-Cron event (see checkview_*_run_deferred_entry_delete()), so that add-ons
 * which process entries in the background can still read it.
 *
 * That event can be lost:
 * - When WP-Cron does not run on the site, nothing is ever deleted. On one
 *   site 541 test entries piled up over five months this way.
 * - WP-Cron keeps every event in one option. Two requests that schedule at the
 *   same moment (tests often run in parallel) can each write their own copy of
 *   that option, so one event is lost. Test entries then stay behind now and
 *   then, even on sites where cron works.
 *
 * This file adds a second record of each pending deletion: one option per
 * entry. add_option() is a single INSERT, so concurrent tests cannot overwrite
 * each other's records. A sweep deletes every entry whose record is older than
 * the deferral window. It runs during each test submission, which needs no
 * cron at all, and on the helper's daily cleanup event. When the normal cron
 * event does run, it removes the record itself.
 *
 * @package Checkview
 * @subpackage Checkview/includes
 */

if ( ! defined( 'CHECKVIEW_ENTRY_CLEANUP_PREFIX' ) ) {
	define( 'CHECKVIEW_ENTRY_CLEANUP_PREFIX', 'checkview_entry_cleanup_' );
}

if ( ! function_exists( 'checkview_entry_cleanup_types' ) ) {
	/**
	 * Form plugins whose test entries are deleted later, with the cron hook that
	 * normally does it.
	 *
	 * @return array<string,string> Short type => deferred-delete cron hook.
	 */
	function checkview_entry_cleanup_types() {
		return array(
			'gf' => 'checkview_gf_deferred_entry_delete',
			'ff' => 'checkview_ff_deferred_entry_delete',
			'nf' => 'checkview_nf_deferred_entry_delete',
		);
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_delay' ) ) {
	/**
	 * Seconds a pending deletion waits before the sweep handles it.
	 *
	 * Longer than the 15-minute deferral, so the normal cron event gets the
	 * first chance and background add-ons keep the time the deferral gives them.
	 *
	 * @return int
	 */
	function checkview_entry_cleanup_delay() {
		return 20 * MINUTE_IN_SECONDS;
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_option_name' ) ) {
	/**
	 * Option name for one pending deletion, or '' for an unknown type or ID.
	 *
	 * Entry IDs are unique within each plugin (GF entries, FF submissions and
	 * NF `nf_sub` posts all use one auto-increment), so type + entry ID is
	 * enough. Fluent Forms also needs the form ID to delete, which is stored
	 * in the value.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @return string
	 */
	function checkview_entry_cleanup_option_name( $type, $entry_id ) {
		$entry_id = (int) $entry_id;
		if ( $entry_id <= 0 || ! isset( checkview_entry_cleanup_types()[ $type ] ) ) {
			return '';
		}
		return CHECKVIEW_ENTRY_CLEANUP_PREFIX . $type . '_' . $entry_id;
	}
}

if ( ! function_exists( 'checkview_queue_entry_cleanup' ) ) {
	/**
	 * Records a test entry that must be deleted later.
	 *
	 * Call it next to the wp_schedule_single_event() of the deferred delete.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms needs it to delete).
	 * @return bool True when the record was added.
	 */
	function checkview_queue_entry_cleanup( $type, $entry_id, $form_id = 0 ) {
		$name = checkview_entry_cleanup_option_name( $type, $entry_id );
		if ( '' === $name ) {
			return false;
		}
		// Value: queued time and form ID. Not autoloaded: only the sweep reads it.
		return (bool) add_option( $name, time() . '|' . max( 0, (int) $form_id ), '', false );
	}
}

if ( ! function_exists( 'checkview_forget_entry_cleanup' ) ) {
	/**
	 * Removes the record of a pending deletion once the entry is handled.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @return void
	 */
	function checkview_forget_entry_cleanup( $type, $entry_id ) {
		$name = checkview_entry_cleanup_option_name( $type, $entry_id );
		if ( '' !== $name ) {
			delete_option( $name );
		}
	}
}

if ( ! function_exists( 'checkview_run_entry_cleanup' ) ) {
	/**
	 * Deletes one test entry through the plugin's own deferred-delete handler,
	 * then drops any cron event still waiting for it.
	 *
	 * The handlers keep their checks: each does nothing when its form plugin is
	 * gone, and the Ninja Forms one deletes only `nf_sub` posts.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms only).
	 * @return void
	 */
	function checkview_run_entry_cleanup( $type, $entry_id, $form_id = 0 ) {
		$entry_id = (int) $entry_id;
		$form_id  = (int) $form_id;

		switch ( $type ) {
			case 'gf':
				$args    = array( $entry_id );
				$handler = 'checkview_gf_run_deferred_entry_delete';
				break;
			case 'ff':
				$args    = array( $entry_id, $form_id );
				$handler = 'checkview_ff_run_deferred_entry_delete';
				break;
			case 'nf':
				$args    = array( $entry_id );
				$handler = 'checkview_nf_run_deferred_entry_delete';
				break;
			default:
				return;
		}

		if ( function_exists( $handler ) ) {
			call_user_func_array( $handler, $args );
		}

		// The cron event would now delete nothing. Remove it so a site whose
		// cron never runs does not collect one stale event per test.
		$hook      = checkview_entry_cleanup_types()[ $type ];
		$timestamp = wp_next_scheduled( $hook, $args );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook, $args );
		}
	}
}

if ( ! function_exists( 'checkview_sweep_entry_cleanups' ) ) {
	/**
	 * Deletes test entries whose deletion is overdue.
	 *
	 * @param int $limit Most records to look at in one call (oldest first).
	 * @return int Number of entries handled.
	 */
	function checkview_sweep_entry_cleanups( $limit = 20 ) {
		global $wpdb;

		$limit = max( 1, (int) $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads this helper's own records by prefix; there is no API for a prefix lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d',
				$wpdb->options,
				$wpdb->esc_like( CHECKVIEW_ENTRY_CLEANUP_PREFIX ) . '%',
				$limit
			)
		);
		if ( empty( $rows ) ) {
			return 0;
		}

		$cutoff  = time() - checkview_entry_cleanup_delay();
		$handled = 0;
		$pattern = '/^' . preg_quote( CHECKVIEW_ENTRY_CLEANUP_PREFIX, '/' ) . '(gf|ff|nf)_([1-9][0-9]*)$/';

		foreach ( $rows as $row ) {
			if ( ! preg_match( $pattern, (string) $row->option_name, $m ) ) {
				continue;
			}
			$parts     = explode( '|', (string) $row->option_value );
			$queued_at = (int) $parts[0];
			$form_id   = isset( $parts[1] ) ? (int) $parts[1] : 0;
			if ( $queued_at > $cutoff ) {
				continue; // Not due yet: the normal cron event still has time.
			}

			// Claim the record by deleting it. Only the request whose delete
			// succeeds goes on, so tests sweeping at the same moment do not
			// repeat each other's work. Deleting first also means an entry whose
			// delete dies is not retried on every later test.
			if ( ! delete_option( $row->option_name ) ) {
				continue;
			}
			checkview_run_entry_cleanup( $m[1], (int) $m[2], $form_id );
			++$handled;
		}

		if ( $handled > 0 && class_exists( 'Checkview_Admin_Logs' ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'Deleted ' . $handled . ' overdue test entr' . ( 1 === $handled ? 'y' : 'ies' ) . ' that WP-Cron had not removed.' );
		}

		return $handled;
	}
}

if ( ! function_exists( 'checkview_sweep_entry_cleanups_daily' ) ) {
	/**
	 * Daily sweep, on the helper's existing daily cleanup event.
	 *
	 * Takes no parameters: do_action() passes an empty string to callbacks of an
	 * event without arguments, which would otherwise land in $limit.
	 *
	 * @return void
	 */
	function checkview_sweep_entry_cleanups_daily() {
		checkview_sweep_entry_cleanups( 200 );
	}
	add_action( 'checkview_test_users_cleanup_cron', 'checkview_sweep_entry_cleanups_daily' );
}
