<?php
/**
 * Checkview_Outbound_Watch class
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
 * Records which hosts the site's server calls while it handles a request of
 * a CheckView test, and writes them to the CheckView log.
 *
 * A test can reach services nobody thought of: a tax service, an accounting
 * sync, an ad platform. This makes those visible, so what to hold back is
 * decided from what a store really calls. It only watches. No request is
 * blocked, delayed or changed.
 *
 * What it sees: calls made through the WordPress HTTP API (`wp_remote_*`)
 * from the test's own requests. A call the site itself refused to send
 * (`WP_HTTP_BLOCK_EXTERNAL`) is marked "not sent" and one that failed is
 * marked "failed". A URL core rejected as unsafe reaches this class without
 * its address and is counted as "unreadable address". It does not see:
 *   - a plugin that uses its own HTTP client (raw cURL, Guzzle);
 *   - calls made from a scheduled job, or from a background request the
 *     site sends to itself (that request is not a test request);
 *   - services that fetch data from the site;
 *   - where a redirect led (the first host is recorded);
 *   - calls made after this class wrote its line at the very end of
 *     `shutdown`.
 *
 * What it writes: host, HTTP method and a count. Never a path, query string,
 * port, header or body: those carry account ids and keys, and the log can be
 * read in the CheckView dashboard. A first label of a host name that looks
 * like a token (`<id>.m.pipedream.net`) is written as `*`, and a private or
 * reserved IP address as "private address". The token check is a guess by
 * shape: a short id (ten characters, as AWS API Gateway uses) is written in
 * full, and a descriptive label with a digit in it, or a single word of
 * twenty or more letters, may be written as `*`.
 *
 * One line per request, on the outbound log. The one exception: when the
 * request carries a malformed test id, looking it up repeats the helper's
 * own "Invalid UUID" line on its other log.
 *
 * Created only for a signed CheckView request (`CheckView::is_bot()`). The
 * filter `checkview_outbound_watch_enabled` or the option `cv_outbound_watch`
 * set to `off` turns it off.
 *
 * @since 2.6.7
 */
class Checkview_Outbound_Watch {

	/**
	 * Most distinct entries (host + method + outcome) kept per request. More
	 * than this is counted as "other calls". With `MAX_HOST_LENGTH` it keeps
	 * the line well under the 4096 bytes the log reader takes per line.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	const MAX_ENTRIES = 25;

	/**
	 * Longest host name written. Longer ones are counted, not written.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	const MAX_HOST_LENGTH = 80;

	/**
	 * Calls seen in this request: entry label => count.
	 *
	 * @since 2.6.7
	 *
	 * @var array<string, int>
	 */
	private $calls = array();

	/**
	 * Calls beyond `MAX_ENTRIES` distinct entries.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	private $overflow = 0;

	/**
	 * Calls whose URL had no host that can be written.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	private $unreadable = 0;

	/**
	 * Hosts of this site (home and site URL), looked up once.
	 *
	 * @since 2.6.7
	 *
	 * @var string[]|null
	 */
	private $own_hosts = null;

	/**
	 * Starts watching, unless it is turned off.
	 *
	 * `http_api_debug` is an action that fires once per HTTP API call that
	 * was not answered through `pre_http_request`. A callback on it cannot
	 * change the call.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function register() {
		$enabled = ! in_array( strtolower( (string) get_option( 'cv_outbound_watch' ) ), array( 'off', 'no', 'false', '0' ), true );

		/**
		 * Filters whether CheckView records the hosts the server calls
		 * during a test.
		 *
		 * @since 2.6.7
		 *
		 * @param bool $enabled Whether to record. Default true, false when
		 *                      the option `cv_outbound_watch` is `off`. Code
		 *                      should use this filter: a boolean false saved
		 *                      to the option is stored as an empty string,
		 *                      which leaves it on.
		 */
		if ( ! apply_filters( 'checkview_outbound_watch_enabled', $enabled ) ) {
			return;
		}
		// Sites that silence CheckView's logs have nothing to write to.
		if ( ! apply_filters( 'checkview_logging_enabled', true, 'outbound-logs' ) ) {
			return;
		}

		add_action( 'http_api_debug', array( $this, 'note_call' ), 10, 5 );
		add_action( 'shutdown', array( $this, 'write_summary' ), PHP_INT_MAX );
	}

	/**
	 * Counts one call by host, method and outcome.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $response    HTTP response or WP_Error. Only whether it is an error, and its error code, is read.
	 * @param mixed $context     Context, `response` (unused).
	 * @param mixed $transport   Transport class (unused).
	 * @param mixed $parsed_args Request arguments. Only the method is read, never headers or body.
	 * @param mixed $url         Request URL. Only its host is kept.
	 * @return void
	 */
	public function note_call( $response = null, $context = '', $transport = '', $parsed_args = array(), $url = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		try {
			$host = $this->writable_host( $url );
			if ( '' === $host ) {
				++$this->unreadable;
				return;
			}

			$method = ( is_array( $parsed_args ) && isset( $parsed_args['method'] ) && is_string( $parsed_args['method'] ) ) ? strtoupper( $parsed_args['method'] ) : 'GET';
			if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' ), true ) ) {
				$method = 'OTHER';
			}

			$label = $host . ' ' . $method;
			if ( is_wp_error( $response ) ) {
				// Core's own code for a call it refused to make. Any other
				// error is a call that was tried and failed.
				$label .= 'http_request_not_executed' === $response->get_error_code() ? ' (not sent)' : ' (failed)';
			}

			if ( isset( $this->calls[ $label ] ) ) {
				++$this->calls[ $label ];
			} elseif ( count( $this->calls ) < self::MAX_ENTRIES ) {
				$this->calls[ $label ] = 1;
			} else {
				++$this->overflow;
			}
		} catch ( \Throwable $e ) {
			// Watching must never affect the request.
			return;
		}
	}

	/**
	 * Reduces a URL to the host as it may be written, or '' when there is
	 * none that can be.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $url Request URL.
	 * @return string Host for the log, or ''.
	 */
	private function writable_host( $url ) {
		$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : '';
		$host = is_string( $host ) ? strtolower( rtrim( $host, '.' ) ) : '';

		// A host name, an IPv4 address or a bracketed IPv6 address.
		if ( '' === $host || strlen( $host ) > self::MAX_HOST_LENGTH || ! preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9_]([a-z0-9._-]*[a-z0-9_])?)$/', $host ) ) {
			return '';
		}

		$ip = trim( $host, '[]' );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
			// PHP 8.2+: also carrier-grade NAT and the other non-global ranges.
			if ( defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ) {
				$flags |= FILTER_FLAG_GLOBAL_RANGE;
			}
			$private = false === filter_var( $ip, FILTER_VALIDATE_IP, $flags );
			// An IPv6 address written with an IPv4 tail (`::ffff:10.0.0.5`) is
			// also judged by that IPv4 address.
			if ( ! $private && false !== strpos( $ip, ':' ) && false !== strpos( $ip, '.' ) ) {
				$private = false === filter_var( substr( $ip, strrpos( $ip, ':' ) + 1 ), FILTER_VALIDATE_IP, $flags );
			}
			return $private ? 'private address' : $host;
		}

		if ( null === $this->own_hosts ) {
			$this->own_hosts = array_filter(
				array(
					strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
					strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
				)
			);
		}
		if ( in_array( $host, $this->own_hosts, true ) ) {
			return $host . ' (this site)';
		}

		// Some services put an account id or the whole secret in the first
		// label. Write `*` for one that looks like a token.
		$labels = explode( '.', $host );
		if ( count( $labels ) > 2 && preg_match( '/^(?=.*[0-9])(?=.*[a-z])[a-z0-9_-]{12,}$|^[0-9a-f]{16,}$|^[0-9]{8,}$|^[a-z0-9]{20,}$/', $labels[0] ) ) {
			$labels[0] = '*';
			$host      = implode( '.', $labels );
		}

		return $host;
	}

	/**
	 * Writes one line for this request if it made any call.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function write_summary() {
		try {
			if ( ( empty( $this->calls ) && 0 === $this->overflow && 0 === $this->unreadable ) || ! class_exists( 'Checkview_Admin_Logs' ) ) {
				return;
			}

			$parts = array();
			foreach ( $this->calls as $label => $count ) {
				$parts[] = $label . ' x' . $count;
			}
			if ( $this->overflow ) {
				$parts[] = 'other calls x' . $this->overflow;
			}
			if ( $this->unreadable ) {
				$parts[] = 'unreadable address x' . $this->unreadable;
			}

			$test_id = '';
			if ( defined( 'CHECKVIEW_TEST_ID' ) && CHECKVIEW_TEST_ID ) {
				$test_id = (string) CHECKVIEW_TEST_ID;
			} elseif ( function_exists( 'checkview_get_test_id' ) ) {
				$test_id = (string) checkview_get_test_id();
			}
			// Checked here, not with checkview_is_valid_uuid(): that helper
			// writes the value to another log when it is not a UUID.
			if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $test_id ) ) {
				$test_id = 'unknown';
			}

			if ( wp_doing_ajax() ) {
				$kind = 'AJAX request';
			} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$kind = 'REST request';
			} else {
				$kind = 'page request';
			}

			$this->calls      = array();
			$this->overflow   = 0;
			$this->unreadable = 0;

			Checkview_Admin_Logs::add(
				'outbound-logs',
				'Server calls during test [' . $test_id . '], ' . $kind . ': ' . implode( ', ', $parts ) . '.'
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
