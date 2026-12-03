<?php

namespace NexoForge\OAuth;

/**
 * The apps that are connected through OAuth right now, and how to disconnect them.
 *
 * An app is "connected" while at least one of its token families is live: an unrevoked, unexpired
 * access token, or an unrevoked, unexpired refresh token that was not rotated yet. Authorization
 * codes do not count (they live 60 seconds and nothing was issued from them yet).
 */
final class ConnectedApps {

	/**
	 * @return list<array{client_id:string,name:string,source:string,approvers:list<int>,since:int,last_used:?int}>
	 *         Oldest connection first.
	 */
	public function all(): array {
		global $wpdb;
		$tokens = Schema::tokens_table();
		// Every row (codes and rotated tokens too) of the live families: the first one marks when the app was connected.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT t.client_id, t.user_id, t.created_at FROM {$tokens} t WHERE t.family_id IN (
				SELECT DISTINCT l.family_id FROM {$tokens} l
				WHERE l.type IN (%s, %s) AND l.revoked = 0 AND l.expires_at >= %d AND (l.type = %s OR l.used = 0)
			) ORDER BY t.id ASC",
			TokenStore::ACCESS,
			TokenStore::REFRESH,
			time(),
			TokenStore::ACCESS
		), ARRAY_A );

		$apps = array();
		foreach ( $rows as $row ) {
			$id = (string) $row['client_id'];
			if ( ! isset( $apps[ $id ] ) ) {
				$apps[ $id ] = array( 'since' => (int) $row['created_at'], 'approvers' => array() );
			}
			$apps[ $id ]['since'] = min( $apps[ $id ]['since'], (int) $row['created_at'] );
			if ( ! in_array( (int) $row['user_id'], $apps[ $id ]['approvers'], true ) ) {
				$apps[ $id ]['approvers'][] = (int) $row['user_id'];
			}
		}

		$clients = new ClientRepository();
		$list    = array();
		foreach ( $apps as $id => $data ) {
			$client = $clients->find_stored( (string) $id );
			if ( null === $client ) {
				continue;
			}
			$list[] = array(
				'client_id' => $client->client_id,
				'name'      => $client->name,
				'source'    => $client->source,
				'approvers' => $data['approvers'],
				'since'     => $data['since'],
				'last_used' => $client->last_used,
			);
		}
		usort( $list, static fn( array $a, array $b ): int => $a['since'] <=> $b['since'] );
		return $list;
	}

	/**
	 * Revokes every token family of the app. A DCR app is deleted too (it only exists because the
	 * app registered itself and will register again); other apps keep their (document-backed) record.
	 *
	 * @return array{client_id:string,name:string,source:string,approvers:list<int>,since:int,last_used:?int}|null
	 *         The app as it was listed, or null when it is not connected (nothing was changed).
	 */
	public function disconnect( string $client_id ): ?array {
		foreach ( $this->all() as $app ) {
			if ( $app['client_id'] === $client_id ) {
				$this->revoke( $client_id, $app['source'] );
				return $app;
			}
		}
		return null;
	}

	/**
	 * Disconnects every listed app and revokes every other live token row too (families whose client
	 * row is gone are not listed but must not outlive "disconnect all").
	 *
	 * @return int Number of listed apps disconnected.
	 */
	public function disconnect_all(): int {
		$apps = $this->all();
		foreach ( $apps as $app ) {
			$this->revoke( $app['client_id'], $app['source'] );
		}
		( new TokenStore() )->revoke_all();
		return count( $apps );
	}

	private function revoke( string $client_id, string $source ): void {
		( new TokenStore() )->revoke_client( $client_id );
		if ( 'dcr' === $source ) {
			( new ClientRepository() )->delete( $client_id );
		}
	}
}
