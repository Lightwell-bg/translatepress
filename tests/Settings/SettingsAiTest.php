<?php
/**
 * Tests for the AI part of the settings: carry-over in sanitize() and sanitizeAi().
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Settings;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Settings\Settings;

#[CoversClass( Settings::class )]
final class SettingsAiTest extends TestCase {

	protected function tearDown(): void {
		lingocanvas_test_options( array() );
	}

	/**
	 * @param array<string, mixed> $overrides Stored values on top of defaults.
	 */
	private function settings( array $overrides = array() ): Settings {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), $overrides ) ) );

		return new Settings();
	}

	public function testSanitizeKeepsAiFieldsWhenAbsentFromInput(): void {
		$settings = $this->settings(
			array(
				'openai_api_key'           => 'sk-openai',
				'openai_model'             => 'gpt-4o-mini',
				'openai_base_url'          => 'https://gateway.test/v1',
				'openai_base_url_explicit' => true,
				'openai_daily_char_limit'  => 5555,
				'provider'                 => 'deepseek',
				'deepseek_api_key'         => 'sk-ds',
				'deepseek_model'           => 'deepseek-chat',
				'cloud_consent_at'         => 1700000000,
			)
		);

		$out = $settings->sanitize(
			array(
				'default_locale' => 'ru',
				'languages'      => array( array( 'locale' => 'ru', 'slug' => 'ru' ) ),
			)
		)['settings'];

		$this->assertSame( 'sk-openai', $out['openai_api_key'] );
		$this->assertSame( 'gpt-4o-mini', $out['openai_model'] );
		$this->assertSame( 'https://gateway.test/v1', $out['openai_base_url'] );
		$this->assertTrue( $out['openai_base_url_explicit'] );
		$this->assertSame( 5555, $out['openai_daily_char_limit'] );
		$this->assertSame( 'deepseek', $out['provider'] );
		$this->assertSame( 'sk-ds', $out['deepseek_api_key'] );
		$this->assertSame( 'deepseek-chat', $out['deepseek_model'] );
		$this->assertSame( 1700000000, $out['cloud_consent_at'] );
	}

	public function testSanitizeAiDoesNotTouchLanguagesOrCheckboxes(): void {
		$settings = $this->settings(
			array(
				'discover_strings'         => true,
				'discover_from_visitors'   => true,
				'delete_data_on_uninstall' => true,
				'sitemap_excluded_slugs'   => array( 'keep-me' ),
			)
		);
		$before   = $settings->raw();

		$out = $settings->sanitizeAi(
			array(
				'provider'       => 'deepseek',
				'deepseek_model' => 'deepseek-chat',
			)
		);

		$this->assertSame( array(), $out['errors'] );
		$this->assertSame( 'deepseek', $out['settings']['provider'] );
		$this->assertSame( 'deepseek-chat', $out['settings']['deepseek_model'] );
		$this->assertSame( $before['languages'], $out['settings']['languages'] );
		$this->assertSame( $before['default_locale'], $out['settings']['default_locale'] );
		$this->assertTrue( $out['settings']['discover_strings'] );
		$this->assertTrue( $out['settings']['discover_from_visitors'] );
		$this->assertTrue( $out['settings']['delete_data_on_uninstall'] );
		$this->assertSame( array( 'keep-me' ), $out['settings']['sitemap_excluded_slugs'] );
	}

	public function testDeepSeekKeyBlankKeepsAndClearDeletes(): void {
		$settings = $this->settings( array( 'deepseek_api_key' => 'sk-ds' ) );

		$kept = $settings->sanitizeAi( array( 'deepseek_api_key' => '' ) );
		$this->assertSame( 'sk-ds', $kept['settings']['deepseek_api_key'] );

		$replaced = $settings->sanitizeAi( array( 'deepseek_api_key' => ' sk-new-1234567890abcdef ' ) );
		$this->assertSame( 'sk-new-1234567890abcdef', $replaced['settings']['deepseek_api_key'] );
		$this->assertSame( array(), $replaced['errors'] );

		$cleared = $settings->sanitizeAi( array( 'deepseek_api_key' => '', 'deepseek_api_key_clear' => '1' ) );
		$this->assertSame( '', $cleared['settings']['deepseek_api_key'] );
	}

	public function testAutofilledPasswordIsNotSavedAsKey(): void {
		$settings = $this->settings(
			array(
				'deepseek_api_key'   => 'sk-ds-1234567890abcdef',
				'openai_api_key'     => 'sk-openai-1234567890abcdef',
				'openrouter_api_key' => 'sk-or-1234567890abcdef',
			)
		);

		$out = $settings->sanitizeAi(
			array(
				'deepseek_api_key'   => 'MyBrowserPassword0307',
				'openai_api_key'     => 'has space inside the value',
				'openrouter_api_key' => 'sk-ds-1234567890abcdef',
			)
		);

		$this->assertCount( 3, $out['errors'] );
		$all = implode( ' ', $out['errors'] );
		$this->assertStringContainsString( 'DeepSeek', $all );
		$this->assertStringContainsString( 'OpenRouter', $all );
		$this->assertStringContainsString( 'OpenAI', $all );
		$this->assertStringContainsString( 'browser may have inserted', $all );
		$this->assertSame( 'sk-ds-1234567890abcdef', $out['settings']['deepseek_api_key'] );
		$this->assertSame( 'sk-openai-1234567890abcdef', $out['settings']['openai_api_key'] );
		$this->assertSame( 'sk-or-1234567890abcdef', $out['settings']['openrouter_api_key'] );

		// A DeepSeek key must not be an OpenRouter key.
		$bad = $settings->sanitizeAi( array( 'deepseek_api_key' => 'sk-or-1234567890abcdef' ) );
		$this->assertCount( 1, $bad['errors'] );

		// Official OpenAI address: strict rule (sk-, 20+ characters).
		$strict = $settings->sanitizeAi( array( 'openai_api_key' => 'gateway-token-1234567890' ) );
		$this->assertCount( 1, $strict['errors'] );
		$this->assertSame( 'sk-openai-1234567890abcdef', $strict['settings']['openai_api_key'] );

		// Custom gateway: any non-empty value without whitespace, even a short one.
		$gateway = $settings->sanitizeAi( array( 'openai_base_url' => 'https://gateway.test/v1', 'openai_api_key' => 'gw-short' ) );
		$this->assertSame( array(), $gateway['errors'] );
		$this->assertSame( 'gw-short', $gateway['settings']['openai_api_key'] );

		$gatewaySpaces = $settings->sanitizeAi( array( 'openai_base_url' => 'https://gateway.test/v1', 'openai_api_key' => 'has space' ) );
		$this->assertCount( 1, $gatewaySpaces['errors'] );

		// Stored custom base URL applies when the form does not send one.
		$stored = $this->settings( array( 'openai_base_url' => 'https://gateway.test/v1', 'openai_base_url_explicit' => true ) );
		$kept   = $stored->sanitizeAi( array( 'openai_api_key' => 'gw-short' ) );
		$this->assertSame( array(), $kept['errors'] );
	}

	public function testSanitizeAiHandlesOpenAiFieldsAndConsent(): void {
		$settings = $this->settings( array( 'openai_api_key' => 'sk-openai' ) );

		$out = $settings->sanitizeAi(
			array(
				'openai_base_url'         => 'https://gateway.test/v1/',
				'openai_daily_char_limit' => '2000',
				'cloud_consent'           => '1',
				'provider'                => 'bogus',
			)
		)['settings'];

		$this->assertSame( 'sk-openai', $out['openai_api_key'] );
		$this->assertSame( 'https://gateway.test/v1', $out['openai_base_url'] );
		$this->assertTrue( $out['openai_base_url_explicit'] );
		$this->assertSame( 2000, $out['openai_daily_char_limit'] );
		$this->assertGreaterThan( 0, $out['cloud_consent_at'] );
		$this->assertSame( 'openai', $out['provider'] );
	}

	public function testProviderAcceptsDeepSeek(): void {
		$this->assertSame( 'deepseek', Settings::sanitizeProvider( 'DeepSeek', 'openai' ) );
		$this->assertSame( 'openai', Settings::sanitizeProvider( 'nope', 'openai' ) );
	}
}
