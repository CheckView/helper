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
		return false; // Same as WordPress: the INSERT hits the unique key.
	}
	$GLOBALS['cv_t']['options'][ $name ] = array(
		'id'       => $GLOBALS['cv_t']['next_id']++,
		'value'    => $value,
		'autoload' => $autoload,
	);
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
		list( $table, $like, $limit ) = $q['args'];
		if ( 'wp_options' !== $table ) {
			throw new Exception( 'wrong table' );
		}
		$prefix = stripcslashes( substr( $like, 0, -1 ) ); // Undo esc_like, drop the %.
		$rows   = array();
		foreach ( $GLOBALS['cv_t']['options'] as $name => $o ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				$rows[ $o['id'] ] = (object) array( 'option_name' => $name, 'option_value' => $o['value'] );
			}
		}
		ksort( $rows );
		return array_slice( array_values( $rows ), 0, (int) $limit );
	}
}
$GLOBALS['wpdb'] = new CV_T_WPDB();

/*
 * The plugins' deferred-delete handlers live in checkview-functions.php. These
 * copies record the call and, like the real ones, forget the record first
 * (that the real ones do is checked against the source further down).
 */
function checkview_gf_run_deferred_entry_delete( $entry_id ) {
	checkview_forget_entry_cleanup( 'gf', $entry_id );
	$GLOBALS['cv_t']['deleted'][] = 'gf:' . $entry_id;
}
function checkview_ff_run_deferred_entry_delete( $entry_id = 0, $form_id = 0 ) {
	checkview_forget_entry_cleanup( 'ff', $entry_id );
	$GLOBALS['cv_t']['deleted'][] = 'ff:' . $entry_id . ',' . $form_id;
}
function checkview_nf_run_deferred_entry_delete( $entry_id = 0 ) {
	checkview_forget_entry_cleanup( 'nf', (int) $entry_id );
	$GLOBALS['cv_t']['deleted'][] = 'nf:' . $entry_id;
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
check( 'same entry twice is one record', false === checkview_queue_entry_cleanup( 'nf', 7288 ) && 2 === count( $GLOBALS['cv_t']['options'] ) );
check( 'unknown type refused', false === checkview_queue_entry_cleanup( 'cf7', 9 ) );
check( 'zero id refused', false === checkview_queue_entry_cleanup( 'gf', 0 ) );
check( 'negative id refused', false === checkview_queue_entry_cleanup( 'gf', -4 ) );
check( 'refusals add nothing', 2 === count( $GLOBALS['cv_t']['options'] ) );

// 2. Records not yet due stay: the normal cron event still has its 15 minutes.
cv_t_reset();
checkview_queue_entry_cleanup( 'nf', 10 );
cv_t_age( $p . 'nf_10', 16 * MINUTE_IN_SECONDS );
check( 'not due: nothing handled', 0 === checkview_sweep_entry_cleanups() );
check( 'not due: record kept', isset( $GLOBALS['cv_t']['options'][ $p . 'nf_10' ] ) );
check( 'not due: no delete', array() === $GLOBALS['cv_t']['deleted'] );

// 3. Due records are deleted through the plugin handlers, and stale cron events go.
cv_t_reset();
wp_schedule_single_event( 1000, 'checkview_nf_deferred_entry_delete', array( 10 ) );
wp_schedule_single_event( 1001, 'checkview_gf_deferred_entry_delete', array( 20 ) );
wp_schedule_single_event( 1002, 'checkview_ff_deferred_entry_delete', array( 30, 4 ) );
wp_schedule_single_event( 1003, 'checkview_nf_deferred_entry_delete', array( 99 ) ); // Unrelated entry.
checkview_queue_entry_cleanup( 'nf', 10 );
checkview_queue_entry_cleanup( 'gf', 20 );
checkview_queue_entry_cleanup( 'ff', 30, 4 );
foreach ( array( 'nf_10', 'gf_20', 'ff_30' ) as $n ) {
	cv_t_age( $p . $n, 25 * MINUTE_IN_SECONDS );
}
check( 'due: three handled', 3 === checkview_sweep_entry_cleanups() );
check( 'due: handlers got the right args', array( 'nf:10', 'gf:20', 'ff:30,4' ) === $GLOBALS['cv_t']['deleted'] );
check( 'due: records removed', array() === $GLOBALS['cv_t']['options'] );
check( 'due: their cron events removed', array( 'checkview_nf_deferred_entry_delete|[99]' ) === array_keys( $GLOBALS['cv_t']['cron'] ) );
check( 'due: one log line', 1 === count( $GLOBALS['cv_t']['logs'] ) && false !== strpos( $GLOBALS['cv_t']['logs'][0], '3 overdue test entries' ) );

// 4. Mixed: only the due ones go, oldest first, limit respected.
cv_t_reset();
for ( $i = 1; $i <= 30; $i++ ) {
	checkview_queue_entry_cleanup( 'nf', $i );
	cv_t_age( $p . 'nf_' . $i, 2 * HOUR_IN_SECONDS );
}
check( 'limit: first sweep handles 20', 20 === checkview_sweep_entry_cleanups() );
check( 'limit: oldest first', 'nf:1' === $GLOBALS['cv_t']['deleted'][0] && 'nf:20' === $GLOBALS['cv_t']['deleted'][19] );
check( 'limit: second sweep handles the other 10', 10 === checkview_sweep_entry_cleanups() );
check( 'limit: nothing left', array() === $GLOBALS['cv_t']['options'] );

// 5. Records that are not ours by shape are left alone.
cv_t_reset();
add_option( $p . 'nf_abc', '1|0' );
add_option( $p . 'xx_5', '1|0' );
add_option( $p . 'nf_05', '1|0' ); // Leading zero: not an ID this code writes.
check( 'foreign shapes: nothing handled', 0 === checkview_sweep_entry_cleanups() );
check( 'foreign shapes: kept', 3 === count( $GLOBALS['cv_t']['options'] ) );

// 6. Two sweeps at once: the one that loses the delete does not delete the entry again.
cv_t_reset();
checkview_queue_entry_cleanup( 'nf', 41 );
cv_t_age( $p . 'nf_41', HOUR_IN_SECONDS );
$GLOBALS['cv_t']['steal'] = array( $p . 'nf_41' );
check( 'race: loser handles nothing', 0 === checkview_sweep_entry_cleanups() );
check( 'race: loser calls no handler', array() === $GLOBALS['cv_t']['deleted'] );

// 7. Normal path: the cron handler runs first and forgets the record.
cv_t_reset();
checkview_queue_entry_cleanup( 'ff', 77, 2 );
checkview_ff_run_deferred_entry_delete( 77, 2 );
check( 'cron path: record forgotten', array() === $GLOBALS['cv_t']['options'] );
check( 'cron path: later sweep has nothing to do', 0 === checkview_sweep_entry_cleanups() );

// 8. Daily event: registered, and the empty string do_action passes is ignored.
check( 'daily: hooked to the helper cleanup event', in_array( 'checkview_sweep_entry_cleanups_daily', $GLOBALS['cv_t_actions']['checkview_test_users_cleanup_cron'] ?? array(), true ) );
cv_t_reset();
for ( $i = 1; $i <= 25; $i++ ) {
	checkview_queue_entry_cleanup( 'gf', $i );
	cv_t_age( $p . 'gf_' . $i, 86400 );
}
call_user_func( 'checkview_sweep_entry_cleanups_daily', '' );
check( 'daily: takes more than the per-test limit', 25 === count( $GLOBALS['cv_t']['deleted'] ) );

// 9. The real code is wired the way these stubs assume.
$functions = file_get_contents( dirname( __DIR__ ) . '/includes/checkview-functions.php' );
foreach ( array( 'gf', 'ff', 'nf' ) as $t ) {
	$start = strpos( $functions, 'function checkview_' . $t . '_run_deferred_entry_delete(' );
	$body  = false === $start ? '' : substr( $functions, $start, 600 );
	check( "source: $t handler forgets its record", false !== strpos( $body, "checkview_forget_entry_cleanup( '$t', \$entry_id )" ) );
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
