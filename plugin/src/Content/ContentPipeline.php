<?php

namespace NexoForge\Content;

use NexoForge\Divi\Gateway;
use WP_Error;
use WP_Post;

/**
 * Tree → markup: the one pipeline behind create-content, update-content and (later) proposals.
 * Validates, refuses unsafe URLs, sanitizes, serializes, enforces the 2 MB limit and trial-renders.
 * Stores and snapshots nothing; ContentWriter::apply() does that with the prepared markup.
 */
final class ContentPipeline {

	/** Offending values listed in an unsafe-URL error: enough to fix by hand without flooding the reply; the rest is only counted. */
	private const MAX_UNSAFE_LINES = 50;

	/**
	 * @param mixed        $tree   The tree as the caller sent it (validated here).
	 * @param WP_Post|null $target Page being updated (null for a new page): its stored content decides which
	 *                             layout references and builderVersions are kept and whether the render is skipped.
	 * @return PreparedContent|WP_Error
	 */
	public function prepare( $tree, ?WP_Post $target = null ) {
		$stored_content = $target ? (string) $target->post_content : '';
		$base           = $target ? PreparedContent::fingerprint( $stored_content ) : null;

		$gateway   = new Gateway();
		$validator = StepTimer::measure( 'setup', static fn() => TreeValidator::from_gateway( $gateway ) );
		if ( is_wp_error( $validator ) ) {
			return $validator;
		}
		// Without unfiltered_html, unsafe URLs are all reported by unsafe_urls() below (same filter as sanitize()).
		$can_unfiltered = current_user_can( 'unfiltered_html' );
		$errors         = StepTimer::measure( 'validate', static fn() => $validator->validate( $tree, TreeSerializer::layout_references( $stored_content ), $can_unfiltered ) );
		if ( array() !== $errors ) {
			return new WP_Error(
				'nexoforge_invalid_tree',
				sprintf(
					/* translators: %d: number of problems. */
					_n( 'The content tree has %d problem:', 'The content tree has %d problems:', count( $errors ), 'nexoforge' ),
					count( $errors )
				) . "\n- " . implode( "\n- ", $errors )
			);
		}

		// A value the URL protocol filter would change is refused, not silently corrected. Nothing has
		// been stored or snapshotted yet (callers save only after prepare() succeeds).
		if ( ! $can_unfiltered ) {
			$unsafe = StepTimer::measure( 'unsafe_urls', static fn() => TreeSerializer::unsafe_urls( (array) $tree ) );
			if ( array() !== $unsafe ) {
				return $this->unsafe_urls_error( $unsafe );
			}
		}

		// Block attributes are JSON-escaped, so WordPress's own kses never sees the HTML inside
		// them; strip it here the way kses would for a user without unfiltered_html.
		$tree   = StepTimer::measure( 'sanitize', static fn() => TreeSerializer::sanitize( TreeSerializer::global_colors( (array) $tree ), $can_unfiltered ) );
		// A client-supplied builderVersion survives only when the page being updated already stores it.
		$markup = StepTimer::measure( 'serialize', static fn() => TreeSerializer::serialize( $tree, $gateway->version(), TreeSerializer::builder_versions( $stored_content ) ) );
		if ( strlen( $markup ) > TreeValidator::MAX_BYTES ) {
			return self::too_large();
		}
		// Markup byte-identical to what the post stores is what the site already renders (S12.2): validation,
		// the URL check and sanitizing above still ran, and the render is the single most expensive step.
		// Anything that differs, and every create, is rendered below.
		if ( '' !== $stored_content && $markup === $stored_content ) {
			return new PreparedContent( $markup, array(), $base );
		}
		$trial  = new TrialRender();
		$result = StepTimer::measure( 'trial_render', static fn() => $trial->run( $markup ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Warnings from other plugins' code are not a reason to refuse the save: pass them on.
		return new PreparedContent( $markup, $trial->warnings(), $base );
	}

	public static function too_large(): WP_Error {
		return new WP_Error( 'nexoforge_tree_too_large', __( 'The content is larger than 2 MB. Split it into several pages.', 'nexoforge' ) );
	}

	/**
	 * @param list<array{path:string,scheme:string}> $unsafe
	 */
	private function unsafe_urls_error( array $unsafe ): WP_Error {
		$lines = array();
		foreach ( array_slice( $unsafe, 0, self::MAX_UNSAFE_LINES ) as $item ) {
			/* translators: %s: URL scheme such as javascript. */
			$lines[] = $item['path'] . ': ' . sprintf( __( '%s: is not allowed', 'nexoforge' ), $item['scheme'] );
		}
		if ( count( $unsafe ) > self::MAX_UNSAFE_LINES ) {
			/* translators: %d: number of values not listed. */
			$lines[] = sprintf( __( '…and %d more', 'nexoforge' ), count( $unsafe ) - self::MAX_UNSAFE_LINES );
		}
		return new WP_Error(
			'nexoforge_unsafe_url',
			sprintf(
				/* translators: %d: number of values. */
				_n( 'Nothing was saved: %d value has a protocol that is not allowed.', 'Nothing was saved: %d values have a protocol that is not allowed.', count( $unsafe ), 'nexoforge' ),
				count( $unsafe )
			) . ' ' . __( 'Under URL attributes (url, linkUrl, src, srcset, href, background image/video…) use http, https, mailto, tel, a /relative/path, #anchor or ?query; in other text values never start a value with javascript:, vbscript:, file:, blob:, filesystem:, view-source: or a data: URL.', 'nexoforge' )
			. "\n- " . implode( "\n- ", $lines )
		);
	}
}
