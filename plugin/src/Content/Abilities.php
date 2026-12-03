<?php

namespace NexoForge\Content;

use NexoForge\Divi\Gateway;
use NexoForge\Mcp\Server;
use NexoForge\Snapshots\Snapshots;
use WP_Error;
use WP_Post;

/**
 * Content tools: list / get / create / update / delete pages, posts and Divi projects, and
 * upload images. Permissions are the current user's WordPress meta capabilities
 * (edit_post, delete_post, publish_*, upload_files); nothing here bypasses them.
 * Exposed only through the NexoForge MCP server (no meta.mcp.public).
 */
final class Abilities {

	/** Offending values listed in an unsafe-URL error: enough to fix by hand without flooding the reply; the rest is only counted. */
	private const MAX_UNSAFE_LINES = 50;

	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/** @var list<string> Third-party PHP diagnostics ignored by the last trial render. */
	private array $render_warnings = array();

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		$type   = array(
			'type'        => 'string',
			'enum'        => Posts::TYPES,
			'description' => __( 'Content type: page, post or project (Divi project).', 'nexoforge' ),
		);
		$id     = array(
			'type'        => 'integer',
			'description' => __( 'ID of the page, post or project.', 'nexoforge' ),
		);
		$tree   = array(
			'type'        => array( 'array', 'object' ),
			'description' => __( 'Divi 5 content: a list of top-level nodes {name, attrs, children}, normally divi/section > divi/row > divi/column > modules. name is a module such as divi/text (see list-modules), attrs an object (see get-module-schema), children a list of nodes.', 'nexoforge' ),
		);
		$status = array(
			'type'        => 'string',
			'enum'        => array( 'draft', 'publish' ),
			'description' => __( 'draft or publish. Publishing may be disabled on this site.', 'nexoforge' ),
		);

		$this->add(
			'list-content',
			__( 'List content', 'nexoforge' ),
			__( 'Lists pages, posts or Divi projects (newest changes first) with id, title, status, type, modified date, link and whether they use Divi 5.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'type'     => $type,
					'status'   => array( 'type' => 'string', 'enum' => array_merge( self::STATUSES, array( 'any' ) ), 'description' => __( 'Only items with this status (default: any).', 'nexoforge' ) ),
					'search'   => array( 'type' => 'string', 'description' => __( 'Search in title and content.', 'nexoforge' ) ),
					'page'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => __( 'Page of results, from 1.', 'nexoforge' ) ),
					'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => __( 'Items per page (1-50, default 20).', 'nexoforge' ) ),
				),
				'required'             => array( 'type' ),
				'additionalProperties' => false,
			),
			array( $this, 'list_content' ),
			array( $this, 'can_list' ),
			array( true, false, true )
		);
		$this->add(
			'get-content',
			__( 'Get content', 'nexoforge' ),
			__( 'Returns a page, post or project with its Divi 5 content as a compact tree of {name, attrs, children} nodes, ready to edit and send back to update-content. Content that is not Divi 5 (classic editor or Gutenberg) comes back with is_divi5 false, an empty tree and its HTML in legacy_html. HTML and non-Divi blocks (for example core/paragraph or core/group) that sit between or around Divi blocks cannot be part of the tree: they are returned in legacy_html (full original block markup), with a warnings list, even when is_divi5 is true.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array( 'id' => $id ),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			array( $this, 'get_content' ),
			static fn( $input = null ) => self::allowed( Posts::readable( (int) ( $input['id'] ?? 0 ) ) ),
			array( true, false, true )
		);
		$this->add(
			'create-content',
			__( 'Create content', 'nexoforge' ),
			__( 'Creates a page, post or Divi project from a content tree and saves it as valid Divi 5 content. Use status "draft" unless the user asked to publish. If PHP warnings from other plugins appeared while checking the page, the result lists them in warnings (the page is saved anyway). A link or other value with a protocol that is not allowed (javascript:, data:, file:… under URL attributes only http, https, mailto, tel, relative paths and anchors) is refused with an error that lists each path; nothing is saved.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'type'   => $type,
					'title'  => array( 'type' => 'string', 'minLength' => 1, 'description' => __( 'Title.', 'nexoforge' ) ),
					'status' => $status,
					'tree'   => $tree,
				),
				'required'             => array( 'type', 'title', 'tree' ),
				'additionalProperties' => false,
			),
			array( $this, 'create_content' ),
			array( $this, 'can_create' ),
			array( false, false, false )
		);
		$this->add(
			'update-content',
			__( 'Update content', 'nexoforge' ),
			__( 'Changes the title, status and/or content tree of a page, post or project. The previous version is saved as a snapshot first, so it can be restored with rollback. A tree replaces the whole content: call get-content first and send the modified tree. Existing non-Divi content (classic editor or Gutenberg) is replaced, not merged: rebuild it in the tree (get-content shows it in legacy_html) and the page is converted to Divi 5. Update replaces the whole content and never keeps non-Divi blocks (core/paragraph, core/group…) or loose HTML: any legacy_html that should stay on the page must be carried into a text module of the tree, or it is lost (it remains recoverable from the snapshot). If PHP warnings from other plugins appeared while checking the page, the result lists them in warnings (the page is saved anyway). A link or other value with a protocol that is not allowed (javascript:, data:, file:… under URL attributes only http, https, mailto, tel, relative paths and anchors) is refused with an error that lists each path; nothing is saved and no snapshot is taken.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id'     => $id,
					'title'  => array( 'type' => 'string', 'minLength' => 1, 'description' => __( 'New title.', 'nexoforge' ) ),
					'status' => $status,
					'tree'   => $tree,
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			array( $this, 'update_content' ),
			static fn( $input = null ) => self::allowed( Posts::editable( (int) ( $input['id'] ?? 0 ) ) ),
			array( false, true, true )
		);
		$this->add(
			'delete-content',
			__( 'Delete content', 'nexoforge' ),
			__( 'Moves a page, post or project to the trash (it is never deleted permanently). A snapshot is saved first and can be restored with rollback.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array( 'id' => $id ),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			array( $this, 'delete_content' ),
			static fn( $input = null ) => self::allowed( Posts::deletable( (int) ( $input['id'] ?? 0 ) ) ),
			array( false, true, true )
		);
		$this->add(
			'upload-media',
			__( 'Upload media', 'nexoforge' ),
			__( 'Downloads an image (JPEG, PNG, GIF, WebP or AVIF, max 10 MB) from a public http(s) URL into the media library and returns its id and URL. If the URL is a media library file of this same site (also a resized variant), nothing is downloaded or duplicated: the existing item is returned with reused: true (title and alt are not changed). Any other URL of this site is refused.', 'nexoforge' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'url'   => array( 'type' => 'string', 'description' => __( 'Public http(s) URL of the image, or the URL of an existing media library item of this site.', 'nexoforge' ) ),
					'title' => array( 'type' => 'string', 'description' => __( 'Media title.', 'nexoforge' ) ),
					'alt'   => array( 'type' => 'string', 'description' => __( 'Alternative text.', 'nexoforge' ) ),
				),
				'required'             => array( 'url' ),
				'additionalProperties' => false,
			),
			array( $this, 'upload_media' ),
			static fn() => current_user_can( 'upload_files' ) ? true : new WP_Error( 'nexoforge_forbidden', __( 'You are not allowed to upload files.', 'nexoforge' ) ),
			array( false, false, false )
		);
	}

	/**
	 * @param array<string,mixed>         $input
	 * @param array{0:bool,1:bool,2:bool} $hints readonly, destructive, idempotent.
	 */
	private function add( string $slug, string $label, string $description, array $input, callable $callback, callable $permission, array $hints ): void {
		wp_register_ability(
			'nexoforge/' . $slug,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => Server::CATEGORY,
				'input_schema'        => $input,
				'execute_callback'    => $callback,
				'permission_callback' => $permission,
				'meta'                => array(
					'annotations' => array(
						'readonly'    => $hints[0],
						'destructive' => $hints[1],
						'idempotent'  => $hints[2],
					),
					// No meta.mcp.public: only the keyed NexoForge server may list these.
				),
			)
		);
	}

	/**
	 * @param WP_Post|WP_Error $post
	 * @return true|WP_Error
	 */
	private static function allowed( $post ) {
		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_list( $input = null ) {
		$type = Posts::type_object( (string) ( $input['type'] ?? '' ) );
		if ( ! $type ) {
			return new WP_Error( 'nexoforge_wrong_type', __( 'The type must be page, post or project.', 'nexoforge' ) );
		}
		return current_user_can( $type->cap->edit_posts ) ? true : new WP_Error( 'nexoforge_forbidden', __( 'You are not allowed to list this content type.', 'nexoforge' ) );
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_create( $input = null ) {
		$type = Posts::type_object( (string) ( $input['type'] ?? '' ) );
		if ( ! $type ) {
			return new WP_Error( 'nexoforge_wrong_type', __( 'The type must be page, post or project.', 'nexoforge' ) );
		}
		return current_user_can( $type->cap->create_posts ) ? true : new WP_Error( 'nexoforge_forbidden', __( 'You are not allowed to create this content type.', 'nexoforge' ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function list_content( $input = array() ): array {
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = min( 50, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
		$status   = (string) ( $input['status'] ?? 'any' );

		$query = new \WP_Query(
			array(
				'post_type'      => (string) $input['type'],
				'post_status'    => 'any' === $status ? self::STATUSES : $status,
				'perm'           => 'readable',
				's'              => (string) ( $input['search'] ?? '' ),
				'paged'          => $page,
				'posts_per_page' => $per_page,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = array(
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'status'   => $post->post_status,
				'type'     => $post->post_type,
				'modified' => get_post_modified_time( 'c', true, $post ),
				'link'     => (string) get_permalink( $post ),
				'is_divi5' => Posts::is_divi5( $post ),
			);
		}
		return array(
			'items'    => $items,
			'total'    => (int) $query->found_posts,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_content( $input = array() ) {
		$post = Posts::readable( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$is_divi5 = Posts::is_divi5( $post );
		$result   = array(
			'id'       => $post->ID,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'type'     => $post->post_type,
			'link'     => (string) get_permalink( $post ),
			'is_divi5' => $is_divi5,
			'tree'     => $is_divi5 ? TreeSerializer::to_tree( $post->post_content, ( new Gateway() )->version() ) : array(),
		);
		if ( ! $is_divi5 ) {
			// Classic or Gutenberg content has no Divi tree; update-content with a tree replaces it.
			$result['legacy_html'] = $post->post_content;
		} else {
			// Non-block HTML between Divi blocks is not in the tree and update-content would drop it.
			$stray = TreeSerializer::stray_html( $post->post_content );
			if ( '' !== $stray ) {
				$result['legacy_html'] = $stray;
				$result['warnings']    = array( __( 'This content has HTML outside the Divi blocks (legacy_html). It is not part of the tree, and update-content replaces the whole content: if it should stay, add it to a text module in the tree.', 'nexoforge' ) );
				$foreign               = TreeSerializer::non_divi_blocks( $post->post_content );
				if ( array() !== $foreign ) {
					$result['warnings'][] = sprintf(
						/* translators: %s: comma-separated block names such as core/paragraph. */
						__( 'This content has blocks that are not Divi modules (%s). They are complete in legacy_html, not part of the tree, and are lost if you send the tree to update-content without carrying their content into a text module.', 'nexoforge' ),
						implode( ', ', $foreign )
					);
				}
			}
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_content( $input = array() ) {
		$type   = Posts::type_object( (string) $input['type'] );
		$status = (string) ( $input['status'] ?? 'draft' );
		if ( ! $type ) {
			return new WP_Error( 'nexoforge_wrong_type', __( 'The type must be page, post or project.', 'nexoforge' ) );
		}
		$allowed = $this->check_status( $status, $type );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$markup = $this->markup( $input['tree'] ?? null );
		if ( is_wp_error( $markup ) ) {
			return $markup;
		}
		$warnings = $this->render_warnings;

		$id = StepTimer::measure(
			'save',
			static fn() => wp_insert_post(
				wp_slash(
					array(
						'post_type'    => $type->name,
						'post_title'   => (string) $input['title'],
						'post_status'  => $status,
						'post_content' => $markup,
					)
				),
				true
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		StepTimer::measure( 'save', fn() => $this->mark_as_divi5( (int) $id ) );

		return $this->saved( (int) $id, $warnings );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function update_content( $input = array() ) {
		$post = Posts::editable( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! isset( $input['title'] ) && ! isset( $input['status'] ) && ! isset( $input['tree'] ) ) {
			return new WP_Error( 'nexoforge_nothing_to_update', __( 'Nothing to update: send a title, a status or a tree.', 'nexoforge' ) );
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'nexoforge_in_trash', __( 'This content is in the trash. Restore it with rollback (list-snapshots shows the saved versions) before editing it.', 'nexoforge' ) );
		}

		$changes  = array( 'ID' => $post->ID );
		$warnings = array();
		if ( isset( $input['title'] ) ) {
			$changes['post_title'] = (string) $input['title'];
		}
		if ( isset( $input['status'] ) ) {
			$allowed = $this->check_status( (string) $input['status'], Posts::type_object( $post->post_type ) );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			$changes['post_status'] = (string) $input['status'];
		}
		if ( isset( $input['tree'] ) ) {
			$markup = $this->markup( $input['tree'], $post->post_content );
			if ( is_wp_error( $markup ) ) {
				return $markup;
			}
			$changes['post_content'] = $markup;
			$warnings                = $this->render_warnings;
		}

		// Everything is validated: now save the previous version, then change it.
		$snapshot = StepTimer::measure( 'snapshot', static fn() => ( new Snapshots() )->take( $post->ID, 'update' ) );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$result = StepTimer::measure( 'save', static fn() => wp_update_post( wp_slash( $changes ), true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $changes['post_content'] ) ) {
			StepTimer::measure( 'save', fn() => $this->mark_as_divi5( $post->ID ) );
		}

		return $this->saved( $post->ID, $warnings );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function delete_content( $input = array() ) {
		$post = Posts::deletable( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new WP_Error( 'nexoforge_in_trash', __( 'This content is already in the trash.', 'nexoforge' ) );
		}
		// wp_trash_post() deletes for good when the trash is disabled; the AI never may.
		if ( ! EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'nexoforge_no_trash', __( 'The trash is disabled on this site, so the content was not deleted.', 'nexoforge' ) );
		}

		$snapshot = ( new Snapshots() )->take( $post->ID, 'delete' );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( ! wp_trash_post( $post->ID ) ) {
			return new WP_Error( 'nexoforge_trash_failed', __( 'The content could not be moved to the trash.', 'nexoforge' ) );
		}
		return array(
			'id'     => $post->ID,
			'status' => 'trash',
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{id:int,url:string}|WP_Error
	 */
	public function upload_media( $input = array() ) {
		return ( new MediaUploader() )->upload( (string) $input['url'], (string) ( $input['title'] ?? '' ), (string) ( $input['alt'] ?? '' ) );
	}

	/**
	 * Draft-only (S5.2b): publishing needs the type's publish capability, which the AI loses in
	 * draft-only mode. Never silently downgraded to a draft.
	 *
	 * @return true|WP_Error
	 */
	private function check_status( string $status, \WP_Post_Type $type ) {
		if ( 'publish' === $status && ! current_user_can( $type->cap->publish_posts ) ) {
			return new WP_Error( 'nexoforge_publish_not_allowed', __( 'Publishing is not allowed for the AI user on this site: it can only save drafts. Use status "draft".', 'nexoforge' ) );
		}
		return true;
	}

	/**
	 * Validates, sanitizes and serializes a tree to Divi 5 block markup.
	 *
	 * @param mixed $tree
	 * @return string|WP_Error
	 */
	private function markup( $tree, string $stored_content = '' ) {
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
		// been stored or snapshotted yet (callers save only after markup() succeeds).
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
			return new WP_Error( 'nexoforge_tree_too_large', __( 'The content is larger than 2 MB. Split it into several pages.', 'nexoforge' ) );
		}
		// Markup byte-identical to what the post stores is what the site already renders (S12.2): validation,
		// the URL check and sanitizing above still ran, and the render is the single most expensive step.
		// Anything that differs, and every create, is rendered below.
		if ( '' !== $stored_content && $markup === $stored_content ) {
			$this->render_warnings = array();
			return $markup;
		}
		$trial  = new TrialRender();
		$result = StepTimer::measure( 'trial_render', static fn() => $trial->run( $markup ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Warnings from other plugins' code are not a reason to refuse the save: pass them on.
		$this->render_warnings = $trial->warnings();
		return $markup;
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

	/**
	 * Meta that makes Divi treat the post as a Divi 5 layout (what Divi's own builder save writes).
	 *
	 * Findings (Divi 5.19.1, includes/builder-5/server/VisualBuilder/REST/SyncToServer/SyncToServerController.php
	 * and Framework/Portability): a save from the Visual Builder writes `_et_pb_use_divi_5` = on
	 * (marks the post as Divi 5 so the D5 Readiness migrator skips it and the page is rendered
	 * and edited as D5), `_et_pb_use_builder` = on (legacy flag D4 components still read) and
	 * `_et_pb_show_page_creation` = off (hides the "start building" screen). `_et_pb_built_for_post_type`
	 * belongs to library layouts only, `_et_pb_page_layout` is an optional sidebar choice and
	 * `_et_pb_old_content` is the Classic Editor backup: none are needed to render a page.
	 * Verified over HTTP on the local stack: the same block markup renders (et_pb_text, et_pb_button)
	 * with no meta, with only `_et_pb_use_builder` and with only `_et_pb_use_divi_5`; the meta is what
	 * lets the Visual Builder open the page as Divi 5 and keeps the D5 Readiness migrator away, so we
	 * always write all three, exactly like Divi's own save.
	 */
	private function mark_as_divi5( int $id ): void {
		update_post_meta( $id, '_et_pb_use_builder', 'on' );
		update_post_meta( $id, '_et_pb_use_divi_5', 'on' );
		update_post_meta( $id, '_et_pb_show_page_creation', 'off' );
	}

	/**
	 * @param list<string> $warnings
	 * @return array{id:int,status:string,link:string,warnings?:list<string>}
	 */
	private function saved( int $id, array $warnings = array() ): array {
		$result = array(
			'id'     => $id,
			'status' => (string) get_post_status( $id ),
			'link'   => (string) get_permalink( $id ),
		);
		if ( array() !== $warnings ) {
			$result['warnings'] = $warnings;
		}
		return $result;
	}
}
