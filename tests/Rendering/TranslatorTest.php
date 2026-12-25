<?php
/**
 * Translator: fallback translations of shared alt/aria-label and editor occurrences.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use LingoCanvas\I18n\GettextRegistry;
use LingoCanvas\Rendering\EditorContext;
use LingoCanvas\Rendering\EditorMarkers;
use LingoCanvas\Rendering\Extractor;
use LingoCanvas\Rendering\Segment;
use LingoCanvas\Rendering\Translator;
use LingoCanvas\Settings\Language;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Storage\OccurrenceRepository;
use LingoCanvas\Storage\SourceRepository;
use LingoCanvas\Storage\TranslationCache;
use LingoCanvas\Support\Hash;
use LingoCanvas\Tests\Doubles\FakeWpdb;

#[CoversClass( Translator::class )]
final class TranslatorTest extends TestCase {

	private const HTML = '<!DOCTYPE html><html><body><p>Cat</p><img src="a.png" alt="Cat"></body></html>';

	private FakeWpdb $db;

	protected function setUp(): void {
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'default_locale' => 'ru',
					'languages'      => array(
						'ru' => array( 'locale' => 'ru', 'slug' => 'ru', 'status' => 'published' ),
						'en' => array( 'locale' => 'en', 'slug' => 'en', 'status' => 'published' ),
					),
					'discovery'      => false,
				),
				'home' => 'https://site.example',
			)
		);
		lingocanvas_test_wp( array() );
		$_SERVER['REQUEST_URI'] = '/en/page/';

		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		lingocanvas_test_options( array() );
		lingocanvas_test_wp( array() );
		unset( $_SERVER['REQUEST_URI'], $GLOBALS['wpdb'] );
	}

	private static function hash( string $kind, string $text ): string {
		return Hash::ofParts( array( 'ru', $kind, Hash::of( $text ), Hash::of( '' ), '', '', '' ) );
	}

	/**
	 * @return array{uniq_hash: string, id: int, translated_text: ?string, status: ?string}
	 */
	private static function row( string $hash, int $id, ?string $text ): array {
		return array(
			'uniq_hash'       => $hash,
			'id'              => $id,
			'translated_text' => $text,
			'status'          => null === $text ? null : 'manual',
		);
	}

	private function translate( bool $editorMode, string $html = self::HTML ): string {
		$editor = ( new \ReflectionClass( EditorContext::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( EditorContext::class, 'active' ) )->setValue( $editor, $editorMode );

		$translator = new Translator(
			new Extractor(),
			new SourceRepository(),
			new OccurrenceRepository(),
			new TranslationCache(),
			new Settings(),
			$editor,
			new EditorMarkers(),
			( new \ReflectionClass( GettextRegistry::class ) )->newInstanceWithoutConstructor()
		);

		$language = ( new Settings() )->anyBySlug( 'en' );
		$this->assertInstanceOf( Language::class, $language );

		return (string) $translator->translateHtml( $html, $language );
	}

	/**
	 * @return list<string>
	 */
	private function inserts( string $table ): array {
		return array_values(
			array_filter( $this->db->queries, static fn( string $sql ): bool => str_contains( $sql, 'INSERT' ) && str_contains( $sql, 'wp_lingocanvas_' . $table ) )
		);
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function modes(): array {
		return array(
			'visitor' => array( false ),
			'editor'  => array( true ),
		);
	}

	#[DataProvider( 'modes' )]
	public function testOldAttributeTranslationIsUsedWhileThePageTextHasNone( bool $editorMode ): void {
		$this->db->rows = array(
			self::row( self::hash( Segment::KIND_TEXT, 'Cat' ), 7, null ),
			self::row( self::hash( Segment::KIND_ATTRIBUTE, 'Cat' ), 9, 'Old alt' ),
		);

		$html = $this->translate( $editorMode );

		$this->assertStringContainsString( 'alt="Old alt"', $html );
		$this->assertStringContainsString( '>Cat</', $html );
		$this->assertSame( array(), $this->inserts( 'sources' ) );

		foreach ( $this->inserts( 'occurrences' ) as $sql ) {
			$this->assertStringNotContainsString( '(9, ', $sql );
		}
	}

	#[DataProvider( 'modes' )]
	public function testPageTextTranslationWinsOverTheOldAttributeOne( bool $editorMode ): void {
		$this->db->rows = array(
			self::row( self::hash( Segment::KIND_TEXT, 'Cat' ), 7, 'New' ),
			self::row( self::hash( Segment::KIND_ATTRIBUTE, 'Cat' ), 9, 'Old alt' ),
		);

		$html = $this->translate( $editorMode );

		$this->assertStringContainsString( 'alt="New"', $html );
		$this->assertStringNotContainsString( 'Old alt', $html );
	}

	public function testEditorWritesOccurrencesForAlreadyKnownStrings(): void {
		lingocanvas_test_wp( array( 'is_singular' => true, 'queried_object' => new \WP_Post( array( 'ID' => 11 ) ) ) );
		$this->db->rows = array( self::row( self::hash( Segment::KIND_ATTRIBUTE, 'https://example.com/x/' ), 7, null ) );

		$this->translate( true, '<!DOCTYPE html><html><body><a href="https://example.com/x/"><img src="a.png"></a></body></html>' );

		$inserts = $this->inserts( 'occurrences' );

		$this->assertSame( array(), $this->inserts( 'sources' ) );
		$this->assertCount( 1, $inserts );
		$this->assertStringContainsString( "(7, 'post', NULLIF(11, 0)", $inserts[0] );
		$this->assertStringContainsString( "'href'", $inserts[0] );
	}
}
