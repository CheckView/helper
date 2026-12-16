<?php
/**
 * Backstop for deleting test form entries.
 *
 * Gravity Forms, Fluent Forms and Ninja Forms tests leave a real entry in the
 * form plugin. The helper deletes it about 15 minutes later through a one-off
 * WP-Cron event (checkview_*_run_deferred_entry_delete() below), so that add-ons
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
 * normal cron event does run, it claims the record itself and applies the
 * same ownership check.
 *
 * Safety rules of the sweep:
 * - The sweep and the cron event delete only an entry that was created no
 *   later than its record. An entry ID that the form plugin handed out again
 *   later (plugin reinstalled, auto-increment reset) is left alone.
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
		$value = time() . '|' . max( 0, (int) $form_id );
		if ( add_option( $name, $value, '', false ) ) {
			return true;
		}
		// A record for this ID already exists: left from an earlier entry with
		// the same ID (form plugin reinstalled, IDs restarted). The ID is this
		// test's now, so refresh the record. Kept stale, its older time would
		// make the new entry look like someone else's.
		return (bool) update_option( $name, $value, false );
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

if ( ! function_exists( 'checkview_gf_delete_test_entry' ) ) {
	/**
	 * Deletes a Gravity Forms test entry. No ownership check: callers check.
	 *
	 * @param int $entry_id GF entry ID.
	 * @return void
	 */
	function checkview_gf_delete_test_entry( $entry_id ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return; // Gravity Forms not active anymore — nothing to delete.
		}
		$result = GFAPI::delete_entry( (int) $entry_id );
		// Log only real failures. Skip 'invalid_entry_id' — that's the expected
		// case when the entry was already cleaned up (admin manual delete, etc.)
		// and would otherwise spam ip-logs (logs file grows unbounded).
		if ( is_wp_error( $result )
			&& 'invalid_entry_id' !== $result->get_error_code()
			&& class_exists( 'Checkview_Admin_Logs' ) ) {
			Checkview_Admin_Logs::add(
				'ip-logs',
				'GF deferred entry delete failed for entry [' . (int) $entry_id . ']: ' . $result->get_error_message()
			);
		}
	}
}

if ( ! function_exists( 'checkview_ff_delete_test_entry' ) ) {
	/**
	 * Deletes a Fluent Forms test submission. No ownership check: callers check.
	 *
	 * @param int $entry_id Fluent Forms submission ID.
	 * @param int $form_id  Fluent Forms form ID.
	 * @return void
	 */
	function checkview_ff_delete_test_entry( $entry_id, $form_id ) {
		if ( ! function_exists( 'wpFluent' ) ) {
			return; // Fluent Forms not active anymore — nothing to delete.
		}
		$entry_id = (int) $entry_id;
		$form_id  = (int) $form_id;

		// Defensive: refuse to run with degenerate IDs. FF auto-increments id from 1
		// and form_id is never zero for real submissions, so a 0/negative pair can
		// only come from coercion of garbage args (string/array/null) and would
		// otherwise execute WHERE id=0 AND form_id=0 — a no-op today, but a footgun
		// if FF ever seeds either column with 0.
		if ( $entry_id <= 0 || $form_id <= 0 ) {
			return;
		}

		wpFluent()->table( 'fluentform_submissions' )
			->where( 'form_id', $form_id )
			->where( 'id', '=', $entry_id )
			->delete();
		wpFluent()->table( 'fluentform_entry_details' )
			->where( 'form_id', $form_id )
			->where( 'submission_id', '=', $entry_id )
			->delete();
	}
}

if ( ! function_exists( 'checkview_nf_delete_test_entry' ) ) {
	/**
	 * Deletes a Ninja Forms test submission (`nf_sub` post). No ownership
	 * check beyond the post type: callers check.
	 *
	 * @param int $entry_id NF submission post ID.
	 * @return void
	 */
	function checkview_nf_delete_test_entry( $entry_id ) {
		$entry_id = (int) $entry_id;
		if ( $entry_id <= 0 ) {
			return;
		}
		// Post-type confinement: refuse to delete anything that isn't an NF
		// submission. wp_delete_post() is type-agnostic, so without this
		// guard a stale/poisoned cron event with an arbitrary post ID could
		// force-delete unrelated content (pages, products, attachments).
		if ( 'nf_sub' !== get_post_type( $entry_id ) ) {
			return;
		}
		wp_delete_post( $entry_id, true );
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_delete' ) ) {
	/**
	 * Deletes one test entry of any of the three plugins.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms only).
	 * @return void
	 */
	function checkview_entry_cleanup_delete( $type, $entry_id, $form_id = 0 ) {
		switch ( $type ) {
			case 'gf':
				checkview_gf_delete_test_entry( $entry_id );
				break;
			case 'ff':
				checkview_ff_delete_test_entry( $entry_id, $form_id );
				break;
			case 'nf':
				checkview_nf_delete_test_entry( $entry_id );
				break;
		}
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_is_own_entry' ) ) {
	/**
	 * Whether the entry exists and was created no later than its record.
	 *
	 * A later entry with the same ID belongs to someone else (the form plugin
	 * handed the ID out again). One minute of slack covers the record being
	 * written just after the entry, in the same request.
	 *
	 * @param string $type      gf, ff or nf.
	 * @param int    $entry_id  Entry ID in the form plugin.
	 * @param int    $form_id   Form ID (Fluent Forms only).
	 * @param int    $queued_at When the record was written.
	 * @return bool
	 */
	function checkview_entry_cleanup_is_own_entry( $type, $entry_id, $form_id, $queued_at ) {
		$created = checkview_entry_cleanup_created_gmt( $type, $entry_id, $form_id );
		return 0 !== $created && $created <= (int) $queued_at + MINUTE_IN_SECONDS;
	}
}

if ( ! function_exists( 'checkview_entry_cleanup_cron_may_delete' ) ) {
	/**
	 * Gate for the deferred-delete cron event: claims the entry's record and
	 * answers whether the event may delete the entry.
	 *
	 * - With a record: the event deletes only the test's own entry, and only if
	 *   it wins the claim (a sweep may have taken it). While the form plugin is
	 *   inactive the record is kept, so a later sweep can still delete it.
	 * - Without a record (already handled, or scheduled before this release):
	 *   Gravity Forms and Fluent Forms do nothing, because their IDs can be
	 *   handed out again after a reinstall. Ninja Forms IDs are post IDs, which
	 *   WordPress never reuses, so the event deletes as it always did.
	 *
	 * @param string $type     gf, ff or nf.
	 * @param int    $entry_id Entry ID in the form plugin.
	 * @param int    $form_id  Form ID (Fluent Forms only).
	 * @return bool
	 */
	function checkview_entry_cleanup_cron_may_delete( $type, $entry_id, $form_id = 0 ) {
		$name = checkview_entry_cleanup_option_name( $type, $entry_id );
		if ( '' === $name ) {
			return false;
		}
		$value = get_option( $name, false );
		if ( false === $value ) {
			return 'nf' === $type;
		}
		if ( ! checkview_entry_cleanup_plugin_ready( $type ) ) {
			return false;
		}
		if ( ! delete_option( $name ) ) {
			return false;
		}
		$queued_at = (int) explode( '|', (string) $value )[0];
		return $queued_at > 0 && checkview_entry_cleanup_is_own_entry( $type, $entry_id, $form_id, $queued_at );
	}
}

if ( ! function_exists( 'checkview_gf_run_deferred_entry_delete' ) ) {
	/**
	 * Cron handler: deletes a GF entry deferred from form submission.
	 *
	 * The deletion is deferred so GF async feed processing (GF_Background_Process)
	 * has time to load the entry and fire third-party integrations. Without this
	 * delay, GF_Feed_Processor::task() aborts with "entry not found".
	 *
	 * @param int $entry_id GF entry ID.
	 * @return void
	 */
	function checkview_gf_run_deferred_entry_delete( $entry_id ) {
		if ( checkview_entry_cleanup_cron_may_delete( 'gf', $entry_id ) ) {
			checkview_gf_delete_test_entry( $entry_id );
		}
	}
	add_action( 'checkview_gf_deferred_entry_delete', 'checkview_gf_run_deferred_entry_delete' );
}

if ( ! function_exists( 'checkview_ff_run_deferred_entry_delete' ) ) {
	/**
	 * Cron handler: deletes a Fluent Forms entry deferred from form submission.
	 *
	 * The deletion is deferred so Fluent Forms Pro async feed processing
	 * (Mailchimp, Webhooks, Slack, Zapier, HubSpot, Pipedrive, etc.) has time to
	 * load the submission row and fire third-party integrations.
	 *
	 * @param int $entry_id Fluent Forms submission ID.
	 * @param int $form_id  Fluent Forms form ID.
	 * @return void
	 */
	function checkview_ff_run_deferred_entry_delete( $entry_id = 0, $form_id = 0 ) {
		if ( checkview_entry_cleanup_cron_may_delete( 'ff', $entry_id, $form_id ) ) {
			checkview_ff_delete_test_entry( $entry_id, $form_id );
		}
	}
	add_action( 'checkview_ff_deferred_entry_delete', 'checkview_ff_run_deferred_entry_delete', 10, 2 );
}

if ( ! function_exists( 'checkview_nf_run_deferred_entry_delete' ) ) {
	/**
	 * Cron handler: deletes a Ninja Forms submission deferred from form
	 * submission. NF stores submissions as a custom post type (`nf_sub`).
	 *
	 * Deferring matches the FF/GF pattern so any NF add-on that queues async
	 * work keyed on the `nf_sub` post ID has time to run before the post is gone.
	 *
	 * @param int $entry_id NF submission post ID.
	 * @return void
	 */
	function checkview_nf_run_deferred_entry_delete( $entry_id = 0 ) {
		if ( checkview_entry_cleanup_cron_may_delete( 'nf', $entry_id ) ) {
			checkview_nf_delete_test_entry( $entry_id );
		}
	}
	add_action( 'checkview_nf_deferred_entry_delete', 'checkview_nf_run_deferred_entry_delete' );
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

		// Leave out the records of an inactive form plugin: they wait, and must
		// not fill the LIMIT window ahead of records that can be handled now.
		// NOT LIKE '' excludes nothing.
		$skip_gf = checkview_entry_cleanup_plugin_ready( 'gf' ) ? '' : $wpdb->esc_like( CHECKVIEW_ENTRY_CLEANUP_PREFIX . 'gf_' ) . '%';
		$skip_ff = checkview_entry_cleanup_plugin_ready( 'ff' ) ? '' : $wpdb->esc_like( CHECKVIEW_ENTRY_CLEANUP_PREFIX . 'ff_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads this helper's own records by prefix; there is no API for a prefix lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_id ASC LIMIT %d',
				$wpdb->options,
				$wpdb->esc_like( CHECKVIEW_ENTRY_CLEANUP_PREFIX ) . '%',
				$skip_gf,
				$skip_ff,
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

			if ( checkview_entry_cleanup_is_own_entry( $type, $entry_id, $form_id, $queued_at ) ) {
				checkview_entry_cleanup_delete( $type, $entry_id, $form_id );
				++$deleted;
			} else {
				++$skipped; // Already gone, or the ID now belongs to someone else.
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
