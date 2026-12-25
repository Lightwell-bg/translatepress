<?php
/**
 * The plugin's own language switcher is never collected; aria-label/alt that repeat page text share its translation.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Rendering\Extractor;
use LingoCanvas\Rendering\HtmlDocument;
use LingoCanvas\Rendering\Segment;

#[CoversClass( Extractor::class )]
final class ExtractorSwitcherTest extends TestCase {

	/**
	 * @param array<string, true> $skipTexts Texts served by gettext.
	 * @return list<Segment>
	 */
	private function segments( string $body, array $skipTexts = array() ): array {
		$document = HtmlDocument::parse( '<!DOCTYPE html><html><body>' . $body . '</body></html>' );

		$this->assertNotNull( $document );

		return ( new Extractor() )->extract( $document, 'ru', array(), false, $skipTexts );
	}

	/**
	 * @return list<string>
	 */
	private function texts( string $body ): array {
		return array_map( static fn( Segment $s ): string => $s->text, $this->segments( $body ) );
	}

	public function testShortcodeListIsSkippedWhole(): void {
		$texts = $this->texts(
			'<p>До</p>'
			. '<ul class="mlp-language-switcher"><li class="mlp-language-switcher__item">'
			. '<a href="/de/" class="mlp-language-item" title="Deutsch">DE</a></li></ul>'
			. '<p>После</p>'
		);

		$this->assertSame( array( 'До', 'После' ), $texts );
	}

	public function testDropdownSelectIsSkipped(): void {
		$texts = $this->texts(
			'<p>Текст</p>'
			. '<select class="mlp-language-switcher mlp-language-switcher--dropdown" aria-label="Site language">'
			. '<option value="/de/">Deutsch</option><option value="/bg/">bg</option></select>'
		);

		$this->assertSame( array( 'Текст' ), $texts );
	}

	public function testNavMenuTriggerAndRowItemsAreSkippedButOtherItemsStay(): void {
		$texts = $this->texts(
			'<ul><li><a href="/about/">О нас</a></li>'
			. '<li class="menu-item mlp-language-switcher-trigger menu-item-has-children"><a href="#">DE</a>'
			. '<ul class="sub-menu"><li class="mlp-language-item mlp-language-item-bg"><a href="/bg/">bg</a></li></ul></li>'
			. '<li class="mlp-language-item mlp-language-item-de"><a href="/de/" class="mlp-language-item">Deutsch</a></li></ul>'
		);

		$this->assertSame( array( '/about/', 'О нас' ), $texts );
	}

	public function testSimilarClassNameIsNotSkipped(): void {
		$this->assertSame( array( 'Текст' ), $this->texts( '<div class="mlp-language-switcher-help">Текст</div>' ) );
	}

	public function testAriaLabelAndAltShareVisibleTextHash(): void {
		$segments = $this->segments(
			'<div aria-label="Заголовок статьи"></div><img alt="Заголовок статьи" src="a.png"><h2>Заголовок статьи</h2>'
		);

		$this->assertCount( 3, $segments );
		$this->assertSame( $segments[2]->uniqHash, $segments[0]->uniqHash );
		$this->assertSame( $segments[2]->uniqHash, $segments[1]->uniqHash );
		$this->assertSame( Segment::KIND_ATTRIBUTE, $segments[0]->kind );
	}

	public function testAriaLabelAndAltAbsentFromPageStayAttributes(): void {
		$segments = $this->segments( '<div aria-label="Обложка 2"></div><img alt="Другая подпись" src="a.png"><p>Обложка</p>' );

		$this->assertCount( 3, $segments );
		$this->assertSame( 'Обложка 2', $segments[0]->text, 'The number is stripped for title only.' );
		$this->assertNotSame( $segments[2]->uniqHash, $segments[0]->uniqHash );
		$this->assertNotSame( $segments[2]->uniqHash, $segments[1]->uniqHash );
	}

	public function testGettextServedTextIsStillNotCollected(): void {
		$this->assertSame( array(), $this->segments( '<div aria-label="Ответить">Ответить</div>', array( 'Ответить' => true ) ) );
	}
}
