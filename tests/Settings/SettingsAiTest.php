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

		$replaced = $settings->sanitizeAi( array( 'deepseek_api_key' => ' sk-new ' ) );
		$this->assertSame( 'sk-new', $replaced['settings']['deepseek_api_key'] );

		$cleared = $settings->sanitizeAi( array( 'deepseek_api_key' => '', 'deepseek_api_key_clear' => '1' ) );
		$this->assertSame( '', $cleared['settings']['deepseek_api_key'] );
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
