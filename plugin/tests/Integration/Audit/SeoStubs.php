<?php
/**
 * Minimal stand-ins for the two public template resolvers of the SEO plugins (the real plugins are
 * not installed in the test stack). They resolve the usual variables only. Loaded by SeoTest.
 */

namespace {
	if ( ! class_exists( 'WPSEO_Replace_Vars', false ) ) {
		class WPSEO_Replace_Vars {
			public function replace( $text, $args, $omit = array() ) {
				$post = (object) $args;
				return strtr( (string) $text, array( '%%title%%' => $post->post_title, '%%sep%%' => '-', '%%sitename%%' => 'Site' ) );
			}
		}
	}
}

namespace RankMath {
	if ( ! class_exists( 'RankMath\Helper', false ) ) {
		class Helper {
			public static function replace_vars( $content, $args = array(), $exclude = array() ) {
				$post = (object) $args;
				return strtr( (string) $content, array( '%title%' => $post->post_title, '%sep%' => '-', '%sitename%' => 'Site' ) );
			}
		}
	}
}
