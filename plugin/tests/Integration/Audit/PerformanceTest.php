<?php

namespace NexoForge\Tests\Integration\Audit;

use NexoForge\Access\AiUser;
use NexoForge\Audit\Engine;
use NexoForge\Audit\Performance;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Proposals;
use WP_UnitTestCase;

/** S1.3, S1.4: performance hints (image weight and dimensions from the media library, page size), read-only. */
final class PerformanceTest extends WP_UnitTestCase {

	use AuditFixtures;

	private const KB = 1024;
	private const MB = 1048576;

	/** @var list<string> Files made in the uploads directory, removed in tear_down. */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		wp_set_current_user( ( new AiUser() )->create_ai_user() );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * An image attachment with explicit metadata; returns its original URL.
	 *
	 * @param array<string,mixed> $meta Merged over {file, width, height, sizes}.
	 */
	private function attachment( string $rel, array $meta = array() ): string {
		$id = self::factory()->attachment->create_object( array( 'file' => $rel, 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $id, $meta + array( 'file' => $rel, 'width' => 1200, 'height' => 800, 'sizes' => array() ) );
		return wp_get_upload_dir()['baseurl'] . '/' . $rel;
	}

	/** @return array<string,mixed> */
	private function audit_all( array $tree ): array {
		$id     = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Audited', 'post_status' => 'publish', 'post_content' => wp_slash( self::markup( $tree ) ) ) );
		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $id ) );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** @return list<array<string,mixed>> */
	private function of( array $tree, string $check ): array {
		return array_values( array_filter( $this->audit_all( $tree )['findings'], static fn( $f ) => $f['check'] === $check ) );
	}

	private function sized( string $rel, int $bytes, array $meta = array() ): string {
		return $this->attachment( $rel, $meta + array( 'filesize' => $bytes ) );
	}

	public function test_the_thresholds_are_documented_constants(): void {
		$this->assertSame( 300 * self::KB, Performance::NOTICE_BYTES );
		$this->assertSame( self::MB, Performance::WARNING_BYTES );
		$this->assertSame( 2560, Performance::MAX_WIDTH );
		$this->assertSame( 15, Performance::MAX_SECTIONS );
		$this->assertSame( 150, Performance::MAX_MODULES );
		$this->assertSame( array( 'image-weight', 'page-size' ), Engine::PERFORMANCE_CHECKS );
		$this->assertContains( 'image-weight', Engine::CHECKS );
		$this->assertContains( 'page-size', Engine::CHECKS );
	}

	public function test_file_size_thresholds_give_a_notice_then_a_warning(): void {
		$cases = array(
			'a.jpg' => array( 300 * self::KB, array() ),
			'b.jpg' => array( 300 * self::KB + 1, array( 'notice' ) ),
			'c.jpg' => array( self::MB, array( 'notice' ) ),
			'd.jpg' => array( self::MB + 1, array( 'warning' ) ),
		);
		foreach ( $cases as $name => $case ) {
			$url      = $this->sized( "2024/01/$name", $case[0] );
			$findings = $this->of( self::tree( self::image( 'Alt', $url ) ), 'image-weight' );

			$this->assertSame( $case[1], array_column( $findings, 'severity' ), $name );
		}
	}

	public function test_a_finding_names_the_image_the_size_the_path_and_how_to_fix_it(): void {
		$url      = $this->sized( '2024/01/hero.jpg', 1500 * self::KB );
		$findings = $this->of( self::tree( self::image( 'Alt', $url ) ), 'image-weight' );

		$this->assertCount( 1, $findings );
		$f = $findings[0];
		$this->assertSame( array( 'check', 'severity', 'path', 'module', 'message', 'fix' ), array_keys( $f ) );
		$this->assertSame( self::in_column( 'Image 1' ), $f['path'] );
		$this->assertSame( array( 'name' => 'divi/image', 'label' => '' ), $f['module'] );
		$this->assertStringContainsString( 'hero.jpg', $f['message'] );
		$this->assertStringContainsString( size_format( 1500 * self::KB, 1 ), $f['message'] );
		$this->assertNotSame( '', $f['fix'] );
	}

	public function test_a_size_suffix_url_is_judged_by_that_sizes_own_file(): void {
		$base = wp_get_upload_dir()['baseurl'] . '/2024/01/';
		$this->sized(
			'2024/01/photo.jpg',
			2 * self::MB,
			array(
				'width' => 3000, 'height' => 2000,
				'sizes' => array(
					'medium' => array( 'file' => 'photo-300x200.jpg', 'width' => 300, 'height' => 200, 'filesize' => 20 * self::KB ),
					'large'  => array( 'file' => 'photo-1024x683.jpg', 'width' => 1024, 'height' => 683, 'filesize' => 400 * self::KB ),
				),
			)
		);

		$this->assertSame( array(), $this->of( self::tree( self::image( 'A', $base . 'photo-300x200.jpg' ) ), 'image-weight' ) );
		$findings = $this->of( self::tree( self::image( 'A', $base . 'photo-1024x683.jpg' ) ), 'image-weight' );
		$this->assertSame( array( 'notice' ), array_column( $findings, 'severity' ) );
		$this->assertStringContainsString( size_format( 400 * self::KB, 1 ), $findings[0]['message'] );
	}

	public function test_a_scaled_url_and_its_size_variants_resolve_to_the_attachment(): void {
		$base = wp_get_upload_dir()['baseurl'] . '/2024/01/';
		$this->sized(
			'2024/01/big-scaled.jpg',
			1200 * self::KB,
			array(
				'width' => 2560, 'height' => 1700, 'original_image' => 'big.jpg',
				'sizes' => array( 'large' => array( 'file' => 'big-scaled-1024x680.jpg', 'width' => 1024, 'height' => 680, 'filesize' => 90 * self::KB ) ),
			)
		);

		$scaled = $this->of( self::tree( self::image( 'A', $base . 'big-scaled.jpg' ) ), 'image-weight' );
		$this->assertSame( array( 'warning', 'notice' ), array_column( $scaled, 'severity' ) ); // weight, then the registered large size
		$this->assertSame( array(), $this->of( self::tree( self::image( 'A', $base . 'big-scaled-1024x680.jpg' ) ), 'image-weight' ) );
		// A size suffix with no entry in the metadata still resolves to the attachment (and its file is read from disk, absent here).
		$result = $this->audit_all( self::tree( self::image( 'A', $base . 'big-640x425.jpg' ) ) );
		$this->assertSame( 1, $result['performance']['images']['local'] );
	}

	public function test_a_local_file_is_measured_with_filesize_when_the_metadata_has_none(): void {
		$dir = wp_get_upload_dir()['basedir'] . '/2024/01';
		wp_mkdir_p( $dir );
		$this->files[] = $dir . '/disk.jpg';
		file_put_contents( $dir . '/disk.jpg', str_repeat( 'x', 310 * self::KB ) );
		$url = $this->attachment( '2024/01/disk.jpg' );

		$result = $this->audit_all( self::tree( self::image( 'A', $url ) ) );

		$this->assertSame( array( 'notice' ), array_column( array_filter( $result['findings'], static fn( $f ) => 'image-weight' === $f['check'] ), 'severity' ) );
		$this->assertSame( 310 * self::KB, $result['performance']['image_bytes_known'] );
	}

	public function test_an_original_wider_than_the_limit_suggests_a_smaller_size(): void {
		$wide = $this->sized( '2024/01/wide.jpg', 100 * self::KB, array( 'width' => 2561, 'height' => 1800 ) );
		$edge = $this->sized( '2024/01/edge.jpg', 100 * self::KB, array( 'width' => 2560, 'height' => 1800 ) );

		$findings = $this->of( self::tree( self::image( 'A', $wide ), self::image( 'A', $edge ) ), 'image-weight' );

		$this->assertSame( array( self::in_column( 'Image 1' ) ), array_column( $findings, 'path' ) );
		$this->assertSame( 'notice', $findings[0]['severity'] );
		$this->assertStringContainsString( '2561', $findings[0]['message'] );
	}

	public function test_a_heavy_large_original_with_a_registered_smaller_size_names_that_size(): void {
		$sizes = array( 'large' => array( 'file' => 'o-1024x683.jpg', 'width' => 1024, 'height' => 683, 'filesize' => 80 * self::KB ) );
		$heavy = $this->sized( '2024/01/o.jpg', 700 * self::KB, array( 'width' => 2000, 'height' => 1333, 'sizes' => $sizes ) );
		$light = $this->sized( '2024/01/p.jpg', 100 * self::KB, array( 'width' => 2000, 'height' => 1333, 'sizes' => $sizes ) );
		$none  = $this->sized( '2024/01/q.jpg', 100 * self::KB, array( 'width' => 2000, 'height' => 1333 ) );

		$findings = $this->of( self::tree( self::image( 'A', $heavy ), self::image( 'A', $light ), self::image( 'A', $none ) ), 'image-weight' );

		$this->assertSame( array( 'notice', 'notice' ), array_column( $findings, 'severity' ) ); // weight, then the smaller size
		$this->assertSame( array( self::in_column( 'Image 1' ), self::in_column( 'Image 1' ) ), array_column( $findings, 'path' ) );
		$this->assertStringContainsString( 'large', $findings[1]['message'] . $findings[1]['fix'] );
	}

	public function test_external_and_unresolvable_images_give_no_finding_but_are_counted(): void {
		$local = $this->sized( '2024/01/ok.jpg', 10 * self::KB );
		$tree  = self::tree(
			self::image( 'A', 'https://cdn.example.org/huge.jpg' ),
			self::image( 'A', home_url( '/wp-content/themes/x/logo.png' ) ),
			self::image( 'A', wp_get_upload_dir()['baseurl'] . '/2024/01/not-in-library.jpg' ),
			self::image( 'A', $local ),
			self::image( 'A', '' ),
			self::html( '<img src="https://other.example.net/p.png" alt="x"><img src="/wp-content/uploads/2024/01/ok.jpg" alt="x">' )
		);

		$result = $this->audit_all( $tree );

		$this->assertSame( array(), array_values( array_filter( $result['findings'], static fn( $f ) => 'image-weight' === $f['check'] ) ) );
		$this->assertSame( array( 'total' => 6, 'local' => 2, 'external' => 2, 'unresolved' => 2 ), $result['performance']['images'] );
		$this->assertSame( 10 * self::KB, $result['performance']['image_bytes_known'] );
	}

	public function test_images_are_read_from_modules_rich_text_and_backgrounds(): void {
		$heavy = fn( string $name ) => $this->sized( "2024/01/$name.jpg", 2 * self::MB );
		$blurb = self::blurb_image( 'Alt' );
		$blurb['attrs']['imageIcon']['innerContent']['desktop']['value']['src'] = $heavy( 'blurb' );
		$icon = self::blurb_image( 'Alt', 'on' );
		$icon['attrs']['imageIcon']['innerContent']['desktop']['value']['src'] = $heavy( 'icon' );
		$bg = array( 'module' => array( 'decoration' => array( 'background' => array( 'desktop' => array( 'value' => array( 'image' => array( 'url' => $heavy( 'bg' ) ) ) ) ) ) ) );
		$tree = array(
			self::node( 'section', $bg, array( self::node( 'row', array(), array( self::node( 'column', array(), array(
				self::image( 'A', $heavy( 'image' ) ),
				$blurb,
				$icon,
				self::html( '<p><img src="' . $heavy( 'text' ) . '" alt="x"></p>' ),
			) ) ) ) ) ),
		);

		$findings = $this->of( $tree, 'image-weight' );

		$this->assertSame(
			array( 'Section 1', self::in_column( 'Image 1' ), self::in_column( 'Blurb 1 “With image”' ), self::in_column( 'Text 1 “' . '' ) ),
			array_map( static fn( $f ) => str_starts_with( $f['path'], self::in_column( 'Text 1' ) ) ? self::in_column( 'Text 1 “' ) : $f['path'], $findings )
		);
		$this->assertSame( array( 'warning', 'warning', 'warning', 'warning' ), array_column( $findings, 'severity' ) );
	}

	public function test_the_same_url_is_looked_up_once_and_the_lookups_are_capped(): void {
		$url   = $this->sized( '2024/01/same.jpg', 2 * self::MB );
		$count = function ( array $tree ): int {
			wp_cache_flush();
			$n = 0;
			$f = static function ( $sql ) use ( &$n ) {
				if ( str_contains( $sql, '_wp_attached_file' ) ) {
					++$n;
				}
				return $sql;
			};
			add_filter( 'query', $f );
			$this->audit_all( $tree );
			remove_filter( 'query', $f );
			return $n;
		};

		$once  = $count( self::tree( self::image( 'A', $url ) ) );
		$thrice = $count( self::tree( self::image( 'A', $url ), self::image( 'A', $url ), self::image( 'A', $url ) ) );
		$this->assertGreaterThan( 0, $once );
		$this->assertSame( $once, $thrice );

		$many = array();
		for ( $i = 0; $i < Performance::MAX_IMAGE_LOOKUPS + 10; $i++ ) {
			$many[] = self::image( 'A', wp_get_upload_dir()['baseurl'] . "/2024/02/missing-$i.jpg" );
		}
		$this->assertLessThanOrEqual( Performance::MAX_IMAGE_LOOKUPS * 4, $count( self::tree( ...$many ) ) );
		$result = $this->audit_all( self::tree( ...$many ) );
		$this->assertSame( array( 'total' => Performance::MAX_IMAGE_LOOKUPS + 10, 'local' => 0, 'external' => 0, 'unresolved' => Performance::MAX_IMAGE_LOOKUPS + 10 ), $result['performance']['images'] );
	}

	public function test_theme_assets_do_not_use_up_the_media_library_lookups(): void {
		$heavy = $this->sized( '2024/03/late.jpg', 2 * self::MB );
		$many  = array();
		for ( $i = 0; $i < Performance::MAX_IMAGE_LOOKUPS + 5; $i++ ) {
			$many[] = self::image( 'A', home_url( "/wp-content/themes/x/asset-$i.png" ) );
		}
		$result = $this->audit_all( self::tree( ...$many, ...array( self::image( 'A', $heavy ) ) ) );

		$weight = array_values( array_filter( $result['findings'], static fn( $f ) => 'image-weight' === $f['check'] ) );
		$this->assertSame( array( 'warning' ), array_column( $weight, 'severity' ) );
		$this->assertSame( 1, $result['performance']['images']['local'] );
		$this->assertSame( Performance::MAX_IMAGE_LOOKUPS + 5, $result['performance']['images']['unresolved'] );
	}

	public function test_a_file_used_several_times_is_one_finding_and_counted_once(): void {
		$url    = $this->sized( '2024/01/dup.jpg', 2 * self::MB );
		$other  = $this->sized( '2024/01/solo.jpg', 2 * self::MB );
		$result = $this->audit_all( self::tree( self::image( 'A', $url ), self::image( 'A', $other ), self::image( 'A', $url . '?v=2' ), self::html( '<img src="' . $url . '" alt="x">' ) ) );

		$weight = array_values( array_filter( $result['findings'], static fn( $f ) => 'image-weight' === $f['check'] ) );
		$this->assertCount( 2, $weight );
		$this->assertSame( self::in_column( 'Image 1' ), $weight[0]['path'] );
		$this->assertStringContainsString( 'dup.jpg', $weight[0]['message'] );
		$this->assertStringContainsString( '3 times', $weight[0]['message'] );
		$this->assertStringNotContainsString( 'times', $weight[1]['message'] );
		$this->assertSame( 4, $result['performance']['images']['local'] );
		$this->assertSame( 4 * self::MB, $result['performance']['image_bytes_known'] );
	}

	public function test_a_symlink_or_traversal_attachment_never_measures_a_file_outside_uploads(): void {
		$dir = wp_get_upload_dir()['basedir'] . '/2024/05';
		wp_mkdir_p( $dir );
		symlink( '/etc/passwd', "$dir/link.jpg" );
		$this->files[] = "$dir/link.jpg";
		$this->attachment( '2024/05/link.jpg', array( 'file' => '2024/05/link.jpg' ) ); // no filesize in meta
		$this->attachment( '2024/05/../../../wp-config.php', array( 'file' => 'wp-config.php' ) );
		$base   = wp_get_upload_dir()['baseurl'];
		$result = $this->audit_all( self::tree( self::image( 'A', "$base/2024/05/link.jpg" ), self::image( 'A', "$base/2024/05/../../../wp-config.php" ) ) );
		$this->assertSame( 0, $result['performance']['image_bytes_known'] );
		$this->assertSame( array(), $this->of( self::tree( self::image( 'A', "$base/2024/05/link.jpg" ) ), 'image-weight' ) );
	}

	public function test_a_dot_dot_path_is_rejected_before_any_file_is_touched(): void {
		$base = wp_get_upload_dir()['baseurl'];
		$this->attachment( '2024/05/../../../wp-config.php', array( 'file' => 'wp-config.php' ) );
		$stat = new \ReflectionMethod( Performance::class, 'disk_size' );
		$stat->setAccessible( true );
		$dir = wp_get_upload_dir()['basedir'];

		foreach ( array( '2024/../../wp-config.php', '../wp-config.php', '2024/%2e%2e/x.jpg', 'a/./../b.jpg' ) as $rel ) {
			$this->assertNull( $stat->invoke( new Performance(), $dir, $rel ), $rel );
		}
		$this->assertSame( 0, $this->audit_all( self::tree( self::image( 'A', "$base/2024/05/../../../wp-config.php" ) ) )['performance']['image_bytes_known'] );
	}

	public function test_stream_wrapper_and_traversal_addresses_are_never_resolved(): void {
		$base = wp_get_upload_dir()['baseurl'];
		foreach ( array( 'phar://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/wp-content/uploads/x.jpg/a', 'phar:///etc/x.phar/a.jpg', 'file:///etc/passwd', 'php://filter/resource=/etc/passwd', "$base/%2e%2e/%2e%2e/wp-config.php", '/wp-content/uploads/../../wp-config.php' ) as $src ) {
			$images = $this->audit_all( self::tree( self::image( 'A', $src ) ) )['performance']['images'];
			$this->assertSame( 0, $images['local'], $src );
		}
	}

	public function test_only_http_and_https_addresses_of_another_host_are_external(): void {
		$tree   = self::tree(
			self::image( 'A', 'https://cdn.example.org/a.jpg' ),
			self::image( 'A', '//cdn.example.org/b.jpg' ),
			self::image( 'A', 'data:image/png;base64,AAAA' ),
			self::image( 'A', 'file:///etc/passwd' ),
			self::image( 'A', 'php://filter/x' ),
			self::image( 'A', 'images/relative.jpg' )
		);
		$result = $this->audit_all( $tree );

		$this->assertSame( array( 'total' => 6, 'local' => 0, 'external' => 2, 'unresolved' => 4 ), $result['performance']['images'] );
		$this->assertStringContainsString( 'http', wp_get_ability( 'nexoforge/audit-content' )->get_description() );
	}

	public function test_page_size_thresholds_are_notices_on_the_page(): void {
		$sections = fn( int $n ) => array_map( static fn() => self::node( 'section' ), range( 1, $n ) );
		$modules  = fn( int $n ) => self::tree( ...array_map( static fn() => self::html( '<p>x</p>' ), range( 1, $n ) ) );

		$this->assertSame( array(), $this->of( $sections( 15 ), 'page-size' ) );
		$this->assertSame( array(), $this->of( $modules( 150 ), 'page-size' ) );

		$many_sections = $this->of( $sections( 16 ), 'page-size' );
		$this->assertSame( array( 'notice' ), array_column( $many_sections, 'severity' ) );
		$this->assertSame( '', $many_sections[0]['path'] );
		$this->assertStringContainsString( '16', $many_sections[0]['message'] );

		$many_modules = $this->of( $modules( 151 ), 'page-size' );
		$this->assertSame( array( 'notice' ), array_column( $many_modules, 'severity' ) );
		$this->assertStringContainsString( '151', $many_modules[0]['message'] );
		$this->assertStringContainsString( 'split', strtolower( $many_modules[0]['fix'] ) );
	}

	public function test_the_performance_summary_counts_sections_and_modules(): void {
		$tree   = array(
			self::node( 'section', array(), array( self::node( 'row', array(), array( self::node( 'column', array(), array( self::heading( 'T', 'h1' ), self::html( 'x' ) ) ) ) ) ) ),
			self::node( 'section', array(), array( self::node( 'row', array(), array( self::node( 'column', array(), array( self::button( 'Buy' ) ) ) ) ) ) ),
		);
		$result = $this->audit_all( $tree );

		$this->assertSame( array( 'sections', 'modules', 'images', 'image_bytes_known' ), array_keys( $result['performance'] ) );
		$this->assertSame( 2, $result['performance']['sections'] );
		$this->assertSame( 3, $result['performance']['modules'] );
		$this->assertSame( array( 'total' => 0, 'local' => 0, 'external' => 0, 'unresolved' => 0 ), $result['performance']['images'] );
		$this->assertSame( 0, $result['performance']['image_bytes_known'] );
		$this->assertSame( array( 'target', 'counts', 'findings', 'checks', 'truncated', 'seo', 'performance' ), array_keys( $result ) );
	}

	public function test_page_level_findings_come_before_the_modules_findings(): void {
		$url    = $this->sized( '2024/01/h.jpg', 2 * self::MB );
		$tree   = array_merge( self::tree( self::image( 'A', $url ) ), array_map( static fn() => self::node( 'section' ), range( 1, 15 ) ) );
		$checks = array_column( $this->audit_all( $tree )['findings'], 'check' );

		$this->assertSame( array( 'page-size', 'image-weight' ), array_values( array_intersect( $checks, array( 'page-size', 'image-weight' ) ) ) );
	}

	public function test_a_proposal_is_audited_for_performance_too(): void {
		$url      = $this->sized( '2024/01/prop.jpg', 2 * self::MB );
		$page     = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( self::markup( self::tree( self::heading( 'T', 'h1' ) ) ) ) ) );
		$proposal = $this->propose( $page, self::tree( self::heading( 'T', 'h1' ), self::image( 'A', $url ) ) );

		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $proposal ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'proposal', $result['target']['type'] );
		$heavy = array_values( array_filter( $result['findings'], static fn( $f ) => 'image-weight' === $f['check'] ) );
		$this->assertSame( array( 'warning' ), array_column( $heavy, 'severity' ) );
		$this->assertSame( 1, $result['performance']['images']['local'] );
	}

	public function test_the_performance_audit_runs_no_write_query_and_no_http_request(): void {
		$url      = $this->sized( '2024/01/guard.jpg', 2 * self::MB );
		$page     = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( self::markup( self::tree( self::image( 'A', $url ), self::image( 'A', 'https://cdn.example.org/x.jpg' ) ) ) ) ) );
		$proposal = $this->propose( $page, self::tree( self::image( 'A', $url ), self::image( 'A', 'https://cdn.example.org/x.jpg' ) ) );
		$writes   = array();
		$http     = 0;
		$on_query = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql ) ) {
				$writes[] = $sql;
			}
			return $sql;
		};
		$on_http  = static function () use ( &$http ) {
			++$http;
			return new \WP_Error( 'blocked', 'no requests' );
		};
		add_filter( 'query', $on_query );
		add_filter( 'pre_http_request', $on_http );
		try {
			$this->assertNotWPError( wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $page->ID ) ) );
			$this->assertNotWPError( wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $proposal ) ) );
		} finally {
			remove_filter( 'query', $on_query );
			remove_filter( 'pre_http_request', $on_http );
		}

		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $http );
	}

	public function test_the_description_documents_the_performance_checks_and_summary(): void {
		$description = wp_get_ability( 'nexoforge/audit-content' )->get_description();

		foreach ( array( 'image-weight', 'page-size', 'performance', 'image_bytes_known', 'external', 'unresolved' ) as $word ) {
			$this->assertStringContainsString( $word, $description );
		}
	}

	/** @return int Proposal ID. */
	private function propose( \WP_Post $page, array $tree ): int {
		$proposal = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( $tree ) ) ) );
		$this->assertNotWPError( $proposal );
		return $proposal;
	}
}
