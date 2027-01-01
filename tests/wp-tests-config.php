<?php
/**
 * WordPress test library settings. bin/test.sh sets the environment variables.
 */

define( 'ABSPATH', getenv( 'WP_TEST_ROOT' ) );

define( 'DB_NAME', getenv( 'DB_NAME' ) ?: 'wordpress_test' );
define( 'DB_USER', getenv( 'DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', false === getenv( 'DB_PASSWORD' ) ? 'root' : getenv( 'DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'DB_HOST' ) ?: '127.0.0.1' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
$table_prefix = 'wptests_';

define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Site' );
define( 'WP_PHP_BINARY', PHP_BINARY );
