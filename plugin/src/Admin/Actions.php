<?php

namespace NexoForge\Admin;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Mcp\Authenticator;
use NexoForge\Mcp\ConnectorKey;
use NexoForge\OAuth\ConnectedApps;
use NexoForge\Proposals\Proposals;
use NexoForge\Proposals\Review;
use NexoForge\Snapshots\Snapshots;

/**
 * State-changing admin actions (admin-post.php). Each one requires manage_options and a nonce,
 * does its work and redirects back to the screen with a notice.
 */
final class Actions {

	public const QUERY_KEY_OPTION = Authenticator::QUERY_KEY_OPTION;
	public const KEY_TRANSIENT    = 'nexoforge_new_key_';
	/** How long a just-generated key waits to be displayed. */
	public const KEY_TTL = MINUTE_IN_SECONDS;
	public const NOTICE_TRANSIENT = 'nexoforge_notice_';

	private const HANDLERS = array(
		'generate_key'     => 'connection',
		'revoke_key'       => 'connection',
		'set_query_key'    => 'connection',
		'disconnect_app'   => 'connection',
		'disconnect_all_apps' => 'connection',
		'create_ai_user'   => 'ai',
		'set_ai_access'    => 'ai',
		'set_write_mode'   => 'ai',
		'delete_ai_user'   => 'ai',
		'restore_snapshot' => 'activity',
		'approve_proposal' => 'proposals',
		'reject_proposal'  => 'proposals',
	);

	public function register(): void {
		foreach ( array_keys( self::HANDLERS ) as $name ) {
			add_action( 'admin_post_nexoforge_' . $name, array( $this, 'handle_' . $name ) );
		}
	}

	public static function action_name( string $name ): string {
		return 'nexoforge_' . $name;
	}

	public function handle_generate_key(): void {
		$this->guard( 'generate_key' );
		$key = ( new ConnectorKey() )->generate();
		// Shown once on the next render, then deleted. Until then it waits in a transient (an options
		// row without a persistent object cache) for at most KEY_TTL, encrypted with a key derived
		// from the site salts. When AUTH_KEY/AUTH_SALT are defined in wp-config.php (the normal
		// case) the database alone cannot decrypt it; if WordPress generated the salts itself they
		// live in wp_options too, and only the short TTL limits the exposure.
		set_transient( self::KEY_TRANSIENT . get_current_user_id(), self::seal( $key ), self::KEY_TTL );
		$this->finish( 'generate_key', 'success', __( 'New connector key generated. Copy it now: it is shown only once. The previous key no longer works.', 'nexoforge' ) );
	}

	public function handle_revoke_key(): void {
		$this->guard( 'revoke_key' );
		( new ConnectorKey() )->revoke();
		delete_transient( self::KEY_TRANSIENT . get_current_user_id() );
		$this->finish( 'revoke_key', 'success', __( 'Connector key revoked. No AI app can connect until you generate a new one.', 'nexoforge' ) );
	}

	public function handle_set_query_key(): void {
		$this->guard( 'set_query_key' );
		update_option( self::QUERY_KEY_OPTION, $this->flag() );
		$this->finish( 'set_query_key', 'success', __( 'Setting saved.', 'nexoforge' ) );
	}

	public function handle_disconnect_app(): void {
		$id = isset( $_REQUEST['client_id'] ) ? wp_unslash( $_REQUEST['client_id'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in guard(); only compared with stored ids and bound to a prepared query.
		$id = is_string( $id ) ? $id : '';
		$this->guard( 'disconnect_app', $id );

		$app = ( new ConnectedApps() )->disconnect( $id );
		if ( null === $app ) {
			$this->finish( 'disconnect_app', 'error', __( 'That app is no longer connected.', 'nexoforge' ) );
		}
		/* translators: %s: name of the app, as given by the app itself. */
		$this->finish( 'disconnect_app', 'success', sprintf( __( '%s was disconnected. Its access is revoked.', 'nexoforge' ), $app['name'] ) );
	}

	public function handle_disconnect_all_apps(): void {
		$this->guard( 'disconnect_all_apps' );
		$count = ( new ConnectedApps() )->disconnect_all();
		if ( 0 === $count ) {
			$this->finish( 'disconnect_all_apps', 'error', __( 'No apps were connected.', 'nexoforge' ) );
		}
		$this->finish( 'disconnect_all_apps', 'success', __( 'All apps were disconnected. Their access is revoked.', 'nexoforge' ) );
	}

	public function handle_create_ai_user(): void {
		$this->guard( 'create_ai_user' );
		$result = ( new AiUser() )->create_ai_user();
		if ( is_wp_error( $result ) ) {
			$this->finish( 'create_ai_user', 'error', $result->get_error_message() );
		}
		$this->finish( 'create_ai_user', 'success', __( 'AI user ready.', 'nexoforge' ) );
	}

	public function handle_set_ai_access(): void {
		$this->guard( 'set_ai_access' );
		update_option( AiUser::ACCESS_OPTION, $this->flag() );
		$this->finish( 'set_ai_access', 'success', __( 'Setting saved.', 'nexoforge' ) );
	}

	public function handle_set_write_mode(): void {
		$this->guard( 'set_write_mode' );
		$mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? wp_unslash( $_POST['mode'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); compared with the known levels.
		if ( ! ( new WriteMode() )->set( $mode ) ) {
			$this->finish( 'set_write_mode', 'error', __( 'Choose one of the options. Nothing was changed.', 'nexoforge' ) );
		}
		$this->finish( 'set_write_mode', 'success', __( 'Setting saved.', 'nexoforge' ) );
	}

	public function handle_delete_ai_user(): void {
		$this->guard( 'delete_ai_user' );
		$result = ( new AiUser() )->delete_ai_user( get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$this->finish( 'delete_ai_user', 'error', $result->get_error_message() );
		}
		$this->finish( 'delete_ai_user', 'success', __( 'AI user deleted. Its content now belongs to you.', 'nexoforge' ) );
	}

	public function handle_restore_snapshot(): void {
		$id = isset( $_REQUEST['snapshot_id'] ) ? absint( wp_unslash( $_REQUEST['snapshot_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard().
		$this->guard( 'restore_snapshot', (string) $id );

		$snapshots = new Snapshots();
		$snapshot  = $snapshots->get( $id );
		if ( ! $snapshot || ! get_post( $snapshot->post_parent ) ) {
			$this->finish( 'restore_snapshot', 'error', __( 'That snapshot no longer exists.', 'nexoforge' ) );
		}
		if ( ! current_user_can( 'edit_post', $snapshot->post_parent ) ) {
			$this->finish( 'restore_snapshot', 'error', __( 'You are not allowed to edit this content.', 'nexoforge' ) );
		}

		$rolled = $snapshots->rollback_to( $snapshot );
		if ( is_wp_error( $rolled ) ) {
			$this->finish( 'restore_snapshot', 'error', $rolled->get_error_message() );
		}
		$this->finish( 'restore_snapshot', 'success', __( 'Snapshot restored. The previous state was saved as a new snapshot.', 'nexoforge' ) );
	}

	/**
	 * Approve: the capability is S2's (see Review::can_decide), so reviewers who are not administrators may use it.
	 * The nonce is bound to the proposal; WordPress binds it to the user.
	 */
	public function handle_approve_proposal(): void {
		$id = $this->guard_review( 'approve_proposal' );

		$result = ( new Review() )->approve( $id );
		if ( is_wp_error( $result ) ) {
			$this->finish( 'approve_proposal', 'error', $result->get_error_message() );
		}
		$message = __( 'Proposal approved and applied.', 'nexoforge' );
		$this->finish( 'approve_proposal', 'success', '' !== $result['note'] ? $message . ' ' . $result['note'] : $message );
	}

	public function handle_reject_proposal(): void {
		$id      = $this->guard_review( 'reject_proposal' );
		$comment = isset( $_POST['comment'] ) && is_string( $_POST['comment'] ) ? wp_unslash( $_POST['comment'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard_review(); sanitised and capped by Proposals::set_status().

		$result = ( new Review() )->reject( $id, $comment );
		if ( is_wp_error( $result ) ) {
			$this->finish( 'reject_proposal', 'error', $result->get_error_message() );
		}
		$this->finish( 'reject_proposal', 'success', __( 'Proposal rejected. The AI can read your comment.', 'nexoforge' ) );
	}

	/**
	 * Who may decide the proposal (then the nonce for that action and proposal); both end the request with wp_die().
	 * A missing proposal looks like a forbidden one, so its ID is not confirmed.
	 *
	 * @return int The proposal ID.
	 */
	private function guard_review( string $name ): int {
		$id = isset( $_REQUEST['proposal_id'] ) ? absint( wp_unslash( $_REQUEST['proposal_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		if ( ! ( new Review() )->can_decide( ( new Proposals() )->find( $id ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nexoforge' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::action_name( $name ) . $id );
		return $id;
	}

	/**
	 * Encrypts a just-generated key for its short wait in a transient.
	 */
	public static function seal( string $key ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $key, $nonce, self::box_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext.
	}

	/**
	 * The key sealed by seal(), or '' when the value is missing, malformed or was tampered with.
	 *
	 * @param mixed $sealed
	 */
	public static function open( $sealed ): string {
		if ( ! is_string( $sealed ) ) {
			return '';
		}
		$raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		try {
			$key = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::box_key() );
		} catch ( \SodiumException $e ) {
			return '';
		}
		return is_string( $key ) ? $key : '';
	}

	private static function box_key(): string {
		return sodium_crypto_generichash( 'nexoforge-pending-key|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Capability then nonce; both end the request with wp_die() when they fail.
	 */
	private function guard( string $name, string $suffix = '' ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nexoforge' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::action_name( $name ) . $suffix );
	}

	/**
	 * Exactly '1' when the checkbox was sent as "1", otherwise '0'.
	 */
	private function flag(): string {
		$value = isset( $_POST['enabled'] ) ? wp_unslash( $_POST['enabled'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); compared to a literal.
		return '1' === $value ? '1' : '0';
	}

	/**
	 * Stores the notice for the next render and redirects back to the tab. Never returns.
	 */
	private function finish( string $name, string $type, string $message ): void {
		set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
		wp_safe_redirect( 'proposals' === self::HANDLERS[ $name ] ? ProposalsScreen::url() : Screen::tab_url( self::HANDLERS[ $name ] ) );
		exit;
	}
}
