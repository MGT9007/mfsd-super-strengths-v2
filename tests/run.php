<?php
/**
 * Plain-PHP test runner for Super Strengths' pure code (no WordPress). Run: php tests/run.php
 */
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['__ss_tests'] = array();
function t( string $name, callable $fn ): void { $GLOBALS['__ss_tests'][] = array( $name, $fn ); }
function eq( $a, $b, string $msg = '' ): void {
    if ( $a !== $b ) throw new Exception( ( $msg ? "$msg: " : '' ) . 'expected ' . var_export( $b, true ) . ', got ' . var_export( $a, true ) );
}
function has( string $haystack, string $needle, string $msg = '' ): void {
    if ( strpos( $haystack, $needle ) === false ) throw new Exception( ( $msg ? "$msg: " : '' ) . "missing '$needle'" );
}
function hasnt( string $haystack, string $needle, string $msg = '' ): void {
    if ( strpos( $haystack, $needle ) !== false ) throw new Exception( ( $msg ? "$msg: " : '' ) . "should not contain '$needle'" );
}

$f = dirname( __DIR__ ) . '/includes/class-ss-content.php';
if ( file_exists( $f ) ) require_once $f;
foreach ( glob( __DIR__ . '/test-*.php' ) as $tf ) require $tf;

$fail = 0;
foreach ( $GLOBALS['__ss_tests'] as [ $name, $fn ] ) {
    try { $fn(); echo "PASS $name\n"; }
    catch ( Throwable $e ) { $fail++; echo "FAIL $name — " . $e->getMessage() . "\n"; }
}
echo ( $fail ? "$fail failed" : 'all passed' ) . ' (' . count( $GLOBALS['__ss_tests'] ) . " tests)\n";
exit( $fail ? 1 : 0 );
