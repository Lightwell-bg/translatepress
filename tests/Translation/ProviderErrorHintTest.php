<?php
/**
 * Tests of the shared provider error mapping (codes and hints) and the WP_Error data it builds.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Translation;

use LingoCanvas\Translation\ProviderErrorHint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( ProviderErrorHint::class )]
final class ProviderErrorHintTest extends TestCase {

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function lastErrors(): array {
		return array(
			'region'        => array( 'HTTP 403: Country, region, or territory not supported', 'region', 'Choose DeepSeek or OpenRouter' ),
			'auth'          => array( 'HTTP 401: Incorrect API key', 'auth', 'The key was rejected' ),
			'balance 402'   => array( 'HTTP 402: Insufficient Balance', 'balance', 'no money left' ),
			'balance text'  => array( 'HTTP 400: insufficient balance', 'balance', 'no money left' ),
			'rate limit'    => array( 'HTTP 429: slow down', 'rate_limit', 'Too many requests' ),
			'server error'  => array( 'HTTP 500', 'http', 'The provider returned an error' ),
			'network'       => array( 'network error: cURL error 28', 'network', 'could not reach the provider' ),
		);
	}

	#[DataProvider( 'lastErrors' )]
	public function testLastErrorIsClassified( string $lastError, string $code, string $hint ): void {
		$result = ProviderErrorHint::fromProviderError( $lastError );

		$this->assertSame( $code, $result[0] );
		$this->assertStringContainsString( $hint, $result[1] );
	}

	public function testUnknownErrorHasNoCodeAndHint(): void {
		$this->assertSame( array( '', '' ), ProviderErrorHint::fromProviderError( 'the model replied, but the reply could not be parsed' ) );
		$this->assertSame( array( '', '' ), ProviderErrorHint::fromProviderError( null ) );
	}

	public function testBalanceHintNamesTheTopUpPageOfTheProvider(): void {
		$this->assertStringContainsString( 'platform.deepseek.com/top_up', ProviderErrorHint::fromProviderError( 'HTTP 402', null, 'deepseek' )[1] );
		$this->assertStringContainsString( 'openrouter.ai/credits', ProviderErrorHint::fromProviderError( 'HTTP 402', null, 'openrouter' )[1] );
	}

	public function testCloudCodesAreMapped(): void {
		$this->assertSame( 'balance', ProviderErrorHint::fromProviderError( 'x', 'insufficient_quota' )[0] );
		$this->assertSame( 'auth', ProviderErrorHint::fromProviderError( 'x', 'invalid_token' )[0] );
		$this->assertSame( 'rate_limit', ProviderErrorHint::fromProviderError( 'x', 'rate_limited' )[0] );
		$this->assertSame( 'rate_limit', ProviderErrorHint::fromProviderError( 'x', 'too_many_in_flight' )[0] );
	}

	public function testNotConfiguredPointsToTheAiTranslationPage(): void {
		$result = ProviderErrorHint::notConfigured();

		$this->assertSame( 'not_configured', $result[0] );
		$this->assertStringContainsString( 'Multilingual → AI translation', $result[1] );
	}

	public function testErrorDataCarriesCodeAndHintOnlyWhenKnown(): void {
		$this->assertSame( array( 'status' => 502 ), ProviderErrorHint::errorData( 502, array( '', '' ) ) );
		$this->assertSame(
			array(
				'status'     => 400,
				'error_code' => 'not_configured',
				'error_hint' => ProviderErrorHint::notConfigured()[1],
			),
			ProviderErrorHint::errorData( 400, ProviderErrorHint::notConfigured() )
		);
	}

	public function testForProviderWithoutDiagnosticsIsEmpty(): void {
		$provider = new \LingoCanvas\Translation\ManualProvider();

		$this->assertSame( array( '', '' ), ProviderErrorHint::forProvider( $provider ) );
	}
}
