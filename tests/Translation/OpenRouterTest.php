<?php
/**
 * Tests for the OpenRouter own-key provider: settings, factory, model catalog and model list.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Translation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Rest\AiModelsController;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\Env;
use LingoCanvas\Translation\ManualProvider;
use LingoCanvas\Translation\ModelCatalog;
use LingoCanvas\Translation\OpenAiProvider;
use LingoCanvas\Translation\ProviderFactory;

#[CoversClass( ProviderFactory::class )]
#[CoversClass( ModelCatalog::class )]
#[CoversClass( AiModelsController::class )]
final class OpenRouterTest extends TestCase {

	private const KEY = 'sk-or-secret-key-12345678';

	/** Real process value of the variables (a developer machine may have them set). */
	private array $savedEnv = array();

	protected function setUp(): void {
		foreach ( array( 'OPENROUTER_API_KEY', 'OPENROUTER_MODEL' ) as $name ) {
			$this->savedEnv[ $name ] = getenv( $name );
			putenv( $name );
		}

		Env::reset();
		lingocanvas_test_options( array( Settings::optionName() => Settings::defaults() ) );
		lingocanvas_test_http( array() );
	}

	protected function tearDown(): void {
		foreach ( $this->savedEnv as $name => $value ) {
			if ( false !== $value ) {
				putenv( $name . '=' . $value );
			}
		}

		Env::reset();
		lingocanvas_test_options( array() );
		lingocanvas_test_http( array() );
	}

	/**
	 * @param array<string, mixed> $overrides Settings on top of defaults.
	 * @param array<string, string> $constants Constants.
	 */
	private function factory( array $overrides = array(), array $constants = array() ): ProviderFactory {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), $overrides ) ) );

		return new ProviderFactory( new Settings(), static fn( string $name ): ?string => $constants[ $name ] ?? null, array() );
	}

	// --- Settings ----------------------------------------------------------------

	public function testProviderIsAcceptedAndFieldsAreSanitized(): void {
		$this->assertSame( 'openrouter', Settings::sanitizeProvider( ' OpenRouter ', 'openai' ) );

		$result = ( new Settings() )->sanitizeAi(
			array(
				'provider'           => 'openrouter',
				'openrouter_api_key' => self::KEY,
				'openrouter_model'   => ' openai/gpt-4.1-mini ',
			)
		);

		$this->assertSame( 'openrouter', $result['settings']['provider'] );
		$this->assertSame( self::KEY, $result['settings']['openrouter_api_key'] );
		$this->assertSame( 'openai/gpt-4.1-mini', $result['settings']['openrouter_model'] );
	}

	public function testKeyIsKeptWhenFieldIsEmptyAndClearedByCheckbox(): void {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), array( 'openrouter_api_key' => self::KEY ) ) ) );

		$kept = ( new Settings() )->sanitizeAi( array( 'openrouter_api_key' => '' ) );
		$this->assertSame( self::KEY, $kept['settings']['openrouter_api_key'] );

		$cleared = ( new Settings() )->sanitizeAi( array( 'openrouter_api_key' => '', 'openrouter_api_key_clear' => '1' ) );
		$this->assertSame( '', $cleared['settings']['openrouter_api_key'] );
	}

	// --- Factory -----------------------------------------------------------------

	public function testSelectedOpenRouterWithoutKeyReportsKeyMissingOnly(): void {
		$factory = $this->factory( array( 'provider' => 'openrouter' ) );

		$this->assertSame( 'openrouter', $factory->activeOwnKeyProvider() );
		$this->assertSame( array( ProviderFactory::FIELD_KEY ), $factory->missing() );
		$this->assertInstanceOf( ManualProvider::class, $factory->create() );
	}

	public function testDefaultsAndReadyProvider(): void {
		$factory = $this->factory( array( 'provider' => 'openrouter', 'openrouter_api_key' => self::KEY ) );

		$this->assertSame( 'deepseek/deepseek-chat', $factory->model() );
		$this->assertSame( 'https://openrouter.ai/api/v1', $factory->baseUrl() );
		$this->assertTrue( $factory->isReady() );
		$this->assertInstanceOf( OpenAiProvider::class, $factory->create() );
	}

	public function testConstantsOverrideDatabase(): void {
		$factory = $this->factory(
			array( 'openrouter_api_key' => 'db', 'openrouter_model' => 'db/model' ),
			array(
				ProviderFactory::CONST_OPENROUTER_API_KEY => 'const-key',
				ProviderFactory::CONST_OPENROUTER_MODEL   => 'const/model',
			)
		);

		$this->assertSame( 'const-key', $factory->apiKeyFor( 'openrouter' ) );
		$this->assertSame( 'const/model', $factory->modelFor( 'openrouter' ) );
		$this->assertTrue( $factory->isKeyOverriddenByConstant( 'openrouter' ) );
		$this->assertSame( ProviderFactory::SOURCE_CONSTANT, $factory->apiKeySourceFor( 'openrouter' ) );
		$this->assertSame( 'LINGOCANVAS_OPENROUTER_API_KEY', ProviderFactory::keyConstantFor( 'openrouter' ) );
	}

	public function testDatabaseSourceAndIndependenceFromOtherProviders(): void {
		$factory = $this->factory( array( 'openrouter_api_key' => self::KEY, 'openai_api_key' => 'sk-openai' ) );

		$this->assertSame( ProviderFactory::SOURCE_DATABASE, $factory->apiKeySourceFor( 'openrouter' ) );
		$this->assertSame( self::KEY, $factory->storedKeyFor( 'openrouter' ) );
		$this->assertSame( 'sk-openai', $factory->storedKeyFor( 'openai' ) );
		$this->assertSame( ProviderFactory::SOURCE_NONE, $factory->apiKeySourceFor( 'deepseek' ) );
	}

	// --- Catalog -----------------------------------------------------------------

	public function testTierFollowsLivePrice(): void {
		$this->assertSame( ModelCatalog::TIER_CHEAP, ModelCatalog::describe( 'openrouter', 'x/y', 0.5 )['tier'] );
		$this->assertSame( ModelCatalog::TIER_MID, ModelCatalog::describe( 'openrouter', 'x/y', 3.0 )['tier'] );
		$this->assertSame( ModelCatalog::TIER_EXPENSIVE, ModelCatalog::describe( 'openrouter', 'x/y', 15.0 )['tier'] );
		$this->assertSame( ModelCatalog::TIER_UNKNOWN, ModelCatalog::describe( 'openrouter', 'x/y' )['tier'] );
	}

	public function testFreeModelsAreCheapWithWarningAndNotRecommended(): void {
		$info = ModelCatalog::describe( 'openrouter', 'deepseek/deepseek-chat:free', 0.0 );

		$this->assertSame( ModelCatalog::TIER_CHEAP, $info['tier'] );
		$this->assertStringContainsString( 'Free, but with strict rate limits', $info['note'] );
		$this->assertFalse( $info['recommended'] );
	}

	public function testNoteComesFromTheUnderlyingModelOrIsGeneric(): void {
		$mini = ModelCatalog::describe( 'openrouter', 'openai/gpt-4.1-mini', 0.4 );
		$this->assertSame( ModelCatalog::describe( 'openai', 'gpt-4.1-mini' )['note'], $mini['note'] );

		$other = ModelCatalog::describe( 'openrouter', 'meta-llama/llama-3.3-70b-instruct', 0.1 );
		$this->assertSame( 'Cheap', $other['note'] );
		$this->assertSame( 'Medium price', ModelCatalog::describe( 'openrouter', 'a/b', 2.0 )['note'] );
		$this->assertSame( 'Expensive', ModelCatalog::describe( 'openrouter', 'a/b', 9.0 )['note'] );
	}

	public function testRecommendedModels(): void {
		foreach ( array( 'deepseek/deepseek-chat', 'deepseek/deepseek-chat-v3', 'openai/gpt-4.1-mini', 'openai/gpt-4o-mini', 'google/gemini-2.5-flash' ) as $id ) {
			$this->assertTrue( ModelCatalog::describe( 'openrouter', $id, 0.3 )['recommended'], $id );
		}

		$this->assertFalse( ModelCatalog::describe( 'openrouter', 'google/gemini-2.5-flash-lite', 0.1 )['recommended'] );
		$this->assertFalse( ModelCatalog::describe( 'openrouter', 'anthropic/claude-sonnet-4.5', 3.0 )['recommended'] );
	}

	public function testFallbackListPricingUrlAndAnnotatePassesPrices(): void {
		$this->assertSame( 'deepseek/deepseek-chat', ModelCatalog::fallback( 'openrouter' )[0] );
		$this->assertContains( 'google/gemini-2.5-flash', ModelCatalog::fallback( 'openrouter' ) );
		$this->assertSame( 'https://openrouter.ai/models', ModelCatalog::pricingUrl( 'openrouter' ) );

		$rows = ModelCatalog::annotate(
			'openrouter',
			array(
				array( 'id' => 'a/b', 'created' => 1, 'price_in' => 9.0, 'price_out' => 18.0 ),
				array( 'id' => 'deepseek/deepseek-chat', 'created' => 2, 'price_in' => 0.27, 'price_out' => 1.1 ),
				array( 'id' => 'c/d', 'created' => 3 ),
			)
		);

		$this->assertSame( 'deepseek/deepseek-chat', $rows[0]['id'] );
		$this->assertSame( 0.27, $rows[0]['price_in'] );
		$this->assertSame( 1.1, $rows[0]['price_out'] );
		$this->assertNull( $rows[2]['price_in'] );
	}

	public function testOtherProvidersDoNotGetPriceKeys(): void {
		$rows = ModelCatalog::annotate( 'openai', array( array( 'id' => 'gpt-4o-mini', 'created' => 1 ) ) );

		$this->assertArrayNotHasKey( 'price_in', $rows[0] );
	}

	// --- Model list --------------------------------------------------------------

	private function controller( string $key = '' ): AiModelsController {
		lingocanvas_test_options( array( Settings::optionName() => array( 'openrouter_api_key' => $key ) ) );

		return new AiModelsController( new ProviderFactory( new Settings(), static fn( string $name ): ?string => null, array() ) );
	}

	public function testFilterKeepsTextModelsAndConvertsPricesPerMillion(): void {
		$list = AiModelsController::filterAndSort(
			array(
				array( 'id' => 'deepseek/deepseek-chat', 'created' => 5, 'pricing' => array( 'prompt' => '0.00000027', 'completion' => '0.0000011' ), 'architecture' => array( 'output_modalities' => array( 'text' ) ) ),
				array( 'id' => 'google/imagen', 'created' => 9, 'architecture' => array( 'output_modalities' => array( 'image' ) ) ),
				array( 'id' => 'meta/free:free', 'created' => 1, 'pricing' => array( 'prompt' => '0', 'completion' => '0' ) ),
				array( 'id' => 'openrouter/auto', 'created' => 2, 'pricing' => array( 'prompt' => '-1', 'completion' => '-1' ) ),
			),
			true
		);

		$byId = array_column( $list, null, 'id' );

		$this->assertArrayNotHasKey( 'google/imagen', $byId );
		$this->assertSame( 0.27, $byId['deepseek/deepseek-chat']['price_in'] );
		$this->assertSame( 1.1, $byId['deepseek/deepseek-chat']['price_out'] );
		$this->assertSame( 0.0, $byId['meta/free:free']['price_in'] );
		$this->assertNull( $byId['openrouter/auto']['price_in'] );
	}

	public function testNoKeyAndNoRefreshDoesNotTouchTheNetwork(): void {
		$data = $this->controller( '' )->models( new \WP_REST_Request( array( 'provider' => 'openrouter' ) ) )->get_data();

		$this->assertSame( array(), lingocanvas_test_http()['calls'] );
		$this->assertSame( 'fallback', $data['source'] );
		$this->assertSame( 'not_loaded', $data['error_code'] );
		$this->assertStringContainsString( 'click Refresh list', $data['error'] );
		$this->assertSame( 'deepseek/deepseek-chat', $data['models'][0]['id'] );
	}

	public function testListWorksWithoutKeyOnExplicitRefreshAndSendsNoAuthorization(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) json_encode( array( 'data' => array( array( 'id' => 'openai/gpt-4.1-mini', 'created' => 1, 'pricing' => array( 'prompt' => '0.0000004', 'completion' => '0.0000016' ) ) ) ) ),
			)
		);

		$data = $this->controller( '' )->models( new \WP_REST_Request( array( 'provider' => 'openrouter', 'refresh' => '1' ) ) )->get_data();
		$call = lingocanvas_test_http()['calls'][0];

		$this->assertSame( 'https://openrouter.ai/api/v1/models', $call[0] );
		$this->assertArrayNotHasKey( 'Authorization', $call[1]['headers'] );
		$this->assertSame( 'live', $data['source'] );
		$this->assertSame( 0.4, $data['models'][0]['price_in'] );
		$this->assertSame( 1.6, $data['models'][0]['price_out'] );
		$this->assertSame( 'https://openrouter.ai/models', $data['pricing_url'] );
	}

	public function testKeyIsSentWhenPresentAndBalanceHintMentionsCredits(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 402 ),
				'body'     => (string) json_encode( array( 'error' => array( 'message' => 'Insufficient credits ' . self::KEY ) ) ),
			)
		);

		$data = $this->controller( self::KEY )->models( new \WP_REST_Request( array( 'provider' => 'openrouter' ) ) )->get_data();
		$call = lingocanvas_test_http()['calls'][0];

		$this->assertSame( 'Bearer ' . self::KEY, $call[1]['headers']['Authorization'] );
		$this->assertSame( 'balance', $data['error_code'] );
		$this->assertStringContainsString( 'openrouter.ai/credits', $data['error_hint'] );
		$this->assertStringNotContainsString( self::KEY, $data['error'] );
		$this->assertSame( 'deepseek/deepseek-chat', $data['models'][0]['id'] );
	}
}
