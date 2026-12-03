<?php
/**
 * Removes NexoForge's OAuth data (tables, schema option, cron) when the plugin is deleted.
 * Connector key, AI user and settings are left as they are.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/vendor/autoload_packages.php';

\NexoForge\OAuth\Schema::drop();
