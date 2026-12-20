<?php
/**
 * Checkview_Mail_Redirect class
 *
 * Form-plugin-agnostic backstop that rewrites wp_mail recipients to
 * CHECKVIEW_TEST_EMAIL during a CheckView test. Catches notification
 * paths that bypass the per-plugin filters (gform_pre_send_email,
 * wpforms_email_send_*, etc.) — e.g., when a transactional-email plugin
 * (Postmark, FluentSMTP, SendGrid) overrides wp_mail, or when a
 * third-party integration sends notifications outside the form
 * plugin's standard chain.
 *
 * Runs only when CHECKVIEW_TEST_EMAIL is defined (i.e., inside a verified
 * test session), at wp_mail filter priority 999 so transport plugins
 * have already applied their own modifications before we rewrite the recipient.
 *
 * @since 2.0.35
 * @package Checkview
 * @subpackage Checkview/includes
 */

if ( ! defined( 'WPINC' ) ) {
	die( 'Direct access not Allowed.' );
}

if ( ! class_exists( 'Checkview_Mail_Redirect' ) ) {

	/**
	 * Rewrites wp_mail recipients to CHECKVIEW_TEST_EMAIL during a CheckView test.
	 *
	 * Acts as a backstop for cases where form-plugin-specific filters
	 * (gform_pre_send_email, wpforms_*, etc.) do not fire — for example, when a
	 * custom snippet or third-party integration sends the form notification via
	 * wp_mail directly, bypassing the form plugin's standard notification chain.
	 *
	 * @author Check View <support@checkview.io>
	 */
	class Checkview_Mail_Redirect {

		/**
		 * Constructor — registers the wp_mail filter when in test context.
		 */
		public function __construct() {
			if ( ! defined( 'CHECKVIEW_TEST_EMAIL' ) || '' === (string) CHECKVIEW_TEST_EMAIL ) {
				return;
			}

			// Priority 999: run after most other wp_mail filters (transport
			// plugins, GF Postmark add-on, etc.) so we rewrite the final
			// recipient just before send.
			add_filter( 'wp_mail', array( $this, 'redirect_recipient' ), 999, 1 );

			// First of all pre_wp_mail callbacks, before mailers that send from
			// it (Elastic Email Sender uses 10), so a stopped email never
			// reaches them.
			add_filter( 'pre_wp_mail', array( $this, 'block_unaddressed_send' ), PHP_INT_MIN, 2 );
		}

		/**
		 * Key redirect_recipient() adds to the wp_mail args of an email whose
		 * recipients it emptied. It travels with that one call's args, so a
		 * nested wp_mail() or a mailer that never runs pre_wp_mail cannot carry
		 * it over to another email. Core ignores keys it does not know. A later
		 * wp_mail filter that rebuilds the array drops the key; the email then
		 * goes on with an empty To and reaches nobody, so nothing leaks.
		 */
		const STOP_KEY = 'checkview_stop_send';

		/**
		 * Rewrites the wp_mail recipient to the CheckView test inbox.
		 *
		 * Mirrors Checkview_Gforms_Helper::checkview_inject_email() behavior:
		 * - Default (REPLACE): replace `to` with CHECKVIEW_TEST_EMAIL and strip Cc/Bcc.
		 * - When `disable_email_receipt_<test_id>` is 'true' or the site-scoped
		 *   allow_original_recipients_<test_id> window is active (APPEND):
		 *   append CHECKVIEW_TEST_EMAIL to the existing recipients rather than replacing,
		 *   and inject Reply-To: CHECKVIEW_TEST_EMAIL for MTA-variance defense.
		 *
		 * Two skip conditions avoid double-work when an earlier filter
		 * (e.g. gform_pre_send_email at priority 99) already did the rewrite:
		 * - REPLACE mode: skip the To rewrite if $to is already exactly
		 *   CHECKVIEW_TEST_EMAIL, but still strip Cc/Bcc.
		 * - APPEND mode: skip if $to already contains CHECKVIEW_TEST_EMAIL.
		 *
		 * An email whose To holds no address wp_mail() would accept, and that
		 * has no valid Cc/Bcc, is not sent to the test inbox: nobody would get
		 * it (see the comment in the method). Its recipients are emptied and
		 * block_unaddressed_send() stops it, so no mailer can deliver it to a
		 * real address either.
		 *
		 * @param mixed $atts wp_mail compact args (to/subject/message/headers/attachments).
		 * @return mixed Modified args (or original if not applicable).
		 */
		public function redirect_recipient( $atts ) {
			if ( ! is_array( $atts ) ) {
				return $atts;
			}
			unset( $atts[ self::STOP_KEY ] );

			// A To with no address wp_mail() would accept (blank, only
			// separators such as two CF7 mail-tags that both rendered empty:
			// ",", or an invalid address such as "orders@shop") reaches nobody
			// through WordPress's own mailer, and a form plugin's own recipient
			// filter has already left it that way on purpose. Addressing it to
			// the test inbox here would let a test pass for an email a real
			// visitor's submission never sends. An email that still has a
			// valid Cc or Bcc does go out, so it is redirected.
			//
			// Leaving the original To in place is not safe either: a mailer
			// that sends through its own API without is_email() (Elastic Email
			// Sender) delivered such an email to the site's real address
			// during a test. So the recipients are emptied and the send is
			// stopped in block_unaddressed_send().
			if ( checkview_guard_unaddressed_email() && ! checkview_recipients_have_valid_address( $atts['to'] ?? '' ) && ! checkview_headers_have_copy_recipients( $atts['headers'] ?? '' ) ) {
				if ( ! empty( $atts['to'] ) ) {
					checkview_log_no_recipients( 'wp_mail backstop', $atts['to'] );
				}
				$atts['to']             = is_array( $atts['to'] ?? '' ) ? array() : '';
				$atts['headers']        = $this->strip_cc_bcc_headers( $atts['headers'] ?? '' );
				$atts[ self::STOP_KEY ] = true;
				return $atts;
			}

			// A blank To with no valid Cc or Bcc reaches nobody; with the guard
			// off it is left as before. A blank To with a valid Cc or Bcc does go
			// out, so it is redirected below like any other email.
			if ( empty( $atts['to'] ) && ! checkview_headers_have_copy_recipients( $atts['headers'] ?? '' ) ) {
				return $atts;
			}

			$cv_test_id = checkview_get_test_id();
			// Append mode is signaled two ways: the legacy per-test option, or the
			// per-test allow_original_recipients_<test_id> option the SaaS sets at
			// test-init.
			$append_mode = ( $cv_test_id
				&& 'true' === get_option( 'disable_email_receipt_' . $cv_test_id, false ) )
				|| ( function_exists( 'checkview_should_allow_original_recipients' ) && checkview_should_allow_original_recipients() );

			if ( $append_mode ) {
				// Injected before the recipient short-circuit below, because it is
				// a separate concern: some form plugins build their headers with
				// no filter in between (Ninja Forms assembles them in
				// Actions/Email.php and hands them straight to wp_mail), so this
				// backstop is the only place the MTA-variance defense can reach
				// them. checkview_inject_reply_to_header() dedups and preserves the input
				// type, so helpers that already injected are left unchanged.
				if ( function_exists( 'checkview_inject_reply_to_header' ) ) {
					$atts['headers'] = checkview_inject_reply_to_header( $atts['headers'] ?? '' );
				}

				if ( $this->contains_test_email( $atts['to'] ) ) {
					return $atts;
				}
				$original_to = $atts['to'];
				if ( is_array( $atts['to'] ) ) {
					$atts['to'][] = CHECKVIEW_TEST_EMAIL;
				} elseif ( '' === trim( (string) $atts['to'] ) ) {
					$atts['to'] = CHECKVIEW_TEST_EMAIL;
				} else {
					$atts['to'] .= ', ' . CHECKVIEW_TEST_EMAIL;
				}
			} else {
				if ( $this->is_only_test_email( $atts['to'] ) ) {
					// An earlier filter rewrote To but may have left Cc/Bcc behind.
					if ( ! empty( $atts['headers'] ) ) {
						$stripped = $this->strip_cc_bcc_headers( $atts['headers'] );
						if ( $stripped !== $atts['headers'] ) {
							$atts['headers'] = $stripped;
							Checkview_Admin_Logs::add( 'ip-logs', 'wp_mail backstop: removed Cc/Bcc from an email already addressed to the test inbox.' );
						}
					}
					return $atts;
				}
				$original_to     = $atts['to'];
				$atts['to']      = CHECKVIEW_TEST_EMAIL;
				$atts['headers'] = $this->strip_cc_bcc_headers( $atts['headers'] ?? '' );
			}

			Checkview_Admin_Logs::add(
				'ip-logs',
				'wp_mail backstop: rewrote recipient from ' . wp_json_encode( $original_to ) . ' to ' . wp_json_encode( $atts['to'] )
			);

			return $atts;
		}

		/**
		 * Stops the email redirect_recipient() just emptied, before any mailer sends it.
		 *
		 * Core applies the wp_mail filter and then pre_wp_mail to the same
		 * arguments in one wp_mail() call. The send is stopped only when the
		 * args carry STOP_KEY and the To is still empty with no valid Cc or
		 * Bcc, so a later filter that addressed the email again cannot have a
		 * real email blocked. wp_mail() then returns false, as it does when
		 * WordPress's own mailer has no valid recipient.
		 *
		 * @param null|bool $short_circuit Short-circuit value from earlier filters.
		 * @param mixed     $atts          wp_mail compact args.
		 * @return null|bool
		 */
		public function block_unaddressed_send( $short_circuit, $atts ) {
			if ( null !== $short_circuit || ! is_array( $atts ) || empty( $atts[ self::STOP_KEY ] ) ) {
				return $short_circuit;
			}
			if ( ! checkview_recipients_are_empty( $atts['to'] ?? '' ) || checkview_headers_have_copy_recipients( $atts['headers'] ?? '' ) ) {
				return $short_circuit;
			}
			Checkview_Admin_Logs::add( 'ip-logs', 'wp_mail backstop: stopped an email with no valid recipient, so no mailer can send it during the test.' );
			return false;
		}

		/**
		 * True if any address in $to is exactly CHECKVIEW_TEST_EMAIL (case-insensitive).
		 *
		 * Tokenises the recipient by comma/whitespace and compares each token
		 * for exact equality with CHECKVIEW_TEST_EMAIL — avoids substring false-positives
		 * like "abc@test-mail.checkview.io.attacker.com".
		 *
		 * @param array|string $to Current recipient(s).
		 * @return bool
		 */
		private function contains_test_email( $to ): bool {
			$addresses = is_array( $to ) ? $to : preg_split( '/[,\s]+/', (string) $to );
			foreach ( (array) $addresses as $addr ) {
				if ( ! is_string( $addr ) ) {
					continue;
				}
				if ( 0 === strcasecmp( trim( $addr ), CHECKVIEW_TEST_EMAIL ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * True if $to is exactly one address and that address is CHECKVIEW_TEST_EMAIL.
		 *
		 * Used to skip rewriting in REPLACE mode when an earlier filter already
		 * set $to to CHECKVIEW_TEST_EMAIL — prevents a redundant log line.
		 *
		 * @param array|string $to Current recipient(s).
		 * @return bool
		 */
		private function is_only_test_email( $to ): bool {
			if ( is_string( $to ) ) {
				$tokens = preg_split( '/[,\s]+/', $to, -1, PREG_SPLIT_NO_EMPTY );
				return is_array( $tokens )
					&& count( $tokens ) === 1
					&& 0 === strcasecmp( $tokens[0], CHECKVIEW_TEST_EMAIL );
			}
			if ( is_array( $to ) && 1 === count( $to ) ) {
				$only = reset( $to );
				return is_string( $only ) && 0 === strcasecmp( trim( $only ), CHECKVIEW_TEST_EMAIL );
			}
			return false;
		}

		/**
		 * Removes Cc: and Bcc: headers so other recipients don't receive the test email.
		 *
		 * Preserves the input type: string in → string out, array in → array out.
		 * Avoids type changes that downstream transport plugins might mishandle.
		 * Matches "Cc :" as well as "Cc:", as wp_mail() does, and drops folded
		 * continuation lines of a removed header. Any other type is returned as is.
		 *
		 * @param array|string $headers Original headers.
		 * @return array|string Filtered headers.
		 */
		private function strip_cc_bcc_headers( $headers ) {
			$was_string = is_string( $headers );
			if ( ! $was_string && ! is_array( $headers ) ) {
				return $headers;
			}
			$list = $was_string ? preg_split( '/\r?\n/', $headers ) : $headers;

			$filtered = array();
			$dropping = false;
			foreach ( $list as $header ) {
				if ( ! is_string( $header ) ) {
					$filtered[] = $header;
					$dropping   = false;
					continue;
				}
				if ( preg_match( '/^\s*b?cc\s*:/i', $header ) ) {
					$dropping = true;
					continue;
				}
				if ( $dropping && preg_match( '/^[ \t]+\S/', $header ) ) {
					continue;
				}
				$dropping   = false;
				$filtered[] = $header;
			}

			return $was_string ? implode( "\r\n", $filtered ) : $filtered;
		}
	}

	new Checkview_Mail_Redirect();
}
