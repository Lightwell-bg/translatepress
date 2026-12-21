<?php
/**
 * Admin page "AI translation": provider choice, API keys, models, daily limit, Cloud.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Admin;

use LingoCanvas\Rest\AiModelsController;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\Assets;
use LingoCanvas\Support\Env;
use LingoCanvas\Support\Hookable;
use LingoCanvas\Translation\ModelCatalog;
use LingoCanvas\Translation\ProviderFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Separate settings screen for everything about AI translation.
 *
 * It has its own form and its own admin-post action: saving it never touches
 * the language table, and saving the language table never touches the keys
 * (Settings::sanitize() keeps AI fields that are absent from its input).
 */
final class AiSettingsPage implements Hookable {

	public const MENU_SLUG   = 'lingocanvas-ai';
	public const ACTION_SAVE = 'lingocanvas_save_ai_settings';

	/** Transient prefix with validation errors (per user). */
	private const ERRORS_PREFIX = 'lingocanvas_ai_errors_';

	/**
	 * Form fields read as one sanitized line (see postedInput()).
	 */
	private const TEXT_FIELDS = array(
		'provider',
		'openai_api_key',
		'openai_api_key_clear',
		'openai_model',
		'openai_daily_char_limit',
		'deepseek_api_key',
		'deepseek_api_key_clear',
		'deepseek_model',
		'openrouter_api_key',
		'openrouter_api_key_clear',
		'openrouter_model',
		'cloud_consent',
	);

	/**
	 * @param Settings          $settings  Plugin settings.
	 * @param ProviderFactory   $providers Where keys and models come from.
	 * @param CloudSection|null $cloud     LingoCanvas Cloud block (null in tests).
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ProviderFactory $providers,
		private readonly ?CloudSection $cloud = null
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( $this, 'handleSave' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the submenu item right after "Languages" (same priority, registered right after it).
	 */
	public function addMenu(): void {
		add_submenu_page(
			SettingsPage::MENU_SLUG,
			__( 'AI translation', 'lingocanvas' ),
			__( 'AI translation', 'lingocanvas' ),
			SettingsPage::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Loads the styles and the script of the page.
	 *
	 * @param mixed $hook Current screen id.
	 */
	public function enqueue( $hook ): void {
		if ( ! is_string( $hook ) || ! str_contains( $hook, self::MENU_SLUG ) ) {
			return;
		}

		$ui = Assets::enqueueAdminUi();

		wp_enqueue_style(
			'lingocanvas-settings',
			Assets::url( 'assets/settings.css' ),
			array(),
			Assets::version( 'assets/settings.css' )
		);
		wp_enqueue_style(
			'lingocanvas-ai-settings',
			Assets::url( 'assets/ai-settings.css' ),
			array( 'lingocanvas-settings', $ui, 'dashicons' ),
			Assets::version( 'assets/ai-settings.css' )
		);
		wp_enqueue_script(
			'lingocanvas-ai-settings',
			Assets::url( 'assets/ai-settings.js' ),
			array(),
			Assets::version( 'assets/ai-settings.js' ),
			true
		);
		wp_localize_script(
			'lingocanvas-ai-settings',
			'lingocanvasAiSettings',
			array(
				'modelsUrl' => esc_url_raw( rest_url( AiModelsController::NAMESPACE . '/ai/models' ) ),
				'keyUrl'    => esc_url_raw( rest_url( AiModelsController::NAMESPACE . '/ai/key' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'i18n'      => array(
					'showKey'     => __( 'Show key', 'lingocanvas' ),
					'hideKey'     => __( 'Hide key', 'lingocanvas' ),
					'keyError'    => __( 'Could not load the saved key', 'lingocanvas' ),
					'copyKey'     => __( 'Copy', 'lingocanvas' ),
					'copied'      => __( 'Copied', 'lingocanvas' ),
					'pillRecommended' => __( 'Recommended', 'lingocanvas' ),
					'saved'       => __( '(saved)', 'lingocanvas' ),
					'custom'      => __( 'Other model…', 'lingocanvas' ),
					'refresh'     => __( 'Refresh list', 'lingocanvas' ),
					'loading'     => __( 'Loading list…', 'lingocanvas' ),
					'error'       => __( 'Could not load the model list', 'lingocanvas' ),
					'recommended' => __( '★ recommended', 'lingocanvas' ),
					'builtin'     => __( 'Showing built-in list', 'lingocanvas' ),
					'perMillion'  => __( 'per 1M tokens', 'lingocanvas' ),
					'filter'      => __( 'Filter models…', 'lingocanvas' ),
				),
			)
		);
	}

	/**
	 * Collects from $_POST only the fields that Settings::sanitizeAi() reads.
	 * Foreign keys are dropped; every value is sanitized on the line that reads it.
	 *
	 * Call only after the capability and nonce checks (handleSave()).
	 *
	 * @return array<string, mixed>
	 */
	public function postedInput(): array {
		$input = array();

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is verified in handleSave() before this call; values are sanitized on the reading line.
		foreach ( self::TEXT_FIELDS as $field ) {
			if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
				$input[ $field ] = sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) );
			}
		}

		if ( isset( $_POST['openai_base_url'] ) && is_scalar( $_POST['openai_base_url'] ) ) {
			$input['openai_base_url'] = esc_url_raw( trim( wp_unslash( (string) $_POST['openai_base_url'] ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return $input;
	}

	/**
	 * Accepts the form.
	 */
	public function handleSave(): void {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'lingocanvas' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_SAVE );

		$result = $this->settings->sanitizeAi( $this->postedInput() );

		$this->settings->save( $result['settings'] );

		$query = array( 'page' => self::MENU_SLUG );

		if ( array() === $result['errors'] ) {
			$query['lingocanvas-updated'] = '1';
		} else {
			set_transient( self::ERRORS_PREFIX . get_current_user_id(), $result['errors'], MINUTE_IN_SECONDS );
			$query['lingocanvas-errors'] = '1';
		}

		wp_safe_redirect( add_query_arg( $query, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			return;
		}

		?>
		<div class="wrap lingocanvas-ui lingocanvas-ai mlp-accent-<?php echo esc_attr( Settings::sanitizeProvider( $this->settings->provider(), Settings::PROVIDER_OPENAI ) ); ?>">
			<h1><?php esc_html_e( 'AI translation', 'lingocanvas' ); ?></h1>

			<?php $this->renderNotices(); ?>
			<?php echo wp_kses( $this->statusBannerHtml(), AllowedHtml::statusBanner() ); ?>

			<p class="description">
				<?php esc_html_e( 'AI translation runs only when you click "Translate with AI" in the editor or on the string translation screen. Choose who translates and enter the access data.', 'lingocanvas' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>">
				<?php wp_nonce_field( self::ACTION_SAVE ); ?>

				<?php if ( null !== $this->cloud ) : ?>
				<div class="mlp-panel mlp-panel--neutral">
					<h2 class="mlp-panel__title"><?php esc_html_e( 'AI translation provider', 'lingocanvas' ); ?></h2>
					<?php echo wp_kses( $this->cloud->providerHtml(), AllowedHtml::cloudSection() ); ?>
				</div>
				<?php endif; ?>

				<div class="mlp-panel mlp-panel--deepseek" data-provider-block="deepseek">
					<h2 class="mlp-panel__title">DeepSeek</h2>
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mlp-deepseek-key"><?php esc_html_e( 'DeepSeek key', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderKeyField( Settings::PROVIDER_DEEPSEEK ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mlp-deepseek-model"><?php esc_html_e( 'DeepSeek model', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderModelField( Settings::PROVIDER_DEEPSEEK ); ?>
						</td>
					</tr>
					</table>
					</div>

					<div class="mlp-panel mlp-panel--openai" data-provider-block="openai">
					<h2 class="mlp-panel__title">OpenAI</h2>
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mlp-openai-key"><?php esc_html_e( 'OpenAI key', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderKeyField( Settings::PROVIDER_OPENAI ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mlp-openai-model"><?php esc_html_e( 'OpenAI model', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderModelField( Settings::PROVIDER_OPENAI ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mlp-openai-base"><?php esc_html_e( 'API address', 'lingocanvas' ); ?></label></th>
						<td>
							<input type="text" name="openai_base_url" id="mlp-openai-base" class="regular-text"
								<?php wp_readonly( $this->providers->isOverriddenByConstant( ProviderFactory::CONST_BASE_URL ) ); ?>
								value="<?php echo esc_attr( $this->settings->openAiBaseUrlExplicit() ); ?>"
								placeholder="<?php echo esc_attr( Settings::DEFAULT_OPENAI_BASE_URL ); ?>">
							<?php if ( $this->providers->isOverriddenByConstant( ProviderFactory::CONST_BASE_URL ) ) : ?>
								<div class="notice notice-info inline"><p><?php echo esc_html( $this->overriddenNote( ProviderFactory::CONST_BASE_URL ) ); ?></p></div>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Change only for your own proxy or a compatible gateway instead of api.openai.com.', 'lingocanvas' ); ?></p>
						</td>
					</tr>
					</table>
					</div>

					<div class="mlp-panel mlp-panel--openrouter" data-provider-block="openrouter">
					<h2 class="mlp-panel__title">OpenRouter</h2>
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mlp-openrouter-key"><?php esc_html_e( 'OpenRouter key', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderKeyField( Settings::PROVIDER_OPENROUTER ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mlp-openrouter-model"><?php esc_html_e( 'OpenRouter model', 'lingocanvas' ); ?></label></th>
						<td>
							<?php $this->renderModelField( Settings::PROVIDER_OPENROUTER ); ?>
						</td>
					</tr>
					</table>
					</div>

					<div class="mlp-panel mlp-panel--neutral" data-provider-block="openai deepseek openrouter">
					<h2 class="mlp-panel__title"><?php esc_html_e( 'Limit', 'lingocanvas' ); ?></h2>
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mlp-ai-limit"><?php esc_html_e( 'Daily character limit', 'lingocanvas' ); ?></label></th>
						<td>
							<input type="number" name="openai_daily_char_limit" id="mlp-ai-limit"
								min="0" max="10000000" step="1000"
								value="<?php echo esc_attr( (string) $this->settings->openAiDailyCharLimit() ); ?>">
							<p class="description"><?php esc_html_e( 'How many characters in total can be sent to the AI provider per day by clicking "Translate with AI". A safeguard against accidental spending, not automation — the plugin never translates anything on its own.', 'lingocanvas' ); ?></p>
						</td>
					</tr>
					</table>
					</div>

					<?php if ( null !== $this->cloud ) : ?>
					<div class="mlp-panel mlp-panel--cloud">
						<h2 class="mlp-panel__title"><?php esc_html_e( 'LingoCanvas Cloud', 'lingocanvas' ); ?></h2>
						<?php echo wp_kses( $this->cloud->cloudHtml(), AllowedHtml::cloudSection() ); ?>
					</div>
					<?php endif; ?>

				<?php submit_button( __( 'Save', 'lingocanvas' ) ); ?>
			</form>
			<?php
			if ( null !== $this->cloud ) {
				echo wp_kses( $this->cloud->formsHtml(), AllowedHtml::cloudSection() );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Status card under the notices: green when AI translation is ready, red with the reason otherwise.
	 * All output is escaped.
	 */
	public function statusBannerHtml(): string {
		$missing = $this->providers->missing();

		if ( array() !== $missing ) {
			return '<div class="mlp-banner mlp-banner--bad" role="status"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span>'
				. esc_html( ProviderFactory::unavailableMessage( $missing ) ) . '</span></div>';
		}

		if ( Settings::PROVIDER_CLOUD === $this->settings->provider() ) {
			$what = 'LingoCanvas Cloud';
		} else {
			$names = array(
				Settings::PROVIDER_DEEPSEEK   => 'DeepSeek',
				Settings::PROVIDER_OPENROUTER => 'OpenRouter',
			);
			$what  = ( $names[ $this->providers->activeOwnKeyProvider() ] ?? 'OpenAI' ) . ' · ' . $this->providers->model();
		}

		return '<div class="mlp-banner mlp-banner--ok" role="status"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span>'
			. esc_html(
				sprintf(
					/* translators: %s: provider and model, e.g. "DeepSeek · deepseek-flash" */
					__( 'Ready to translate: %s', 'lingocanvas' ),
					$what
				)
			) . '</span></div>';
	}

	/**
	 * Key field of one provider: status line, password input, clear checkbox, help link.
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI or Settings::PROVIDER_DEEPSEEK.
	 */
	private function renderKeyField( string $provider ): void {
		$deepseek = Settings::PROVIDER_DEEPSEEK === $provider;
		$name     = $provider . '_api_key';
		$saved    = $this->providers->storedKeyFor( $provider );

		?>
		<div class="mlp-key-row">
		<div class="mlp-key-group">
		<?php /* A text input masked by CSS: Chrome offers saved passwords only for type=password. */ ?>
		<input type="text" name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( 'mlp-' . $provider . '-key' ); ?>"
			class="regular-text mlp-secret" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"
			data-1p-ignore="true" data-lpignore="true" data-form-type="other"
			<?php wp_readonly( $this->providers->isKeyOverriddenByConstant( $provider ) ); ?>
			placeholder="<?php echo esc_attr( '' !== $saved ? __( '••••••••  (leave empty to keep unchanged)', 'lingocanvas' ) : 'sk-...' ); ?>">
		<?php /* The saved key is never printed here: the button asks the REST route on click. */ ?>
		<button type="button" class="button mlp-key-toggle" data-target="<?php echo esc_attr( 'mlp-' . $provider . '-key' ); ?>" data-provider="<?php echo esc_attr( $provider ); ?>" aria-pressed="false">
			<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
			<span class="screen-reader-text"><?php esc_html_e( 'Show key', 'lingocanvas' ); ?></span>
		</button>
		</div>
		<span class="mlp-key-note description" role="status" aria-live="polite"></span>
		<?php if ( '' !== $saved ) : ?>
			<label>
				<input type="checkbox" name="<?php echo esc_attr( $name . '_clear' ); ?>" value="1">
				<?php esc_html_e( 'Delete the saved key', 'lingocanvas' ); ?>
			</label>
		<?php endif; ?>
		</div>
		<?php echo wp_kses( $this->keyStatusHtml( $provider ), AllowedHtml::keyStatus() ); ?>
		<p class="description">
			<?php
			if ( $deepseek ) {
				$link = '<a href="https://platform.deepseek.com/api_keys" target="_blank" rel="noopener noreferrer">platform.deepseek.com/api_keys</a>';
			} elseif ( Settings::PROVIDER_OPENROUTER === $provider ) {
				$link = '<a href="https://openrouter.ai/keys" target="_blank" rel="noopener noreferrer">openrouter.ai/keys</a>';
			} else {
				$link = '<a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">platform.openai.com/api-keys</a>';
			}

			echo wp_kses(
				sprintf(
					/* translators: %s: link to the page where the key is created */
					__( 'Stored in the site database, not in files. Get a key: %s.', 'lingocanvas' ),
					$link
				),
				AllowedHtml::externalLink()
			);
			?>
		</p>
		<?php if ( $deepseek ) : ?>
			<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the DeepSeek balance top-up page */
						__( 'DeepSeek works from Russia. Top up the balance before the first translation: %s.', 'lingocanvas' ),
						'<a href="https://platform.deepseek.com/top_up" target="_blank" rel="noopener noreferrer">platform.deepseek.com/top_up</a>'
					),
					AllowedHtml::externalLink()
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Model field of one provider. The input is the value that is submitted; ai-settings.js
	 * wraps it in a dropdown with price and quality hints (without JS the plain input works).
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI or Settings::PROVIDER_DEEPSEEK.
	 */
	private function renderModelField( string $provider ): void {
		$openai = Settings::PROVIDER_OPENAI === $provider;
		$const  = $this->modelConstantFor( $provider );
		$locked = $this->providers->isOverriddenByConstant( $const );
		$state  = $this->modelFieldState( $provider );

		/*
		 * The input holds only the model the owner saved. The effective model (environment or
		 * built-in default) is a placeholder and the first dropdown option "Default: ...":
		 * saving the form must never copy it into the database, or it would silently override
		 * the environment value.
		 */
		?>
		<div class="mlp-model-field" data-provider="<?php echo esc_attr( $provider ); ?>" data-locked="<?php echo esc_attr( $locked ? '1' : '0' ); ?>" data-default-label="<?php echo esc_attr( $state['label'] ); ?>">
			<input type="text" name="<?php echo esc_attr( $provider . '_model' ); ?>"
				id="<?php echo esc_attr( 'mlp-' . $provider . '-model' ); ?>" class="regular-text"
				<?php wp_readonly( $locked ); ?>
				value="<?php echo esc_attr( $state['stored'] ); ?>"
				placeholder="<?php echo esc_attr( '' !== $state['default'] ? $state['default'] : 'gpt-4.1-mini' ); ?>">
		</div>
		<?php

		if ( $locked ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $this->overriddenNote( $const ) ) . '</p></div>';
		} elseif ( $openai && '' === trim( $this->providers->modelFor( Settings::PROVIDER_OPENAI ) ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The field is empty — without it the "Translate with AI" button will not appear, even if a key is saved.', 'lingocanvas' ) . '</p></div>';
		}

		echo wp_kses( $this->modelLegendHtml( $provider ), AllowedHtml::modelLegend() );
		?>
		<p class="description"><?php esc_html_e( 'Choose a model from the list returned by the API, or enter the identifier manually ("Other model…").', 'lingocanvas' ); ?></p>
		<?php
	}

	/**
	 * wp-config.php constant that fixes the model of a provider.
	 *
	 * @param string $provider Provider id.
	 */
	private function modelConstantFor( string $provider ): string {
		if ( Settings::PROVIDER_DEEPSEEK === $provider ) {
			return ProviderFactory::CONST_DEEPSEEK_MODEL;
		}

		return Settings::PROVIDER_OPENROUTER === $provider ? ProviderFactory::CONST_OPENROUTER_MODEL : ProviderFactory::CONST_MODEL;
	}

	/**
	 * What the model field shows for a provider.
	 *
	 * `stored` is only what is saved in the database (empty when nothing is saved).
	 * `default` is the model used when the field is empty: the environment value, else
	 * the built-in default of the provider (OpenAI has none). `label` is the text of the
	 * "use the default" dropdown option, empty when there is no default.
	 *
	 * @param string $provider Provider id.
	 * @return array{stored: string, default: string, label: string}
	 */
	public function modelFieldState( string $provider ): array {
		if ( Settings::PROVIDER_DEEPSEEK === $provider ) {
			$stored  = $this->settings->deepSeekModel();
			$envName = 'DEEPSEEK_MODEL';
			$builtin = Settings::DEFAULT_DEEPSEEK_MODEL;
		} elseif ( Settings::PROVIDER_OPENROUTER === $provider ) {
			$stored  = $this->settings->openRouterModel();
			$envName = 'OPENROUTER_MODEL';
			$builtin = Settings::DEFAULT_OPENROUTER_MODEL;
		} else {
			$stored  = $this->settings->openAiModel();
			$envName = 'OPENAI_MODEL';
			$builtin = '';
		}

		$fromEnv = trim( Env::get( $envName ) );

		if ( '' !== $fromEnv ) {
			$default = $fromEnv;
			$source  = __( 'environment', 'lingocanvas' );
		} else {
			$default = $builtin;
			$source  = __( 'built-in default', 'lingocanvas' );
		}

		return array(
			'stored'  => trim( $stored ),
			'default' => $default,
			'label'   => '' !== $default
				? sprintf(
					/* translators: 1: model id, 2: where it comes from (environment or built-in default) */
					__( 'Default: %1$s (from %2$s)', 'lingocanvas' ),
					$default,
					$source
				)
				: '',
		);
	}

	/**
	 * Static legend under the model field: what the price signs mean and where the current prices are.
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI or Settings::PROVIDER_DEEPSEEK.
	 */
	public function modelLegendHtml( string $provider ): string {
		$url = ModelCatalog::pricingUrl( $provider );

		return '<p class="description mlp-model-legend">'
			. '<span class="mlp-pill mlp-pill--1">$</span> ' . esc_html__( 'cheap', 'lingocanvas' ) . ' · '
			. '<span class="mlp-pill mlp-pill--2">$$</span> ' . esc_html__( 'medium', 'lingocanvas' ) . ' · '
			. '<span class="mlp-pill mlp-pill--3">$$$</span> ' . esc_html__( 'expensive', 'lingocanvas' ) . '. '
			. esc_html__( 'Current prices:', 'lingocanvas' )
			. ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html( (string) preg_replace( '#^https?://#', '', $url ) )
			. '</a></p>';
	}

	/**
	 * Text "the field is set by a constant" for the model and the API address.
	 *
	 * @param string $constName One of ProviderFactory::CONST_*.
	 */
	private function overriddenNote( string $constName ): string {
		return sprintf(
			/* translators: %s: constant name */
			__( 'The value is set in wp-config.php (%s); the field above is not used.', 'lingocanvas' ),
			$constName
		);
	}

	/**
	 * HTML of the key status line of a provider. All output is escaped.
	 *
	 * Only the last 4 characters of a key stored in the database are shown, to
	 * confirm "this is the key I entered"; for the other sources the key is not
	 * shown at all.
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI (default) or Settings::PROVIDER_DEEPSEEK.
	 */
	public function keyStatusHtml( string $provider = Settings::PROVIDER_OPENAI ): string {
		$plain = static fn( string $text ): string => sprintf( '<p class="description">%s</p>', esc_html( $text ) );
		$info  = static fn( string $text ): string => sprintf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html( $text ) );

		switch ( $this->providers->apiKeySourceFor( $provider ) ) {
			case ProviderFactory::SOURCE_CONSTANT:
				return $info(
					sprintf(
						/* translators: %s: constant name */
						__( 'The key is set in wp-config.php (%s); the field below is not used.', 'lingocanvas' ),
						ProviderFactory::keyConstantFor( $provider )
					)
				);

			case ProviderFactory::SOURCE_DATABASE:
				return sprintf(
					'<p class="description mlp-key-status mlp-key-status--saved"><span class="dashicons dashicons-lock" aria-hidden="true"></span>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: last 4 characters of the saved key */
							__( 'The key is stored in the database and survives plugin updates. Ends with "%s".', 'lingocanvas' ),
							substr( $this->providers->storedKeyFor( $provider ), -4 )
						)
					)
				);

			case ProviderFactory::SOURCE_CONTENT_ENV:
				$html = $plain( __( 'The key is read from wp-content/lingocanvas.env.php and survives plugin updates.', 'lingocanvas' ) );
				break;

			case ProviderFactory::SOURCE_PARENT_ENV:
				$html = $plain( __( 'The key is read from a lingocanvas.env file above the WordPress root and survives plugin updates.', 'lingocanvas' ) );
				break;

			case ProviderFactory::SOURCE_PLUGIN_ENV:
				$html = sprintf(
					'<div class="notice notice-warning inline"><p>%s</p></div>',
					esc_html__( 'The key is read from .env in the plugin folder; it will be deleted when the plugin is replaced via ZIP. Paste the key into the field below or move it to wp-content/lingocanvas.env.php.', 'lingocanvas' )
				);
				break;

			case ProviderFactory::SOURCE_PROCESS_ENV:
				$html = $plain( __( 'The key is set by a server environment variable.', 'lingocanvas' ) );
				break;

			default:
				$html = sprintf(
						'<p class="description mlp-key-status"><span class="dashicons dashicons-minus" aria-hidden="true"></span>%s</p>',
						esc_html__( 'No key saved.', 'lingocanvas' )
					);
		}

		// A file in wp-content without the guard line could be read by a direct link, so it is not used.
		if ( array() !== Env::unguardedFiles() ) {
			$html .= sprintf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'The lingocanvas.env.php file has no protective first line and is not used. The first line must be: <?php exit; ?>', 'lingocanvas' )
			);
		}

		return $html;
	}

	/**
	 * Red notices for what is missing for the selected own-key provider.
	 *
	 * @return list<string> Messages (also printed).
	 */
	public function renderSetupProblems(): array {
		$problems = $this->setupProblems();

		foreach ( $problems as $problem ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $problem ) );
		}

		return $problems;
	}

	/**
	 * What prevents AI translation from working with the selected own-key provider.
	 *
	 * @return list<string>
	 */
	public function setupProblems(): array {
		if ( Settings::PROVIDER_CLOUD === $this->settings->provider() ) {
			return array();
		}

		$provider = $this->providers->activeOwnKeyProvider();
		$names    = array(
			Settings::PROVIDER_DEEPSEEK   => 'DeepSeek',
			Settings::PROVIDER_OPENROUTER => 'OpenRouter',
		);
		$name     = $names[ $provider ] ?? 'OpenAI';
		$problems = array();

		if ( '' === trim( $this->providers->apiKeyFor( $provider ) ) ) {
			/* translators: %s: provider name, OpenAI or DeepSeek */
			$problems[] = sprintf( __( 'AI translation will not work until you enter the %s key.', 'lingocanvas' ), $name );
		}

		if ( '' === trim( $this->providers->modelFor( $provider ) ) ) {
			/* translators: %s: provider name, OpenAI or DeepSeek */
			$problems[] = sprintf( __( 'AI translation will not work until you choose the %s model.', 'lingocanvas' ), $name );
		}

		return $problems;
	}

	/**
	 * Messages after saving and after Cloud actions.
	 */
	private function renderNotices(): void {
		$this->cloud?->renderNotice();
		$this->renderSetupProblems();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading display flags from the URL only.
		if ( isset( $_GET['lingocanvas-updated'] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Settings saved.', 'lingocanvas' )
			);
		}

		if ( ! isset( $_GET['lingocanvas-errors'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$key    = self::ERRORS_PREFIX . get_current_user_id();
		$errors = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $errors ) ) {
			return;
		}

		foreach ( $errors as $error ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( (string) $error ) );
		}
	}
}
