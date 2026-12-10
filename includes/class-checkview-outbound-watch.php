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
 * that were really attempted, from the test's own requests. It does not see
 * a plugin that uses its own HTTP client (raw cURL, Guzzle), calls made from
 * a scheduled job, or services that fetch data from the site.
 *
 * What it writes: host names and counts. Never a path, query string, header
 * or body: those carry account ids and keys, and the log can be read in the
 * CheckView dashboard.
 *
 * Created only for a signed CheckView request (`CheckView::is_bot()`).
 * Setting the option `cv_outbound_watch` to `off` turns it off.
 *
 * @since 2.6.7
 */
class Checkview_Outbound_Watch {

	/**
	 * Most distinct hosts kept per request. More than this is counted as
	 * "other hosts".
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	const MAX_HOSTS = 40;

	/**
	 * Calls seen in this request: host => count.
	 *
	 * @since 2.6.7
	 *
	 * @var array<string, int>
	 */
	private $hosts = array();

	/**
	 * Calls to hosts beyond `MAX_HOSTS`.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	private $overflow = 0;

	/**
	 * Calls whose URL had no readable host.
	 *
	 * @since 2.6.7
	 *
	 * @var int
	 */
	private $unreadable = 0;

	/**
	 * Starts watching, unless the option turns it off.
	 *
	 * `http_api_debug` fires after every call the HTTP API really attempted
	 * (not for one another plugin answered through `pre_http_request`), and
	 * a callback on it cannot change the call.
	 *
	 * @since 2.6.7
	 *
	 * @return void
	 */
	public function register() {
		if ( 'off' === get_option( 'cv_outbound_watch' ) ) {
			return;
		}

		add_action( 'http_api_debug', array( $this, 'note_call' ), 10, 5 );
		add_action( 'shutdown', array( $this, 'write_summary' ), PHP_INT_MAX );
	}

	/**
	 * Counts one call by its host.
	 *
	 * @since 2.6.7
	 *
	 * @param mixed $response    HTTP response or WP_Error (unused).
	 * @param mixed $context     Context, `response` (unused).
	 * @param mixed $transport   Transport class (unused).
	 * @param mixed $parsed_args Request arguments (unused: headers and body are never read).
	 * @param mixed $url         Request URL. Only its host is kept.
	 * @return void
	 */
	public function note_call( $response = null, $context = '', $transport = '', $parsed_args = array(), $url = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		try {
			$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : '';
			$host = is_string( $host ) ? strtolower( rtrim( $host, '.' ) ) : '';
			// A host name, an IPv4 address or a bracketed IPv6 address. Anything
			// else is counted without being written.
			if ( '' === $host || strlen( $host ) > 120 || ! preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)$/', $host ) ) {
				++$this->unreadable;
				return;
			}

			if ( isset( $this->hosts[ $host ] ) ) {
				++$this->hosts[ $host ];
			} elseif ( count( $this->hosts ) < self::MAX_HOSTS ) {
				$this->hosts[ $host ] = 1;
			} else {
				++$this->overflow;
			}
		} catch ( \Throwable $e ) {
			// Watching must never affect the request.
			return;
		}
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
			if ( ( empty( $this->hosts ) && 0 === $this->overflow && 0 === $this->unreadable ) || ! class_exists( 'Checkview_Admin_Logs' ) ) {
				return;
			}

			$own_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$parts    = array();
			foreach ( $this->hosts as $host => $count ) {
				$parts[] = ( $host === $own_host ? $host . ' (this site)' : $host ) . ' x' . $count;
			}
			if ( $this->overflow ) {
				$parts[] = 'other hosts x' . $this->overflow;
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

			if ( wp_doing_ajax() ) {
				$kind = 'AJAX request';
			} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$kind = 'REST request';
			} else {
				$kind = 'page request';
			}

			Checkview_Admin_Logs::add(
				'outbound-logs',
				'Server calls during test [' . ( '' !== $test_id ? $test_id : 'unknown' ) . '], ' . $kind . ': ' . implode( ', ', $parts ) . '.'
			);

			$this->hosts      = array();
			$this->overflow   = 0;
			$this->unreadable = 0;
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
