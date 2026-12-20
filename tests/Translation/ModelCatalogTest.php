<?php
/**
 * Tests for the AI model catalog.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Translation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Translation\ModelCatalog;

#[CoversClass( ModelCatalog::class )]
final class ModelCatalogTest extends TestCase {

	/**
	 * @return array<string, array{string, string, int, bool}>
	 */
	public static function openAiCases(): array {
		return array(
			'nano'            => array( 'gpt-4.1-nano', 'openai', 1, false ),
			'mini recommended' => array( 'gpt-4.1-mini', 'openai', 1, true ),
			'dated mini'      => array( 'gpt-4o-mini-2024-07-18', 'openai', 1, true ),
			'o3 mini'         => array( 'o3-mini', 'openai', 3, false ),
			'o1'              => array( 'o1', 'openai', 3, false ),
			'reasoning word'  => array( 'gpt-5-thinking', 'openai', 3, false ),
			'pro'             => array( 'gpt-5-pro', 'openai', 3, false ),
			'gpt 3.5'         => array( 'gpt-3.5-turbo', 'openai', 1, false ),
			'chatgpt alias'   => array( 'chatgpt-4o-latest', 'openai', 2, false ),
			'gpt-4o'          => array( 'gpt-4o', 'openai', 2, false ),
			'future gpt'      => array( 'gpt-6-luna', 'openai', 2, false ),
			'unknown'         => array( 'some-model', 'openai', 0, false ),
			'ds chat'         => array( 'deepseek-chat', 'deepseek', 1, true ),
			'ds flash'        => array( 'deepseek-flash', 'deepseek', 1, true ),
			'ds v4 pro'       => array( 'deepseek-v4-pro', 'deepseek', 3, false ),
			'ds reasoner'     => array( 'deepseek-reasoner', 'deepseek', 2, false ),
			'ds unknown'      => array( 'deepseek-coder', 'deepseek', 0, false ),
			'ds gpt-like'     => array( 'gpt-4o', 'deepseek', 0, false ),
		);
	}

	#[DataProvider( 'openAiCases' )]
	public function testDescribe( string $id, string $provider, int $tier, bool $recommended ): void {
		$info = ModelCatalog::describe( $provider, $id );

		$this->assertSame( $tier, $info['tier'] );
		$this->assertSame( $recommended, $info['recommended'] );
		$this->assertNotSame( '', $info['note'] );
	}

	public function testFallbackListsAndPricingUrls(): void {
		$this->assertSame( array( 'deepseek-flash', 'deepseek-v4-pro', 'deepseek-chat' ), ModelCatalog::fallback( 'deepseek' ) );
		$this->assertContains( 'gpt-4.1-mini', ModelCatalog::fallback( 'openai' ) );
		$this->assertSame( 'https://openai.com/api/pricing/', ModelCatalog::pricingUrl( 'openai' ) );
		$this->assertSame( 'https://api-docs.deepseek.com/quick_start/pricing', ModelCatalog::pricingUrl( 'deepseek' ) );
	}

	public function testAnnotatePutsRecommendedFirstAndKeepsOrderOfTheRest(): void {
		$rows = ModelCatalog::annotate(
			'openai',
			array(
				array( 'id' => 'gpt-5', 'created' => 300 ),
				array( 'id' => 'gpt-4.1-mini', 'created' => 200 ),
				array( 'id' => 'gpt-4o', 'created' => 100 ),
			)
		);

		$this->assertSame( array( 'gpt-4.1-mini', 'gpt-5', 'gpt-4o' ), array_column( $rows, 'id' ) );
		$this->assertSame( 200, $rows[0]['created'] );
		$this->assertTrue( $rows[0]['recommended'] );
		$this->assertSame( 1, $rows[0]['tier'] );
	}
}
