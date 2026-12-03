<?php

namespace NexoForge\OAuth;

/** A registered OAuth client (public client, no secret). */
final class Client {

	/** Grant types of a client that did not state any (stored clients from before they were recorded, CIMD documents without `grant_types`). */
	public const DEFAULT_GRANTS = array( 'authorization_code', 'refresh_token' );

	/**
	 * @param list<string> $redirect_uris
	 * @param list<string> $grant_types
	 */
	public function __construct(
		public readonly string $client_id,
		public readonly string $name,
		public readonly array $redirect_uris,
		public readonly string $source,
		public readonly int $created_at,
		public readonly ?int $last_used = null,
		public readonly array $grant_types = self::DEFAULT_GRANTS
	) {}

	public function allows_grant( string $grant ): bool {
		return in_array( $grant, $this->grant_types, true );
	}
}
