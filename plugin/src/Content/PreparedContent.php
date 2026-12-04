<?php

namespace NexoForge\Content;

/**
 * Result of ContentPipeline::prepare(): markup that passed validation, the URL check, sanitizing,
 * serialization and the trial render, plus what a later apply needs to know about the page it was
 * prepared against.
 */
final class PreparedContent {

	/**
	 * @param string       $markup        Block markup, exactly the bytes ContentWriter::apply() stores.
	 * @param list<string> $warnings      Third-party PHP diagnostics ignored by the trial render.
	 * @param string|null  $base_sha256   sha256 of the target's post_content when this was prepared; null for a new page.
	 */
	public function __construct(
		public readonly string $markup,
		public readonly array $warnings = array(),
		public readonly ?string $base_sha256 = null
	) {}

	/** Fingerprint of stored post content, the staleness signal (compare with base_sha256). */
	public static function fingerprint( string $post_content ): string {
		return hash( 'sha256', $post_content );
	}
}
