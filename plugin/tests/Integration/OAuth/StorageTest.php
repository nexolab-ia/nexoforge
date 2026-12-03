<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Client;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Schema;
use WP_UnitTestCase;

final class StorageTest extends WP_UnitTestCase {

	public function test_tables_exist_with_the_documented_columns(): void {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'nexoforge_oauth_clients', Schema::clients_table() );
		$this->assertSame( $wpdb->prefix . 'nexoforge_oauth_tokens', Schema::tokens_table() );

		$clients = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::clients_table() ); // phpcs:ignore
		foreach ( array( 'client_id', 'name', 'redirect_uris', 'source', 'created_at', 'last_used' ) as $column ) {
			$this->assertContains( $column, $clients );
		}
		$tokens = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::tokens_table() ); // phpcs:ignore
		foreach ( array( 'token_hash', 'type', 'client_id', 'family_id', 'resource', 'scope', 'redirect_uri', 'code_challenge', 'user_id', 'expires_at', 'revoked', 'used', 'created_at' ) as $column ) {
			$this->assertContains( $column, $tokens );
		}
		foreach ( $tokens as $column ) {
			$this->assertNotSame( 'token', $column, 'no plaintext token column' );
		}
	}

	public function test_schema_version_option_is_set_and_a_bump_reinstalls_cheaply(): void {
		global $wpdb;
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );

		// Nothing happens (no query against information_schema) when the version is current.
		$before = $wpdb->num_queries;
		Schema::maybe_upgrade();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before );

		// An old/missing version triggers dbDelta again and stores the current version.
		update_option( Schema::VERSION_OPTION, '0' );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::tokens_table() ) ) );
	}

	public function test_daily_purge_is_scheduled_and_removes_only_expired_rows(): void {
		global $wpdb;
		Schema::schedule();
		$this->assertNotFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
		$this->assertSame( 'daily', wp_get_schedule( Schema::PURGE_HOOK ) );
		$this->assertNotFalse( has_action( Schema::PURGE_HOOK ) );

		$now = time();
		foreach ( array( 'old' => $now - 10, 'live' => $now + 1000 ) as $label => $expires ) {
			$wpdb->insert( Schema::tokens_table(), array(
				'token_hash' => hash( 'sha256', $label ), 'type' => 'access', 'client_id' => 'c', 'family_id' => 'f',
				'resource' => 'r', 'scope' => 'nexoforge', 'user_id' => 1, 'expires_at' => $expires, 'created_at' => $now,
			) );
		}
		do_action( Schema::PURGE_HOOK );
		$this->assertSame( array( hash( 'sha256', 'live' ) ), $wpdb->get_col( 'SELECT token_hash FROM ' . Schema::tokens_table() ) ); // phpcs:ignore
	}

	public function test_client_repository_round_trip(): void {
		$repo = new ClientRepository();
		$this->assertNull( $repo->find( 'https://x.example/c.json' ) );

		$client = $repo->create( 'https://x.example/c.json', 'X app', array( 'https://x.example/cb', 'http://localhost/cb' ), 'cimd' );
		$this->assertInstanceOf( Client::class, $client );

		$found = $repo->find( 'https://x.example/c.json' );
		$this->assertSame( 'X app', $found->name );
		$this->assertSame( array( 'https://x.example/cb', 'http://localhost/cb' ), $found->redirect_uris );
		$this->assertSame( 'cimd', $found->source );
		$this->assertNull( $found->last_used );

		$repo->touch( 'https://x.example/c.json' );
		$this->assertNotNull( $repo->find( 'https://x.example/c.json' )->last_used );

		$repo->delete( 'https://x.example/c.json' );
		$this->assertNull( $repo->find( 'https://x.example/c.json' ) );
	}

	public function test_client_repository_rejects_bad_input_and_duplicates(): void {
		$repo = new ClientRepository();
		$repo->create( 'dup', 'A', array( 'https://a.example/cb' ), 'test' );
		foreach ( array(
			array( '', 'n', array( 'https://a.example/cb' ) ),
			array( 'no-uris', 'n', array() ),
			array( 'dup', 'B', array( 'https://b.example/cb' ) ),
			array( 'frag', 'n', array( 'https://a.example/cb#x' ) ),
			array( 'bad', 'n', array( 'not a url' ) ),
			array( 'js', 'n', array( 'javascript:alert(1)' ) ),
		) as $args ) {
			$this->assertWPError( $repo->create( $args[0], $args[1], $args[2], 'test' ), $args[0] );
		}
		$this->assertSame( 'A', $repo->find( 'dup' )->name, 'duplicate did not overwrite' );
		$this->assertNull( $repo->find( 'no-uris' ) );
	}

	public function test_unknown_clients_can_be_resolved_through_a_filter(): void {
		$repo = new ClientRepository();
		add_filter( 'nexoforge_oauth_resolve_client', static function ( $client, $id ) use ( $repo ) {
			return 'https://cimd.example/c.json' === $id ? $repo->create( $id, 'CIMD', array( 'https://cimd.example/cb' ), 'cimd' ) : $client;
		}, 10, 2 );
		$this->assertSame( 'CIMD', $repo->find( 'https://cimd.example/c.json' )->name );
		$this->assertNull( $repo->find( 'https://nope.example/c.json' ) );
	}

	/** @return array<string,array{0:string,1:bool}> */
	public static function redirect_uris(): array {
		return array(
			'https'                         => array( 'https://app.example/cb', true ),
			'https with port and path'      => array( 'https://app.example:8443/a/b?x=1', true ),
			'http on a public host'         => array( 'http://app.example/cb', false ),
			'http on an ip'                 => array( 'http://203.0.113.5/cb', false ),
			'http on a lookalike host'      => array( 'http://localhost.evil.example/cb', false ),
			'http localhost'                => array( 'http://localhost/cb', true ),
			'http localhost port'           => array( 'http://localhost:54321/cb', true ),
			'http 127.0.0.1'                => array( 'http://127.0.0.1:8080/cb', true ),
			'http ipv6 loopback'            => array( 'http://[::1]:8080/cb', true ),
			'http uppercase loopback'       => array( 'http://LOCALHOST/cb', true ),
			'private-use scheme with host'  => array( 'cursor://anysphere.cursor-retrieval/oauth/callback', true ),
			'private-use reverse-dns scheme' => array( 'com.example.app:/cb', true ),
			'javascript'                    => array( 'javascript:alert(1)', false ),
			'data'                          => array( 'data:text/html,hi', false ),
			'vbscript'                      => array( 'vbscript:msgbox(1)', false ),
			'file'                          => array( 'file:///etc/passwd', false ),
			'ftp'                           => array( 'ftp://app.example/cb', false ),
			'credentials'                   => array( 'https://user:pw@app.example/cb', false ),
			'fragment'                      => array( 'https://app.example/cb#x', false ),
			'no scheme'                     => array( '//app.example/cb', false ),
		);
	}

	/** @dataProvider redirect_uris */
	public function test_redirect_uri_policy( string $uri, bool $valid ): void {
		$this->assertSame( $valid, ClientRepository::is_valid_redirect_uri( $uri ), $uri );
	}

	public function test_clients_source_has_no_default(): void {
		global $wpdb;
		$source = $wpdb->get_row( 'SHOW COLUMNS FROM ' . Schema::clients_table() . " LIKE 'source'", ARRAY_A ); // phpcs:ignore
		$this->assertNull( $source['Default'] );
		$this->assertSame( 'NO', $source['Null'] );
	}
}
