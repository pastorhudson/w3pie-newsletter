<?php
/**
 * Tiny test runner, so tests need nothing beyond PHP itself.
 *
 * Run from the plugin folder:  php tests/run.php
 */

require __DIR__ . '/bootstrap.php';

final class T {
	public static $passed = 0;
	public static $failed = array();
	public static $current = '';

	public static function ok( $cond, $msg = '' ) {
		if ( $cond ) {
			++self::$passed;
		} else {
			self::$failed[] = self::$current . ': ' . $msg;
		}
	}

	public static function same( $expected, $actual, $msg = '' ) {
		self::ok( $expected === $actual, $msg . ' expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

$files = glob( __DIR__ . '/test-*.php' );
sort( $files );
foreach ( $files as $file ) {
	$tests = require $file;
	foreach ( $tests as $name => $fn ) {
		T::$current = basename( $file, '.php' ) . ' > ' . $name;
		try {
			$fn();
		} catch ( \Throwable $e ) {
			T::$failed[] = T::$current . ': threw ' . get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
		}
	}
}

foreach ( T::$failed as $f ) {
	fwrite( STDERR, "FAIL $f\n" );
}
printf( "%d passed, %d failed\n", T::$passed, count( T::$failed ) );
exit( T::$failed ? 1 : 0 );
