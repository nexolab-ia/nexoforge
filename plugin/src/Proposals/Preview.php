<?php

namespace NexoForge\Proposals;

use NexoForge\Content\ContentWriter;
use NexoForge\Content\Posts;
use NexoForge\Content\PreparedContent;
use NexoForge\Snapshots\Snapshots;
use WP_Error;
use WP_Post;

/**
 * Previewing a proposal without applying it (S5.4, S7; spike: docs/spike-proposal-preview.md).
 *
 * Existing page (update, delete, rollback): the target's own preview link plus the proposal ID and a
 * nonce. WordPress itself decides who may follow it: with `?preview=true` it calls the `the_preview`
 * filter only for users who can edit_post the target, and our filter then swaps the proposal's stored
 * markup into the main post for that one request. Nothing is saved (no autosave, no revision, no meta,
 * no Divi cache: Divi keeps its caches untouched while is_preview() is true). Anyone else, anonymous
 * included, gets WordPress' normal answer and never sees proposal content.
 *
 * New page (create): there is no target, so create_clone() makes (after a confirmation POST) a hidden `draft` clone of the proposed page
 * (never `private`: a private post takes a slug, shows in searches and leaves Divi CSS files behind).
 * It is removed when its preview response ends and, for the ones never opened, by an hourly cleanup
 * and by the next launch of the same proposal.
 *
 * Two kinds of link, because a nonce is bound to the user who made it:
 *  - url()      direct preview link of the current user (existing pages), what the admin UI embeds;
 *  - open_url() link that is the same for everybody (what the AI gives in the chat): the reviewer logs
 *               in, WordPress checks their rights, and they are redirected to their own direct link.
 *               It writes nothing for an existing page; for a new page it creates the clone.
 *
 * Every request that carries a proposal ID is answered with no-store / noindex headers. The pages this
 * class answers itself (confirmation, refusals, "preview closed") also send X-Frame-Options: DENY, and
 * keep every one of those headers even after wp_die() calls nocache_headers() (see die_page()).
 *
 * Why the markup of a proposal skips kses when it is stored (Proposals::create) and when it is cloned
 * (create_clone): it is the output of ContentPipeline::prepare(), which already validated it, refused
 * unsafe URLs, ran wp_kses_post() over every HTML attribute value as for a user without unfiltered_html,
 * and serialised it. WordPress' own kses on post_content would only re-encode that JSON-escaped markup
 * and change the bytes, and the approved page must be the previewed bytes (S7). Nothing else may reach
 * those two writers: they only take a PreparedContent or a stored proposal's own content.
 *
 * Consumed clones: a clone is single use (deleted when its response ends); Preview::discard_for_proposal()
 * also removes them when a proposal is decided, and T5 (approve/reject) calls it.
 */
final class Preview {

	/** Query arguments of the preview link. */
	public const PARAM       = 'nexoforge_proposal';
	public const NONCE_PARAM = 'nexoforge_nonce';
	/** admin-post.php action of the link that does not depend on the user. */
	public const ACTION = 'nexoforge_preview';
	/** Meta of a clone: the proposal it previews, and when the cleanup may remove it. */
	public const CLONE_META   = '_nexoforge_preview_of';
	public const EXPIRES_META = '_nexoforge_preview_expires';
	/** Seconds an unopened clone lives. */
	public const TTL           = HOUR_IN_SECONDS;
	public const CLEANUP_HOOK = 'nexoforge_cleanup_previews';

	private const NONCE_ACTION = 'nexoforge_preview_';
	/** Error code of launch() for a new page: it needs the reviewer's confirmation first. */
	public const CONFIRM = 'nexoforge_preview_confirm';
	/** Nonce action of the confirmation form (proposal id is appended). */
	private const CONFIRM_NONCE = 'nexoforge_open_';

	/** @var list<int> Clones served in this request, removed when it ends. */
	private static array $served = array();

	/** @var callable(string,?string):void Sends (value) or removes (null) one response header. */
	private $header;

	/** @param callable(string,?string):void|null $header Test seam; defaults to PHP's header()/header_remove(). */
	public function __construct( ?callable $header = null ) {
		$this->header = $header ?? static function ( string $name, ?string $value ): void {
			if ( headers_sent() ) {
				return;
			}
			null === $value ? header_remove( $name ) : header( $name . ': ' . $value );
		};
	}

	public function register(): void {
		add_filter( 'the_preview', array( $this, 'filter_preview' ), 20, 2 );
		add_filter( 'wp_headers', array( $this, 'filter_headers' ) );
		add_filter( 'wp_robots', array( $this, 'filter_robots' ), 99 );
		add_action( 'template_redirect', array( $this, 'handle_closed' ), 1 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_open' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_open' ) );
		add_action( 'shutdown', array( self::class, 'discard_served' ) );
		add_action( self::CLEANUP_HOOK, array( self::class, 'sweep' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'deactivate_plugin', array( self::class, 'on_deactivate_plugin' ) );
	}

	/* ---------- links ---------- */

	/**
	 * The preview link of an existing page for the current user: the target's preview link plus the
	 * proposal ID and a nonce bound to (proposal, user). Null for a new page (see launch()), when the
	 * proposal or its target does not exist or the user cannot edit the target.
	 */
	public function url( int $proposal_id ): ?string {
		$proposal = ( new Proposals() )->find( $proposal_id );
		if ( ! $proposal || Proposals::CREATE === ( new Proposals() )->data( $proposal )['operation'] ) {
			return null;
		}
		$target = get_post( (int) $proposal->post_parent );
		if ( ! $target || ! current_user_can( 'edit_post', $target->ID ) ) {
			return null;
		}
		return $this->direct( $target, $proposal->ID );
	}

	/**
	 * The link that is the same for everybody, for the AI to show and for the admin list: it asks to
	 * be logged in, then sends the reviewer to their own preview. Null when there is nothing to preview
	 * (no such proposal; a new page that is already approved or rejected).
	 */
	public static function open_url( int $proposal_id ): ?string {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $proposal_id );
		if ( ! $proposal ) {
			return null;
		}
		$data = $proposals->data( $proposal );
		if ( Proposals::CREATE === $data['operation'] && ! in_array( $data['status'], array( Proposals::PENDING, Proposals::STALE ), true ) ) {
			return null;
		}
		return add_query_arg( array( 'action' => self::ACTION, 'proposal' => $proposal->ID ), admin_url( 'admin-post.php' ) );
	}

	/**
	 * Where the current user previews a proposal, without writing anything. An existing page answers its
	 * direct link (edit_post on the target required). A new page needs a clone, which is only made by
	 * create_clone() after the reviewer confirmed with a POST, so this answers the error
	 * `nexoforge_preview_confirm` once the user is known to be allowed to preview it.
	 *
	 * @return string|WP_Error
	 */
	public function launch( int $proposal_id ) {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $proposal_id );
		if ( ! $proposal ) {
			return Proposals::not_found( $proposal_id );
		}
		$data = $proposals->data( $proposal );

		if ( Proposals::CREATE !== $data['operation'] ) {
			$target = get_post( $data['target'] );
			if ( ! $target ) {
				return self::unavailable();
			}
			if ( ! current_user_can( 'edit_post', $target->ID ) ) {
				return self::forbidden();
			}
			return $this->direct( $target, $proposal->ID ) ?? self::unavailable();
		}
		$allowed = $this->check_create( $data );
		return is_wp_error( $allowed ) ? $allowed : new WP_Error( self::CONFIRM, __( 'Confirm to create the preview.', 'nexoforge' ) );
	}

	/**
	 * The user may preview a new-page proposal: they can publish that type of content (S2, amended after review R1-003: create_posts alone would let contributors read and own proposed content) and it is still open.
	 *
	 * @param array<string,mixed> $data
	 * @return \WP_Post_Type|WP_Error
	 */
	private function check_create( array $data ) {
		$type = Posts::type_object( (string) $data['type'] );
		if ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) {
			return self::forbidden();
		}
		if ( ! in_array( $data['status'], array( Proposals::PENDING, Proposals::STALE ), true ) ) {
			return self::unavailable();
		}
		return $type;
	}

	/**
	 * Makes the hidden draft clone of a new-page proposal for the current user (replacing their previous
	 * one for it) and returns its preview link. This writes: callers only reach it from a POST.
	 *
	 * @return string|WP_Error
	 */
	public function create_clone( int $proposal_id ) {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $proposal_id );
		if ( ! $proposal ) {
			return Proposals::not_found( $proposal_id );
		}
		$data = $proposals->data( $proposal );
		if ( Proposals::CREATE !== $data['operation'] ) {
			return self::unavailable();
		}
		$type = $this->check_create( $data );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		self::discard_for_proposal( $proposal->ID, get_current_user_id() );
		$created = Proposals::without_kses(
			static fn() => ( new ContentWriter() )->apply(
				null,
				new PreparedContent( $proposal->post_content ),
				array(
					'type'   => (string) $data['type'],
					'title'  => null === $data['title'] || '' === $data['title'] ? __( 'Proposal preview', 'nexoforge' ) : (string) $data['title'],
					'status' => 'draft',
				)
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$clone = get_post( (int) $created['id'] );
		if ( ! $clone || 'draft' !== $clone->post_status ) { // something forced another status: never leave a viewable clone
			wp_delete_post( (int) $created['id'], true );
			return self::unavailable();
		}
		update_post_meta( $clone->ID, self::CLONE_META, $proposal->ID );
		update_post_meta( $clone->ID, self::EXPIRES_META, time() + self::TTL );
		return $this->direct( $clone, $proposal->ID ) ?? self::unavailable();
	}

	private function direct( WP_Post $post, int $proposal_id ): ?string {
		return get_preview_post_link(
			$post,
			array(
				self::PARAM       => $proposal_id,
				self::NONCE_PARAM => wp_create_nonce( self::NONCE_ACTION . $proposal_id ),
			)
		);
	}

	/**
	 * admin-post.php handler of open_url(). A GET never writes: an existing page redirects to the
	 * reviewer's own preview, a new page shows a confirmation page whose POST (nonce bound to proposal
	 * and user) is the only thing that creates the clone.
	 */
	public function handle_open(): void {
		if ( ! is_user_logged_in() ) {
			auth_redirect(); // ends the request
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- navigation; a POST is verified below, and launch() checks the user's rights.
		$posted = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
		$source = $posted ? $_POST : $_GET;
		$id     = isset( $source['proposal'] ) && is_scalar( $source['proposal'] ) ? absint( $source['proposal'] ) : 0;
		$nonce  = $posted && isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable
		$url     = $this->launch( $id );
		$created = false;
		if ( is_wp_error( $url ) && self::CONFIRM === $url->get_error_code() ) {
			if ( ! $posted ) {
				$this->send_confirmation( $id );
				return;
			}
			if ( false === wp_verify_nonce( $nonce, self::CONFIRM_NONCE . $id ) ) {
				$this->refuse_page( esc_html__( 'This confirmation has expired. Open the proposal’s link again.', 'nexoforge' ), 403 );
				return; // wp_die() normally ends the request; if a handler returns, nothing more happens
			}
			$url     = $this->create_clone( $id );
			$created = ! is_wp_error( $url );
		}
		if ( is_wp_error( $url ) ) {
			$this->refuse_page( esc_html( $url->get_error_message() ), 'nexoforge_preview_forbidden' === $url->get_error_code() ? 403 : 404 );
			return;
		}
		nocache_headers();
		if ( wp_redirect( $url ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- built here from the page's own preview link.
			exit;
		}
		// A filter vetoed the redirect: the user never gets the link, so a clone made for it is not kept.
		if ( $created ) {
			self::discard_for_proposal( $id, get_current_user_id() );
		}
		$this->refuse_page( esc_html__( 'The preview could not be opened. Open the proposal’s link again.', 'nexoforge' ), 500 );
	}

	/**
	 * template_redirect: a preview link of a new page is single use (its clone is deleted when the
	 * response ends), so reloading it or opening it again would be a bare 404. When the link was issued to
	 * the logged-in user (its nonce is bound to them and the proposal), explain that the preview was
	 * closed and point back to the shared open link, if the proposal is still open. Everyone else keeps
	 * WordPress' 404.
	 */
	public function handle_closed(): void {
		$request = self::requested();
		if ( null === $request || ! is_404() || ! is_user_logged_in() ) {
			return;
		}
		$proposals = new Proposals();
		$proposal  = $proposals->find( $request['id'] );
		if ( ! $proposal || Proposals::CREATE !== $proposals->data( $proposal )['operation'] || false === wp_verify_nonce( $request['nonce'], self::NONCE_ACTION . $proposal->ID ) ) {
			return;
		}
		$open = self::open_url( $proposal->ID );
		$html = '<h1>' . esc_html__( 'This preview was closed', 'nexoforge' ) . '</h1><p>'
			. esc_html__( 'The temporary draft that showed this proposal was removed when the preview ended. Nothing was published and nothing on your site changed.', 'nexoforge' ) . '</p>';
		if ( null !== $open ) {
			$html .= '<p><a href="' . esc_url( $open ) . '">' . esc_html__( 'Open the preview again', 'nexoforge' ) . '</a></p>';
		}
		$this->die_page( $html, esc_html__( 'Preview closed', 'nexoforge' ), 410 );
	}

	/** @param int|string $status */
	private function refuse_page( string $message, $status ): void {
		$this->die_page( $message, '', (int) $status ); // $message is escaped by the callers
	}

	/**
	 * Ends the request with a page that is never cached, indexed or framed. The headers are sent first
	 * and also forced through `nocache_headers`, because wp_die() calls nocache_headers() before it
	 * prints and would otherwise replace Cache-Control with whatever another plugin made of it.
	 */
	private function die_page( string $html, string $title, int $status, bool $back_link = false ): void {
		$force = static fn( $headers ): array => array_merge( (array) $headers, self::forced_headers() );
		add_filter( 'nocache_headers', $force, 99 );
		foreach ( self::confirmation_headers() as $name => $value ) {
			( $this->header )( $name, false === $value ? null : (string) $value );
		}
		try {
			wp_die( $html, $title, array( 'response' => $status, 'back_link' => $back_link ) );
		} finally {
			remove_filter( 'nocache_headers', $force, 99 );
		}
	}

	/** @return array<string,string> */
	private static function forced_headers(): array {
		return array(
			'Cache-Control'   => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'X-Robots-Tag'    => 'noindex, nofollow',
			'X-Frame-Options' => 'DENY',
		);
	}

	/**
	 * Headers of the confirmation page: not cached, not indexed, not framed.
	 *
	 * @return array<string,string>
	 */
	public static function confirmation_headers(): array {
		return array_merge( wp_get_nocache_headers(), self::forced_headers() );
	}

	/**
	 * The confirmation page for a new-page proposal: its title and type (nothing of its content) and a
	 * button that POSTs back with a nonce bound to (proposal, user). Call after launch() allowed it.
	 */
	public function confirmation_html( int $proposal_id ): string {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $proposal_id );
		$data      = $proposal ? $proposals->data( $proposal ) : array();
		$type      = Posts::type_object( (string) ( $data['type'] ?? '' ) );
		$title     = '' === (string) ( $data['title'] ?? '' ) ? __( 'Proposal preview', 'nexoforge' ) : (string) $data['title'];
		return '<h1>' . esc_html__( 'Preview of a new page', 'nexoforge' ) . '</h1>'
			. '<p>' . sprintf(
				/* translators: 1: proposed title, 2: content type (for example Page). */
				esc_html__( 'The AI proposes a new page: “%1$s” (%2$s). Nothing is created on your site until you approve it. To see how it would look, a hidden draft is made for you and removed after the preview.', 'nexoforge' ),
				esc_html( $title ),
				esc_html( $type ? $type->labels->singular_name : '' )
			) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. '<input type="hidden" name="proposal" value="' . esc_attr( (string) $proposal_id ) . '" />'
			. wp_nonce_field( self::CONFIRM_NONCE . $proposal_id, '_wpnonce', false, false )
			. '<button type="submit" class="button button-primary">' . esc_html__( 'View preview', 'nexoforge' ) . '</button>'
			. '</form>';
	}

	private function send_confirmation( int $proposal_id ): void {
		$this->die_page( $this->confirmation_html( $proposal_id ), esc_html__( 'Preview of a new page', 'nexoforge' ), 200 );
	}

	/* ---------- the request ---------- */

	/**
	 * The preview request, if this is one: the proposal ID and nonce from the query string.
	 *
	 * @return array{id:int,nonce:string}|null
	 */
	private static function requested(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified in authorized().
		if ( ! isset( $_GET[ self::PARAM ] ) || ! is_scalar( $_GET[ self::PARAM ] ) ) {
			return null;
		}
		$nonce = isset( $_GET[ self::NONCE_PARAM ] ) && is_string( $_GET[ self::NONCE_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NONCE_PARAM ] ) ) : '';
		// phpcs:enable
		return array( 'id' => absint( $_GET[ self::PARAM ] ), 'nonce' => $nonce ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Core calls this only for the main post of a preview request and only when the user can edit_post it.
	 *
	 * @param WP_Post|mixed $post
	 * @param \WP_Query|null $query
	 * @return WP_Post|mixed
	 */
	public function filter_preview( $post, $query = null ) {
		$request = self::requested();
		if ( null === $request || ! $post instanceof WP_Post || ( $query instanceof \WP_Query && ! $query->is_main_query() ) ) {
			return $post;
		}
		$proposals = new Proposals();
		$proposal  = $proposals->find( $request['id'] );
		if ( ! $proposal || ! $this->authorized( $proposal, $post, $request['nonce'] ) ) {
			// A user who can edit this page followed a link that does not fit: say so instead of showing the live page as if it were the proposal.
			wp_die( esc_html__( 'This preview link is not valid or has expired. Open the proposal’s link again to get a new one.', 'nexoforge' ), '', array( 'response' => 403 ) );
		}
		$data = $proposals->data( $proposal );

		if ( Proposals::DELETE === $data['operation'] ) {
			$this->deletion_notice( $post );
		}
		if ( Proposals::CREATE === $data['operation'] ) {
			self::$served[] = $post->ID; // the clone already holds the proposal; it goes away with this response
			return $post;
		}
		$preview = clone $post; // never the cached object
		if ( $data['has_content'] || Proposals::ROLLBACK === $data['operation'] ) {
			$preview->post_content = $proposal->post_content;
		}
		if ( null !== $data['title'] ) {
			$preview->post_title = (string) $data['title'];
		}
		if ( Proposals::ROLLBACK === $data['operation'] ) {
			$snapshot = get_post( $data['snapshot_id'] );
			if ( $snapshot && Snapshots::POST_TYPE === $snapshot->post_type && (int) $snapshot->post_parent === $post->ID ) {
				$preview->post_title = $snapshot->post_title;
			}
		}
		return $preview;
	}

	/**
	 * The nonce is this user's, for this proposal; the proposal belongs to this page (or this page is the
	 * clone made for it); and the user may edit the page (and, for a clone, publish that type of content).
	 */
	private function authorized( WP_Post $proposal, WP_Post $post, string $nonce ): bool {
		if ( false === wp_verify_nonce( $nonce, self::NONCE_ACTION . $proposal->ID ) ) {
			return false;
		}
		$data = ( new Proposals() )->data( $proposal );
		if ( Proposals::CREATE !== $data['operation'] ) {
			return $post->ID === $data['target'] && current_user_can( 'edit_post', $post->ID );
		}
		$type = get_post_type_object( $post->post_type );
		return $type
			&& 'draft' === $post->post_status
			&& (int) get_post_meta( $post->ID, self::CLONE_META, true ) === $proposal->ID
			&& current_user_can( $type->cap->publish_posts )
			&& current_user_can( 'edit_post', $post->ID );
	}

	/** What a deletion proposal shows instead of the page (the page is not rendered at all). */
	private function deletion_notice( WP_Post $post ): void {
		wp_die(
			'<h1>' . esc_html__( 'This page would be moved to the trash', 'nexoforge' ) . '</h1><p>'
			. sprintf(
				/* translators: %s: page title. */
				esc_html__( 'If this proposal is approved, “%s” is moved to the trash. Nothing was deleted: this is only a preview.', 'nexoforge' ),
				esc_html( $post->post_title )
			) . '</p>',
			esc_html__( 'Deletion preview', 'nexoforge' ),
			array( 'response' => 200, 'back_link' => false )
		);
	}

	/**
	 * Any request that names a proposal is never cached and never indexed, whoever sends it.
	 *
	 * @param array<string,string> $headers
	 * @return array<string,string>
	 */
	public function filter_headers( $headers ): array {
		$headers = (array) $headers;
		if ( null === self::requested() ) {
			return $headers;
		}
		return array_merge(
			$headers,
			wp_get_nocache_headers(),
			array(
				'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
				'X-Robots-Tag'  => 'noindex, nofollow',
			)
		);
	}

	/**
	 * @param array<string,mixed> $robots
	 * @return array<string,mixed>
	 */
	public function filter_robots( $robots ): array {
		$robots = (array) $robots;
		if ( null !== self::requested() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/* ---------- clones: lifecycle ---------- */

	/** Removes the clones served in this request (shutdown hook). */
	public static function discard_served(): void {
		$ids          = self::$served;
		self::$served = array();
		foreach ( $ids as $id ) {
			self::discard( $id );
		}
	}

	/**
	 * Removes the clones of one proposal (all of them, or one user's): when it is decided, or replaced by a new launch.
	 *
	 * @return int Clones removed.
	 */
	public static function discard_for_proposal( int $proposal_id, int $author = 0 ): int {
		$query = array(
			'post_type'        => Posts::TYPES,
			'post_status'      => 'draft',
			'numberposts'      => -1,
			'fields'           => 'ids',
			'suppress_filters' => true,
			'meta_key'         => self::CLONE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'       => $proposal_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);
		if ( $author > 0 ) {
			$query['author'] = $author;
		}
		return self::discard_all( get_posts( $query ) );
	}

	/**
	 * Cleanup (hourly cron): clones nobody opened before they expired.
	 *
	 * @return int Clones removed.
	 */
	public static function sweep(): int {
		$ids = get_posts(
			array(
				'post_type'        => Posts::TYPES,
				'post_status'      => 'draft',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array( 'key' => self::CLONE_META, 'compare' => 'EXISTS' ),
					array( 'key' => self::EXPIRES_META, 'value' => time(), 'compare' => '<=', 'type' => 'NUMERIC' ),
				),
			)
		);
		return self::discard_all( $ids );
	}

	/** @param array<int,mixed> $ids */
	private static function discard_all( array $ids ): int {
		$removed = 0;
		foreach ( $ids as $id ) {
			$removed += self::discard( (int) $id ) ? 1 : 0;
		}
		return $removed;
	}

	/** Deletes one clone, and nothing that is not a draft carrying the clone marker. */
	private static function discard( int $id ): bool {
		$post = get_post( $id );
		if ( ! $post || 'draft' !== $post->post_status || ! metadata_exists( 'post', $id, self::CLONE_META ) ) {
			return false;
		}
		return (bool) wp_delete_post( $id, true );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	/** @param string $plugin Basename of the plugin being deactivated. */
	public static function on_deactivate_plugin( $plugin ): void {
		if ( defined( 'NEXOFORGE_FILE' ) && plugin_basename( NEXOFORGE_FILE ) === $plugin ) {
			self::unschedule();
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/* ---------- errors ---------- */

	private static function forbidden(): WP_Error {
		return new WP_Error( 'nexoforge_preview_forbidden', __( 'You are not allowed to preview this proposal.', 'nexoforge' ) );
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'nexoforge_preview_unavailable', __( 'There is nothing to preview for this proposal anymore.', 'nexoforge' ) );
	}
}
