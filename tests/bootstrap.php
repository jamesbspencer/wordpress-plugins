<?php
/**
 * Start the WordPress test library with the plugin's required plugins active.
 * With PLUGIN_LOAD=1, the plugin being tested is active too.
 */

$tests_dir = getenv( 'WP_TESTS_DIR' );
require_once $tests_dir . '/includes/functions.php';

$slugs = array_filter( explode( ',', getenv( 'PLUGIN_REQUIRES' ) ) );
if ( '1' === getenv( 'PLUGIN_LOAD' ) ) {
    $slugs[] = getenv( 'PLUGIN_UNDER_TEST' );
}

// Find each plugin's main file, which is not always named after its folder.
$active = array();
foreach ( $slugs as $slug ) {
    foreach ( glob( getenv( 'WP_TEST_ROOT' ) . "wp-content/plugins/$slug/*.php" ) as $file ) {
        if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*Plugin Name:/mi', file_get_contents( $file, false, null, 0, 8192 ) ) ) {
            $active[] = $slug . '/' . basename( $file );
            continue 2;
        }
    }
    echo "Error: no plugin found in $slug\n";
    exit( 1 );
}
// WordPress loads active plugins in alphabetical order.
sort( $active );
$GLOBALS['wp_tests_options'] = array( 'active_plugins' => $active );

require $tests_dir . '/includes/bootstrap.php';
