<?php
/**
 * Tests of the "AI translation" admin page: posted fields, key status line, model legend, markup.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Admin;

use LingoCanvas\Admin\AiSettingsPage;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\Env;
use LingoCanvas\Translation\ProviderFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( AiSettingsPage::class )]
final class AiSettingsPageTest extends TestCase {

	/**
	 * Original $_POST (tests replace it).
	 *
	 * @var array<string, mixed>
	 */
	private array $originalPost = array();

	protected function setUp(): void {
		$this->originalPost = $_POST;
		Env::reset();
		lingocanvas_test_options( array( Settings::optionName() => Settings::defaults() ) );
	}

	protected function tearDown(): void {
		$_POST = $this->originalPost;
		Env::reset();
		lingocanvas_test_options( array() );
	}

	/**
	 * @param array<string, string> $constants Constants of wp-config.php.
	 * @param array<string, mixed>  $overrides Settings on top of the defaults.
	 * @param array{content?: ?string, parent?: ?string}|null $envPaths Env file paths.
	 */
	private function page( array $constants = array(), array $overrides = array(), ?array $envPaths = null ): AiSettingsPage {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), $overrides ) ) );

		$settings = new Settings();

		return new AiSettingsPage(
			$settings,
			new ProviderFactory( $settings, static fn( string $name ): ?string => $constants[ $name ] ?? null, $envPaths )
		);
	}

	// --- Posted fields ----------------------------------------------------------

	public function testOnlyAiFieldsArePassedOn(): void {
		$_POST = array(
			'action'                   => 'lingocanvas_save_ai_settings',
			'_wpnonce'                 => 'abc',
			'evil'                     => 'x',
			'default_locale'           => 'ru',
			'languages'                => array( array( 'locale' => 'ru' ) ),
			'cloud_token'              => 'must-not-pass',
			'provider'                 => 'deepseek',
			'deepseek_api_key'         => 'sk-ds-123',
			'deepseek_api_key_clear'   => '1',
			'deepseek_model'           => ' deepseek-<b>chat</b> ',
			'openai_api_key'           => 'sk-oa-123',
			'openai_api_key_clear'     => '',
			'openai_model'             => 'gpt-4.1-mini',
			'openai_base_url'          => ' https://proxy.example.com/v1/ ',
			'openai_daily_char_limit'  => '5000',
			'cloud_consent'            => '1',
		);

		$input = $this->page()->postedInput();

		$this->assertEqualsCanonicalizing(
			array(
				'provider',
				'deepseek_api_key',
				'deepseek_api_key_clear',
				'deepseek_model',
				'openai_api_key',
				'openai_api_key_clear',
				'openai_model',
				'openai_base_url',
				'openai_daily_char_limit',
				'cloud_consent',
			),
			array_keys( $input )
		);
		$this->assertSame( 'deepseek-chat', $input['deepseek_model'] );
		$this->assertSame( 'https://proxy.example.com/v1/', $input['openai_base_url'] );
	}

	public function testArraysInScalarFieldsAreIgnored(): void {
		$_POST = array(
			'provider'         => array( 'deepseek' ),
			'deepseek_api_key' => array( 'k' ),
			'openai_base_url'  => array( 'https://x.example' ),
		);

		$this->assertSame( array(), $this->page()->postedInput() );
	}

	public function testPostedInputFeedsSanitizeAiAndKeepsLanguages(): void {
		$_POST = array(
			'provider'                => 'deepseek',
			'deepseek_api_key'        => 'sk-ds-1234567890abcdef',
			'deepseek_model'          => 'deepseek-flash',
			'openai_daily_char_limit' => '5000',
		);

		$page     = $this->page();
		$settings = new Settings();
		$result   = $settings->sanitizeAi( $page->postedInput() );

		$this->assertSame( 'deepseek', $result['settings']['provider'] );
		$this->assertSame( 'sk-ds-1234567890abcdef', $result['settings']['deepseek_api_key'] );
		$this->assertSame( 5000, $result['settings']['openai_daily_char_limit'] );
		$this->assertSame( $settings->raw()['languages'], $result['settings']['languages'] );
	}

	// --- Model field --------------------------------------------------------------

	/**
	 * Loads an env file with the given contents.
	 *
	 * @param string $contents File contents.
	 */
	private function loadEnv( string $contents ): void {
		$dir = sys_get_temp_dir() . '/mlp-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/.env', $contents );
		Env::load( $dir . '/.env' );
		unlink( $dir . '/.env' );
		rmdir( $dir );
	}

	public function testModelFieldShowsOnlyTheStoredValueAndDescribesTheDefault(): void {
		$state = $this->page()->modelFieldState( Settings::PROVIDER_DEEPSEEK );

		$this->assertSame( '', $state['stored'] );
		$this->assertSame( Settings::DEFAULT_DEEPSEEK_MODEL, $state['default'] );
		$this->assertSame( 'Default: ' . Settings::DEFAULT_DEEPSEEK_MODEL . ' (from built-in default)', $state['label'] );

		$saved = $this->page( array(), array( 'deepseek_model' => 'deepseek-reasoner' ) )->modelFieldState( Settings::PROVIDER_DEEPSEEK );

		$this->assertSame( 'deepseek-reasoner', $saved['stored'] );
		$this->assertSame( Settings::DEFAULT_DEEPSEEK_MODEL, $saved['default'] );
	}

	public function testEnvironmentModelIsTheDefaultNotTheStoredValue(): void {
		$this->loadEnv( "DEEPSEEK_MODEL=env-model\nOPENROUTER_MODEL=env/router\nOPENAI_MODEL=env-gpt\n" );

		$page = $this->page();

		foreach ( array(
			Settings::PROVIDER_DEEPSEEK   => 'env-model',
			Settings::PROVIDER_OPENROUTER => 'env/router',
			Settings::PROVIDER_OPENAI     => 'env-gpt',
		) as $provider => $model ) {
			$state = $page->modelFieldState( $provider );

			$this->assertSame( '', $state['stored'], $provider );
			$this->assertSame( $model, $state['default'], $provider );
			$this->assertSame( 'Default: ' . $model . ' (from environment)', $state['label'], $provider );
		}
	}

	public function testOpenAiHasNoDefaultOptionWithoutEnvironmentModel(): void {
		$state = $this->page()->modelFieldState( Settings::PROVIDER_OPENAI );

		$this->assertSame( '', $state['default'] );
		$this->assertSame( '', $state['label'] );
	}

	public function testSavingAnEmptyModelKeepsTheEnvironmentModelEffective(): void {
		$this->loadEnv( "DEEPSEEK_MODEL=env-model\nOPENROUTER_MODEL=env/router\n" );

		$_POST = array(
			'provider'         => 'deepseek',
			'deepseek_model'   => '',
			'openrouter_model' => '',
			'openai_model'     => '',
		);

		$page     = $this->page( array(), array( 'deepseek_model' => 'old-model' ) );
		$settings = new Settings();
		$result   = $settings->sanitizeAi( $page->postedInput() );

		// An empty field is stored as empty: the owner went back to the default.
		$this->assertSame( '', $result['settings']['deepseek_model'] );
		$this->assertSame( '', $result['settings']['openrouter_model'] );

		lingocanvas_test_options( array( Settings::optionName() => $result['settings'] ) );
		$factory = new ProviderFactory( new Settings(), static fn( string $name ): ?string => null, array() );

		$this->assertSame( 'env-model', $factory->modelFor( Settings::PROVIDER_DEEPSEEK ) );
		$this->assertSame( 'env/router', $factory->modelFor( Settings::PROVIDER_OPENROUTER ) );
	}

	public function testRenderedModelInputIsNotPrefilledWithTheDefault(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/AiSettingsPage.php' );

		$this->assertStringContainsString( "value=\"<?php echo esc_attr( \$state['stored'] ); ?>\"", $source );
		$this->assertStringContainsString( 'data-default-label=', $source );
	}

	// --- Key status -------------------------------------------------------------

	public function testConstantStatusNamesConstantWithoutKey(): void {
		$html = $this->page( array( ProviderFactory::CONST_API_KEY => 'sk-secret-value' ) )->keyStatusHtml();

		$this->assertStringContainsString( 'wp-config.php', $html );
		$this->assertStringContainsString( ProviderFactory::CONST_API_KEY, $html );
		$this->assertStringNotContainsString( 'sk-secret-value', $html );
	}

	public function testDeepSeekConstantStatusNamesDeepSeekConstant(): void {
		$html = $this->page( array( ProviderFactory::CONST_DEEPSEEK_API_KEY => 'sk-ds-secret' ) )->keyStatusHtml( Settings::PROVIDER_DEEPSEEK );

		$this->assertStringContainsString( ProviderFactory::CONST_DEEPSEEK_API_KEY, $html );
		$this->assertStringNotContainsString( 'sk-ds-secret', $html );
		$this->assertStringNotContainsString( ProviderFactory::CONST_API_KEY, $html );
	}

	public function testDatabaseStatusShowsOnlyLastFourCharacters(): void {
		$html = $this->page( array(), array( 'openai_api_key' => 'sk-secret-abcd' ) )->keyStatusHtml();

		$this->assertStringContainsString( 'survives plugin updates', $html );
		$this->assertStringContainsString( 'abcd', $html );
		$this->assertStringNotContainsString( 'sk-secret', $html );
	}

	public function testDeepSeekDatabaseStatusShowsItsOwnKeyTail(): void {
		$page = $this->page( array(), array( 'openai_api_key' => 'sk-openai-1111', 'deepseek_api_key' => 'sk-deepseek-9876' ) );

		$deepseek = $page->keyStatusHtml( Settings::PROVIDER_DEEPSEEK );
		$openai   = $page->keyStatusHtml( Settings::PROVIDER_OPENAI );

		$this->assertStringContainsString( '9876', $deepseek );
		$this->assertStringNotContainsString( '1111', $deepseek );
		$this->assertStringNotContainsString( 'sk-deepseek', $deepseek );
		$this->assertStringContainsString( '1111', $openai );
		$this->assertStringNotContainsString( '9876', $openai );
	}

	public function testDeepSeekWithoutKeyReportsNoKeyWhileOpenAiHasOne(): void {
		$page = $this->page( array(), array( 'openai_api_key' => 'sk-openai-1111' ) );

		$this->assertStringContainsString( 'No key saved', $page->keyStatusHtml( Settings::PROVIDER_DEEPSEEK ) );
	}

	public function testClearCheckboxStaysVisibleWhenConstantOverridesSavedKey(): void {
		// render() pulls dozens of WP functions, so the markup is checked in the source:
		// the clear checkbox must not depend on the constant.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/AiSettingsPage.php' );

		$this->assertSame( 1, preg_match( '/if \( \'\' !== \$saved \) : \?>\s*<label>\s*<input type="checkbox" name="<\?php echo esc_attr\( \$name \. \'_clear\' \)/', $source ) );
	}

	public function testClearCheckboxWipesDbKeyEvenUnderConstant(): void {
		lingocanvas_test_options( array( Settings::optionName() => array_merge( Settings::defaults(), array( 'deepseek_api_key' => 'sk-old-db-key' ) ) ) );

		$result = ( new Settings() )->sanitizeAi(
			array(
				'deepseek_api_key'       => '',
				'deepseek_api_key_clear' => '1',
			)
		);

		$this->assertSame( '', $result['settings']['deepseek_api_key'] );
	}

	public function testPluginEnvShowsWarningNotice(): void {
		$dir = sys_get_temp_dir() . '/mlp-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/.env', "OPENAI_API_KEY=sk-plugin-secret\n" );
		Env::load( $dir . '/.env' );

		$html = $this->page()->keyStatusHtml();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'will be deleted when the plugin is replaced', $html );
		$this->assertStringNotContainsString( 'sk-plugin-secret', $html );

		unlink( $dir . '/.env' );
		rmdir( $dir );
	}

	public function testContentEnvAndNoneStatuses(): void {
		$dir = sys_get_temp_dir() . '/mlp-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/lingocanvas.env.php', "<?php exit; ?>\nOPENAI_API_KEY=sk-content\n" );
		Env::loadGuarded( $dir . '/lingocanvas.env.php' );

		$html = $this->page( array(), array(), array( 'content' => $dir . '/lingocanvas.env.php' ) )->keyStatusHtml();

		$this->assertStringContainsString( 'wp-content/lingocanvas.env.php', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );

		unlink( $dir . '/lingocanvas.env.php' );
		rmdir( $dir );
		Env::reset();

		$this->assertStringContainsString( 'No key saved', $this->page()->keyStatusHtml() );
	}

	public function testUnguardedContentFileShowsWarning(): void {
		$dir = sys_get_temp_dir() . '/mlp-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/lingocanvas.env.php', "OPENAI_API_KEY=sk-leak\n" );
		Env::loadGuarded( $dir . '/lingocanvas.env.php' );

		$html = $this->page()->keyStatusHtml();

		$this->assertStringContainsString( 'no protective first line', $html );
		$this->assertStringContainsString( 'No key saved', $html );
		$this->assertStringNotContainsString( 'sk-leak', $html );

		unlink( $dir . '/lingocanvas.env.php' );
		rmdir( $dir );
	}

	// --- Problems and notices ---------------------------------------------------

	public function testSetupProblemsNameMissingKeyOfSelectedProvider(): void {
		$problems = $this->page( array(), array( 'provider' => 'deepseek' ) )->setupProblems();

		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'DeepSeek key', $problems[0] );
	}

	public function testSetupProblemsListMissingKeyAndModelForOpenAi(): void {
		$problems = $this->page( array(), array( 'provider' => 'openai', 'openai_model' => '' ) )->setupProblems();

		$this->assertCount( 2, $problems );
		$this->assertStringContainsString( 'OpenAI key', $problems[0] );
		$this->assertStringContainsString( 'OpenAI model', $problems[1] );
	}

	public function testNoProblemsWhenConfiguredOrCloudSelected(): void {
		$this->assertSame( array(), $this->page( array(), array( 'provider' => 'deepseek', 'deepseek_api_key' => 'sk-ds-1234' ) )->setupProblems() );
		$this->assertSame( array(), $this->page( array(), array( 'provider' => 'cloud' ) )->setupProblems() );
	}

	public function testConstantKeyStatusIsABlueInfoNotice(): void {
		$html = $this->page( array( ProviderFactory::CONST_API_KEY => 'sk-secret-value' ) )->keyStatusHtml();

		$this->assertStringContainsString( 'notice notice-info inline', $html );
	}

	// --- Model legend and markup ------------------------------------------------

	public function testModelLegendLinksToTheProviderPriceList(): void {
		$page = $this->page();

		$deepseek = $page->modelLegendHtml( Settings::PROVIDER_DEEPSEEK );
		$openai   = $page->modelLegendHtml( Settings::PROVIDER_OPENAI );

		$this->assertStringContainsString( 'href="https://api-docs.deepseek.com/quick_start/pricing"', $deepseek );
		$this->assertStringContainsString( 'href="https://openai.com/api/pricing/"', $openai );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $deepseek );
		$this->assertStringContainsString( 'mlp-pill--1">$</span> cheap', $openai );
		$this->assertStringContainsString( 'mlp-pill--3">$$$</span> expensive', $openai );
	}

	public function testPageMarkupHasProviderBlocksAndOneFormPerAction(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/AiSettingsPage.php' );

		$this->assertStringContainsString( 'data-provider-block="deepseek"', $source );
		$this->assertStringContainsString( 'data-provider-block="openai"', $source );
		$this->assertStringContainsString( "ACTION_SAVE = 'lingocanvas_save_ai_settings'", $source );
		$this->assertStringContainsString( 'check_admin_referer( self::ACTION_SAVE )', $source );
		$this->assertStringContainsString( "MENU_SLUG   = 'lingocanvas-ai'", $source );
	}

	public function testLanguagesPageNoLongerCarriesAiFields(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/SettingsPage.php' );

		foreach ( array( 'openai_api_key', 'openai_model', 'deepseek_api_key', 'openai_base_url', 'openai_daily_char_limit', "'provider'", 'cloud_consent' ) as $field ) {
			$this->assertStringNotContainsString( $field, $source, $field );
		}
	}
}
