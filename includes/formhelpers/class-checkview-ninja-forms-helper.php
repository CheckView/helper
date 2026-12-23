<?php
/**
 * Checkview_Ninja_Forms_Helper class
 *
 * @since 1.0.0
 *
 * @package Checkview
 * @subpackage Checkview/includes/formhelpers
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die( 'Direct access not Allowed.' );
}

if ( ! class_exists( 'Checkview_Ninja_Forms_Helper' ) ) {
	/**
	 * Adds support for Ninja Forms.
	 *
	 * During CheckView tests, modifies Ninja Forms hooks, overwrites the
	 * recipient email address, and handles test cleanup.
	 *
	 * @package Checkview
	 * @subpackage Checkview/includes/formhelpers
	 * @author Check View <support@checkview.io>
	 */
	class Checkview_Ninja_Forms_Helper {
		/**
		 * Captcha field types built into Ninja Forms. During a test their
		 * widget is not rendered; their server check is already skipped (see
		 * ninja_forms_validate_fields below).
		 *
		 * @since 2.6.13
		 */
		const CAPTCHA_FIELD_TYPES = array( 'turnstile', 'hcaptcha' );

		/**
		 * Ninja Forms' own script handles for those fields.
		 *
		 * @since 2.6.13
		 */
		const CAPTCHA_SCRIPT_HANDLES = array( 'nf-cloudflare-turnstile', 'nf-hcaptcha' );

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
		 * Constructor.
		 *
		 * Initiates loader property, adds hooks.
		 */
		public function __construct() {
			$this->loader = new Checkview_Loader();

			add_action(
				'ninja_forms_after_submission',
				array(
					$this,
					'checkview_clone_entry',
				),
				99,
				1
			);

			add_filter(
				'akismet_get_api_key',
				'__return_null',
				-10
			);

			// The field stays in the form (add-ons such as Conditional Logic
			// read the field list); with no site key Ninja Forms' front end
			// does not render the widget.
			foreach ( self::CAPTCHA_FIELD_TYPES as $type ) {
				add_filter(
					'ninja_forms_localize_field_settings_' . $type,
					array(
						$this,
						'checkview_blank_captcha_site_key',
					),
					20
				);
			}

			// Ninja Forms enqueues these while it renders the form, after
			// wp_enqueue_scripts, so they are dequeued before the footer prints.
			add_action(
				'wp_print_footer_scripts',
				array(
					$this,
					'checkview_dequeue_captcha_scripts',
				),
				1
			);

			add_filter(
				'ninja_forms_validate_fields',
				function () {
					return false;
				},
				99,
				2
			);

			add_filter(
				'cfturnstile_whitelisted',
				'__return_true',
				999
			);

			add_filter(
				'ninja_forms_action_recaptcha__verify_response',
				'__return_true',
				99
			);

			if ( defined( 'CHECKVIEW_TEST_EMAIL' ) ) {
				add_filter(
					'ninja_forms_action_email_send',
					array(
						$this,
						'checkview_inject_email',
					),
					99,
					5
				);
			}

			// Disable form actions.
			add_filter(
				'ninja_forms_submission_actions',
				array(
					$this,
					'checkview_disable_form_actions',
				),
				99,
				3
			);
		}

		/**
		 * Removes CC and BCC from the form submission email.
		 *
		 * @param string $sent Status of email.
		 * @param array  $action_settings Settings for actions.
		 * @param string $message Message to be sent.
		 * @param array  $headers Headers details.
		 * @param array  $attachments Attachments if any.
		 * @return bool
		 */
		public function checkview_inject_email( $sent, $action_settings, $message, $headers, $attachments ) {
			// This filter runs before Ninja Forms checks any recipient. With no
			// valid To, Cc or Bcc address a real submission sends nothing, so
			// hand the send back to Ninja Forms (its wp_mail() then has no one
			// to send to) instead of sending to the test inbox below.
			if ( checkview_guard_unaddressed_email() && ! checkview_recipients_have_valid_address( $action_settings['to'] ?? '', $action_settings['cc'] ?? '', $action_settings['bcc'] ?? '' ) ) {
				checkview_log_no_recipients( 'Ninja Forms', $action_settings['to'] ?? '' );
				return $sent;
			}

			// Append-mode branch — let Ninja Forms' own pipeline send ONE email
			// with merged recipients (real + CHECKVIEW_TEST_EMAIL) instead of the
			// direct wp_mail() to CHECKVIEW_TEST_EMAIL only that replace-mode does
			// below. This avoids the double-send risk the existing code structure has.
			if ( checkview_should_allow_original_recipients() ) {
				// Nothing can be mutated at this hook. `ninja_forms_action_email_send`
				// is a plain apply_filters(), so $action_settings arrives by value and
				// any change is discarded; NF then sends with $action_settings['to']
				// (Actions/Email.php), a key this callback is not even passed under
				// that name. NF also exposes no filter between _get_headers() and
				// wp_mail(), so neither recipients nor headers are reachable here.
				//
				// Both are handled by the wp_mail backstop (Checkview_Mail_Redirect),
				// which appends CHECKVIEW_TEST_EMAIL to the recipients and injects
				// Reply-To for MTA-variance defense. Returning the pass-through $sent
				// lets NF run its own send, so exactly one email goes out.
				Checkview_Admin_Logs::add( 'ip-logs', 'Append-mode: NF send passed through to the wp_mail backstop.' );

				return $sent;
			}

			// Ensure headers are an array.
			if ( ! is_array( $headers ) ) {
				$headers = explode( "\r\n", $headers );
			}

			// Filter out 'Cc:' and 'Bcc:' headers.
			$filtered_headers = array_filter(
				$headers,
				function ( $header ) {
					// Same header-name rule as wp_mail(): `Cc : x` is a Cc too.
					return ! preg_match( '/^\s*b?cc\s*:/i', (string) $header );
				}
			);

			Checkview_Admin_Logs::add( 'ip-logs', 'Submission recipient email address: ' . wp_json_encode( CHECKVIEW_TEST_EMAIL ) );
			Checkview_Admin_Logs::add( 'ip-logs', 'Submission email headers: ' . wp_json_encode( $filtered_headers ) );

			// Send the email without the 'Cc:' and 'Bcc:' headers.
			wp_mail( CHECKVIEW_TEST_EMAIL, wp_strip_all_tags( $action_settings['email_subject'] ), $message, $filtered_headers, $attachments );
			$cv_test_id = checkview_get_test_id();
			if ( ! $cv_test_id || 'true' !== get_option( 'disable_email_receipt_' . $cv_test_id, false ) ) {
				return true;
			} else {
				return false;
			}
		}
		/**
		 * Clones the Ninja Forms submission to cv_entry tables, schedules
		 * deferred deletion of the source `nf_sub` post, and finishes the
		 * testing session.
		 *
		 * Deletion is deferred ~15 min as defense-in-depth. When the test
		 * flow has `disable_actions=no` (integrations opted in), stock NF +
		 * Add-Ons Pack runs Mailchimp/Webhooks synchronously inside the
		 * actions pipeline before priority 99, so there is no known
		 * async-feed orphaning today. Deferring mirrors the FF/GF fix so
		 * any future NF add-on that queues async work keyed on the
		 * `nf_sub` post ID won't silently fail. See
		 * checkview_nf_should_defer_delete() for the emergency-rollback
		 * escape hatch (CHECKVIEW_NF_DEFER_ENTRY_DELETE = false).
		 *
		 * @param array $form_data Form data.
		 * @return void
		 */
		public function checkview_clone_entry( $form_data ) {
			global $wpdb;

			$form_id  = $form_data['form_id'];
			$entry_id = (int) ( isset( $form_data['actions']['save']['sub_id'] ) ? $form_data['actions']['save']['sub_id'] : 0 );

			Checkview_Admin_Logs::add( 'ip-logs', 'Cloning submission entry [' . $entry_id . ']...' );

			$checkview_test_id = checkview_get_test_id();

			if ( empty( $checkview_test_id ) ) {
				$checkview_test_id = $form_id . gmdate( 'Ymd' );
			}

			// Insert Entry.
			$entry_data  = array(
				'form_id'      => $form_id,
				'status'       => 'publish',
				'source_url'   => isset( $_SERVER['HTTP_REFERER'] ) ? substr( sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 200 ) : '',
				'date_created' => current_time( 'mysql' ),
				'date_updated' => current_time( 'mysql' ),
				'uid'          => $checkview_test_id,
				'form_type'    => 'NinjaForms',
			);
			$entry_table = $wpdb->prefix . 'cv_entry';

			$result = $wpdb->insert( $entry_table, $entry_data );

			if ( ! $result ) {
				Checkview_Admin_Logs::add( 'ip-logs', 'Failed to clone submission entry data. wpdb->last_error=[' . $wpdb->last_error . ']' );
			} else {
				Checkview_Admin_Logs::add( 'ip-logs', 'Cloned submission entry data (inserted ' . (int) $result . ' rows into ' . $entry_table . ').' );
			}

			// Skip meta loop when parent insert failed: $wpdb->insert_id
			// is 0, meta rows would be orphaned with entry_id=0.
			// NF entry deferred-delete and checkview_complete_test() below still run.
			if ( $result ) {
				$entry_meta_table = $wpdb->prefix . 'cv_entry_meta';
				$count            = 0;

				// Read field values from the raw AJAX POST data instead of
				// wp_postmeta or $form_data['fields']. NF actions in the
				// Submission.php action loop (lines 500-508) can replace
				// $this->_data, clearing values for conditionally hidden
				// fields before ninja_forms_after_submission fires.
				// The raw $_POST['formData'] JSON contains the original
				// values submitted by the browser.
				$raw_fields = array();
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs in ninja_forms_after_submission; NF verified the request.
				if ( isset( $_POST['formData'] ) && is_string( $_POST['formData'] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw JSON; sanitizing would corrupt field values.
					$raw_form = json_decode( wp_unslash( $_POST['formData'] ), true );
					if ( is_array( $raw_form ) && ! empty( $raw_form['fields'] ) && is_array( $raw_form['fields'] ) ) {
						$raw_fields = $raw_form['fields'];
					}
				}

				// Use $form_data['fields'] for field metadata (type, key)
				// but override the value from raw POST when available.
				$fields_source = ( ! empty( $form_data['fields'] ) && is_array( $form_data['fields'] ) )
					? $form_data['fields']
					: array();

				if ( empty( $fields_source ) ) {
					Checkview_Admin_Logs::add( 'ip-logs', 'WARNING: form_data[fields] is missing or not an array.' );
				} else {
					$skip_types = array( 'submit', 'html', 'hr', 'divider', 'note', 'confirm', 'save', 'recaptcha', 'spam', 'hcaptcha-for-ninja-forms', 'turnstile', 'hcaptcha' );

					foreach ( $fields_source as $field_id => $field ) {
						if ( ! is_array( $field ) ) {
							continue;
						}

						$type = $field['type'] ?? '';
						if ( in_array( $type, $skip_types, true ) ) {
							continue;
						}

						// Prefer the raw POST value over the (possibly modified) hook value.
						$value = '';
						if ( isset( $raw_fields[ $field_id ]['value'] ) ) {
							$value = $raw_fields[ $field_id ]['value'];
						} else {
							$value = $field['value'] ?? '';
						}

						if ( is_array( $value ) ) {
							$value = maybe_serialize( $value );
						} else {
							$value = (string) $value;
						}

						$entry_metadata = array(
							'uid'        => $checkview_test_id,
							'form_id'    => $form_id,
							'entry_id'   => $entry_id,
							// phpcs:disable WordPress.DB.SlowDBQuery -- cv_entry_meta columns for $wpdb->insert(), not WP_Query args.
							'meta_key'   => 'nf-field-' . $field_id,
							'meta_value' => $value,
							// phpcs:enable WordPress.DB.SlowDBQuery
						);

						$result = $wpdb->insert( $entry_meta_table, $entry_metadata );

						if ( $result ) {
							++$count;
						}
					}
				}

				if ( $count > 0 ) {
					Checkview_Admin_Logs::add( 'ip-logs', 'Cloned submission entry meta data (inserted ' . $count . ' rows into ' . $entry_meta_table . ').' );
				} else {
					Checkview_Admin_Logs::add( 'ip-logs', 'Failed to clone submission entry meta data. wpdb->last_error=[' . $wpdb->last_error . ']' );
				}
			}

			if ( $entry_id > 0 ) {
				if ( checkview_nf_should_defer_delete() ) {
					// Defer entry deletion as defense-in-depth so any future NF
					// add-on that queues async work keyed on the `nf_sub` post ID
					// has time to run before the post is gone.
					wp_schedule_single_event(
						time() + 15 * MINUTE_IN_SECONDS,
						'checkview_nf_deferred_entry_delete',
						array( (int) $entry_id )
					);
					// Second record in case the cron event is lost or cron never runs.
					checkview_queue_entry_cleanup( 'nf', $entry_id );
				} else {
					// Emergency-rollback escape hatch — legacy synchronous deletion.
					wp_delete_post( $entry_id, true );
				}
			}

			checkview_complete_test( $checkview_test_id );

			// Delete earlier test entries that WP-Cron left behind.
			checkview_sweep_entry_cleanups();
		}

		/**
		 * Blanks the site key of Ninja Forms' built-in Turnstile or hCaptcha
		 * field, so its widget is not rendered in the test browser.
		 *
		 * @since 2.6.13
		 *
		 * @param mixed $settings Localized settings of the field.
		 *
		 * @return mixed
		 */
		public function checkview_blank_captcha_site_key( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['site_key'] = '';
			}
			return $settings;
		}

		/**
		 * Dequeues the scripts of Ninja Forms' built-in Turnstile and hCaptcha.
		 *
		 * @since 2.6.13
		 */
		public function checkview_dequeue_captcha_scripts() {
			foreach ( self::CAPTCHA_SCRIPT_HANDLES as $handle ) {
				wp_dequeue_script( $handle );
			}
		}

		/**
		 * Disables non-essential form actions during CheckView tests.
		 *
		 * Only email (needed for assert_email_received), save (needed for
		 * checkview_clone_entry to capture the submission), and successmessage
		 * (needed for the front-end success response) are kept active. All
		 * others -- including recaptcha, webhooks, payment, CRM integrations -- are deactivated
		 * to prevent side effects and submission pipeline failures.
		 *
		 * The ninja_forms_action_recaptcha__verify_response bypass filter can
		 * be skipped by NF's process() method (missing token early exit, or
		 * Google API failure). Deactivating the action entirely at
		 * the submission-actions level is more robust.
		 *
		 * @param array $form_cache_actions form actions.
		 * @param array $form_cache form cache.
		 * @param array $form_data form data.
		 * @return array
		 */
		public function checkview_disable_form_actions( $form_cache_actions, $form_cache, $form_data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
			// Gate on the disable_actions flag. Without this gate, NF integrations
			// (Mailchimp, Webhooks, Zapier, etc.) are always suppressed during
			// CheckView tests — even when the flow's `disable_actions` setting is
			// "no". Returning the actions unchanged lets non-essential addons
			// fire when the user has opted out of suppression.
			$cv_test_id = checkview_get_test_id();
			if ( ! $cv_test_id || 'true' !== get_option( 'disable_actions_' . $cv_test_id, false ) ) {
				return $form_cache_actions;
			}

			$allowed_actions = array( 'email', 'successmessage', 'save' );
			foreach ( $form_cache_actions as &$action ) {
				if ( isset( $action['settings']['type'] ) &&
					! in_array( $action['settings']['type'], $allowed_actions, true ) ) {
					$action['settings']['active'] = 0;

					Checkview_Admin_Logs::add(
						'ip-logs',
						'Disabled NF action type [' . $action['settings']['type'] . '] for CheckView test.'
					);
				}
			}
			unset( $action );
			return $form_cache_actions;
		}
	}

	$checkview_ninjaforms_helper = new Checkview_Ninja_Forms_Helper();
}
