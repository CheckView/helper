<?php
/**
 * Tests that the helper skips OPcache invalidation when the host restricts
 * the OPcache API.
 *
 * With opcache.restrict_api set (Pressable sets it), PHP allows the OPcache
 * API only to requests whose script path starts with that value. Every other
 * opcache_invalidate() call writes "Zend OPcache API is restricted" to the
 * PHP log, so a plugin update logged one warning per file and then claimed
 * the files were invalidated.
 *
 * The two functions under test are read from checkview.php and run in a test
 * namespace, where ini_get(), opcache_invalidate(), error_log() and
 * plugin_dir_path() are stubbed (unqualified calls resolve to the namespace
 * first). Runs with plain PHP (8.0+) from the plugin root:
 *
 *     php tests/opcache-restrict-test.php
 *
 * Exits non-zero when any assertion fails.
 *
 * @package CheckView
 */

// phpcs:disable -- Test script with stubs; not shipped (see .distignore).

namespace CheckViewOpcacheTest;

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit( 1 );
}

$ini         = array();
$invalidated = array();
$logged      = array();

function function_exists( $name ) {
	return 'opcache_invalidate' === $name ? true : \function_exists( $name );
}
function ini_get( $name ) {
	global $ini;
	return $ini[ $name ] ?? '';
}
function opcache_invalidate( $file, $force = false ) {
	global $invalidated;
	$invalidated[] = $file;
	return true;
}
function error_log( $message ) {
	global $logged;
	$logged[] = $message;
	return true;
}
function plugin_dir_path( $file ) {
	return $GLOBALS['fixture_dir'] . '/';
}

/** The source of a top-level function in checkview.php. */
function function_source( $code, $name ) {
	$tokens = \PhpToken::tokenize( $code );
	$count  = \count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		if ( T_FUNCTION !== $tokens[ $i ]->id ) {
			continue;
		}
		$j = $i + 1;
		while ( T_WHITESPACE === $tokens[ $j ]->id ) {
			++$j;
		}
		if ( $name !== $tokens[ $j ]->text ) {
			continue;
		}
		$depth = 0;
		$out   = '';
		for ( $k = $i; $k < $count; $k++ ) {
			$out .= $tokens[ $k ]->text;
			if ( '{' === $tokens[ $k ]->text ) {
				++$depth;
			} elseif ( '}' === $tokens[ $k ]->text ) {
				--$depth;
				if ( 0 === $depth ) {
					return $out;
				}
			}
		}
	}
	throw new \RuntimeException( "function $name not found in checkview.php" );
}

$source = file_get_contents( __DIR__ . '/../checkview.php' );
eval(
	"namespace CheckViewOpcacheTest;\nuse RecursiveIteratorIterator, RecursiveDirectoryIterator, FilesystemIterator;\n"
	. function_source( $source, 'checkview_invalidate_opcache' ) . "\n"
	. function_source( $source, 'checkview_opcache_api_allowed' )
);

$failures = 0;
function check( $label, $condition ) {
	global $failures;
	if ( $condition ) {
		echo "ok   - $label\n";
	} else {
		echo "FAIL - $label\n";
		++$failures;
	}
}

// The rule itself, as PHP applies it to SCRIPT_FILENAME.
check( 'no restriction allows any request', checkview_opcache_api_allowed( '', '/srv/htdocs/index.php' ) );
check( 'no restriction allows a request with no script path', checkview_opcache_api_allowed( '', '' ) );
check( 'a restricted path refuses a request outside it', ! checkview_opcache_api_allowed( '/srv/admin/', '/srv/htdocs/index.php' ) );
check( 'a restricted path allows a request under it', checkview_opcache_api_allowed( '/srv/htdocs/', '/srv/htdocs/wp-cron.php' ) );
check( 'a restriction refuses a request with no script path', ! checkview_opcache_api_allowed( '/srv/htdocs/', '' ) );
check( 'the match is a byte prefix, as in PHP (no directory boundary)', checkview_opcache_api_allowed( '/srv/htdocs', '/srv/htdocs2/x.php' ) );

// The invalidation, over a fixture plugin folder with two PHP files.
$GLOBALS['fixture_dir'] = sys_get_temp_dir() . '/checkview-opcache-' . getmypid();
register_shutdown_function(
	function () {
		$dir = $GLOBALS['fixture_dir'];
		foreach ( array( '/checkview.php', '/includes/a.php', '/readme.txt' ) as $file ) {
			@unlink( $dir . $file );
		}
		@rmdir( $dir . '/includes' );
		@rmdir( $dir );
	}
);
@mkdir( $GLOBALS['fixture_dir'] . '/includes', 0777, true );
file_put_contents( $GLOBALS['fixture_dir'] . '/checkview.php', '<?php' );
file_put_contents( $GLOBALS['fixture_dir'] . '/includes/a.php', '<?php' );
file_put_contents( $GLOBALS['fixture_dir'] . '/readme.txt', 'x' );

$_SERVER['SCRIPT_FILENAME'] = '/srv/htdocs/index.php';

$ini = array( 'opcache.restrict_api' => '/srv/opcache-admin/' );
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache( 'version change 2.6.3 -> 2.6.4' );
check( 'restricted: no opcache_invalidate() call', array() === $invalidated );
check( 'restricted: one log line', 1 === count( $logged ) );
check( 'restricted: the log line says nothing was invalidated, with the reason', isset( $logged[0] ) && str_contains( $logged[0], 'OPcache not invalidated' ) && str_contains( $logged[0], 'version change 2.6.3 -> 2.6.4' ) );

$_SERVER['SCRIPT_FILENAME'] = 'C:\\inetpub\\site\\index.php';
$ini = array( 'opcache.restrict_api' => 'C:\\inetpub\\site\\' );
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache( 'windows path' );
check( 'a backslash path is compared raw, not unslashed', 2 === count( $invalidated ) );
// Under the CLI the real path is compared, so an existing path with ".." is
// resolved first. sys_get_temp_dir() can itself be a symlink (macOS).
$real_dir = realpath( $GLOBALS['fixture_dir'] );
$_SERVER['SCRIPT_FILENAME'] = $GLOBALS['fixture_dir'] . '/includes/../checkview.php';
$ini = array( 'opcache.restrict_api' => $real_dir . '/checkview.php' );
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache( 'cli real path' );
check( 'CLI: only the resolved path matches this restriction, and it is used', 2 === count( $invalidated ) );

$ini = array( 'opcache.restrict_api' => $GLOBALS['fixture_dir'] . '/includes/' );
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache( 'cli raw path' );
check( 'CLI: a prefix only the raw path matches is refused, as in PHP', array() === $invalidated );

$_SERVER['SCRIPT_FILENAME'] = '/srv/htdocs/index.php';

$ini = array();
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache( 'plugin activation' );
check( 'unrestricted: both PHP files invalidated', 2 === count( $invalidated ) );
check( 'unrestricted: the log line counts them', isset( $logged[0] ) && str_contains( $logged[0], 'OPcache invalidated 2 PHP files' ) && str_contains( $logged[0], 'plugin activation' ) );

$ini = array( 'opcache.restrict_api' => '/srv/htdocs/' );
$invalidated = array();
$logged      = array();
checkview_invalidate_opcache();
check( 'allowed path: files invalidated', 2 === count( $invalidated ) );
check( 'allowed path: an empty reason logs "unspecified"', isset( $logged[0] ) && str_contains( $logged[0], 'reason: unspecified' ) );

echo $failures ? "\n$failures failure(s)\n" : "\nAll passed\n";
exit( $failures ? 1 : 0 );
