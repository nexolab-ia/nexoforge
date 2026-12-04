<?php

namespace NexoForge\Tests\Integration;

use WP_UnitTestCase;

/**
 * The LATAM Spanish locales shipped next to es_ES (neutral tú, voseo for es_AR and es_UY).
 */
final class LocalesTest extends WP_UnitTestCase {

	private const TU_LOCALES     = array( 'es_MX', 'es_CO', 'es_CL', 'es_PE', 'es_VE', 'es_EC' );
	private const VOSEO_LOCALES  = array( 'es_AR', 'es_UY' );
	private const MSGID_COPY     = 'Copy your key now. It is shown only once.';
	private const MSGID_DENIED   = 'You are not allowed to edit this content.';
	private const MSGID_GEMINI   = 'Add this to ~/.gemini/settings.json, then run /mcp auth nexoforge inside Gemini CLI and sign in with WordPress (OAuth):';

	/** @return array<string, array{string}> */
	public static function all_locales(): array {
		$out = array();
		foreach ( array_merge( self::TU_LOCALES, self::VOSEO_LOCALES ) as $locale ) {
			$out[ $locale ] = array( $locale );
		}
		return $out;
	}

	/** @return array<string, array{string}> */
	public static function voseo_locales(): array {
		return array(
			'es_AR' => array( 'es_AR' ),
			'es_UY' => array( 'es_UY' ),
		);
	}

	/** @return array<string, array{string}> */
	public static function tu_locales(): array {
		$out = array();
		foreach ( self::TU_LOCALES as $locale ) {
			$out[ $locale ] = array( $locale );
		}
		return $out;
	}

	/**
	 * Runs the callback with the site locale switched and the plugin textdomain reloaded.
	 *
	 * switch_to_locale() ignores locales whose WordPress core language pack is not installed
	 * (the container only has es_ES), so the locale is forced through the "locale" filter and the
	 * translation controller, and the textdomain is reloaded from languages/ for that locale.
	 *
	 * @param callable():mixed $callback
	 * @return mixed
	 */
	private function in_locale( string $locale, callable $callback ) {
		global $l10n;
		$force      = static fn() => $locale;
		$controller = \WP_Translation_Controller::get_instance();
		$previous   = $controller->get_locale();

		add_filter( 'locale', $force, 99 );
		try {
			unset( $l10n['nexoforge'] );
			$controller->unload_textdomain( 'nexoforge' );
			$this->assertTrue( load_plugin_textdomain( 'nexoforge', false, 'nexoforge/languages' ), $locale . ' .mo not loaded' );
			return $callback();
		} finally {
			remove_filter( 'locale', $force, 99 );
			unset( $l10n['nexoforge'] );
			$controller->unload_textdomain( 'nexoforge' );
			$controller->set_locale( $previous );
		}
	}

	/** @dataProvider all_locales */
	public function test_locale_translates_admin_error_guide_and_plural( string $locale ): void {
		$result = $this->in_locale(
			$locale,
			static fn() => array(
				'admin'  => __( 'Connector key', 'nexoforge' ),
				'button' => __( 'Generate key', 'nexoforge' ),
				'error'  => __( 'You are not allowed to do this.', 'nexoforge' ),
				'guide'  => __( 'Official documentation', 'nexoforge' ),
				'one'    => sprintf( _n( 'The content tree has %d problem:', 'The content tree has %d problems:', 1, 'nexoforge' ), 1 ),
				'many'   => sprintf( _n( 'The content tree has %d problem:', 'The content tree has %d problems:', 3, 'nexoforge' ), 3 ),
			)
		);

		$this->assertSame( 'Clave del conector', $result['admin'] );
		$this->assertSame( 'Generar clave', $result['button'] );
		$this->assertMatchesRegularExpression( '/^No (tienes|tenés) permiso para hacer esto\.$/u', $result['error'] );
		$this->assertSame( 'Documentación oficial', $result['guide'] );
		$this->assertSame( 'El árbol de contenido tiene 1 problema:', $result['one'] );
		$this->assertSame( 'El árbol de contenido tiene 3 problemas:', $result['many'] );
	}

	/** @dataProvider tu_locales */
	public function test_neutral_locales_use_tu_and_no_voseo( string $locale ): void {
		$strings = $this->in_locale(
			$locale,
			static fn() => array(
				__( self::MSGID_COPY, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
				__( self::MSGID_DENIED, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
				__( self::MSGID_GEMINI, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
			)
		);

		$this->assertSame( 'Copia tu clave ahora. Solo se muestra una vez.', $strings[0] );
		$this->assertSame( 'No tienes permiso para editar este contenido.', $strings[1] );
		$this->assertStringStartsWith( 'Agrega esto a ~/.gemini/settings.json, luego ejecuta ', $strings[2] );
		$this->assertStringNotContainsString( 'Copiá', $strings[0] );
	}

	/** @dataProvider voseo_locales */
	public function test_voseo_locales_use_voseo( string $locale ): void {
		$strings = $this->in_locale(
			$locale,
			static fn() => array(
				__( self::MSGID_COPY, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
				__( self::MSGID_DENIED, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
				__( self::MSGID_GEMINI, 'nexoforge' ), // phpcs:ignore WordPress.WP.I18n
				__( 'Alternative without signing in, with the connector key:', 'nexoforge' ),
			)
		);

		$this->assertSame( 'Copiá tu clave ahora. Solo se muestra una vez.', $strings[0] );
		$this->assertSame( 'No tenés permiso para editar este contenido.', $strings[1] );
		$this->assertStringStartsWith( 'Agregá esto a ~/.gemini/settings.json, luego ejecutá ', $strings[2] );
		$this->assertSame( 'Alternativa sin iniciar sesión, con la clave del conector:', $strings[3] );
	}

	/** @dataProvider all_locales */
	public function test_the_proposal_mode_strings_are_translated_with_the_right_register( string $locale ): void {
		$strings = $this->in_locale(
			$locale,
			static fn() => array(
				__( 'Everything as a proposal', 'nexoforge' ),
				__( 'Choose one of the options. Nothing was changed.', 'nexoforge' ),
				__( 'No proposal found with ID %d.', 'nexoforge' ),
			)
		);

		$this->assertSame( 'Todo como propuesta', $strings[0] );
		$this->assertSame( in_array( $locale, self::VOSEO_LOCALES, true ) ? 'Elegí una de las opciones. No se cambió nada.' : 'Elige una de las opciones. No se cambió nada.', $strings[1] );
		$this->assertSame( 'No se encontró ninguna propuesta con el ID %d.', $strings[2] );
	}

	/** @dataProvider all_locales */
	public function test_the_change_summary_is_translated( string $locale ): void {
		$text = $this->in_locale(
			$locale,
			static function (): string {
				$entries = array(
					array( 'kind' => 'changed', 'path' => 'Section 1 › Text 1', 'parent' => 'Section 1', 'position' => 1, 'changes' => array( array( 'attribute' => __( 'background color', 'nexoforge' ), 'before' => '#eee', 'after' => '#f00' ) ) ),
					array( 'kind' => 'added', 'label' => 'Button', 'parent' => '', 'position' => 2 ),
				);
				return \NexoForge\Proposals\Diff::render( $entries ) . "\n" . \NexoForge\Proposals\Diff::render( array() );
			}
		);

		$this->assertStringContainsString( 'Cambiado: Section 1 › Text 1 — color de fondo cambió de “#eee” a “#f00”', $text );
		$this->assertMatchesRegularExpression( '/(Añadido|Agregado): Button en la raíz de la página \(posición 2\)/u', $text );
		$this->assertStringContainsString( 'Sin cambios.', $text );
	}

	public function test_es_es_is_unchanged_and_keeps_tu_and_spain_wording(): void {
		$denied = $this->in_locale( 'es_ES', static fn() => __( self::MSGID_DENIED, 'nexoforge' ) ); // phpcs:ignore WordPress.WP.I18n
		$this->assertSame( 'No tienes permiso para editar este contenido.', $denied );
	}

	public function test_every_po_file_is_fully_translated_and_not_fuzzy(): void {
		$languages = dirname( NEXOFORGE_FILE ) . '/languages';
		require_once ABSPATH . WPINC . '/pomo/po.php';

		$template = new \PO();
		$this->assertTrue( $template->import_from_file( $languages . '/nexoforge.pot' ) );
		$expected = count( $template->entries );
		$this->assertGreaterThan( 200, $expected );

		$locales = array_merge( array( 'es_ES' ), self::TU_LOCALES, self::VOSEO_LOCALES );
		foreach ( $locales as $locale ) {
			$path = $languages . '/nexoforge-' . $locale . '.po';
			$this->assertFileExists( $path, $locale );
			$this->assertFileExists( $languages . '/nexoforge-' . $locale . '.mo', $locale . ' .mo' );

			$po = new \PO();
			$this->assertTrue( $po->import_from_file( $path ), $locale );
			$this->assertSame( $locale, $po->headers['Language'], $locale );
			$this->assertSame( 'nplurals=2; plural=(n != 1);', $po->headers['Plural-Forms'], $locale );
			$this->assertStringContainsString( 'UTF-8', $po->headers['Content-Type'], $locale );
			$this->assertStringStartsWith( 'NexoForge', $po->headers['Project-Id-Version'], $locale );
			$this->assertCount( $expected, $po->entries, $locale . ' has a different number of entries than the template' );

			foreach ( $po->entries as $entry ) {
				$this->assertNotContains( 'fuzzy', $entry->flags, $locale . ' fuzzy: ' . $entry->singular );
				foreach ( $entry->translations as $i => $translation ) {
					$this->assertNotSame( '', trim( $translation ), $locale . ' untranslated: ' . $entry->singular );
				}
				$this->assertSame( $entry->is_plural, count( $entry->translations ) > 1, $locale . ' plural forms: ' . $entry->singular );
			}
		}
	}
}
