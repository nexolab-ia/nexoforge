<?php

namespace NexoForge\Audit;

use NexoForge\Content\Posts;
use NexoForge\Content\TreeSerializer;
use NexoForge\Divi\Gateway;
use NexoForge\Mcp\Server;
use NexoForge\Proposals\Abilities as ProposalAbilities;
use NexoForge\Proposals\Proposals;
use WP_Error;

/**
 * audit-content: a read-only audit of a page, post or Divi project, or of the tree a proposal
 * would apply. It reads exactly what get-content / get-proposal return, with the same permissions,
 * and makes no outbound request. Exposed only through the NexoForge MCP server (no meta.mcp.public).
 */
final class Abilities {

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		wp_register_ability(
			'nexoforge/audit-content',
			array(
				'label'               => __( 'Audit content', 'nexoforge' ),
				'description'         => self::description(),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'       => array( 'type' => 'integer', 'description' => __( 'ID of the page, post or project to audit.', 'nexoforge' ) ),
						'proposal' => array( 'type' => 'integer', 'description' => __( 'ID of one of your proposals: audits the content it proposes.', 'nexoforge' ) ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'audit' ),
				'permission_callback' => array( $this, 'can_audit' ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			)
		);
	}

	/**
	 * The tool description, in small translatable sentences; the check list comes from Engine::CHECKS.
	 */
	public static function description(): string {
		$checks = array(
			'heading-h1'   => __( 'more than one H1 is a warning; none is only a notice, because the theme\'s page title may already be the H1', 'nexoforge' ),
			'heading-skip' => __( 'a heading level that skips, for example h2 to h4: warning', 'nexoforge' ),
			'image-alt'    => __( 'image without alt text: error, also inside rich text; decorative images cannot be detected', 'nexoforge' ),
			'link-text'    => __( 'button or link with no text: error; generic text such as "click here" or "leer más": warning', 'nexoforge' ),
			'button-url'   => __( 'button with text but no link: warning; the submit button of a contact form is exempt, it has no link', 'nexoforge' ),
			'seo-title'        => __( 'the SEO title (the SEO plugin\'s title when it has one, else the page title) missing: error; outside 30-60 characters: notice when short, warning when long', 'nexoforge' ),
			'meta-description' => __( 'no meta description: notice when no SEO plugin is active (WordPress adds none), warning when one is active and it is empty; outside 70-160 characters: notice', 'nexoforge' ),
			'slug'             => __( 'a numeric slug, a "-2" style duplicate suffix, more than 75 characters, or no slug on a published page: notice', 'nexoforge' ),
			'noindex'          => __( 'the page set to noindex by the SEO plugin, or the site discouraging search engines: warning, saying which', 'nexoforge' ),
			'image-weight'     => sprintf(
				/* translators: 1: notice size in KB, 2: warning size in MB, 3: width in pixels. */
				__( 'an image of this site\'s media library heavier than %1$d KB: notice, heavier than %2$d MB: warning; a full-size original wider than %3$d px, or a heavy large original when a smaller registered size exists: notice', 'nexoforge' ),
				(int) ( Performance::NOTICE_BYTES / 1024 ),
				(int) ( Performance::WARNING_BYTES / 1048576 ),
				Performance::MAX_WIDTH
			),
			'page-size'        => sprintf(
				/* translators: 1: section threshold, 2: module threshold. */
				__( 'more than %1$d sections or more than %2$d modules on the page: notice, suggesting to split it', 'nexoforge' ),
				Performance::MAX_SECTIONS,
				Performance::MAX_MODULES
			),
			'long-text'    => sprintf(
				/* translators: %d: word threshold of the long-text check. */
				__( 'a body with more than %d words and no h2-h6: notice', 'nexoforge' ),
				Engine::LONG_TEXT_WORDS
			),
		);
		$list = array();
		foreach ( Engine::CHECKS as $check ) {
			$list[] = $check . ' (' . ( $checks[ $check ] ?? '' ) . ')';
		}
		$parts = array(
			__( 'Audits the structure and basic accessibility of a page, post or Divi project (send id) or of the content tree one of your proposals would apply (send proposal), without changing anything and without any outside request.', 'nexoforge' ),
			__( 'Send exactly one of id or proposal.', 'nexoforge' ),
			__( 'Returns {target: {type, id, title}, counts: {error, warning, notice}, findings, checks, truncated, seo, performance}.', 'nexoforge' ),
			__( 'seo says what was read for the page checks: {plugin: yoast, rankmath, seopress or none, title_source, description_source}, where a source is seo-meta (set on the page), seo-default (the plugin\'s default for the content type), excerpt, post-title, proposal-title, none or not-read, with an -unresolved suffix when the value is a template whose variables could not be replaced (its length is then not judged).', 'nexoforge' ),
			__( 'SEO data of Yoast SEO, Rank Math and SEOPress is only read, never written, and nothing is requested from outside; a proposal that creates a page has no stored SEO data, so only its proposed title is checked.', 'nexoforge' ),
			__( 'performance is {sections, modules, images: {total, local, external, unresolved}, image_bytes_known}: the section and module counts (rows and columns are not modules) and the images the content uses (image modules, Blurb images, images in rich text, background images), where local images are in this site\'s media library and are the only ones judged, external ones are http or https addresses on another site, and unresolved ones are everything else (on this site but not in the media library, beyond the first lookups, or not an http or https address such as data: or file:, or a path that does not start with /; a root-relative path such as /wp-content/uploads/… is looked up in the media library like a full address); image_bytes_known is the total size of the distinct local image files whose size is known (a file used several times counts once, and gets one finding at its first use that says how many times it is used; the images counts are per use). Images are only matched to the media library (file size and dimensions from its metadata): nothing is downloaded and nothing is rendered.', 'nexoforge' ),
			__( 'Each finding is {check, severity (error, warning or notice), path (the module path used in proposal summaries, empty for the whole page), module: {name, label}, message, fix}.', 'nexoforge' ),
			sprintf(
				/* translators: %d: maximum findings returned. */
				__( 'Findings are in page order, then in the order of checks; at most %d are returned and truncated is true when there were more (counts always cover all of them).', 'nexoforge' ),
				Engine::MAX_FINDINGS
			),
			/* translators: %s: list of checks, each with what it reports. */
			sprintf( __( 'checks lists the checks that ran: %s.', 'nexoforge' ), implode( '; ', $list ) ),
			__( 'Headings are the titles of Heading, Blurb and Call to action modules, with their effective level (the level set on the module, or else the default Divi renders: Heading h1, Blurb h4, Call to action h2), and the h1-h6 inside rich text; rich text is the body of Text, Blurb and Call to action modules.', 'nexoforge' ),
			__( 'A proposal target is {type: "proposal", id, title, operation, target_id}.', 'nexoforge' ),
			__( 'A proposal that deletes content or carries no content cannot be audited and is refused.', 'nexoforge' ),
			__( 'Content that is not Divi 5 comes back with no findings and a note.', 'nexoforge' ),
			__( 'Fix what it finds with update-content (a proposal on sites that work with proposals), then audit again.', 'nexoforge' ),
		);
		return implode( ' ', $parts );
	}

	/**
	 * The permission of get-content for an id (read_post) and of get-proposal for a proposal (the AI
	 * user, its own proposals; someone else's reported as missing).
	 *
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_audit( $input = null ) {
		$input = (array) $input;
		if ( isset( $input['id'] ) === isset( $input['proposal'] ) ) {
			return new WP_Error( 'nexoforge_invalid_input', __( 'Send exactly one of id (a page, post or project) or proposal (a proposal ID).', 'nexoforge' ) );
		}
		if ( isset( $input['proposal'] ) ) {
			return ( new ProposalAbilities() )->can_get( array( 'id' => (int) $input['proposal'] ) );
		}
		$post = Posts::readable( (int) $input['id'] );
		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function audit( $input = array() ) {
		$allowed = $this->can_audit( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		return isset( $input['proposal'] ) ? $this->audit_proposal( (int) $input['proposal'] ) : $this->audit_post( (int) $input['id'] );
	}

	/** @return array<string,mixed>|WP_Error */
	private function audit_post( int $id ) {
		$post   = Posts::readable( $id );
		$target = array( 'type' => $post->post_type, 'id' => $post->ID, 'title' => $post->post_title );
		if ( ! Posts::is_divi5( $post ) ) {
			return $this->not_audited( $target );
		}
		return array( 'target' => $target ) + ( new Engine() )->audit( TreeSerializer::to_tree( $post->post_content, ( new Gateway() )->version() ), PageSeo::collect( $post, null ) );
	}

	/** @return array<string,mixed>|WP_Error */
	private function audit_proposal( int $id ) {
		$repo     = new Proposals();
		$proposal = $repo->find( $id );
		$data     = $repo->data( $proposal );
		if ( Proposals::DELETE === $data['operation'] ) {
			return new WP_Error( 'nexoforge_audit_nothing', __( 'This proposal deletes the content, so there is nothing to audit. Audit the page itself with id instead.', 'nexoforge' ) );
		}
		if ( ! str_contains( $proposal->post_content, Posts::DIVI5_MARKER ) ) {
			return new WP_Error( 'nexoforge_audit_nothing', __( 'This proposal carries no content tree (it only changes the title or status), so there is nothing to audit.', 'nexoforge' ) );
		}
		$page  = $data['target'] > 0 ? get_post( $data['target'] ) : null;
		$title = $data['title'] ?? ( $page ? $page->post_title : '' );
		$tree  = TreeSerializer::to_tree( $proposal->post_content, ( new Gateway() )->version() );
		$page  = $page instanceof \WP_Post ? $page : null;
		$seo   = PageSeo::collect( $page, null !== $data['title'] || ! $page ? (string) $title : null );
		$audit = ( new Engine() )->audit( $tree, $seo );
		if ( $data['target'] > 0 && null === $page ) {
			$audit['note'] = __( 'The page this proposal updates no longer exists, so there is no stored SEO data, slug or visibility to read: only the proposed title was audited for SEO.', 'nexoforge' );
		} elseif ( $seo['create'] ) {
			$audit['note'] = __( 'This proposal creates a page that does not exist yet, so there is no stored SEO data, slug or visibility to read: only the proposed title was audited for SEO. Audit the page itself after the proposal is applied for the full SEO check.', 'nexoforge' );
		}
		return array(
			'target' => array(
				'type'      => 'proposal',
				'id'        => $id,
				'title'     => (string) $title,
				'operation' => $data['operation'],
				'target_id' => $data['target'],
			),
		) + $audit;
	}

	/**
	 * @param array<string,mixed> $target
	 * @return array<string,mixed>
	 */
	private function not_audited( array $target ): array {
		return array(
			'target'    => $target,
			'counts'    => array( 'error' => 0, 'warning' => 0, 'notice' => 0 ),
			'findings'  => array(),
			'checks'    => array(),
			'truncated' => false,
			'note'      => __( 'This content is not Divi 5 content (classic editor or Gutenberg), so it has no module tree to audit.', 'nexoforge' ),
		);
	}
}
