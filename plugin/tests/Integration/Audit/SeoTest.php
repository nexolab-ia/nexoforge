<?php

namespace NexoForge\Tests\Integration\Audit;

use NexoForge\Access\AiUser;
use NexoForge\Audit\Engine;
use NexoForge\Audit\SeoSource;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Proposals;
use WP_UnitTestCase;

require_once __DIR__ . '/SeoStubs.php';

/** S1.2, S1.4, S3: layer-2 page-SEO checks, read from the SEO plugins' stored data; read-only, no outside request. */
final class SeoTest extends WP_UnitTestCase {

	use AuditFixtures;

	private const TITLE = 'A good page title of a sensible length'; // 38 characters
	private const DESC  = 'A meta description that says what the page offers, long enough to be useful in a result.'; // 89

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		wp_set_current_user( ( new AiUser() )->create_ai_user() );
		update_option( 'blog_public', '1' );
	}

	public function tear_down(): void {
		remove_all_filters( 'nexoforge_audit_seo_plugin' );
		foreach ( array( 'wpseo_titles', 'rank-math-options-titles', 'seopress_titles_option_name' ) as $option ) {
			delete_option( $option );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function with_plugin( string $plugin ): void {
		add_filter( 'nexoforge_audit_seo_plugin', static fn() => $plugin );
	}

	private function page( array $args = array(), array $meta = array() ): \WP_Post {
		$page = self::factory()->post->create_and_get(
			$args + array( 'post_type' => 'page', 'post_title' => self::TITLE, 'post_status' => 'publish', 'post_content' => wp_slash( self::markup( self::tree( self::heading( 'Title', 'h1' ) ) ) ) )
		);
		foreach ( $meta as $key => $value ) {
			update_post_meta( $page->ID, $key, $value );
		}
		return $page;
	}

	/** @return array<string,mixed> */
	private function audit( \WP_Post $page ): array {
		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $page->ID ) );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** @return list<array<string,mixed>> */
	private static function of( array $result, string $check ): array {
		return array_values( array_filter( $result['findings'], static fn( $f ) => $f['check'] === $check ) );
	}

	/** @return list<array{0:string,1:string}> check and severity of the layer-2 findings. */
	private static function seo_brief( array $result ): array {
		$seo = array( 'seo-title', 'meta-description', 'slug', 'noindex' );
		return array_map( static fn( $f ) => array( $f['check'], $f['severity'] ), array_values( array_filter( $result['findings'], static fn( $f ) => in_array( $f['check'], $seo, true ) ) ) );
	}

	private function propose( array $args ): int {
		$id = ( new Proposals() )->create( $args );
		$this->assertIsInt( $id );
		return $id;
	}

	// ---------- no SEO plugin ----------

	public function test_the_checks_are_listed_and_described(): void {
		$result = $this->audit( $this->page() );

		$this->assertSame( array( 'heading-h1', 'heading-skip', 'image-alt', 'link-text', 'button-url', 'long-text', 'image-weight', 'page-size', 'seo-title', 'meta-description', 'slug', 'noindex' ), $result['checks'] );
		$this->assertSame( array( 'target', 'counts', 'findings', 'checks', 'truncated', 'seo', 'performance' ), array_keys( $result ) );
		$description = wp_get_ability( 'nexoforge/audit-content' )->get_description();
		foreach ( array( 'seo-title', 'meta-description', 'slug', 'noindex', 'title_source', 'description_source', 'yoast', 'rankmath', 'seopress' ) as $word ) {
			$this->assertStringContainsString( $word, $description );
		}
	}

	public function test_without_an_seo_plugin_the_missing_description_is_a_notice_that_explains_why(): void {
		$result = $this->audit( $this->page() );

		$this->assertSame( array( 'plugin' => 'none', 'title_source' => 'post-title', 'description_source' => 'none' ), $result['seo'] );
		$this->assertSame( array( array( 'meta-description', 'notice' ) ), self::seo_brief( $result ) );
		$finding = self::of( $result, 'meta-description' )[0];
		$this->assertSame( '', $finding['path'] );
		$this->assertSame( array( 'name' => '', 'label' => '' ), $finding['module'] );
		$this->assertStringContainsString( 'no SEO plugin', $finding['message'] );
		$this->assertStringContainsString( 'WordPress', $finding['message'] );
	}

	public function test_page_level_findings_come_before_the_module_findings(): void {
		$page   = $this->page( array( 'post_content' => wp_slash( self::markup( self::tree( self::image( null ) ) ) ) ) );
		$result = $this->audit( $page );

		$this->assertSame( array( 'heading-h1', 'meta-description', 'image-alt' ), array_column( $result['findings'], 'check' ) );
	}

	public function test_a_missing_title_is_an_error(): void {
		$page   = $this->page( array( 'post_title' => '', 'post_name' => 'no-title-page' ) );
		$result = $this->audit( $page );

		$finding = self::of( $result, 'seo-title' )[0];
		$this->assertSame( 'error', $finding['severity'] );
		$this->assertSame( '', $finding['path'] );
		$this->assertStringContainsString( 'no title', $finding['message'] );
	}

	public function test_title_length_counts_characters_not_bytes(): void {
		$this->assertSame( array(), self::of( $this->audit( $this->page( array( 'post_title' => str_repeat( 'ó', 40 ) ) ) ), 'seo-title' ), '40 characters (80 bytes) are in range' );

		$short = self::of( $this->audit( $this->page( array( 'post_title' => str_repeat( 'ñ', 29 ) ) ) ), 'seo-title' );
		$this->assertSame( 'notice', $short[0]['severity'] );
		$this->assertStringContainsString( '29 characters', $short[0]['message'] );

		$long = self::of( $this->audit( $this->page( array( 'post_title' => str_repeat( 'é', 61 ) ) ) ), 'seo-title' );
		$this->assertSame( 'warning', $long[0]['severity'] );
		$this->assertStringContainsString( '61 characters', $long[0]['message'] );

		$this->assertSame( array(), self::of( $this->audit( $this->page( array( 'post_title' => str_repeat( 'á', 30 ) ) ) ), 'seo-title' ), '30 is the lower bound' );
		$this->assertSame( array(), self::of( $this->audit( $this->page( array( 'post_title' => str_repeat( 'á', 60 ) ) ) ), 'seo-title' ), '60 is the upper bound' );
	}

	public function test_the_title_message_says_which_source_was_used(): void {
		$finding = self::of( $this->audit( $this->page( array( 'post_title' => 'Short' ) ) ), 'seo-title' )[0];

		$this->assertStringContainsString( 'page title', $finding['message'] );
	}

	// ---------- slug ----------

	public function test_slugs(): void {
		$cases = array(
			'good-slug'                  => false,
			'2024'                       => true,
			'about-us-2'                 => true,
			'about-us-12'                => true,
			'campana-2024'               => false,
			'about-2-us'                 => false,
			str_repeat( 'palabra-', 10 ) . 'fin' => true, // 83 characters
		);
		foreach ( $cases as $slug => $flagged ) {
			$result = $this->audit( $this->page( array( 'post_name' => $slug ) ) );
			$found  = self::of( $result, 'slug' );
			$this->assertSame( $flagged, array() !== $found, $slug );
			if ( $flagged ) {
				$this->assertSame( 'notice', $found[0]['severity'] );
				$this->assertSame( '', $found[0]['path'] );
			}
		}
	}

	public function test_the_slug_length_counts_decoded_characters(): void {
		$page = $this->page( array( 'post_name' => str_repeat( 'ñ', 30 ) ) ); // stored percent-encoded: 180 bytes
		$this->assertSame( array(), self::of( $this->audit( $page ), 'slug' ) );
	}

	public function test_a_published_page_without_a_slug_is_a_notice_and_a_draft_without_one_is_fine(): void {
		global $wpdb;
		$published = $this->page();
		$draft     = $this->page( array( 'post_status' => 'draft' ) );
		foreach ( array( $published, $draft ) as $page ) {
			$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $page->ID ) );
			clean_post_cache( $page->ID );
		}

		$this->assertSame( 'notice', self::of( $this->audit( $published ), 'slug' )[0]['severity'] );
		$this->assertSame( array(), self::of( $this->audit( $draft ), 'slug' ) );
	}

	// ---------- noindex ----------

	public function test_the_site_wide_discourage_setting_is_a_warning(): void {
		update_option( 'blog_public', '0' );
		$findings = self::of( $this->audit( $this->page() ), 'noindex' );

		$this->assertCount( 1, $findings );
		$this->assertSame( 'warning', $findings[0]['severity'] );
		$this->assertStringContainsString( 'Discourage search engines', $findings[0]['message'] );
		$this->assertSame( '', $findings[0]['path'] );
	}

	public function test_a_draft_is_not_warned_about_for_its_status_only(): void {
		$this->assertSame( array(), self::of( $this->audit( $this->page( array( 'post_status' => 'draft' ) ) ), 'noindex' ) );

		update_option( 'blog_public', '0' );
		$this->with_plugin( 'yoast' );
		$draft = $this->page( array( 'post_status' => 'draft' ), array( '_yoast_wpseo_meta-robots-noindex' => '1' ) );
		$this->assertCount( 2, self::of( $this->audit( $draft ), 'noindex' ) );
		$this->assertStringContainsString( 'not published', self::of( $this->audit( $draft ), 'noindex' )[0]['message'] );
	}

	// ---------- Yoast SEO ----------

	public function test_yoast_reads_its_post_meta(): void {
		$this->with_plugin( 'yoast' );
		$page   = $this->page( array(), array( '_yoast_wpseo_title' => 'Servicios de diseño web | Marca', '_yoast_wpseo_metadesc' => self::DESC ) );
		$result = $this->audit( $page );

		$this->assertSame( array( 'plugin' => 'yoast', 'title_source' => 'seo-meta', 'description_source' => 'seo-meta' ), $result['seo'] );
		$this->assertSame( array(), self::seo_brief( $result ), 'the title has 31 characters and the description 89: both in range' );
	}

	public function test_yoast_template_variables_are_resolved_through_its_api(): void {
		$this->with_plugin( 'yoast' );
		$page   = $this->page( array( 'post_title' => 'Page' ), array( '_yoast_wpseo_title' => '%%title%% %%sep%% %%sitename%% and a long tail to reach the minimum', '_yoast_wpseo_metadesc' => self::DESC ) );
		$result = $this->audit( $page );

		$this->assertSame( 'seo-meta', $result['seo']['title_source'] );
		$this->assertSame( array(), self::seo_brief( $result ), 'Page - Site and a long tail to reach the minimum is 53 characters' );
	}

	public function test_without_the_plugin_api_template_variables_stay_unresolved_and_the_length_is_not_judged(): void {
		$this->with_plugin( 'yoast' );
		$page = $this->page( array(), array( '_yoast_wpseo_title' => '%%title%%', '_yoast_wpseo_metadesc' => '%%excerpt%%' ) );
		$read = ( new SeoSource( false ) )->read( $page );

		$this->assertSame( array( 'text' => '%%title%%', 'source' => 'seo-meta', 'resolved' => false ), $read['title'] );
		$this->assertSame( array( 'text' => '%%excerpt%%', 'source' => 'seo-meta', 'resolved' => false ), $read['description'] );
	}

	public function test_yoast_per_post_type_defaults_apply_when_the_page_sets_nothing(): void {
		$this->with_plugin( 'yoast' );
		update_option( 'wpseo_titles', array( 'title-page' => 'A default title for pages that is long enough', 'metadesc-page' => self::DESC, 'noindex-page' => true ) );
		$result = $this->audit( $this->page() );

		$this->assertSame( array( 'plugin' => 'yoast', 'title_source' => 'seo-default', 'description_source' => 'seo-default' ), $result['seo'] );
		$noindex = self::of( $result, 'noindex' );
		$this->assertCount( 1, $noindex );
		$this->assertStringContainsString( 'Yoast SEO', $noindex[0]['message'] );
	}

	public function test_yoast_explicit_index_overrides_the_default_and_noindex_meta_is_read(): void {
		$this->with_plugin( 'yoast' );
		update_option( 'wpseo_titles', array( 'noindex-page' => true ) );
		$this->assertSame( array(), self::of( $this->audit( $this->page( array(), array( '_yoast_wpseo_meta-robots-noindex' => '2' ) ) ), 'noindex' ) );

		delete_option( 'wpseo_titles' );
		$this->assertCount( 1, self::of( $this->audit( $this->page( array(), array( '_yoast_wpseo_meta-robots-noindex' => '1' ) ) ), 'noindex' ) );
		$this->assertSame( array(), self::of( $this->audit( $this->page( array(), array( '_yoast_wpseo_meta-robots-noindex' => '0' ) ) ), 'noindex' ) );
	}

	public function test_an_empty_description_with_an_seo_plugin_active_is_a_warning(): void {
		$this->with_plugin( 'yoast' );
		$result = $this->audit( $this->page() );

		$finding = self::of( $result, 'meta-description' )[0];
		$this->assertSame( 'warning', $finding['severity'] );
		$this->assertStringContainsString( 'Yoast SEO', $finding['message'] );
		$this->assertSame( 'none', $result['seo']['description_source'] );
	}

	public function test_description_length_outside_the_range_is_a_notice(): void {
		$this->with_plugin( 'yoast' );
		foreach ( array( str_repeat( 'á', 69 ) => 69, str_repeat( 'é', 161 ) => 161 ) as $text => $count ) {
			$findings = self::of( $this->audit( $this->page( array(), array( '_yoast_wpseo_metadesc' => $text ) ) ), 'meta-description' );
			$this->assertSame( 'notice', $findings[0]['severity'] );
			$this->assertStringContainsString( $count . ' characters', $findings[0]['message'] );
		}
		foreach ( array( 70, 160 ) as $count ) {
			$this->assertSame( array(), self::of( $this->audit( $this->page( array(), array( '_yoast_wpseo_metadesc' => str_repeat( 'ñ', $count ) ) ) ), 'meta-description' ) );
		}
	}

	// ---------- Rank Math ----------

	public function test_rank_math_reads_its_meta_and_resolves_templates_through_its_helper(): void {
		$this->with_plugin( 'rankmath' );
		$page   = $this->page( array( 'post_title' => 'Page' ), array( 'rank_math_title' => '%title% %sep% %sitename% and a long tail to reach the minimum', 'rank_math_description' => self::DESC, 'rank_math_robots' => array( 'noindex', 'nofollow' ) ) );
		$result = $this->audit( $page );

		$this->assertSame( array( 'plugin' => 'rankmath', 'title_source' => 'seo-meta', 'description_source' => 'seo-meta' ), $result['seo'] );
		$this->assertSame( array( array( 'noindex', 'warning' ) ), self::seo_brief( $result ) );
		$this->assertStringContainsString( 'Rank Math', self::of( $result, 'noindex' )[0]['message'] );
	}

	public function test_rank_math_falls_back_to_the_excerpt_then_the_post_type_template_and_without_its_helper_leaves_templates_unresolved(): void {
		$this->with_plugin( 'rankmath' );
		$excerpt = $this->page( array( 'post_excerpt' => self::DESC ) );
		$this->assertSame( 'excerpt', $this->audit( $excerpt )['seo']['description_source'] );

		update_option( 'rank-math-options-titles', array( 'pt_page_title' => '%title% %sep% %sitename%', 'pt_page_description' => 'A template that is not resolvable without the plugin %title%' ) );
		$result = $this->audit( $this->page( array( 'post_excerpt' => '' ) ) );
		$this->assertSame( 'seo-default', $result['seo']['title_source'] );
		$this->assertSame( 'seo-default', $result['seo']['description_source'] );

		$read = ( new SeoSource( false ) )->read( $this->page( array( 'post_excerpt' => '' ) ) );
		$this->assertFalse( $read['title']['resolved'] );
		$this->assertFalse( $read['description']['resolved'] );
	}

	public function test_rank_math_robots_defaults(): void {
		$this->with_plugin( 'rankmath' );
		update_option( 'rank-math-options-titles', array( 'robots_global' => array( 'noindex' ) ) );
		$this->assertCount( 1, self::of( $this->audit( $this->page() ), 'noindex' ) );

		update_option( 'rank-math-options-titles', array( 'robots_global' => array( 'noindex' ), 'pt_page_custom_robots' => 'on', 'pt_page_robots' => array( 'index' ) ) );
		$this->assertSame( array(), self::of( $this->audit( $this->page() ), 'noindex' ), 'the post type setting wins over the global one' );

		$this->assertSame( array(), self::of( $this->audit( $this->page( array(), array( 'rank_math_robots' => array( 'index' ) ) ) ), 'noindex' ), 'a page that says index wins' );
	}

	// ---------- SEOPress ----------

	public function test_seopress_reads_its_meta_and_never_resolves_templates(): void {
		$this->with_plugin( 'seopress' );
		$page   = $this->page( array(), array( '_seopress_titles_title' => '%%post_title%% %%sep%% %%sitetitle%%', '_seopress_titles_desc' => self::DESC, '_seopress_robots_index' => 'yes' ) );
		$result = $this->audit( $page );

		$this->assertSame( array( 'plugin' => 'seopress', 'title_source' => 'seo-meta-unresolved', 'description_source' => 'seo-meta' ), $result['seo'] );
		$this->assertSame( array( array( 'noindex', 'warning' ) ), self::seo_brief( $result ), 'an unresolved template is not length-checked' );
		$this->assertStringContainsString( 'SEOPress', self::of( $result, 'noindex' )[0]['message'] );
	}

	public function test_seopress_plain_values_and_post_type_defaults(): void {
		$this->with_plugin( 'seopress' );
		$plain = $this->audit( $this->page( array(), array( '_seopress_titles_title' => 'Un título de página con la longitud correcta', '_seopress_titles_desc' => self::DESC ) ) );
		$this->assertSame( array( 'plugin' => 'seopress', 'title_source' => 'seo-meta', 'description_source' => 'seo-meta' ), $plain['seo'] );
		$this->assertSame( array(), self::seo_brief( $plain ) );

		update_option( 'seopress_titles_option_name', array( 'seopress_titles_single_titles' => array( 'page' => array( 'title' => 'A default title for pages that is long enough', 'description' => self::DESC, 'noindex' => '1' ) ) ) );
		$result = $this->audit( $this->page() );
		$this->assertSame( array( 'plugin' => 'seopress', 'title_source' => 'seo-default', 'description_source' => 'seo-default' ), $result['seo'] );
		$this->assertCount( 1, self::of( $result, 'noindex' ) );
	}

	// ---------- proposal targets ----------

	public function test_an_update_proposal_reads_the_seo_meta_of_the_target_and_the_proposed_title(): void {
		$this->with_plugin( 'yoast' );
		$page = $this->page( array(), array( '_yoast_wpseo_title' => 'Servicios de diseño web | Marca', '_yoast_wpseo_metadesc' => self::DESC ) );
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'title' => 'Short', 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'T', 'h1' ) ) ) ) ) );

		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'seo-meta', $result['seo']['title_source'], 'the page\'s own SEO title still wins' );
		$this->assertSame( 'seo-meta', $result['seo']['description_source'] );
		$this->assertSame( 'Short', $result['target']['title'] );
	}

	public function test_an_update_proposal_without_seo_title_audits_the_proposed_title(): void {
		$page = $this->page();
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'title' => 'Short', 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'T', 'h1' ) ) ) ) ) );

		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $id ) );

		$this->assertSame( 'proposal-title', $result['seo']['title_source'] );
		$this->assertStringContainsString( '5 characters', self::of( $result, 'seo-title' )[0]['message'] );
		$this->assertSame( array( 'seo-title', 'meta-description' ), array_column( self::of_seo( $result ), 'check' ) );
	}

	/** @return list<array<string,mixed>> */
	private static function of_seo( array $result ): array {
		return array_values( array_filter( $result['findings'], static fn( $f ) => in_array( $f['check'], array( 'seo-title', 'meta-description', 'slug', 'noindex' ), true ) ) );
	}

	public function test_a_create_proposal_audits_the_title_only_and_says_why(): void {
		update_option( 'blog_public', '0' );
		$id = $this->propose( array( 'operation' => 'create', 'type' => 'page', 'title' => 'New landing', 'status' => 'draft', 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'T', 'h1' ) ) ) ) ) );

		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'seo-title' ), array_column( self::of_seo( $result ), 'check' ) );
		$this->assertSame( array( 'plugin' => 'none', 'title_source' => 'proposal-title', 'description_source' => 'not-read' ), $result['seo'] );
		$this->assertStringContainsString( 'does not exist yet', $result['note'] );
	}

	// ---------- read-only, no outside request ----------

	public function test_the_seo_checks_write_nothing_and_make_no_http_request(): void {
		$this->with_plugin( 'yoast' );
		$page     = $this->page( array(), array( '_yoast_wpseo_title' => '%%title%% %%sep%% %%sitename%%', '_yoast_wpseo_meta-robots-noindex' => '1' ) );
		$proposal = $this->propose( array( 'operation' => 'update', 'target' => $page, 'title' => 'Other', 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'T', 'h1' ) ) ) ) ) );
		$meta     = get_post_meta( $page->ID );
		$writes   = array();
		$http     = 0;
		$count_writes = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql ) ) {
				$writes[] = $sql;
			}
			return $sql;
		};
		$count_http = static function () use ( &$http ) {
			++$http;
			return new \WP_Error( 'blocked', 'no requests' );
		};
		add_filter( 'query', $count_writes );
		add_filter( 'pre_http_request', $count_http );
		try {
			foreach ( array( 'yoast', 'rankmath', 'seopress', 'none' ) as $plugin ) {
				remove_all_filters( 'nexoforge_audit_seo_plugin' );
				$this->with_plugin( $plugin );
				$this->assertNotWPError( wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $page->ID ) ) );
				$this->assertNotWPError( wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'proposal' => $proposal ) ) );
			}
		} finally {
			remove_filter( 'query', $count_writes );
			remove_filter( 'pre_http_request', $count_http );
		}

		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $http );
		clean_post_cache( $page->ID );
		$this->assertSame( $meta, get_post_meta( $page->ID ) );
	}

	public function test_no_seo_plugin_is_detected_in_the_test_stack(): void {
		remove_all_filters( 'nexoforge_audit_seo_plugin' );
		$this->assertSame( 'none', SeoSource::plugin() );
		$this->assertSame( array( 'seo-title', 'meta-description', 'slug', 'noindex' ), Engine::SEO_CHECKS );
	}
}
