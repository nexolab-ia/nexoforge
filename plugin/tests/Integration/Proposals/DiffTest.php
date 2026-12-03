<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Content\TreeSerializer;
use NexoForge\Proposals\Diff;
use NexoForge\Proposals\Proposals;
use NexoForge\Content\PreparedContent;
use WP_UnitTestCase;

/**
 * S5.4 / S7: the change summary. The 18 scenarios of the spike (docs/spike-proposal-preview.md §4) run on the
 * real trees it used (fixtures/): a 2-section page and a 5-section page built from the skill's patterns.
 */
final class DiffTest extends WP_UnitTestCase {

	/** @return list<array<string,mixed>> */
	private static function fixture( string $name ): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/fixtures/' . $name . '.tree.json' ), true );
	}

	/** @return list<array<string,mixed>> */
	private function entries( array $old, array $new ): array {
		return ( new Diff() )->compare( $old, $new )['entries'];
	}

	/** @return list<string> */
	private static function kinds( array $entries ): array {
		return array_column( $entries, 'kind' );
	}

	/* ---------- tree editing helpers (as in the spike's diff-run.php) ---------- */

	private static function &walk( array &$t, array $path ) {
		$ref = &$t[ $path[0] ];
		foreach ( array_slice( $path, 1 ) as $k ) {
			$ref = &$ref['children'][ $k ];
		}
		return $ref;
	}

	private static function remove_at( array &$t, array $path ): array {
		$last = array_pop( $path );
		if ( ! $path ) {
			$node = $t[ $last ];
			array_splice( $t, $last, 1 );
			return $node;
		}
		$parent = &self::walk( $t, $path );
		$node   = $parent['children'][ $last ];
		array_splice( $parent['children'], $last, 1 );
		return $node;
	}

	private static function insert_at( array &$t, array $parent, int $pos, array $node ): void {
		if ( ! $parent ) {
			array_splice( $t, $pos, 0, array( $node ) );
			return;
		}
		$p = &self::walk( $t, $parent );
		array_splice( $p['children'], $pos, 0, array( $node ) );
	}

	private static function set_attr( array &$t, array $path, string $dotted, $value ): void {
		$node = &self::walk( $t, $path );
		$ref  = &$node['attrs'];
		foreach ( explode( '.', $dotted ) as $k ) {
			if ( ! isset( $ref[ $k ] ) || ! is_array( $ref[ $k ] ) ) {
				$ref[ $k ] = array();
			}
			$ref = &$ref[ $k ];
		}
		$ref = $value;
	}

	private static function text_node( string $html ): array {
		return array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ), 'children' => array() );
	}

	private static function button_node( string $label, string $url ): array {
		return array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => $label, 'linkUrl' => $url ) ) ) ) ), 'children' => array() );
	}

	private static function section_node( string $label, array $kids ): array {
		return array( 'name' => 'divi/section', 'attrs' => array( 'module' => array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => $label ) ) ) ) ), 'children' => $kids );
	}

	private static function column_of( array $kids ): array {
		return array( 'name' => 'divi/section', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/row', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/column', 'attrs' => array(), 'children' => $kids ) ) ) ) );
	}

	/** A page whose content is stored byte for byte (block JSON needs wp_slash, and no kses for the test user). */
	private function page_with( string $content ): \WP_Post {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return get_post( wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $content ) ) ) );
	}

	/* ---------- scenarios on the 2-section page ---------- */

	public function test_identical_trees_have_no_changes(): void {
		$base = self::fixture( 'page-two-sections' );
		$this->assertSame( array(), $this->entries( $base, $base ) );
		$this->assertSame( array(), $this->entries( array(), array() ) );
		$this->assertSame( 'No changes.', Diff::render( array() ) );
	}

	public function test_a_text_changed(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		self::set_attr( $new, array( 0, 0, 0, 0 ), 'content.innerContent.desktop.value', '<h2>Nuevo titular</h2>' );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'changed', $entries[0]['kind'] );
		$this->assertSame( 'divi/text', $entries[0]['module'] );
		$this->assertSame( 'Section 1 › Row 1 › Column 1 › Text 1 “Nuevo titular”', $entries[0]['path'] );
		$this->assertSame( array( array( 'attribute' => 'text', 'key' => 'content.innerContent.desktop.value', 'before' => 'SPKMARK Hero title', 'after' => 'Nuevo titular' ) ), $entries[0]['changes'] );
		$this->assertSame( 'Changed: Section 1 › Row 1 › Column 1 › Text 1 “Nuevo titular” — text changed from “SPKMARK Hero title” to “Nuevo titular”', Diff::render( $entries ) );
	}

	public function test_b_module_added(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		self::insert_at( $new, array( 0, 0, 0 ), 2, self::button_node( 'Contactar', 'https://example.com/c' ) );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertSame( array( 'added', 'divi/button', 3, 'Section 1 › Row 1 › Column 1', 'Button “Contactar”' ), array( $entries[0]['kind'], $entries[0]['module'], $entries[0]['position'], $entries[0]['parent'], $entries[0]['label'] ) );
		$this->assertSame( 'Added: Button “Contactar” in Section 1 › Row 1 › Column 1 (position 3)', Diff::render( $entries ) );
	}

	public function test_c_module_removed(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		self::remove_at( $new, array( 0, 0, 0, 1 ) );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertSame( array( 'removed', 'divi/text', 2, 'Section 1 › Row 1 › Column 1', 'Text “Intro paragraph”' ), array( $entries[0]['kind'], $entries[0]['module'], $entries[0]['position'], $entries[0]['parent'], $entries[0]['label'] ) );
	}

	public function test_d_attributes_changed_name_what_changed_with_before_and_after(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		self::set_attr( $new, array( 1 ), 'module.decoration.background.desktop.value.color', '#ff0000' );
		self::set_attr( $new, array( 0, 0, 0, 1 ), 'module.decoration.spacing.desktop.value.padding.top', '40px' );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'changed', 'changed' ), self::kinds( $entries ) );
		$this->assertSame( 'Section 1 › Row 1 › Column 1 › Text 2 “Intro paragraph”', $entries[0]['path'], 'document order' );
		$this->assertSame( array( array( 'attribute' => 'padding (top)', 'key' => 'module.decoration.spacing.desktop.value.padding.top', 'before' => null, 'after' => '40px' ) ), $entries[0]['changes'] );
		$this->assertSame( 'Section 2', $entries[1]['path'] );
		$this->assertSame( array( 'background color', '#eeeeee', '#ff0000' ), array( $entries[1]['changes'][0]['attribute'], $entries[1]['changes'][0]['before'], $entries[1]['changes'][0]['after'] ) );
		$this->assertStringContainsString( 'padding (top) added: “40px”', Diff::render( $entries ) );
	}

	public function test_e_module_moved_between_sections(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		$node = self::remove_at( $new, array( 1, 0, 0, 1 ) );
		self::insert_at( $new, array( 0, 0, 0 ), 1, $node );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'moved', $entries[0]['kind'] );
		$this->assertSame( array( 'parent' => 'Section 2 › Row 1 › Column 1', 'position' => 2 ), $entries[0]['from'] );
		$this->assertSame( array( 'Section 1 › Row 1 › Column 1', 2 ), array( $entries[0]['parent'], $entries[0]['position'] ) );
		$this->assertArrayNotHasKey( 'changes', $entries[0] );
		$this->assertSame( 'Moved: Section 1 › Row 1 › Column 1 › Button 1 “Comprar” from Section 2 › Row 1 › Column 1 (position 2) to Section 1 › Row 1 › Column 1 (position 2)', Diff::render( $entries ) );
	}

	public function test_f_module_moved_and_edited_is_one_entry(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		$node = self::remove_at( $new, array( 1, 0, 0, 1 ) );
		$node['attrs']['button']['innerContent']['desktop']['value']['text'] = 'Comprar ahora';
		self::insert_at( $new, array( 0, 0, 0 ), 1, $node );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'moved' ), self::kinds( $entries ) );
		$this->assertSame( array( 'button text', 'Comprar', 'Comprar ahora' ), array( $entries[0]['changes'][0]['attribute'], $entries[0]['changes'][0]['before'], $entries[0]['changes'][0]['after'] ) );
	}

	public function test_g_section_inserted_first_does_not_shift_everything(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		self::insert_at( $new, array(), 0, self::section_node( 'Banner', array( array( 'name' => 'divi/row', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/column', 'attrs' => array(), 'children' => array( self::text_node( '<p>Oferta</p>' ) ) ) ) ) ) ) );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertSame( array( 'added', 1, '', 'Section “Banner” with 3 modules inside' ), array( $entries[0]['kind'], $entries[0]['position'], $entries[0]['parent'], $entries[0]['label'] ) );
		$this->assertSame( 'Added: Section “Banner” with 3 modules inside in the page root (position 1)', Diff::render( $entries ) );
	}

	public function test_h_sections_swapped_is_one_move(): void {
		$base = self::fixture( 'page-two-sections' );
		$new  = $base;
		$node = self::remove_at( $new, array( 0 ) );
		self::insert_at( $new, array(), 1, $node );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'moved' ), self::kinds( $entries ) );
		$this->assertSame( array( 1, 2 ), array( $entries[0]['from']['position'], $entries[0]['position'] ) );
		$this->assertStringContainsString( 'from position 1 to 2', Diff::render( $entries ) );
	}

	/* ---------- scenarios on the 5-section page ---------- */

	public function test_r1_hero_heading_rewritten(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		self::set_attr( $new, array( 0, 0, 0, 0 ), 'title.innerContent.desktop.value', 'Sitios web que venden mientras duermes' );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'changed' ), self::kinds( $entries ) );
		$this->assertSame( 'Section 1 “Hero” › Row 1 › Column 1 › Heading 1 “Sitios web que venden mient…”', $entries[0]['path'] );
		$this->assertSame( array( 'text', 'Websites that bring you customers' ), array( $entries[0]['changes'][0]['attribute'], $entries[0]['changes'][0]['before'] ) );
	}

	public function test_r2_a_section_removed_is_one_entry(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		self::remove_at( $new, array( 2 ) );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'removed' ), self::kinds( $entries ) );
		$this->assertSame( 3, $entries[0]['position'] );
		$this->assertStringStartsWith( 'Section “Testimonial” with ', $entries[0]['label'] );
	}

	public function test_r3_a_section_inserted_mid_page_is_one_entry(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		self::insert_at( $new, array(), 2, self::section_node( 'Logos', array( array( 'name' => 'divi/row', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/column', 'attrs' => array(), 'children' => array( self::text_node( '<p>Confían en nosotros</p>' ) ) ) ) ) ) ) );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'added' ), self::kinds( $entries ) );
		$this->assertSame( 3, $entries[0]['position'] );
	}

	public function test_r4_a_reorder_is_reported_not_hidden(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		$node = self::remove_at( $new, array( 4 ) );
		self::insert_at( $new, array(), 1, $node );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'moved' ), self::kinds( $entries ) );
		$this->assertSame( array( 5, 2 ), array( $entries[0]['from']['position'], $entries[0]['position'] ) );
		$this->assertSame( 'Section 2 “FAQ”', $entries[0]['path'] );
	}

	public function test_r5_global_color_replaced_by_a_hex_value(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		self::set_attr( $new, array( 0 ), 'module.decoration.background.desktop.value.color', '#0b1f3a' );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'changed' ), self::kinds( $entries ) );
		$this->assertSame( array( 'background color', 'global variable gcid-primary-color', '#0b1f3a' ), array( $entries[0]['changes'][0]['attribute'], $entries[0]['changes'][0]['before'], $entries[0]['changes'][0]['after'] ) );
	}

	public function test_r6_a_module_moved_from_features_to_hero(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		$node = self::remove_at( $new, array( 1, 0, 0, 0 ) );
		self::insert_at( $new, array( 0, 0, 0 ), 2, $node );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'moved' ), self::kinds( $entries ) );
		$this->assertSame( array( 'Section 2 “Features” › Row 1 › Column 1', 1 ), array( $entries[0]['from']['parent'], $entries[0]['from']['position'] ) );
		$this->assertSame( array( 'Section 1 “Hero” › Row 1 › Column 1', 3 ), array( $entries[0]['parent'], $entries[0]['position'] ) );
	}

	public function test_r7_several_changes_at_once_are_three_entries(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		self::set_attr( $new, array( 0, 0, 0, 0 ), 'title.innerContent.desktop.value', 'Otro titular' );
		self::remove_at( $new, array( 2 ) );
		self::insert_at( $new, array(), 0, self::section_node( 'Aviso', array() ) );

		$entries = $this->entries( $base, $new );

		$kinds = self::kinds( $entries );
		sort( $kinds );
		$this->assertSame( array( 'added', 'changed', 'removed' ), $kinds );
		$this->assertSame( 'removed', end( $entries )['kind'], 'removals come after what exists in the proposed page' );
	}

	/* ---------- the three edge scenarios ---------- */

	public function test_r8_two_texts_rewritten_with_no_similarity_are_two_changes(): void {
		$base = array( self::column_of( array( self::text_node( '<p>Alpha alpha alpha</p>' ), self::text_node( '<p>Bravo bravo bravo</p>' ) ) ) );
		$new  = array( self::column_of( array( self::text_node( '<p>Charlie delta echo</p>' ), self::text_node( '<p>Foxtrot golf hotel</p>' ) ) ) );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'changed', 'changed' ), self::kinds( $entries ), 'the spike showed removed + added twice here' );
		$this->assertSame( array( 'Alpha alpha alpha', 'Charlie delta echo' ), array( $entries[0]['changes'][0]['before'], $entries[0]['changes'][0]['after'] ) );
	}

	public function test_r9_two_identical_modules_one_removed_is_one_removal(): void {
		$base = array( self::column_of( array( self::text_node( '<p>Igual</p>' ), self::text_node( '<p>Igual</p>' ), self::button_node( 'Ir', '/x' ) ) ) );
		$new  = array( self::column_of( array( self::text_node( '<p>Igual</p>' ), self::button_node( 'Ir', '/x' ) ) ) );

		$entries = $this->entries( $base, $new );

		$this->assertSame( array( 'removed' ), self::kinds( $entries ) );
	}

	public function test_r10_two_texts_swapped_and_one_edited_is_one_entry(): void {
		$base = array( self::column_of( array( self::text_node( '<p>Primero con bastante texto para comparar</p>' ), self::text_node( '<p>Segundo con otro texto distinto del anterior</p>' ) ) ) );
		$new  = array( self::column_of( array( self::text_node( '<p>Segundo con otro texto distinto del anterior, editado</p>' ), self::text_node( '<p>Primero con bastante texto para comparar</p>' ) ) ) );

		$entries = $this->entries( $base, $new );

		$this->assertCount( 1, $entries );
		$this->assertContains( $entries[0]['kind'], array( 'moved', 'changed' ) );
	}

	/* ---------- hardening ---------- */

	public function test_adminlabel_and_module_names_label_the_path_and_unknown_modules_get_a_readable_name(): void {
		$old = array( self::section_node( 'Hero', array( array( 'name' => 'divi/pricing-tables', 'attrs' => array( 'a' => array( 'b' => '1' ) ), 'children' => array() ) ) ) );
		$new = array( self::section_node( 'Hero', array( array( 'name' => 'divi/pricing-tables', 'attrs' => array( 'a' => array( 'b' => '2' ) ), 'children' => array() ) ) ) );

		$entries = $this->entries( $old, $new );

		$this->assertSame( 'Section 1 “Hero” › Pricing tables 1', $entries[0]['path'] );
		$this->assertSame( 'a › b', $entries[0]['changes'][0]['attribute'] );
	}

	public function test_excerpts_are_plain_text_cut_short_and_never_markup(): void {
		$old = array( self::column_of( array( self::text_node( '<p>Hi <strong>there</strong></p>' ) ) ) );
		$new = array( self::column_of( array( self::text_node( '<p><script>alert(1)</script>' . str_repeat( 'long ', 60 ) . '</p>' ) ) ) );

		$change = $this->entries( $old, $new )[0]['changes'][0];

		$this->assertSame( 'Hi there', $change['before'] );
		$this->assertStringNotContainsString( '<', $change['after'] );
		$this->assertLessThanOrEqual( 80, mb_strlen( $change['after'] ) );
		$this->assertStringEndsWith( '…', $change['after'] );
	}

	public function test_the_result_is_deterministic(): void {
		$base = self::fixture( 'page-five-patterns' );
		$new  = $base;
		$node = self::remove_at( $new, array( 4 ) );
		self::insert_at( $new, array(), 1, $node );
		self::set_attr( $new, array( 0, 0, 0, 0 ), 'title.innerContent.desktop.value', 'Otro' );

		$this->assertSame( ( new Diff() )->compare( $base, $new ), ( new Diff() )->compare( $base, $new ) );
	}

	/** The guard counts work, not seconds: a huge gap is paired by position and the result says so. */
	public function test_a_huge_gap_is_bounded_and_marked_approximate(): void {
		$old = array();
		$new = array();
		for ( $i = 0; $i < 80; $i++ ) {
			$old[] = self::section_node( 'Old ' . $i, array( self::text_node( '<p>old ' . $i . str_repeat( 'x', 50 ) . '</p>' ) ) );
			$new[] = self::section_node( 'New ' . $i, array( self::text_node( '<p>new ' . $i . str_repeat( 'y', 50 ) . '</p>' ) ) );
		}
		$diff   = new Diff();
		$result = $diff->compare( $old, $new ); // 80 × 80 = 6,400 pairs, over the gap limit

		$this->assertTrue( $result['approximate'] );
		$this->assertLessThanOrEqual( Diff::MAX_WORK, $diff->work() );
		$this->assertNotSame( array(), $result['entries'] );
		$small = ( new Diff() )->compare( self::fixture( 'page-two-sections' ), self::fixture( 'page-two-sections' ) );
		$this->assertFalse( $small['approximate'] );
	}

	public function test_work_stays_under_the_budget_for_long_texts_and_many_edits(): void {
		$old = array();
		$new = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$old[] = self::column_of( array( self::text_node( '<p>' . str_repeat( 'abc def ', 4000 ) . $i . '</p>' ), self::button_node( 'Go ' . $i, '/a' . $i ) ) );
			$new[] = self::column_of( array( self::text_node( '<p>' . str_repeat( 'abc xyz ', 4000 ) . $i . '</p>' ), self::button_node( 'Ir ' . $i, '/b' . $i ) ) );
		}
		$diff   = new Diff();
		$result = $diff->compare( $old, $new );

		$this->assertLessThanOrEqual( Diff::MAX_WORK + 5, $diff->work() );
		$this->assertNotSame( array(), $result['entries'] );
	}

	public function test_summarize_counts_and_caps_the_list_for_the_ai(): void {
		$old = array( self::column_of( array() ) );
		$kids = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$kids[] = self::button_node( 'B' . $i, '/' . $i );
		}
		$new = array( self::column_of( $kids ) );

		$summary = Diff::summarize( $old, $new );

		$this->assertSame( array( 'added' => 40, 'removed' => 0, 'changed' => 0, 'moved' => 0 ), $summary['counts'] );
		$this->assertCount( Diff::SUMMARY_ENTRIES, $summary['changes'] );
		$this->assertSame( 40 - Diff::SUMMARY_ENTRIES, $summary['omitted'] );
		$this->assertFalse( $summary['approximate'] );
	}

	public function test_for_proposal_diffs_the_stored_markup_against_the_current_page(): void {
		$old_tree = self::fixture( 'page-two-sections' );
		$new_tree = $old_tree;
		self::set_attr( $new_tree, array( 0, 0, 0, 0 ), 'content.innerContent.desktop.value', '<h2>Nuevo titular</h2>' );
		$page = $this->page_with( TreeSerializer::serialize( $old_tree, '5.0.0' ) );
		$id   = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( TreeSerializer::serialize( $new_tree, '5.0.0' ) ) ) );
		$this->assertIsInt( $id );
		$delete = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		$title  = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'title' => 'Only title' ) );

		$summary = Diff::for_proposal( ( new Proposals() )->find( $id ) );

		$this->assertSame( array( 'added' => 0, 'removed' => 0, 'changed' => 1, 'moved' => 0 ), $summary['counts'] );
		$this->assertTrue( $summary['base_is_divi5'] );
		$this->assertSame( 'text', $summary['changes'][0]['changes'][0]['attribute'] );
		$this->assertNull( Diff::for_proposal( ( new Proposals() )->find( $delete ) ), 'a deletion has no content to compare' );
		$this->assertNull( Diff::for_proposal( ( new Proposals() )->find( $title ) ), 'a title-only update has no content to compare' );
	}

	public function test_for_proposal_of_a_new_page_lists_what_it_adds_and_flags_a_non_divi_base(): void {
		$tree = self::fixture( 'page-two-sections' );
		$new  = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'page', 'title' => 'T', 'status' => 'draft', 'prepared' => new PreparedContent( TreeSerializer::serialize( $tree, '5.0.0' ) ) ) );
		$page = $this->page_with( '<p>Classic</p>' );
		$over = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( TreeSerializer::serialize( $tree, '5.0.0' ) ) ) );

		$created = Diff::for_proposal( ( new Proposals() )->find( $new ) );
		$replace = Diff::for_proposal( ( new Proposals() )->find( $over ) );

		$this->assertSame( array( 'added' => 2, 'removed' => 0, 'changed' => 0, 'moved' => 0 ), $created['counts'] );
		$this->assertTrue( $created['base_is_divi5'] );
		$this->assertFalse( $replace['base_is_divi5'] );
		$this->assertSame( 2, $replace['counts']['added'] );
	}
}
