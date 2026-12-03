<?php

namespace NexoForge\OAuth;

/** A registered OAuth client (public client, no secret). */
final class Client {

	/**
	 * @param list<string> $redirect_uris
	 */
	public function __construct(
		public readonly string $client_id,
		public readonly string $name,
		public readonly array $redirect_uris,
		public readonly string $source,
		public readonly int $created_at,
		public readonly ?int $last_used = null
	) {}
}
