<?php
/**
 * Тесты REST-списка моделей OpenAI.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Rest;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Rest\AiModelsController;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Translation\ProviderFactory;

#[CoversClass( AiModelsController::class )]
final class AiModelsControllerTest extends TestCase {

	private const KEY = 'sk-test-secret-key-12345678';

	protected function setUp(): void {
		lingocanvas_test_options( array() );
		lingocanvas_test_wp( array() );
		lingocanvas_test_http( array() );
	}

	protected function tearDown(): void {
		lingocanvas_test_options( array() );
		lingocanvas_test_wp( array() );
		lingocanvas_test_http( array() );
	}

	private function controller( string $key = self::KEY, string $base = '', string $deepseekKey = '' ): AiModelsController {
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'openai_api_key'   => $key,
					'openai_base_url'  => $base,
					'deepseek_api_key' => $deepseekKey,
				),
			)
		);

		return new AiModelsController(
			new ProviderFactory( new Settings(), static fn( string $name ): ?string => null, array() )
		);
	}

	/**
	 * @param array<mixed> $data Элементы `data`.
	 * @return array<string, mixed>
	 */
	private function ok( array $data ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) json_encode( array( 'data' => $data ) ),
		);
	}

	public function testRequiresManageOptions(): void {
		$controller = $this->controller();

		lingocanvas_test_wp( array( 'caps' => array( 'manage_options' => false ) ) );
		$this->assertFalse( $controller->canManage() );

		lingocanvas_test_wp( array( 'caps' => array( 'manage_options' => true ) ) );
		$this->assertTrue( $controller->canManage() );
	}

	public function testMissingKeyGivesClearError(): void {
		$result = $this->controller( '' )->models( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$data = $result->get_data();
		$this->assertSame( 'fallback', $data['source'] );
		$this->assertSame( 'openai', $data['provider'] );
		$this->assertStringContainsString( 'key', $data['error'] );
		$this->assertSame( 'gpt-4.1-mini', $data['models'][0]['id'] );
		$this->assertTrue( $data['models'][0]['recommended'] );
		$this->assertSame( 'https://openai.com/api/pricing/', $data['pricing_url'] );
		$this->assertSame( array(), lingocanvas_test_http()['calls'] );
	}

	public function testDeepSeekMissingKeyGivesDeepSeekFallback(): void {
		$result = $this->controller( self::KEY, '', '' )->models( new \WP_REST_Request( array( 'provider' => 'deepseek' ) ) );
		$data   = $result->get_data();

		$this->assertSame( 'deepseek', $data['provider'] );
		$this->assertSame( 'fallback', $data['source'] );
		$this->assertSame( array( 'deepseek-flash', 'deepseek-chat', 'deepseek-v4-pro' ), array_column( $data['models'], 'id' ) );
		$this->assertSame( array(), lingocanvas_test_http()['calls'] );
	}

	public function testDeepSeekLiveListUsesDeepSeekUrlAndKey(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'deepseek-reasoner' ), array( 'id' => 'deepseek-chat' ) ) ) );

		$result = $this->controller( self::KEY, '', 'sk-deepseek-12345678' )->models( new \WP_REST_Request( array( 'provider' => 'deepseek' ) ) );
		$data   = $result->get_data();
		$call   = lingocanvas_test_http()['calls'][0];

		$this->assertSame( 'https://api.deepseek.com/models', $call[0] );
		$this->assertSame( 'Bearer sk-deepseek-12345678', $call[1]['headers']['Authorization'] );
		$this->assertSame( 'live', $data['source'] );
		$this->assertSame( 'deepseek-chat', $data['models'][0]['id'] );
		$this->assertTrue( $data['models'][0]['recommended'] );
	}

	public function testDefaultProviderIsTheActiveOne(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'deepseek-chat' ) ) ) );
		$this->controller( self::KEY, '', 'sk-deepseek-12345678' );
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'provider'         => 'deepseek',
					'deepseek_api_key' => 'sk-deepseek-12345678',
				),
			)
		);
		$controller = new AiModelsController( new ProviderFactory( new Settings(), static fn( string $name ): ?string => null, array() ) );

		$data = $controller->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( 'deepseek', $data['provider'] );
	}

	public function testKeyRouteIsDeniedForNonAdmins(): void {
		lingocanvas_test_wp( array( 'caps' => array( 'manage_options' => false ) ) );

		$this->assertFalse( $this->controller()->canManage() );
	}

	public function testKeyRouteReturnsTheDatabaseKeyWithNoStoreHeader(): void {
		$response = $this->controller( self::KEY, '', 'sk-deepseek-12345678' )->key( new \WP_REST_Request( array( 'provider' => 'deepseek' ) ) );

		$this->assertSame( array( 'key' => 'sk-deepseek-12345678', 'note' => '' ), $response->get_data() );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertSame( array(), lingocanvas_test_http()['calls'] );
	}

	public function testKeyRouteNeverRevealsConstantKeys(): void {
		lingocanvas_test_options( array( Settings::optionName() => array( 'openai_api_key' => 'sk-database-key-12345678' ) ) );
		$controller = new AiModelsController(
			new ProviderFactory( new Settings(), static fn( string $name ): ?string => ProviderFactory::CONST_API_KEY === $name ? 'sk-constant-key-12345678' : null, array() )
		);

		$data = $controller->key( new \WP_REST_Request( array( 'provider' => 'openai' ) ) )->get_data();

		$this->assertSame( '', $data['key'] );
		$this->assertNotSame( '', $data['note'] );
		$this->assertStringNotContainsString( 'sk-', (string) json_encode( $data ) );
	}

	public function testKeyRouteHasNoKeyWhenNothingIsSavedAndRejectsUnknownProvider(): void {
		$controller = $this->controller( '', '', '' );

		$this->assertSame( '', $controller->key( new \WP_REST_Request( array( 'provider' => 'openai' ) ) )->get_data()['key'] );
		$this->assertSame( '', $controller->key( new \WP_REST_Request( array( 'provider' => 'bogus' ) ) )->get_data()['key'] );
	}

	public function testOldOpenAiRouteIsAliasForOpenAi(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'gpt-4o-mini', 'created' => 1 ) ) ) );

		$data = $this->controller()->openAiModels( new \WP_REST_Request() )->get_data();

		$this->assertSame( 'openai', $data['provider'] );
		$this->assertSame( 'live', $data['source'] );
	}

	public function testUnsupportedCountry403IsMapped(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 403 ),
				'body'     => (string) json_encode( array( 'error' => array( 'code' => 'unsupported_country_region_territory', 'message' => 'Country, region, or territory not supported' ) ) ),
			)
		);

		$data = $this->controller()->models( new \WP_REST_Request( array( 'provider' => 'openai' ) ) )->get_data();

		$this->assertSame( 'fallback', $data['source'] );
		$this->assertSame( 'The provider does not serve the country where your server is located. Choose DeepSeek or OpenRouter as the provider.', $data['error'] );
	}

	public function testFiltersAndSortsNewestFirst(): void {
		lingocanvas_test_http_set(
			'response',
			$this->ok(
				array(
					array( 'id' => 'gpt-old', 'created' => 100 ),
					array( 'id' => 'text-embedding-3-small', 'created' => 900 ),
					array( 'id' => 'gpt-new', 'created' => 300 ),
					array( 'id' => 'whisper-1', 'created' => 800 ),
					array( 'id' => 'gpt-4o-mini-tts', 'created' => 800 ),
					array( 'id' => 'gpt-image-1', 'created' => 800 ),
					array( 'id' => 'gpt-realtime', 'created' => 800 ),
					array( 'id' => 'omni-moderation-latest', 'created' => 800 ),
					array( 'id' => 'gpt-4o-search-preview', 'created' => 800 ),
					array( 'id' => 'davinci-002', 'created' => 800 ),
					array( 'id' => 'gpt-mid', 'created' => 200 ),
					array( 'created' => 5 ),
				)
			)
		);

		$result = $this->controller()->models( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$data = $result->get_data();

		$this->assertSame( 'live', $data['source'] );
		$this->assertSame( '', $data['error'] );
		$this->assertSame( array( 'gpt-new', 'gpt-mid', 'gpt-old' ), array_column( $data['models'], 'id' ) );
		$this->assertSame( array( 300, 200, 100 ), array_column( $data['models'], 'created' ) );
		$this->assertSame( 2, $data['models'][0]['tier'] );
	}

	public function testRequestUsesBaseUrlKeyAndTimeout(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array() ) );

		$this->controller( self::KEY, 'https://gateway.test/v1/' )->models( new \WP_REST_Request() );

		$call = lingocanvas_test_http()['calls'][0];

		$this->assertSame( 'https://gateway.test/v1/models', $call[0] );
		$this->assertSame( 'Bearer ' . self::KEY, $call[1]['headers']['Authorization'] );
		$this->assertSame( AiModelsController::TIMEOUT, $call[1]['timeout'] );
	}

	public function testSuccessIsCachedAndRefreshBypassesCache(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'gpt-a', 'created' => 1 ) ) ) );
		$controller = $this->controller();

		$controller->models( new \WP_REST_Request() );
		$second = $controller->models( new \WP_REST_Request() );

		$this->assertCount( 1, lingocanvas_test_http()['calls'] );
		$this->assertSame( AiModelsController::CACHE_TTL, lingocanvas_test_http()['transient_ttl'] );
		$this->assertSame( 'gpt-a', $second->get_data()['models'][0]['id'] );

		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'gpt-b', 'created' => 2 ) ) ) );
		$fresh = $controller->models( new \WP_REST_Request( array( 'refresh' => '1' ) ) );

		$this->assertCount( 2, lingocanvas_test_http()['calls'] );
		$this->assertSame( 'gpt-b', $fresh->get_data()['models'][0]['id'] );

		$again = $controller->models( new \WP_REST_Request() );
		$this->assertSame( 'gpt-b', $again->get_data()['models'][0]['id'] );
	}

	public function testCacheKeyDependsOnBaseUrlAndKeyTail(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'gpt-a', 'created' => 1 ) ) ) );

		$this->controller( self::KEY, '' )->models( new \WP_REST_Request() );
		$this->controller( self::KEY, 'https://other.test/v1' )->models( new \WP_REST_Request() );

		$this->assertCount( 2, lingocanvas_test_http()['calls'] );
		$this->assertCount( 2, lingocanvas_test_http()['transients'] );

		foreach ( array_keys( lingocanvas_test_http()['transients'] ) as $name ) {
			$this->assertStringNotContainsString( self::KEY, $name );
		}
	}

	public function testNetworkErrorGivesWpErrorWithoutKey(): void {
		lingocanvas_test_http_set( 'response', new \WP_Error( 'http_request_failed', 'cURL error 28 for Bearer ' . self::KEY ) );

		$result = $this->controller()->models( new \WP_REST_Request() );

		$data = $result->get_data();

		$this->assertSame( 'fallback', $data['source'] );
		$this->assertStringContainsString( 'cURL error 28', $data['error'] );
		$this->assertStringNotContainsString( self::KEY, $data['error'] );
		$this->assertNotEmpty( $data['models'] );
		$this->assertSame( array(), lingocanvas_test_http()['transients'] );
	}

	public function testHttpErrorShowsApiMessageAndIsNotCached(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 401 ),
				'body'     => (string) json_encode( array( 'error' => array( 'message' => 'Incorrect API key provided: ' . self::KEY ) ) ),
			)
		);

		$result = $this->controller()->models( new \WP_REST_Request() );

		$data = $result->get_data();

		$this->assertSame( 'fallback', $data['source'] );
		$this->assertStringContainsString( 'HTTP 401', $data['error'] );
		$this->assertStringContainsString( 'Incorrect API key', $data['error'] );
		$this->assertStringNotContainsString( self::KEY, $data['error'] );
		$this->assertSame( array(), lingocanvas_test_http()['transients'] );
	}

	public function testUnexpectedBodyGivesError(): void {
		lingocanvas_test_http_set( 'response', array( 'response' => array( 'code' => 200 ), 'body' => '<html>' ) );

		$result = $this->controller()->models( new \WP_REST_Request() );

		$this->assertSame( 'fallback', $result->get_data()['source'] );
		$this->assertNotSame( '', $result->get_data()['error'] );
		$this->assertSame( array(), lingocanvas_test_http()['transients'] );
		$this->assertSame( 'bad_response', $result->get_data()['error_code'] );
		$this->assertNotSame( '', $result->get_data()['error_hint'] );
	}

	public function testLiveListHasEmptyErrorCodeAndHint(): void {
		lingocanvas_test_http_set( 'response', $this->ok( array( array( 'id' => 'gpt-4o-mini' ) ) ) );

		$data = $this->controller()->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( '', $data['error_code'] );
		$this->assertSame( '', $data['error_hint'] );
	}

	public function testMissingKeyHasNoKeyCodeAndHint(): void {
		$data = $this->controller( '' )->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( 'no_key', $data['error_code'] );
		$this->assertStringContainsString( 'Paste the key above and click Save', $data['error_hint'] );
	}

	public function testNetworkErrorHasNetworkCode(): void {
		lingocanvas_test_http_set( 'response', new \WP_Error( 'http_request_failed', 'timeout' ) );

		$data = $this->controller()->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( 'network', $data['error_code'] );
		$this->assertStringContainsString( 'could not reach the provider', $data['error_hint'] );
	}

	public function testUnsupportedCountryHasRegionCode(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 403 ),
				'body'     => (string) json_encode( array( 'error' => array( 'code' => 'unsupported_country_region_territory', 'message' => 'Country, region, or territory not supported' ) ) ),
			)
		);

		$data = $this->controller()->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( 'region', $data['error_code'] );
		$this->assertStringContainsString( 'Choose DeepSeek or OpenRouter', $data['error_hint'] );
	}

	/**
	 * @return array<string, array{int, string, string, string}>
	 */
	public static function httpErrors(): array {
		return array(
			'401 auth'            => array( 401, 'Incorrect API key', 'auth', 'The key was rejected' ),
			'402 balance'         => array( 402, 'Insufficient Balance', 'balance', 'no money left' ),
			'200-ish message'     => array( 400, 'Insufficient Balance', 'balance', 'no money left' ),
			'429 rate limit'      => array( 429, 'Rate limit', 'rate_limit', 'Too many requests' ),
			'500 other'           => array( 500, 'oops', 'http', 'The provider returned an error' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'httpErrors' )]
	public function testHttpStatusesMapToCodesAndHints( int $status, string $message, string $code, string $hint ): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => $status ),
				'body'     => (string) json_encode( array( 'error' => array( 'message' => $message . ' ' . self::KEY ) ) ),
			)
		);

		$data = $this->controller()->models( new \WP_REST_Request() )->get_data();

		$this->assertSame( $code, $data['error_code'] );
		$this->assertStringContainsString( $hint, $data['error_hint'] );
		$this->assertStringNotContainsString( self::KEY, $data['error'] );
		$this->assertStringNotContainsString( self::KEY, $data['error_hint'] );
	}

	public function testDeepSeekBalanceHintMentionsTopUpPage(): void {
		lingocanvas_test_http_set(
			'response',
			array(
				'response' => array( 'code' => 402 ),
				'body'     => (string) json_encode( array( 'error' => array( 'message' => 'Insufficient Balance' ) ) ),
			)
		);

		$data = $this->controller( self::KEY, '', 'sk-deepseek-12345678' )->models( new \WP_REST_Request( array( 'provider' => 'deepseek' ) ) )->get_data();

		$this->assertSame( 'balance', $data['error_code'] );
		$this->assertStringContainsString( 'platform.deepseek.com/top_up', $data['error_hint'] );
	}
}
