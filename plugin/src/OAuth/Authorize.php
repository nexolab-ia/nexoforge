<?php

namespace NexoForge\OAuth;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;

/**
 * The browser side of the flow: GET shows the consent page, POST records the decision.
 *
 * Order of checks (all fail closed):
 *  1. client_id known and redirect_uri registered → otherwise an error PAGE, never a redirect.
 *     Only STORED clients are looked up here: a client_id that is an unknown CIMD URL (or a stored
 *     CIMD client that needs refreshing) makes the server fetch a URL the requester chose, so that
 *     happens only once the user is logged in and may manage options (see below).
 *  2. other request errors → redirect to the (now trusted) redirect_uri with RFC 6749 error params.
 *  3. not logged in → wp-login and back; logged in without manage_options → access_denied page.
 *  4. no AI user / AI access off → explanation page, nothing is issued.
 *  5. POST only: nonce, then the decision.
 *
 * The helpers that end the request (error_page, redirect_to_client, page, consent_page and the
 * $fail closure) are declared `never`, so code after a call to them is unreachable and a future
 * edit cannot fall through into issuing a code.
 *
 * Every response carries no-cache and anti-framing headers.
 */
final class Authorize {

	private const NONCE_PREFIX = 'nexoforge_oauth_authorize_';
	private const CODE_CHALLENGE_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

	private int $status = 0;

	/** @var array<string,string> */
	private array $headers = array();

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 0 );
	}

	public function status(): int {
		return $this->status;
	}

	/** @return array<string,string> Headers sent (or that would be sent) with the last response. */
	public function headers(): array {
		return $this->headers;
	}

	public function maybe_handle(): void {
		if ( ! isset( $_GET[ Endpoints::QUERY_VAR ] ) || 'authorize' !== $_GET[ Endpoints::QUERY_VAR ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$this->handle();
	}

	public function handle(): void {
		$is_post = 'POST' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$in      = wp_unslash( $is_post ? $_POST : $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$in      = is_array( $in ) ? $in : array();

		// 1. Client and redirect URI: the only things we trust before anything else is checked.
		$repo      = new ClientRepository();
		$client_id = $this->string( $in, 'client_id' );
		$client    = null !== $client_id ? $repo->find_stored( $client_id ) : null;
		$deferred  = null === $client && null !== $client_id && Cimd::is_client_id_url( $client_id );
		if ( $deferred ) {
			// An unknown client_id that is an https URL: resolving it means fetching it. Not for
			// anonymous visitors or users who cannot approve anything anyway.
			if ( ! is_user_logged_in() ) {
				$this->send_headers();
				auth_redirect();
				return;
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				$this->error_page( __( 'Only site administrators can connect apps. Ask an administrator to approve this connection.', 'nexoforge' ), 403 );
			}
			$client = $repo->find( $client_id );
		}
		if ( null === $client ) {
			$this->error_page( __( 'This sign-in link is not valid: the app is not registered on this site. Nothing was sent to the app.', 'nexoforge' ), 400 );
		}
		$redirect_uri = $this->string( $in, 'redirect_uri' );
		if ( null === $redirect_uri || ! RedirectUri::matches( $redirect_uri, $client->redirect_uris ) ) {
			$this->error_page( __( 'This sign-in link is not valid: the return address is not registered for this app. Nothing was sent to the app.', 'nexoforge' ), 400 );
		}

		// 2. Everything else is reported to the app.
		$state = $this->string( $in, 'state' );
		$fail  = function ( string $error, string $description ) use ( $redirect_uri, $state ): never {
			$this->redirect_to_client( $redirect_uri, array_filter( array(
				'error'             => $error,
				'error_description' => $description,
				'state'             => $state,
			), static fn( $v ) => null !== $v ) );
		};

		if ( 'code' !== ( $in['response_type'] ?? null ) ) {
			$fail( isset( $in['response_type'] ) ? 'unsupported_response_type' : 'invalid_request', 'response_type must be "code".' );
		}
		$challenge = $this->string( $in, 'code_challenge' );
		if ( null === $challenge || ! preg_match( self::CODE_CHALLENGE_PATTERN, $challenge ) ) {
			$fail( 'invalid_request', 'A valid S256 code_challenge is required (PKCE).' );
		}
		if ( 'S256' !== ( $in['code_challenge_method'] ?? null ) ) {
			$fail( 'invalid_request', 'code_challenge_method must be "S256".' );
		}
		$scope = $this->normalize_scope( $in['scope'] ?? null );
		if ( null === $scope ) {
			$fail( 'invalid_scope', 'Unsupported scope. Supported: ' . implode( ' ', Endpoints::scopes() ) . '.' );
		}
		if ( array_key_exists( 'resource', $in ) && Endpoints::resource() !== $in['resource'] ) {
			$fail( 'invalid_target', 'resource must be ' . Endpoints::resource() );
		}

		// 3. Who is approving.
		if ( ! is_user_logged_in() ) {
			$this->send_headers();
			auth_redirect();
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			$this->error_page( __( 'Only site administrators can connect apps. Ask an administrator to approve this connection.', 'nexoforge' ), 403 );
		}
		if ( ! $deferred && 'cimd' === $client->source ) {
			// A stored CIMD client may be stale: refresh it now that the approver is known, and
			// check the return address against what the app says today.
			$client = $repo->find( $client->client_id );
			if ( null === $client || ! RedirectUri::matches( $redirect_uri, $client->redirect_uris ) ) {
				$this->error_page( __( 'This sign-in link is not valid: the return address is not registered for this app. Nothing was sent to the app.', 'nexoforge' ), 400 );
			}
		}

		$restore = switch_to_user_locale( get_current_user_id() );
		try {
			// 4. Never issue anything while the AI cannot act.
			$ai = new AiUser();
			$id = $ai->get_ai_user_id();
			if ( $id <= 0 || ! get_userdata( $id ) ) {
				$this->error_page( __( 'There is no AI user yet. Create it in NexoForge → AI access, then connect the app again.', 'nexoforge' ), 409 );
			}
			if ( '1' !== (string) get_option( AiUser::ACCESS_OPTION, '1' ) ) {
				$this->error_page( __( 'AI access is switched off on this site, so no app can be connected. Switch it on in NexoForge → AI access and try again.', 'nexoforge' ), 409 );
			}

			$fields = array_filter( array(
				'response_type'         => 'code',
				'client_id'             => $client->client_id,
				'redirect_uri'          => $redirect_uri,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'scope'                 => $scope,
				'state'                 => $state,
				'resource'              => isset( $in['resource'] ) ? Endpoints::resource() : null,
			), static fn( $v ) => null !== $v );
			$nonce_action = self::NONCE_PREFIX . substr( hash( 'sha256', $client->client_id . '|' . $redirect_uri . '|' . $challenge ), 0, 16 );

			if ( ! $is_post ) {
				$this->consent_page( $client, $redirect_uri, $fields, wp_create_nonce( $nonce_action ) );
			}

			// 5. The decision.
			$nonce = $this->string( $in, '_wpnonce' );
			if ( null === $nonce || ! wp_verify_nonce( $nonce, $nonce_action ) ) {
				$this->error_page( __( 'This request has expired or is not valid. Go back to the app and start again.', 'nexoforge' ), 403 );
			}
			$decision = $in['decision'] ?? null;
			if ( 'deny' === $decision ) {
				$this->redirect_to_client( $redirect_uri, array_filter( array(
					'error'             => 'access_denied',
					'error_description' => 'The user denied the request.',
					'state'             => $state,
				), static fn( $v ) => null !== $v ) );
			}
			if ( 'approve' !== $decision ) {
				$this->error_page( __( 'This request has expired or is not valid. Go back to the app and start again.', 'nexoforge' ), 400 );
			}

			$code = ( new TokenStore() )->issue( TokenStore::CODE, array(
				'client_id'      => $client->client_id,
				'family_id'      => TokenStore::new_family(),
				'resource'       => Endpoints::resource(),
				'scope'          => $scope,
				'user_id'        => get_current_user_id(),
				'redirect_uri'   => $redirect_uri,
				'code_challenge' => $challenge,
			), TokenStore::CODE_TTL );

			$this->redirect_to_client( $redirect_uri, array_filter( array(
				'code'  => $code,
				'state' => $state,
			), static fn( $v ) => null !== $v ) );
		} finally {
			if ( $restore ) {
				restore_previous_locale();
			}
		}
	}

	/** @param array<string,mixed> $in */
	private function string( array $in, string $key ): ?string {
		return isset( $in[ $key ] ) && is_string( $in[ $key ] ) && '' !== $in[ $key ] ? $in[ $key ] : null;
	}

	/** Space-separated scopes ⊆ supported; always contains `nexoforge`. Null when anything is unsupported. */
	private function normalize_scope( $raw ): ?string {
		if ( null === $raw || '' === $raw ) {
			return Endpoints::SCOPE;
		}
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$requested = preg_split( '/ +/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $requested as $scope ) {
			if ( ! in_array( $scope, Endpoints::scopes(), true ) ) {
				return null;
			}
		}
		return implode( ' ', array_values( array_intersect( Endpoints::scopes(), array_merge( array( Endpoints::SCOPE ), $requested ) ) ) );
	}

	private function send_headers(): void {
		$this->headers = array(
			'Cache-Control'           => 'no-store, no-cache, must-revalidate, max-age=0',
			'Pragma'                  => 'no-cache',
			'X-Frame-Options'         => 'DENY',
			'Content-Security-Policy' => "frame-ancestors 'none'",
			'Referrer-Policy'         => 'no-referrer',
		);
		if ( headers_sent() ) {
			return;
		}
		foreach ( $this->headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/** @param array<string,string> $params */
	private function redirect_to_client( string $uri, array $params ): never {
		$params['iss'] = Endpoints::issuer();
		$this->status  = 302;
		$this->send_headers();
		wp_redirect( $uri . ( str_contains( $uri, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), 302, 'NexoForge' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the URI is a registered redirect URI.
		exit;
	}

	private function error_page( string $message, int $status ): never {
		$this->page( __( 'NexoForge sign-in', 'nexoforge' ), '<p>' . esc_html( $message ) . '</p>', $status );
	}

	private function page( string $title, string $html, int $status ): never {
		$this->status = $status;
		$this->send_headers();
		wp_die( $html, esc_html( $title ), array( 'response' => $status, 'back_link' => false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}

	/** @param array<string,string> $fields */
	private function consent_page( Client $client, string $redirect_uri, array $fields, string $nonce ): never {
		$user = wp_get_current_user();
		$host = (string) wp_parse_url( $redirect_uri, PHP_URL_HOST );
		if ( '' === $host ) {
			$host = (string) wp_parse_url( $redirect_uri, PHP_URL_SCHEME ) . '://';
		}
		$write_mode = ( new WriteMode() )->current();

		$hidden = '';
		foreach ( $fields + array( '_wpnonce' => $nonce ) as $name => $value ) {
			$hidden .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}

		$html  = '<h1>' . esc_html( sprintf(
			/* translators: %s: app name. */
			__( 'Connect %s to this site?', 'nexoforge' ),
			$client->name
		) ) . '</h1>';
		$html .= '<p>' . esc_html( sprintf(
			/* translators: 1: user login, 2: host of the app's return address. */
			__( 'You are signed in as %1$s. If you approve, you will be sent back to %2$s.', 'nexoforge' ),
			$user->user_login,
			$host
		) ) . '</p>';
		if ( 'cimd' === $client->source ) {
			$html .= '<p>' . esc_html( sprintf(
				/* translators: %s: host of the app's client ID address. */
				__( 'The name and identity of this app come from %s (the address of its client ID), not from this site.', 'nexoforge' ),
				(string) wp_parse_url( $client->client_id, PHP_URL_HOST )
			) ) . '</p>';
		}
		$html .= '<p><strong>' . esc_html__( 'This app will be able to:', 'nexoforge' ) . '</strong></p><ul>';
		$html .= '<li>' . esc_html__( 'Act on this site as the limited “NexoForge AI” user: never as you, and never as an administrator.', 'nexoforge' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Read your design system and work on pages, posts and Divi projects, and upload images, within what that AI user is allowed to do.', 'nexoforge' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Respect your AI access setting: you can switch it off at any time in NexoForge → AI access.', 'nexoforge' ) . '</li>';
		$write_notes = array(
			WriteMode::DIRECT    => __( 'Publish content, unless you restrict it in NexoForge → AI access.', 'nexoforge' ),
			WriteMode::DRAFTS    => __( 'Save drafts only: publishing is currently not allowed for the AI user.', 'nexoforge' ),
			WriteMode::PROPOSALS => __( 'Propose changes only: nothing is published or changed until a person approves it.', 'nexoforge' ),
		);
		$html .= '<li>' . esc_html( $write_notes[ $write_mode ] ) . '</li></ul>';
		$html .= '<p>' . esc_html__( 'Only approve if you started this connection from an app you trust.', 'nexoforge' ) . '</p>';
		$html .= '<form method="post" action="' . esc_url( Endpoints::authorization_endpoint() ) . '">' . $hidden
			. '<button type="submit" name="decision" value="approve" class="button button-primary">' . esc_html__( 'Approve', 'nexoforge' ) . '</button> '
			. '<button type="submit" name="decision" value="deny" class="button">' . esc_html__( 'Deny', 'nexoforge' ) . '</button></form>';

		$this->page( __( 'NexoForge sign-in', 'nexoforge' ), $html, 200 );
	}
}
