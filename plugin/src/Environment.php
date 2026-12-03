<?php

namespace NexoForge;

/**
 * Facts about the WordPress environment NexoForge runs in.
 */
final class Environment {

	public const DIVI_MIN_VERSION = '5.0';

	/**
	 * True when the active theme (or the parent of the active child theme) is Divi 5+.
	 */
	public static function is_divi5_active(): bool {
		$theme = wp_get_theme( get_template() );

		// Match the theme name, not the folder, so a renamed Divi folder still counts.
		return $theme->exists()
			&& 'Divi' === $theme->get( 'Name' )
			&& version_compare( (string) $theme->get( 'Version' ), self::DIVI_MIN_VERSION, '>=' );
	}
}
