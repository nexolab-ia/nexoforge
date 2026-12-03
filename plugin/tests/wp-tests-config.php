<?php
/**
 * WordPress test-suite configuration for the local Docker stack.
 * Uses the core files of the running site and a dedicated test database.
 */

define( 'ABSPATH', '/var/www/html/' );
define( 'WP_DEFAULT_THEME', getenv( 'NEXOFORGE_TESTS_WITHOUT_DIVI' ) ? 'twentytwentyfive' : 'Divi' );
define( 'WP_DEBUG', true );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'wordpress_test' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'root' );
define( 'DB_HOST', 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_';

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'NexoForge Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
