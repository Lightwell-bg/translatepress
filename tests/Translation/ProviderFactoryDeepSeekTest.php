<?php
/**
 * Tests for the DeepSeek own-key provider in ProviderFactory.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Translation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\Env;
use LingoCanvas\Translation\ManualProvider;
use LingoCanvas\Translation\OpenAiProvider;
use LingoCanvas\Translation\ProviderFactory;

#[CoversClass( ProviderFactory::class )]
final class ProviderFactoryDeepSeekTest extends TestCase {

	protected function setUp(): void {
		Env::reset();
		lingocanvas_test_options( array( Settings::optionName() => Settings::defaults() ) );
	}

	protected function tearDown(): void {
		Env::reset();
		lingocanvas_test_options( array() );
	}

	/**
	 * @param array<string, mixed>                $overrides Settings on top of defaults.
	 * @param (callable(string): ?string)|null $lookup    Constant lookup double.
	 */
	private function factory( array $overrides = array(), ?callable $lookup = null ): ProviderFactory {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), $overrides ) ) );

		return new ProviderFactory( new Settings(), $lookup, array() );
	}

	public function testSelectedDeepSeekWithoutKeyReportsKeyMissingOnly(): void {
		$factory = $this->factory( array( 'provider' => 'deepseek' ) );

		$this->assertSame( array( ProviderFactory::FIELD_KEY ), $factory->missing() );
		$this->assertInstanceOf( ManualProvider::class, $factory->create() );
	}

	public function testDeepSeekModelDefaultsToDeepSeekFlash(): void {
		$factory = $this->factory( array( 'provider' => 'deepseek', 'deepseek_api_key' => 'sk-ds' ) );

		$this->assertSame( 'deepseek-flash', $factory->model() );
		$this->assertSame( 'https://api.deepseek.com', $factory->baseUrl() );
		$this->assertTrue( $factory->isReady() );
		$this->assertInstanceOf( OpenAiProvider::class, $factory->create() );
	}

	public function testActiveProviderAccessorsFollowDeepSeek(): void {
		$factory = $this->factory(
			array(
				'provider'         => 'deepseek',
				'deepseek_api_key' => 'sk-ds',
				'deepseek_model'   => 'deepseek-reasoner',
				'openai_api_key'   => 'sk-openai',
				'openai_model'     => 'gpt-4o-mini',
			)
		);

		$this->assertSame( 'deepseek', $factory->activeOwnKeyProvider() );
		$this->assertSame( 'sk-ds', $factory->apiKey() );
		$this->assertSame( 'deepseek-reasoner', $factory->model() );
		$this->assertSame( ProviderFactory::SOURCE_DATABASE, $factory->apiKeySource() );

		// The explicit methods still see both providers.
		$this->assertSame( 'sk-openai', $factory->apiKeyFor( 'openai' ) );
		$this->assertSame( 'gpt-4o-mini', $factory->modelFor( 'openai' ) );
		$this->assertSame( 'https://api.openai.com/v1', $factory->baseUrlFor( 'openai' ) );
	}

	public function testOpenAiStaysActiveForOpenAiAndCloud(): void {
		$this->assertSame( 'openai', $this->factory( array( 'provider' => 'openai' ) )->activeOwnKeyProvider() );
		$this->assertSame( 'openai', $this->factory( array( 'provider' => 'cloud' ) )->activeOwnKeyProvider() );
	}

	public function testConstantOverridesDeepSeekKeyAndModel(): void {
		$lookup = static fn( string $name ): ?string => array(
			ProviderFactory::CONST_DEEPSEEK_API_KEY => 'sk-const',
			ProviderFactory::CONST_DEEPSEEK_MODEL   => 'model-const',
		)[ $name ] ?? null;

		$factory = $this->factory(
			array(
				'deepseek_api_key' => 'sk-db',
				'deepseek_model'   => 'model-db',
			),
			$lookup
		);

		$this->assertSame( 'sk-const', $factory->apiKeyFor( 'deepseek' ) );
		$this->assertSame( 'model-const', $factory->modelFor( 'deepseek' ) );
		$this->assertSame( ProviderFactory::SOURCE_CONSTANT, $factory->apiKeySourceFor( 'deepseek' ) );
		$this->assertTrue( $factory->isKeyOverriddenByConstant( 'deepseek' ) );
		$this->assertFalse( $factory->isKeyOverriddenByConstant( 'openai' ) );
		$this->assertSame( ProviderFactory::SOURCE_NONE, $factory->apiKeySourceFor( 'openai' ) );
	}

	public function testDeepSeekEnvFallback(): void {
		$path = tempnam( sys_get_temp_dir(), 'lc' );
		file_put_contents( $path, "DEEPSEEK_API_KEY=sk-env\nDEEPSEEK_MODEL=model-env\n" );
		Env::reset();
		Env::load( $path );

		$factory = $this->factory();

		$this->assertSame( 'sk-env', $factory->apiKeyFor( 'deepseek' ) );
		$this->assertSame( 'model-env', $factory->modelFor( 'deepseek' ) );

		unlink( $path );
	}
}
