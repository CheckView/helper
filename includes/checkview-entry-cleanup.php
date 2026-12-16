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
 *   site 542 test entries piled up over five months this way.
 * - WP-Cron keeps every event in one option. Two requests that schedule at the
 *   same moment (tests often run in parallel) can each write their own copy of
 *   that option, so one event may be lost.
 *
 * This file adds a second record of each pending deletion: one option per
 * entry. add_option() is a single INSERT, so concurrent tests cannot overwrite
 * each other's records. A sweep deletes the entry behind each record once it
 * is older than the deferral window. It runs after each test submission, which
 * needs no cron at all, and on the helper's daily cleanup event. When the
 * normal cron event does run, it removes the record itself.
 *
 * Safety rules of the sweep:
 * - It deletes only an entry that was created no later than its record. An
 *   entry ID that the form plugin handed out again later (plugin reinstalled,
 *   auto-increment reset) is left alone.
 * - It does not consume a record while the form plugin is inactive, so the
 *   entry is still deleted once the plugin is back.
 * - Records older than 30 days are dropped without deleting anything.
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

if ( ! function_exists( 'checkview_entry_cleanup_max_age' ) ) {
	/**
	 * Seconds after which a record is dropped without deleting anything.
	 *
	 * @return int
	 */
	function checkview_entry_cleanup_max_age() {
		return 30 * DAY_IN_SECONDS;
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

if ( ! function_exists( 'checkview_entry_cleanup_plugin_ready' ) ) {
	/**
	 * Whether the form plugin behind a record is active, so its entry can be
	 * checked and deleted now.
	 *
	 * Ninja Forms entries are posts, which WordPress can read and delete with
	 * the plugin inactive.
	 *
	 * @param string $type gf, ff or nf.
	 * @return bool
	 */
	function checkview_entry_cleanup_plugin_ready( $type ) {
		switch ( $type ) {
			case 'gf':
				return class_exists( 'GFAPI' );
			case 'ff':
				return function_exists( 'wpFluent' );
			case 'nf':
				return true;
		}
		return false;
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_created_gmt' ) ) {
	/**
	 * Unix time the entry was created, or 0 when it no longer exists.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms only).
	 * @return int
	 */
	function checkview_entry_cleanup_created_gmt( $type, $entry_id, $form_id = 0 ) {
		$created = '';
		switch ( $type ) {
			case 'gf':
				// GF stores date_created in UTC.
				$entry   = GFAPI::get_entry( (int) $entry_id );
				$created = ( is_array( $entry ) && ! empty( $entry['date_created'] ) ) ? $entry['date_created'] : '';
				break;
			case 'ff':
				// FF stores created_at in the site's time zone.
				$row     = wpFluent()->table( 'fluentform_submissions' )
					->where( 'form_id', (int) $form_id )
					->where( 'id', '=', (int) $entry_id )
					->first();
				$local   = ( $row && ! empty( $row->created_at ) ) ? $row->created_at : '';
				$created = '' !== $local ? get_gmt_from_date( $local ) : '';
				break;
			case 'nf':
				$post    = get_post( (int) $entry_id );
				$created = ( $post && 'nf_sub' === $post->post_type ) ? $post->post_date_gmt : '';
				break;
		}
		if ( '' === $created || 0 === strpos( $created, '0000-00-00' ) ) {
			return 0;
		}
		$time = strtotime( $created . ' UTC' );
		return false === $time ? 0 : (int) $time;
	}
}

if ( ! function_exists( 'checkview_run_entry_cleanup' ) ) {
	/**
	 * Deletes one test entry through the plugin's own deferred-delete handler.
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
		$args = checkview_entry_cleanup_handler_args( $type, $entry_id, $form_id );
		if ( null === $args ) {
			return;
		}
		$handler = 'checkview_' . $type . '_run_deferred_entry_delete';
		if ( function_exists( $handler ) ) {
			call_user_func_array( $handler, $args );
		}
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_handler_args' ) ) {
	/**
	 * Arguments of the deferred-delete handler and cron event, exactly as the
	 * form helpers schedule them.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms only).
	 * @return array|null
	 */
	function checkview_entry_cleanup_handler_args( $type, $entry_id, $form_id = 0 ) {
		switch ( $type ) {
			case 'gf':
			case 'nf':
				return array( (int) $entry_id );
			case 'ff':
				return array( (int) $entry_id, (int) $form_id );
		}
		return null;
	}
}

if ( ! function_exists( 'checkview_sweep_entry_cleanups' ) ) {
	/**
	 * Deletes test entries whose deletion is overdue.
	 *
	 * @param int  $limit           Most records to look at in one call (oldest first).
	 * @param bool $unschedule_cron Also remove the stale cron event of each
	 *                              handled entry. Off during tests: every
	 *                              removal rewrites the whole cron option, which
	 *                              is the write that can lose other events.
	 * @return int Number of entries deleted.
	 */
	function checkview_sweep_entry_cleanups( $limit = 10, $unschedule_cron = false ) {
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

		$now     = time();
		$cutoff  = $now - checkview_entry_cleanup_delay();
		$expired = $now - checkview_entry_cleanup_max_age();
		$deleted = 0;
		$skipped = 0;
		$pattern = '/^' . preg_quote( CHECKVIEW_ENTRY_CLEANUP_PREFIX, '/' ) . '(gf|ff|nf)_([1-9][0-9]*)$/';

		foreach ( $rows as $row ) {
			$name = (string) $row->option_name;

			// Under our prefix but not written by this code: drop it, so such
			// rows cannot fill the LIMIT window for good.
			if ( ! preg_match( $pattern, $name, $m ) ) {
				delete_option( $name );
				continue;
			}
			$type      = $m[1];
			$entry_id  = (int) $m[2];
			$parts     = explode( '|', (string) $row->option_value );
			$queued_at = (int) $parts[0];
			$form_id   = isset( $parts[1] ) ? (int) $parts[1] : 0;

			if ( $queued_at <= 0 || $queued_at < $expired ) {
				delete_option( $name ); // Unreadable or too old to trust: forget, delete nothing.
				continue;
			}
			if ( $queued_at > $cutoff ) {
				continue; // Not due yet: the normal cron event still has time.
			}
			if ( ! checkview_entry_cleanup_plugin_ready( $type ) ) {
				continue; // Keep the record until the form plugin is active again.
			}

			// Claim the record by deleting it. Only the request whose delete
			// succeeds goes on, so tests sweeping at the same moment do not
			// repeat each other's work. Deleting first also means an entry whose
			// delete dies is not retried on every later test.
			if ( ! delete_option( $name ) ) {
				continue;
			}

			// The entry must exist and be no newer than its record. A later
			// entry with the same ID belongs to someone else. One minute of
			// slack covers the record being written just after the entry.
			$created = checkview_entry_cleanup_created_gmt( $type, $entry_id, $form_id );
			if ( 0 === $created || $created > $queued_at + MINUTE_IN_SECONDS ) {
				++$skipped;
			} else {
				checkview_run_entry_cleanup( $type, $entry_id, $form_id );
				++$deleted;
			}

			if ( $unschedule_cron ) {
				$hook      = checkview_entry_cleanup_types()[ $type ];
				$args      = checkview_entry_cleanup_handler_args( $type, $entry_id, $form_id );
				$timestamp = wp_next_scheduled( $hook, $args );
				if ( $timestamp ) {
					wp_unschedule_event( $timestamp, $hook, $args );
				}
			}
		}

		if ( ( $deleted > 0 || $skipped > 0 ) && class_exists( 'Checkview_Admin_Logs' ) ) {
			Checkview_Admin_Logs::add( 'ip-logs', 'Overdue test entries: deleted ' . $deleted . ', skipped ' . $skipped . ' (already gone or ID reused).' );
		}

		return $deleted;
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
		checkview_sweep_entry_cleanups( 200, true );
	}
	add_action( 'checkview_test_users_cleanup_cron', 'checkview_sweep_entry_cleanups_daily' );
}
