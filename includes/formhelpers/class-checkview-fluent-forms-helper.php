<?php
/**
 * Checkview_Fluent_Forms_Helper class
 *
 * @since 1.0.0
 *
 * @package Checkview
 * @subpackage Checkview/includes/formhelpers
 */

if ( ! defined( 'WPINC' ) ) {
	die( 'Direct access not Allowed.' );
}

if ( ! class_exists( 'Checkview_Fluent_Forms_Helper' ) ) {
	/**
	 * Adds support for Fluent Forms.
	 *
	 * During CheckView tests, modifies Fluent Forms hooks, overwrites the
	 * recipient email address, and handles test cleanup.
	 *
	 * @package Checkview
	 * @subpackage Checkview/includes/formhelpers
	 * @author Check View <support@checkview.io>
	 */
	class Checkview_Fluent_Forms_Helper {
		/**
		 * Loader.
		 *
		 * @since 1.0.0
		 * @access protected
		 *
		 * @var Checkview_Loader $loader Maintains and registers all hooks for the plugin.
		 */
		public $loader;

		/**
		 * Checkable inputs counter.
		 *
		 * @var int $counter Number of checkable inputs iterated over during rendering.
		 */
		private static $counter = 0;

		/**
		 * Constructor.
		 *
		 * Initiates loader property, adds hooks.
		 */
		public function __construct() {
			$this->loader = new Checkview_Loader();

			$cv_test_id = checkview_get_test_id();

			// Change Email address to our test email.
			if ( defined( 'CHECKVIEW_TEST_EMAIL' ) && ( ! $cv_test_id || 'true' !== get_option( 'disable_email_receipt_' . $cv_test_id, false ) ) ) {
				add_filter(
					'fluentform/email_to',
					array( $this, 'checkview_remove_receipt' ),
					99,
					4,
				);
			}

			// Registered in BOTH disable_email_receipt branches (but still only
			// inside a test session): `checkview_remove_email_header` is the only
			// place Reply-To injection happens for Fluent, and append-mode needs
			// it even when `disable_email_receipt` is set. Gating registration on
			// the disable flag silently dropped the MTA-variance defense for that
			// combination. The callback is branch-aware and leaves headers
			// untouched in the disable path.
			if ( defined( 'CHECKVIEW_TEST_EMAIL' ) ) {
				add_filter(
					'fluentform/email_template_header',
					array( $this, 'checkview_remove_email_header' ),
					99,
					2,
				);
			}

			// Disable email recipients.
			if ( defined( 'CHECKVIEW_TEST_EMAIL' ) && $cv_test_id && 'true' === get_option( 'disable_email_receipt_' . $cv_test_id, false ) ) {
				add_filter(
					'fluentform/email_to',
					array( $this, 'checkview_inject_email' ),
					99,
					4,
				);
			}

			// Reply-To injection is consolidated into checkview_remove_email_header
			// to avoid same-priority dual-callback race. The `email_to` callbacks
			// (`checkview_remove_receipt` and `checkview_inject_email`) are
			// internally branch-aware and switch to append-semantics when
			// `checkview_should_allow_original_recipients()` returns true.

			// Use before_submission_confirmation instead of submission_inserted because
			// Fluent Forms wraps submission_inserted in a try-catch that silently
			// swallows exceptions (when WP_DEBUG is off). If any other hook handler
			// on submission_inserted throws (e.g., a mail plugin failing to attach a
			// file), the entire hook chain is killed and our clone handler never runs.
			// before_submission_confirmation fires outside the try-catch, so our
			// handler is immune to exceptions from other plugins.
			add_action(
				'fluentform/before_submission_confirmation',
				array( $this, 'checkview_clone_fluentform_entry' ),
				10,
				3
			);

			add_filter(
				'fluentform/has_recaptcha',
				'__return_false',
				20,
			);

			add_filter(
				'fluentform/has_hcaptcha',
				'__return_false',
			);

			add_filter(
				'fluentform/has_turnstile',
				'__return_false',
			);

			// Prevent Turnstile widget from rendering on the page.
			add_filter(
				'fluentform/rendering_field_html_turnstile',
				'__return_empty_string',
				999,
			);

			add_filter(
				'fluentform/akismet_check_spam',
				'__return_false',
				20,
			);

			add_filter(
				'cfturnstile_whitelisted',
				'__return_true',
				999,
			);

			add_filter(
				'fluentform/recaptcha_v3_ref_score',
				function () {
					return -8;
				},
				99,
			);

			// Bypass hCaptcha.
			add_filter( 'hcap_activate', '__return_false' );

			// WP Armour — Honeypot Anti Spam.
			//
			// Unlike every other anti-spam integration this helper handles, WP
			// Armour's Fluent Forms callback cannot be neutralised by any filter:
			// on a spam verdict it calls wp_send_json_error() and wp_die()
			// (honeypot/includes/integration/wpa_fluentform.php:6-14), terminating
			// the request. There is no return value to override, so unhooking is
			// the only remedy.
			//
			// It is also registered OUTSIDE WP Armour's `! is_admin()` gate
			// (wp-armour.php:30), so unlike its Gravity Forms and Formidable
			// integrations it fires on admin-ajax — which is exactly where Fluent
			// Forms submits.
			//
			// Its check fails closed: wpa_check_is_spam()
			// (honeypot/includes/wpa_functions.php:136-153) treats a submission as
			// spam UNLESS it carries WP Armour's JS-injected fields.
			//
			// Registered on `init` at PHP_INT_MAX because WP Armour includes its
			// integrations from an `init` callback at the default priority
			// (wp-armour.php:17-32), the same priority this helper is loaded at.
			add_action(
				'init',
				array( $this, 'checkview_unhook_wp_armour' ),
				PHP_INT_MAX
			);

			// Bypass Akismet.
			add_filter(
				'akismet_get_api_key',
				'__return_null',
				-10
			);

			// Disable feeds.
			add_filter(
				'fluentform/global_notification_active_types',
				array( $this, 'checkview_disable_form_actions' ),
				PHP_INT_MAX,
				2,
			);

			// Disbale honeypot.
			add_filter(
				'fluentform/honeypot_status',
				'__return_false',
				999,
			);

			add_filter(
				'fluentform/token_based_spam_protection_status',
				'__return_false',
				999
			);

			add_filter(
				'fluentform/disable_captcha',
				'__return_true',
				999
			);

			// Fluent Forms answers 429 to a sixth submission from one IP inside
			// 30 seconds, counted across every form on the site.
			add_filter(
				'fluentform/prevent_malicious_attacks',
				'__return_false',
				999
			);

			add_filter(
				'fluentform/rendering_field_html_input_checkbox',
				array( $this, 'static_ids' ),
				99
			);

			add_filter(
				'fluentform/rendering_field_html_terms_and_condition',
				array( $this, 'static_ids' ),
				99
			);

			add_filter(
				'fluentform/rendering_field_html_gdpr_agreement',
				array( $this, 'static_ids' ),
				99
			);

			add_filter(
				'fluentform/rendering_field_html_input_radio',
				array( $this, 'static_ids' ),
				99
			);
		}

		/**
		 * Removes WP Armour's Fluent Forms submission callback for this request.
		 *
		 * Both hook spellings are attempted. WP Armour currently registers the
		 * slash-style `fluentform/before_insert_submission` and leaves the legacy
		 * underscore spelling commented out, but Fluent renamed these hooks at
		 * 4.3.22 and WP Armour has shipped both, so removing either is cheap
		 * insurance.
		 *
		 * Degrades to a logged no-op.
		 *
		 * @since 2.3.0
		 *
		 * @return void
		 */
		public function checkview_unhook_wp_armour() {
			$removed = 0;

			foreach ( array( 'fluentform/before_insert_submission', 'fluentform_before_insert_submission' ) as $hook ) {
				if ( remove_action( $hook, 'wpa_fluent_form_extra_validation', 10 ) ) {
					++$removed;
				}
			}

			if ( $removed > 0 ) {
				Checkview_Admin_Logs::add( 'ip-logs', 'Unhooked WP Armour from [' . $removed . '] Fluent Forms submission hook(s) for this CheckView test.' );
				return;
			}

			if ( function_exists( 'wpa_fluent_form_extra_validation' ) ) {
				Checkview_Admin_Logs::add( 'ip-logs', 'WP Armour detected but its Fluent Forms callback was not removable (priority changed or renamed?) — submissions may still be terminated as spam.' );
			}
		}

		/**
		 * Appends our test email for test form submissions.
		 *
		 * Branch-aware: in append-mode (`checkview_should_allow_original_recipients()`
		 * returns true), uses dedup-protected append. Otherwise preserves
		 * existing partial-append behavior.
		 *
		 * @param string|array $address Email address.
		 * @param string       $notification Email notification.
		 * @param array        $submitted_data Fluent Forms submitted data.
		 * @param object       $form Fluent Forms form object.
		 * @return string|array Email.
		 */
		public function checkview_inject_email( $address, $notification, $submitted_data, $form ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
			if ( checkview_should_allow_original_recipients() ) {
				$address = is_array( $address )
					? checkview_append_test_email_array( $address )
					: checkview_append_test_email_string( $address );
				Checkview_Admin_Logs::add( 'ip-logs', 'Append-mode submission recipient email address: ' . wp_json_encode( $address ) );
				return $address;
			}

			if ( is_array( $address ) ) {
				$address[] = CHECKVIEW_TEST_EMAIL;
			} else {
				$address .= ', ' . CHECKVIEW_TEST_EMAIL;
			}

			Checkview_Admin_Logs::add( 'ip-logs', 'Submission recipient email address: ' . wp_json_encode( $address ) );
			return $address;
		}

		/**
		 * Overwrites email recipient for test form submissions.
		 *
		 * Branch-aware: in append-mode, switches to append-semantics so the
		 * real recipient also receives the email. Otherwise preserves existing
		 * replace behavior.
		 *
		 * @param string|array $address Email address.
		 * @param string       $notification Email notification.
		 * @param array        $submitted_data Fluent Forms submitted data.
		 * @param object       $form Fluent Forms form object.
		 * @return string|array Email.
		 */
		public function checkview_remove_receipt( $address, $notification, $submitted_data, $form ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
			if ( checkview_should_allow_original_recipients() ) {
				$address = is_array( $address )
					? checkview_append_test_email_array( $address )
					: checkview_append_test_email_string( $address );
				Checkview_Admin_Logs::add( 'ip-logs', 'Append-mode submission recipient email address: ' . wp_json_encode( $address ) );
				return $address;
			}

			Checkview_Admin_Logs::add( 'ip-logs', 'Submission recipient email address: ' . wp_json_encode( CHECKVIEW_TEST_EMAIL ) );
			return CHECKVIEW_TEST_EMAIL;
		}


		/**
		 * Removes email headers.
		 *
		 * @param array $headers email header.
		 * @param array $notification .notifications.
		 * @return array
		 */
		public function checkview_remove_email_header( array $headers, array $notification ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
			// Append-mode: preserve original CC/BCC so customer's full
			// recipient list still receives the email (matches the design
			// intent that allow_original_recipients delivers to "everyone
			// configured in the form"). Inject Reply-To here too — single
			// callback avoids the same-priority race that splitting into
			// two callbacks would create.
			if ( checkview_should_allow_original_recipients() ) {
				$headers = checkview_inject_reply_to_header( $headers );
				Checkview_Admin_Logs::add( 'ip-logs', 'Append-mode submission email headers (CC/BCC preserved): ' . wp_json_encode( $headers ) );
				return $headers;
			}

			// Disable-receipt path: the email is already being redirected wholesale,
			// so leave headers alone. Matches the pre-existing behavior from when
			// this filter was only registered outside the disable branch.
			$cv_test_id = checkview_get_test_id();
			if ( $cv_test_id && 'true' === get_option( 'disable_email_receipt_' . $cv_test_id, false ) ) {
				return $headers;
			}

			// Ensure headers are an array.
			if ( ! is_array( $headers ) ) {
				$headers = explode( "\r\n", $headers );
			}
			$filtered_headers = array_filter(
				$headers,
				function ( $header ) {
					// Exclude headers that start with 'bcc:' or 'cc:'.
					return stripos( $header, 'bcc:' ) !== 0 && stripos( $header, 'cc:' ) !== 0;
				}
			);

			$array_values = array_values( $filtered_headers );
			Checkview_Admin_Logs::add( 'ip-logs', 'Submission email headers: ' . wp_json_encode( $array_values ) );
			return $array_values;
		}
		/**
		 * Clones the Fluent Forms submission to cv_entry tables, schedules
		 * deferred deletion of the source FF rows, and finishes the testing
		 * session.
		 *
		 * Deletion is deferred ~15 min so Fluent Forms Pro async feed processing
		 * (Mailchimp, Webhooks, Slack, Zapier, HubSpot, Pipedrive, etc.) has time
		 * to load the submission and fire third-party integrations. See
		 * checkview_ff_should_defer_delete() for the emergency-rollback escape
		 * hatch (CHECKVIEW_FF_DEFER_ENTRY_DELETE = false).
		 *
		 * @param int    $entry_id  Fluent Forms submission ID.
		 * @param array  $form_data Submitted form data.
		 * @param object $form      Fluent Forms form object.
		 * @return void
		 */
		public function checkview_clone_fluentform_entry( $entry_id, $form_data, $form ) {
			global $wpdb;

			// Guard against double execution (e.g., edge-case payment flows).
			static $processed = array();
			$key              = $entry_id . '_' . $form->id;
			if ( isset( $processed[ $key ] ) ) {
				return;
			}
			$processed[ $key ] = true;

			Checkview_Admin_Logs::add( 'ip-logs', 'Cloning submission entry [' . $entry_id . ']...' );

			$form_id           = $form->id;
			$checkview_test_id = checkview_get_test_id();

			if ( empty( $checkview_test_id ) ) {
				$checkview_test_id = $form_id . gmdate( 'Ymd' );
			}

			// Clone entry to check view tables.
			$tablename        = $wpdb->prefix . 'fluentform_entry_details';
			$rows             = $wpdb->get_results( $wpdb->prepare( 'Select * from %i where submission_id=%d and form_id=%d order by id ASC', $tablename, $entry_id, $form_id ) );
			$count            = 0;
			$entry_meta_table = $wpdb->prefix . 'cv_entry_meta';

			foreach ( $rows as $row ) {
				$meta_key = 'ff_' . $form_id . '_' . $row->field_name;

				if ( '' !== $row->sub_field_name ) {
					$meta_key .= '_' . $row->sub_field_name . '_';
				}

				$data = array(
					'uid'        => $checkview_test_id,
					'form_id'    => $form_id,
					'entry_id'   => $row->submission_id,
					// phpcs:disable WordPress.DB.SlowDBQuery -- cv_entry_meta columns for $wpdb->insert(), not WP_Query args.
					'meta_key'   => checkview_truncate_meta_key( $meta_key ),
					'meta_value' => $row->field_value,
					// phpcs:enable WordPress.DB.SlowDBQuery
				);

				$result = $wpdb->insert( $entry_meta_table, $data );

				if ( $result ) {
					++$count;
				}
			}

			if ( $count > 0 ) {
				Checkview_Admin_Logs::add( 'ip-logs', 'Cloned submission entry meta data (inserted ' . $count . ' rows into ' . $entry_meta_table . ').' );
			} elseif ( count( $rows ) > 0 ) {
					Checkview_Admin_Logs::add( 'ip-logs', 'Failed to clone submission entry meta data. wpdb->last_error=[' . $wpdb->last_error . ']' );
			}

			$tablename   = $wpdb->prefix . 'fluentform_submissions';
			$row         = $wpdb->get_row( $wpdb->prepare( 'Select * from %i where id=%d and form_id=%d LIMIT 1', $tablename, $entry_id, $form_id ), ARRAY_A );
			$entry_table = $wpdb->prefix . 'cv_entry';
			$data        = array(
				'uid'            => $checkview_test_id,
				'form_type'      => 'FluentForms',
				'form_id'        => $form_id,
				'source_url'     => isset( $row['source_url'] ) ? substr( $row['source_url'], 0, 200 ) : 'n/a',
				'response'       => isset( $row['response'] ) ? $row['response'] : 'n/a',
				'user_agent'     => isset( $row['browser'] ) ? $row['browser'] : 'n/a',
				'ip'             => isset( $row['ip'] ) ? $row['ip'] : 'n/a',
				'date_created'   => isset( $row['created_at'] ) ? $row['created_at'] : 'n/a',
				'date_updated'   => isset( $row['updated_at'] ) ? $row['updated_at'] : 'n/a',
				'payment_status' => isset( $row['payment_status'] ) ? $row['payment_status'] : 'n/a',
				'payment_method' => isset( $row['payment_method'] ) ? $row['payment_method'] : 'n/a',
				'payment_amount' => isset( $row['payment_total'] ) ? $row['payment_total'] : 0,
			);

			// Fluent's user_agent (passed-through $row['browser']) and
			// payment_method / payment_status fields can exceed cv_entry's
			// limits. checkview_truncate_for_cv_entry() applies the schema's
			// varchar caps to every applicable column.
			$data = checkview_truncate_for_cv_entry( $data );

			$result = $wpdb->insert( $entry_table, $data );

			if ( ! $result ) {
				Checkview_Admin_Logs::add( 'ip-logs', 'Failed to clone submission entry data. wpdb->last_error=[' . $wpdb->last_error . ']' );
			} else {
				Checkview_Admin_Logs::add( 'ip-logs', 'Cloned submission entry data (inserted ' . (int) $result . ' rows into ' . $entry_table . ').' );
			}

			// Remove entry from Fluent Forms tables.
			//
			// Deletion is deferred ~15 min to allow Fluent Forms Pro async feed
			// processing (Mailchimp, Webhooks, Slack, Zapier, HubSpot, Pipedrive,
			// etc.) to load the submission row and fire third-party integrations.
			// Without this delay, queued feed handlers re-fetch the submission
			// seconds later in a separate request and silently abort when the row
			// is gone — exactly the GF async-feed bug, ported to FF Pro queues.
			// See checkview_ff_should_defer_delete() for the emergency-rollback
			// escape hatch (CHECKVIEW_FF_DEFER_ENTRY_DELETE = false).
			if ( checkview_ff_should_defer_delete() ) {
				wp_schedule_single_event(
					time() + 15 * MINUTE_IN_SECONDS,
					'checkview_ff_deferred_entry_delete',
					array( (int) $entry_id, (int) $form_id )
				);
				// Second record in case the cron event is lost or cron never runs.
				checkview_queue_entry_cleanup( 'ff', $entry_id, $form_id );
			} else {
				// Emergency-rollback escape hatch — legacy synchronous deletion.
				wpFluent()->table( 'fluentform_submissions' )
					->where( 'form_id', $form_id )
					->where( 'id', '=', $entry_id )
					->delete();
				wpFluent()->table( 'fluentform_entry_details' )
					->where( 'form_id', $form_id )
					->where( 'submission_id', '=', $entry_id )
					->delete();
			}

			checkview_complete_test( $checkview_test_id );

			// Delete earlier test entries that WP-Cron left behind.
			checkview_sweep_entry_cleanups();
		}

		/**
		 * Disables Form actions.
		 *
		 * @param array $notifications form actions.
		 * @param int   $form_id form id.
		 * @return array
		 */
		public function checkview_disable_form_actions( $notifications, $form_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
			$cv_test_id = checkview_get_test_id();
			if ( ! $cv_test_id || 'true' !== get_option( 'disable_actions_' . $cv_test_id, false ) ) {
				return $notifications;
			}
			if ( ! is_array( $notifications ) || empty( $notifications ) ) {
				return $notifications;
			}
			// Preserve native Fluent Forms feeds only; drop third-party integrations
			// (slack, mailchimp_feeds, webhook, zapier, hubspot, pipedrive, etc.) during
			// CheckView automated tests so assert_email_received still receives the
			// confirmation mail to <test_run_id>@test-mail.checkview.io.
			//
			// Native key list verified against Fluent Forms 6.2.2 upstream source —
			// EmailNotificationActions.php registers $types['notifications'] (the email
			// feed). If a future Fluent version RENAMES this key, assert_email_received
			// will time out on the next run, prompting an update here. If Fluent ADDS a
			// new native non-email key (e.g. a hypothetical 'auto_responder' feed), it
			// will be silently filtered out — acceptable in the test context since the
			// email feed still fires. Visible failure on rename is preferred over a
			// silent fallback to "all feeds fire" which would let real integrations run
			// during automated tests.
			$native_keys = array( 'notifications' );
			$dropped     = array_diff_key( $notifications, array_flip( $native_keys ) );
			foreach ( array_keys( $dropped ) as $key ) {
				Checkview_Admin_Logs::add(
					'ip-logs',
					'Disabled FF action type [' . $key . '] for CheckView test.'
				);
			}
			return array_intersect_key( $notifications, array_flip( $native_keys ) );
		}

		/**
		 * Replace IDs for checkbox/radio inputs & labels with static IDs based on incremental counter.
		 *
		 * @param string $html Input's HTML.
		 *
		 * @return string Modified HTML.
		 */
		public static function static_ids( $html ) {
			$map = array();

			// Build map of old IDs to new IDs.
			preg_match_all( '/\bid=[\'"]([^\'"]+)[\'"]/', $html, $matches );
			foreach ( $matches[1] as $old_id ) {
				if ( ! isset( $map[ $old_id ] ) ) {
					$map[ $old_id ] = 'ff_checkable_' . ( ++self::$counter );
				}
			}

			// Replace both id= and for= attributes.
			foreach ( $map as $old_id => $new_id ) {
				$html = str_replace(
					array( 'id="' . $old_id . '"', "id='" . $old_id . "'", 'for="' . $old_id . '"', "for='" . $old_id . "'" ),
					array( 'id="' . $new_id . '"', "id='" . $new_id . "'", 'for="' . $new_id . '"', "for='" . $new_id . "'" ),
					$html
				);
			}

			return $html;
		}
	}

	$checkview_fluent_forms_helper = new Checkview_Fluent_Forms_Helper();
}
