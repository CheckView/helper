<?php
/**
 * Tests the backstop that deletes test form entries when the deferred WP-Cron
 * delete never runs (includes/checkview-entry-cleanup.php).
 *
 * Self-contained: WordPress is stubbed below, so this runs with plain PHP
 * (8.0+) from the plugin root:
 *
 *     php tests/entry-cleanup-sweep-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with WordPress stubs; not shipped (see .distignore).

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

// A die() in the code under test exits 0 with no summary; count that as a failure.
register_shutdown_function(
	function () {
		if ( empty( $GLOBALS['cv_t_done'] ) ) {
			echo "\nFAIL the script stopped before the summary\n";
			exit( 1 );
		}
	}
);

$GLOBALS['cv_t'] = array();

function cv_t_reset() {
	$GLOBALS['cv_t'] = array(
		'options'   => array(), // name => array( id, value, autoload ).
		'next_id'   => 1,
		'cron'      => array(), // "hook|json args" => timestamp.
		'deleted'   => array(), // Handler calls: "type:args".
		'logs'      => array(),
		'actions'   => array(),
		'steal'     => array(), // Option names another request deletes first.
		'entries'   => array(), // type => id => created, GMT Unix time (FF: stored local).
	);
}
cv_t_reset();

/* ---- WordPress stubs ---- */

class Checkview_Admin_Logs {
	public static function add( $file, $line ) {
		$GLOBALS['cv_t']['logs'][] = $line;
	}
}

function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['cv_t_actions'][ $hook ][] = $cb;
}

function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	if ( isset( $GLOBALS['cv_t']['options'][ $name ] ) ) {
		return false; // Same as WordPress: add_option() returns false when the option exists.
	}
	$GLOBALS['cv_t']['options'][ $name ] = array(
		'id'       => $GLOBALS['cv_t']['next_id']++,
		'value'    => $value,
		'autoload' => $autoload,
	);
	return true;
}

function get_option( $name, $default = false ) {
	return isset( $GLOBALS['cv_t']['options'][ $name ] ) ? $GLOBALS['cv_t']['options'][ $name ]['value'] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	if ( ! isset( $GLOBALS['cv_t']['options'][ $name ] ) ) {
		return add_option( $name, $value, '', $autoload );
	}
	if ( $GLOBALS['cv_t']['options'][ $name ]['value'] === $value ) {
		return false; // Same as WordPress: nothing changed.
	}
	$GLOBALS['cv_t']['options'][ $name ]['value'] = $value;
	return true;
}

function delete_option( $name ) {
	if ( in_array( $name, $GLOBALS['cv_t']['steal'], true ) ) {
		unset( $GLOBALS['cv_t']['options'][ $name ] ); // Another request won the race.
		return false;
	}
	if ( ! isset( $GLOBALS['cv_t']['options'][ $name ] ) ) {
		return false;
	}
	unset( $GLOBALS['cv_t']['options'][ $name ] );
	return true;
}

function cv_t_cron_key( $hook, $args ) {
	return $hook . '|' . json_encode( array_values( $args ) );
}

function wp_schedule_single_event( $ts, $hook, $args = array() ) {
	$GLOBALS['cv_t']['cron'][ cv_t_cron_key( $hook, $args ) ] = $ts;
	return true;
}

function wp_next_scheduled( $hook, $args = array() ) {
	$key = cv_t_cron_key( $hook, $args );
	return $GLOBALS['cv_t']['cron'][ $key ] ?? false;
}

function wp_unschedule_event( $ts, $hook, $args = array() ) {
	$key = cv_t_cron_key( $hook, $args );
	if ( ( $GLOBALS['cv_t']['cron'][ $key ] ?? null ) === $ts ) {
		unset( $GLOBALS['cv_t']['cron'][ $key ] );
		return true;
	}
	return false;
}

/** Answers the one query the sweep makes: options by prefix, oldest first, limited. */
class CV_T_WPDB {
	public $options = 'wp_options';

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( $sql, ...$args ) {
		return array( 'sql' => $sql, 'args' => $args );
	}

	public function get_results( $q ) {
		if ( ! is_array( $q ) || false === strpos( $q['sql'], 'option_name LIKE' ) ) {
			throw new Exception( 'unexpected query' );
		}
		list( $table, $like, $not1, $not2, $limit ) = $q['args'];
		if ( 'wp_options' !== $table ) {
			throw new Exception( 'wrong table' );
		}
		$unlike = function ( $pattern ) {
			return stripcslashes( substr( $pattern, 0, -1 ) ); // Undo esc_like, drop the %.
		};
		$prefix = $unlike( $like );
		$skip   = array_filter( array( '' === $not1 ? '' : $unlike( $not1 ), '' === $not2 ? '' : $unlike( $not2 ) ) );
		$rows   = array();
		foreach ( $GLOBALS['cv_t']['options'] as $name => $o ) {
			foreach ( $skip as $s ) {
				if ( 0 === strpos( $name, $s ) ) {
					continue 2;
				}
			}
			if ( 0 === strpos( $name, $prefix ) ) {
				$rows[ $o['id'] ] = (object) array( 'option_name' => $name, 'option_value' => $o['value'] );
			}
		}
		ksort( $rows );
		return array_slice( array_values( $rows ), 0, (int) $limit );
	}
}
$GLOBALS['wpdb'] = new CV_T_WPDB();


/* Entry lookups the sweep uses to check an entry is the test's own. */
const CV_T_SITE_OFFSET = -5 * 3600; // Site time zone for Fluent Forms' local created_at.

function get_post( $id ) {
	$c = $GLOBALS['cv_t']['entries']['nf'][ $id ] ?? null;
	return null === $c ? null : (object) array( 'post_type' => 'nf_sub', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $c ) );
}
function get_gmt_from_date( $local ) {
	return gmdate( 'Y-m-d H:i:s', strtotime( $local . ' UTC' ) - CV_T_SITE_OFFSET );
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
class WP_Error {
	public function get_error_code() { return 'x'; }
	public function get_error_message() { return 'x'; }
}

function get_post_type( $id ) {
	return isset( $GLOBALS['cv_t']['entries']['nf'][ $id ] ) ? 'nf_sub' : false;
}
function wp_delete_post( $id, $force = false ) {
	$GLOBALS['cv_t']['deleted'][] = 'nf:' . $id;
	unset( $GLOBALS['cv_t']['entries']['nf'][ $id ] );
	return true;
}

/** Declares GFAPI and wpFluent() on demand, so a test can run first with them missing. */
function cv_t_plugins_on() {
	if ( ! class_exists( 'GFAPI' ) ) {
		eval( 'class GFAPI {
			public static function get_entry( $id ) {
				$c = $GLOBALS["cv_t"]["entries"]["gf"][ $id ] ?? null;
				return null === $c ? new WP_Error() : array( "id" => $id, "date_created" => gmdate( "Y-m-d H:i:s", $c ) );
			}
			public static function delete_entry( $id ) {
				$GLOBALS["cv_t"]["deleted"][] = "gf:" . $id;
				unset( $GLOBALS["cv_t"]["entries"]["gf"][ $id ] );
				return true;
			}
		}' );
	}
	if ( ! function_exists( 'wpFluent' ) ) {
		eval( 'class CV_T_FF_Query {
			private $w = array();
			private $t = "";
			public function table( $t ) { $this->t = $t; return $this; }
			public function delete() {
				if ( "fluentform_submissions" === $this->t ) {
					$GLOBALS["cv_t"]["deleted"][] = "ff:" . $this->w["id"] . "," . $this->w["form_id"];
					unset( $GLOBALS["cv_t"]["entries"]["ff"][ $this->w["id"] ] );
				}
				return 1;
			}
			public function where( $col, $op, $val = null ) { $this->w[ $col ] = null === $val ? $op : $val; return $this; }
			public function first() {
				$c = $GLOBALS["cv_t"]["entries"]["ff"][ $this->w["id"] ] ?? null;
				if ( null === $c || $c["form"] !== (int) $this->w["form_id"] ) { return null; }
				return (object) array( "created_at" => gmdate( "Y-m-d H:i:s", $c["at"] + CV_T_SITE_OFFSET ) );
			}
		}
		function wpFluent() { return new CV_T_FF_Query(); }' );
	}
}

/** Adds an entry to a fake form plugin, created $ago seconds ago. */
function cv_t_entry( $type, $id, $ago, $form = 0 ) {
	$at = time() - $ago;
	$GLOBALS['cv_t']['entries'][ $type ][ $id ] = 'ff' === $type ? array( 'at' => $at, 'form' => $form ) : $at;
}

require dirname( __DIR__ ) . '/includes/checkview-entry-cleanup.php';

/* ---- Assertions ---- */

$GLOBALS['cv_t_fail'] = 0;
$GLOBALS['cv_t_pass'] = 0;
function check( $label, $cond ) {
	if ( $cond ) {
		++$GLOBALS['cv_t_pass'];
		echo "ok   $label\n";
	} else {
		++$GLOBALS['cv_t_fail'];
		echo "FAIL $label\n";
	}
}

/** Makes a queued record look $seconds old. */
function cv_t_age( $name, $seconds ) {
	$parts = explode( '|', $GLOBALS['cv_t']['options'][ $name ]['value'] );
	$GLOBALS['cv_t']['options'][ $name ]['value'] = ( time() - $seconds ) . '|' . ( $parts[1] ?? '0' );
}

$p = CHECKVIEW_ENTRY_CLEANUP_PREFIX;

// 1. Queueing.
cv_t_reset();
check( 'queue nf entry', true === checkview_queue_entry_cleanup( 'nf', 7288 ) );
check( 'record name is prefix + type + entry', isset( $GLOBALS['cv_t']['options'][ $p . 'nf_7288' ] ) );
check( 'record is not autoloaded', false === $GLOBALS['cv_t']['options'][ $p . 'nf_7288' ]['autoload'] );
check( 'record value is time|form', (bool) preg_match( '/^\d{10}\|0$/', $GLOBALS['cv_t']['options'][ $p . 'nf_7288' ]['value'] ) );
check( 'ff record keeps the form id', checkview_queue_entry_cleanup( 'ff', 55, 3 ) && '|3' === substr( $GLOBALS['cv_t']['options'][ $p . 'ff_55' ]['value'], -2 ) );
cv_t_age( $p . 'nf_7288', 3 * DAY_IN_SECONDS ); // A stale record from an earlier entry with this ID.
check( 'same id again refreshes the one record', true === checkview_queue_entry_cleanup( 'nf', 7288 ) && 2 === count( $GLOBALS['cv_t']['options'] ) );
check( 'refreshed record carries the new time', abs( (int) $GLOBALS['cv_t']['options'][ $p . 'nf_7288' ]['value'] - time() ) < 5 );
check( 'unknown type refused', false === checkview_queue_entry_cleanup( 'cf7', 9 ) );
check( 'zero id refused', false === checkview_queue_entry_cleanup( 'gf', 0 ) );
check( 'negative id refused', false === checkview_queue_entry_cleanup( 'gf', -4 ) );
check( 'refusals add nothing', 2 === count( $GLOBALS['cv_t']['options'] ) );

// 2. Records not yet due stay: the normal cron event still has its 15 minutes.
cv_t_reset();
cv_t_entry( 'nf', 10, 16 * MINUTE_IN_SECONDS );
checkview_queue_entry_cleanup( 'nf', 10 );
cv_t_age( $p . 'nf_10', 16 * MINUTE_IN_SECONDS );
check( 'not due: nothing handled', 0 === checkview_sweep_entry_cleanups() );
check( 'not due: record kept', isset( $GLOBALS['cv_t']['options'][ $p . 'nf_10' ] ) );
check( 'not due: no delete', array() === $GLOBALS['cv_t']['deleted'] );

// 3. Form plugin inactive: the record waits instead of being used up.
cv_t_reset();
cv_t_entry( 'gf', 20, HOUR_IN_SECONDS );
checkview_queue_entry_cleanup( 'gf', 20 );
cv_t_age( $p . 'gf_20', 50 * MINUTE_IN_SECONDS );
check( 'gf inactive: GFAPI really missing here', ! class_exists( 'GFAPI' ) );
check( 'gf inactive: nothing handled', 0 === checkview_sweep_entry_cleanups() );
check( 'gf inactive: record kept for later', isset( $GLOBALS['cv_t']['options'][ $p . 'gf_20' ] ) );
checkview_gf_run_deferred_entry_delete( 20 );
check( 'gf inactive: cron event keeps the record too', isset( $GLOBALS['cv_t']['options'][ $p . 'gf_20' ] ) );
for ( $i = 1; $i <= 12; $i++ ) { // More waiting GF records than one test's window.
	checkview_queue_entry_cleanup( 'gf', 100 + $i );
	cv_t_age( $p . 'gf_' . ( 100 + $i ), HOUR_IN_SECONDS );
}
cv_t_entry( 'nf', 21, HOUR_IN_SECONDS );
checkview_queue_entry_cleanup( 'nf', 21 );
cv_t_age( $p . 'nf_21', 50 * MINUTE_IN_SECONDS );
check( 'gf inactive: waiting GF records do not block NF', 1 === checkview_sweep_entry_cleanups() && array( 'nf:21' ) === $GLOBALS['cv_t']['deleted'] );
foreach ( range( 101, 112 ) as $i ) {
	delete_option( $p . 'gf_' . $i );
}
$GLOBALS['cv_t']['deleted'] = array();
cv_t_plugins_on();
check( 'gf active again: entry deleted', 1 === checkview_sweep_entry_cleanups() && array( 'gf:20' ) === $GLOBALS['cv_t']['deleted'] );

// 4. Due records are deleted through the plugin handlers, with the right args.
cv_t_reset();
wp_schedule_single_event( 1000, 'checkview_nf_deferred_entry_delete', array( 10 ) );
wp_schedule_single_event( 1001, 'checkview_gf_deferred_entry_delete', array( 20 ) );
wp_schedule_single_event( 1002, 'checkview_ff_deferred_entry_delete', array( 30, 4 ) );
cv_t_entry( 'nf', 10, 26 * MINUTE_IN_SECONDS );
cv_t_entry( 'gf', 20, 26 * MINUTE_IN_SECONDS );
cv_t_entry( 'ff', 30, 26 * MINUTE_IN_SECONDS, 4 );
checkview_queue_entry_cleanup( 'nf', 10 );
checkview_queue_entry_cleanup( 'gf', 20 );
checkview_queue_entry_cleanup( 'ff', 30, 4 );
foreach ( array( 'nf_10', 'gf_20', 'ff_30' ) as $n ) {
	cv_t_age( $p . $n, 25 * MINUTE_IN_SECONDS ); // Entry created a minute before its record.
}
check( 'due: three deleted', 3 === checkview_sweep_entry_cleanups() );
check( 'due: handlers got the right args', array( 'nf:10', 'gf:20', 'ff:30,4' ) === $GLOBALS['cv_t']['deleted'] );
check( 'due: records removed', array() === $GLOBALS['cv_t']['options'] );
check( 'due: per-test sweep leaves the cron option alone', 3 === count( $GLOBALS['cv_t']['cron'] ) );
check( 'due: one log line', 1 === count( $GLOBALS['cv_t']['logs'] ) && false !== strpos( $GLOBALS['cv_t']['logs'][0], 'deleted 3, skipped 0' ) );

// 5. Fluent Forms created_at is local time: converted, not read as UTC.
cv_t_reset();
cv_t_entry( 'ff', 31, 30 * MINUTE_IN_SECONDS, 4 ); // Stored 5 h "behind" UTC.
checkview_queue_entry_cleanup( 'ff', 31, 4 );
cv_t_age( $p . 'ff_31', 30 * MINUTE_IN_SECONDS - 5 ); // Record 5 s after the entry.
check( 'ff local time: entry recognized and deleted', 1 === checkview_sweep_entry_cleanups() && array( 'ff:31,4' ) === $GLOBALS['cv_t']['deleted'] );

// 6. Reused ID: an entry newer than its record is someone else's and is kept.
cv_t_reset();
checkview_queue_entry_cleanup( 'gf', 50 );
cv_t_age( $p . 'gf_50', 3 * DAY_IN_SECONDS );
cv_t_entry( 'gf', 50, DAY_IN_SECONDS ); // Created two days after the test's record.
checkview_queue_entry_cleanup( 'nf', 51 );
cv_t_age( $p . 'nf_51', HOUR_IN_SECONDS );
cv_t_entry( 'nf', 51, 50 * MINUTE_IN_SECONDS );
checkview_queue_entry_cleanup( 'ff', 52, 4 );
cv_t_age( $p . 'ff_52', HOUR_IN_SECONDS );
cv_t_entry( 'ff', 52, 2 * HOUR_IN_SECONDS, 9 ); // Same ID, other form: not ours.
check( 'reused id: nothing deleted', 0 === checkview_sweep_entry_cleanups() && array() === $GLOBALS['cv_t']['deleted'] );
check( 'reused id: records dropped', array() === $GLOBALS['cv_t']['options'] );
check( 'reused id: logged as skipped', false !== strpos( implode( ' ', $GLOBALS['cv_t']['logs'] ), 'deleted 0, skipped 3' ) );

// 7. Entry already gone: record dropped, handler not called.
cv_t_reset();
checkview_queue_entry_cleanup( 'nf', 60 );
cv_t_age( $p . 'nf_60', HOUR_IN_SECONDS );
check( 'gone: nothing deleted', 0 === checkview_sweep_entry_cleanups() && array() === $GLOBALS['cv_t']['deleted'] && array() === $GLOBALS['cv_t']['options'] );

// 8. Unreadable, expired and foreign records are dropped without deleting.
cv_t_reset();
cv_t_entry( 'nf', 70, 40 * DAY_IN_SECONDS );
cv_t_entry( 'nf', 71, 2 * HOUR_IN_SECONDS );
add_option( $p . 'nf_70', ( time() - 31 * DAY_IN_SECONDS ) . '|0' );
add_option( $p . 'nf_71', '' );
add_option( $p . 'nf_72', 'garbage' );
add_option( $p . 'nf_abc', '1|0' );
add_option( $p . 'xx_5', '1|0' );
add_option( $p . 'nf_05', '1|0' );
check( 'junk: nothing deleted', 0 === checkview_sweep_entry_cleanups() && array() === $GLOBALS['cv_t']['deleted'] );
check( 'junk: all dropped', array() === $GLOBALS['cv_t']['options'] );

// 9. Limit and order: oldest first, 10 per test, the rest next time.
cv_t_reset();
for ( $i = 1; $i <= 15; $i++ ) {
	cv_t_entry( 'nf', $i, 3 * HOUR_IN_SECONDS );
	checkview_queue_entry_cleanup( 'nf', $i );
	cv_t_age( $p . 'nf_' . $i, 2 * HOUR_IN_SECONDS );
}
check( 'limit: a test deletes 10', 10 === checkview_sweep_entry_cleanups() );
check( 'limit: oldest first', 'nf:1' === $GLOBALS['cv_t']['deleted'][0] && 'nf:10' === $GLOBALS['cv_t']['deleted'][9] );
check( 'limit: the next test deletes the other 5', 5 === checkview_sweep_entry_cleanups() && array() === $GLOBALS['cv_t']['options'] );

// 10. Two sweeps at once: the one that loses the delete does not delete the entry again.
cv_t_reset();
cv_t_entry( 'nf', 41, 2 * HOUR_IN_SECONDS );
checkview_queue_entry_cleanup( 'nf', 41 );
cv_t_age( $p . 'nf_41', HOUR_IN_SECONDS );
$GLOBALS['cv_t']['steal'] = array( $p . 'nf_41' );
check( 'race: loser deletes nothing', 0 === checkview_sweep_entry_cleanups() && array() === $GLOBALS['cv_t']['deleted'] );

// 11. The cron event: same ownership rules, and it claims the record.
cv_t_reset();
cv_t_entry( 'ff', 77, 16 * MINUTE_IN_SECONDS, 2 );
checkview_queue_entry_cleanup( 'ff', 77, 2 );
cv_t_age( $p . 'ff_77', 15 * MINUTE_IN_SECONDS );
checkview_ff_run_deferred_entry_delete( 77, 2 );
check( 'cron: own entry deleted', array( 'ff:77,2' ) === $GLOBALS['cv_t']['deleted'] );
check( 'cron: record claimed', array() === $GLOBALS['cv_t']['options'] );
check( 'cron: a later sweep has nothing to do', 0 === checkview_sweep_entry_cleanups() );

cv_t_reset();
checkview_queue_entry_cleanup( 'gf', 88 );
cv_t_age( $p . 'gf_88', 15 * MINUTE_IN_SECONDS );
cv_t_entry( 'gf', 88, 5 * MINUTE_IN_SECONDS ); // Newer than the record: reused ID.
checkview_gf_run_deferred_entry_delete( 88 );
check( 'cron: reused id kept', array() === $GLOBALS['cv_t']['deleted'] && isset( $GLOBALS['cv_t']['entries']['gf'][88] ) );

cv_t_reset();
cv_t_entry( 'gf', 89, DAY_IN_SECONDS );
cv_t_entry( 'ff', 90, DAY_IN_SECONDS, 3 );
cv_t_entry( 'nf', 91, DAY_IN_SECONDS );
checkview_gf_run_deferred_entry_delete( 89 );
checkview_ff_run_deferred_entry_delete( 90, 3 );
checkview_nf_run_deferred_entry_delete( 91 );
check( 'cron, no record: GF and FF delete nothing, NF deletes as before', array( 'nf:91' ) === $GLOBALS['cv_t']['deleted'] );

cv_t_reset();
cv_t_entry( 'nf', 92, HOUR_IN_SECONDS );
checkview_queue_entry_cleanup( 'nf', 92 );
cv_t_age( $p . 'nf_92', 30 * MINUTE_IN_SECONDS );
$GLOBALS['cv_t']['steal'] = array( $p . 'nf_92' );
checkview_nf_run_deferred_entry_delete( 92 );
check( 'cron: loses the claim to a sweep, deletes nothing', array() === $GLOBALS['cv_t']['deleted'] );

cv_t_reset();
checkview_nf_run_deferred_entry_delete( 0 );
checkview_nf_run_deferred_entry_delete( 'abc' );
check( 'cron: junk ids do nothing', array() === $GLOBALS['cv_t']['deleted'] );

// 12. Daily event: registered, ignores do_action's empty string, takes more, and clears stale cron events.
check( 'daily: hooked to the helper cleanup event', in_array( 'checkview_sweep_entry_cleanups_daily', $GLOBALS['cv_t_actions']['checkview_test_users_cleanup_cron'] ?? array(), true ) );
cv_t_reset();
for ( $i = 1; $i <= 25; $i++ ) {
	cv_t_entry( 'gf', $i, 2 * DAY_IN_SECONDS );
	checkview_queue_entry_cleanup( 'gf', $i );
	cv_t_age( $p . 'gf_' . $i, DAY_IN_SECONDS );
	wp_schedule_single_event( 5000 + $i, 'checkview_gf_deferred_entry_delete', array( $i ) );
}
wp_schedule_single_event( 9999, 'checkview_gf_deferred_entry_delete', array( 999 ) ); // Unrelated.
call_user_func( 'checkview_sweep_entry_cleanups_daily', '' );
check( 'daily: takes more than the per-test limit', 25 === count( $GLOBALS['cv_t']['deleted'] ) );
check( 'daily: stale cron events removed, others kept', array( 'checkview_gf_deferred_entry_delete|[999]' ) === array_keys( $GLOBALS['cv_t']['cron'] ) );

// 13. The real code is wired the way these stubs assume.
$functions = file_get_contents( dirname( __DIR__ ) . '/includes/checkview-functions.php' );
foreach ( array( 'gf', 'ff', 'nf' ) as $t ) {
	check( "source: $t handler lives only in the backstop file", false === strpos( $functions, 'function checkview_' . $t . '_run_deferred_entry_delete(' ) && function_exists( 'checkview_' . $t . '_run_deferred_entry_delete' ) );
	check( "source: $t handler is hooked to its cron event", in_array( 'checkview_' . $t . '_run_deferred_entry_delete', $GLOBALS['cv_t_actions'][ 'checkview_' . $t . '_deferred_entry_delete' ] ?? array(), true ) );
}
check( 'source: functions file loads the backstop', false !== strpos( $functions, "require_once __DIR__ . '/checkview-entry-cleanup.php';" ) );
$helpers = array(
	'nf' => 'class-checkview-ninja-forms-helper.php',
	'gf' => 'class-checkview-gforms-helper.php',
	'ff' => 'class-checkview-fluent-forms-helper.php',
);
foreach ( $helpers as $t => $file ) {
	$src = file_get_contents( dirname( __DIR__ ) . '/includes/formhelpers/' . $file );
	$q   = strpos( $src, "checkview_queue_entry_cleanup( '$t'" );
	$s   = strpos( $src, "'checkview_{$t}_deferred_entry_delete'" );
	$e   = strpos( $src, '} else {', (int) $s );
	check( "source: $t helper queues inside the deferred branch", false !== $q && false !== $s && $q > $s && $q < $e );
	$c = strpos( $src, 'checkview_complete_test( $checkview_test_id );', (int) $s );
	$w = strpos( $src, 'checkview_sweep_entry_cleanups();', (int) $s );
	check( "source: $t helper sweeps after completing the test", false !== $c && false !== $w && $w > $c );
}

$GLOBALS['cv_t_done'] = true;
echo "\n{$GLOBALS['cv_t_pass']} passed, {$GLOBALS['cv_t_fail']} failed\n";
exit( $GLOBALS['cv_t_fail'] ? 1 : 0 );
