<?php
/**
 * Maps AI provider failures to a machine code and a plain-text "what to do" hint.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Translation;

use LingoCanvas\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One mapping shared by the model list endpoint and the translation endpoints.
 *
 * Codes: not_configured | no_key | region | auth | balance | rate_limit | network |
 * bad_response | http. Hints are plain text (the UI renders them via textContent)
 * and never contain an API key.
 */
final class ProviderErrorHint {

	public const NOT_CONFIGURED = 'not_configured';
	public const NO_KEY         = 'no_key';
	public const REGION         = 'region';
	public const AUTH           = 'auth';
	public const BALANCE        = 'balance';
	public const RATE_LIMIT     = 'rate_limit';
	public const NETWORK        = 'network';
	public const BAD_RESPONSE   = 'bad_response';
	public const HTTP           = 'http';

	/**
	 * AI translation is not set up (no key, model or Cloud connection).
	 *
	 * @return array{0: string, 1: string} Code and hint.
	 */
	public static function notConfigured(): array {
		return array(
			self::NOT_CONFIGURED,
			__( 'Open "Multilingual → AI translation", choose the provider and enter the key (or connect LingoCanvas Cloud), then try again.', 'lingocanvas' ),
		);
	}

	/**
	 * The server could not reach the provider.
	 */
	public static function networkHint(): string {
		return __( 'Your server could not reach the provider. Check the server\'s internet access or try later.', 'lingocanvas' );
	}

	/**
	 * The provider answered, but not like an AI provider.
	 */
	public static function badResponseHint(): string {
		return __( 'The API address answered, but not like an AI provider. Check the API address.', 'lingocanvas' );
	}

	/**
	 * Hint for "the provider does not serve the country of this server".
	 */
	public static function regionHint(): string {
		return __( 'The provider blocks requests from your server\'s country. Choose DeepSeek or OpenRouter in "Multilingual → AI translation"; DeepSeek works from Russia.', 'lingocanvas' );
	}

	/**
	 * Whether a 403 body means "the provider does not serve this country".
	 *
	 * @param string $body    Raw response body.
	 * @param string $message Parsed error message.
	 */
	public static function isUnsupportedCountry( string $body, string $message ): bool {
		$haystack = strtolower( $body . ' ' . $message );

		return str_contains( $haystack, 'unsupported_country' ) || str_contains( $haystack, 'country, region, or territory not supported' );
	}

	/**
	 * Maps a non-200 HTTP status to a code and a hint.
	 *
	 * @param string $provider Provider id (Settings::PROVIDER_*), may be empty.
	 * @param int    $status   HTTP status.
	 * @param string $body     Raw response body (may be empty).
	 * @param string $message  Parsed provider error message.
	 * @return array{0: string, 1: string} Code and hint.
	 */
	public static function classifyHttp( string $provider, int $status, string $body, string $message ): array {
		if ( 403 === $status && self::isUnsupportedCountry( $body, $message ) ) {
			return array( self::REGION, self::regionHint() );
		}

		if ( 402 === $status || str_contains( strtolower( $body . ' ' . $message ), 'insufficient balance' ) ) {
			if ( Settings::PROVIDER_DEEPSEEK === $provider ) {
				$hint = __( 'Your provider account has no money left. Top up the balance (platform.deepseek.com/top_up) and try again.', 'lingocanvas' );
			} elseif ( Settings::PROVIDER_OPENROUTER === $provider ) {
				$hint = __( 'Your provider account has no money left. Top up the balance (openrouter.ai/credits) and try again.', 'lingocanvas' );
			} else {
				$hint = __( 'Your provider account has no money left. Top up the balance in your account and try again.', 'lingocanvas' );
			}

			return array( self::BALANCE, $hint );
		}

		if ( 401 === $status ) {
			return array( self::AUTH, __( 'The key was rejected: check that it is copied completely, without spaces, and has not been deleted in the provider\'s account.', 'lingocanvas' ) );
		}

		if ( 429 === $status ) {
			return array( self::RATE_LIMIT, __( 'Too many requests or the quota is exhausted. Wait a minute or check the limits in your provider account.', 'lingocanvas' ) );
		}

		return array( self::HTTP, __( 'The provider returned an error. Try again later; if it repeats, check the API address.', 'lingocanvas' ) );
	}

	/**
	 * Classifies the last failed call of a provider object.
	 *
	 * @param ProviderInterface $provider   Provider that just failed.
	 * @param string            $providerId Provider id (Settings::PROVIDER_*), may be empty.
	 * @return array{0: string, 1: string} Code and hint; both empty when the cause is unknown.
	 */
	public static function forProvider( ProviderInterface $provider, string $providerId = '' ): array {
		if ( ! $provider instanceof ProviderErrorInterface ) {
			return array( '', '' );
		}

		return self::fromProviderError( $provider->maskedLastError(), $provider->lastErrorCode(), $providerId );
	}

	/**
	 * Data array of a WP_Error: HTTP status plus error_code and error_hint when the cause is known.
	 *
	 * @param int                $status   HTTP status.
	 * @param array{0: string, 1: string} $codeHint Result of notConfigured(), forProvider(), etc.
	 * @return array{status: int, error_code?: string, error_hint?: string}
	 */
	public static function errorData( int $status, array $codeHint ): array {
		$data = array( 'status' => $status );

		if ( '' !== $codeHint[0] ) {
			$data['error_code'] = $codeHint[0];
			$data['error_hint'] = $codeHint[1];
		}

		return $data;
	}

	/**
	 * Classifies the last error text of a provider ("HTTP 402: ...", "network error: ...").
	 *
	 * @param string|null $lastError    Masked last error of the provider.
	 * @param string|null $providerCode Machine code of the provider (LingoCanvas Cloud), if any.
	 * @param string      $provider     Provider id, may be empty.
	 * @return array{0: string, 1: string} Code and hint; both empty when the cause is unknown.
	 */
	public static function fromProviderError( ?string $lastError, ?string $providerCode = null, string $provider = '' ): array {
		switch ( (string) $providerCode ) {
			case 'insufficient_quota':
				return array( self::BALANCE, __( 'The LingoCanvas Cloud quota is used up. Top up or change the plan in "Multilingual → AI translation".', 'lingocanvas' ) );

			case 'invalid_token':
				return array( self::AUTH, __( 'The LingoCanvas Cloud connection was rejected. Reconnect the site in "Multilingual → AI translation".', 'lingocanvas' ) );

			case 'rate_limited':
			case 'too_many_in_flight':
				return array( self::RATE_LIMIT, __( 'Too many requests or the quota is exhausted. Wait a minute or check the limits in your provider account.', 'lingocanvas' ) );
		}

		$error = (string) $lastError;

		if ( 1 === preg_match( '/^HTTP (\d{3})(?:: (.*))?$/s', $error, $match ) ) {
			return self::classifyHttp( $provider, (int) $match[1], '', (string) ( $match[2] ?? '' ) );
		}

		if ( str_starts_with( $error, 'network error' ) ) {
			return array( self::NETWORK, self::networkHint() );
		}

		return array( '', '' );
	}
}
