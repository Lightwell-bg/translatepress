<?php
/**
 * REST list of AI models (OpenAI, DeepSeek) for the settings page dropdown.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Rest;

use WP_REST_Request;
use WP_REST_Response;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\Hookable;
use LingoCanvas\Translation\ModelCatalog;
use LingoCanvas\Translation\OpenAiProvider;
use LingoCanvas\Translation\ProviderErrorHint;
use LingoCanvas\Translation\ProviderFactory;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /wp-json/lingocanvas/v1/ai/models?provider=openai|deepseek[&refresh=1]`
 * (the old `/openai/models` route stays as an alias for provider=openai).
 *
 * The server itself calls `GET {API address}/models` with the saved key: the key
 * never leaves the server and never appears in a response or log. A successful
 * live list is cached in a transient for 12 hours; `refresh=1` skips the cache.
 * When there is no key or the call fails, the response is still 200 with the
 * built-in fallback list and a human readable `error`. Ids and notes are plain
 * text: the UI must render them through `textContent`.
 *
 * Response: { provider, source: 'live'|'fallback', models: [ {id, created, tier,
 * note, recommended} ], error, error_code ('' | no_key | region | auth | balance |
 * rate_limit | network | bad_response | http | not_loaded), error_hint (what to do), pricing_url }.
 */
final class AiModelsController implements Hookable {

	public const NAMESPACE  = 'lingocanvas/v1';
	public const CAPABILITY = 'manage_options';
	public const CACHE_TTL  = 43200;
	public const TIMEOUT    = 10;

	/**
	 * Own-key providers that have a model list.
	 *
	 * @var list<string>
	 */
	public const PROVIDERS = array( Settings::PROVIDER_OPENAI, Settings::PROVIDER_DEEPSEEK, Settings::PROVIDER_OPENROUTER );

	/**
	 * Подстроки идентификаторов, по которым модель не годится для перевода текста.
	 *
	 * @var list<string>
	 */
	public const EXCLUDED_FRAGMENTS = array(
		'embedding',
		'tts',
		'whisper',
		'transcribe',
		'dall-e',
		'image',
		'audio',
		'realtime',
		'moderation',
		'search',
		'computer-use',
		'babbage',
		'davinci',
	);

	/**
	 * @param ProviderFactory $providers Откуда берутся ключ и адрес API.
	 */
	public function __construct( private readonly ProviderFactory $providers ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Регистрирует маршруты.
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/ai/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'models' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'provider' => array(
						'required' => false,
						'type'     => 'string',
						'enum'     => self::PROVIDERS,
					),
					'refresh'  => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/ai/key',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'key' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'provider' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => self::PROVIDERS,
					),
				),
			)
		);

		// Old route, kept as an alias for provider=openai.
		register_rest_route(
			self::NAMESPACE,
			'/openai/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'openAiModels' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'refresh' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => '',
					),
				),
			)
		);
	}

	/**
	 * Право менять настройки плагина.
	 */
	public function canManage(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * "Show key" on the settings page: returns the key saved in the database, on an explicit click only.
	 *
	 * Keys from wp-config.php constants or the environment are never revealed. The
	 * response is never cached, the key is not logged and not stored anywhere else.
	 *
	 * @param WP_REST_Request $request Request with `provider`.
	 */
	public function key( WP_REST_Request $request ): WP_REST_Response {
		$provider = strtolower( trim( (string) $request->get_param( 'provider' ) ) );
		$key      = '';
		$note     = '';

		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			$note = __( 'Unknown provider.', 'lingocanvas' );
		} else {
			$source = $this->providers->apiKeySourceFor( $provider );

			if ( ProviderFactory::SOURCE_DATABASE === $source ) {
				$key = $this->providers->storedKeyFor( $provider );
			} elseif ( ProviderFactory::SOURCE_NONE === $source ) {
				$note = __( 'No key saved.', 'lingocanvas' );
			} else {
				$note = __( 'The key is set in wp-config.php or the server environment and is not shown here.', 'lingocanvas' );
			}
		}

		$response = new WP_REST_Response(
			array(
				'key'  => $key,
				'note' => $note,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * Alias route handler: always the OpenAI list.
	 *
	 * @param WP_REST_Request $request Запрос.
	 */
	public function openAiModels( WP_REST_Request $request ): WP_REST_Response {
		return $this->respond( Settings::PROVIDER_OPENAI, $this->wantsRefresh( $request ) );
	}

	/**
	 * Отдаёт список моделей.
	 *
	 * @param WP_REST_Request $request Запрос.
	 */
	public function models( WP_REST_Request $request ): WP_REST_Response {
		$requested = strtolower( trim( (string) $request->get_param( 'provider' ) ) );
		$provider  = in_array( $requested, self::PROVIDERS, true )
			? $requested
			: $this->providers->activeOwnKeyProvider();

		return $this->respond( $provider, $this->wantsRefresh( $request ) );
	}

	/**
	 * Builds the response for a provider.
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI or Settings::PROVIDER_DEEPSEEK.
	 * @param bool   $refresh  Skip the cache.
	 */
	private function respond( string $provider, bool $refresh ): WP_REST_Response {
		$key = trim( $this->providers->apiKeyFor( $provider ) );

		/*
		 * OpenRouter lists its models (with prices) without authentication, but the plugin
		 * must not contact a service the owner has not set up: without a key the network is
		 * used only on an explicit "Refresh list" click (refresh=1).
		 */
		if ( '' === $key && Settings::PROVIDER_OPENROUTER === $provider && ! $refresh ) {
			return $this->fallbackResponse(
				$provider,
				__( 'Paste the key and save, or click Refresh list to load current models and prices.', 'lingocanvas' ),
				'not_loaded',
				''
			);
		}

		if ( '' === $key && Settings::PROVIDER_OPENROUTER !== $provider ) {
			return $this->fallbackResponse(
				$provider,
				sprintf(
					/* translators: %s: provider name, OpenAI or DeepSeek */
					__( 'Save the %s key first; the list of models will then appear here.', 'lingocanvas' ),
					self::providerLabel( $provider )
				),
				'no_key',
				__( 'Paste the key above and click Save; until then the built-in list is shown.', 'lingocanvas' )
			);
		}

		$base     = rtrim( trim( $this->providers->baseUrlFor( $provider ) ), '/' );
		$cacheKey = 'lingocanvas_ai_models_' . $provider . '_' . md5( $base . substr( $key, -8 ) );
		$cached   = $refresh ? false : get_transient( $cacheKey );

		if ( is_array( $cached ) ) {
			return $this->liveResponse( $provider, $cached );
		}

		$response = wp_remote_get(
			$base . '/models',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array_merge(
					array( 'Accept' => 'application/json' ),
					'' !== $key ? array( 'Authorization' => 'Bearer ' . $key ) : array()
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->fallbackResponse(
				$provider,
				$this->mask( __( 'Network error: ', 'lingocanvas' ) . $response->get_error_message(), $key ),
				'network',
				ProviderErrorHint::networkHint()
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 200 !== $code ) {
			$envelope = json_decode( $body, true );
			$message  = is_array( $envelope ) && is_string( $envelope['error']['message'] ?? null ) ? $envelope['error']['message'] : '';

			[ $errorCode, $hint ] = ProviderErrorHint::classifyHttp( $provider, $code, $body, $message );

			if ( ProviderErrorHint::REGION === $errorCode ) {
				return $this->fallbackResponse(
					$provider,
					__( 'The provider does not serve the country where your server is located. Choose DeepSeek or OpenRouter as the provider.', 'lingocanvas' ),
					$errorCode,
					$hint
				);
			}

			return $this->fallbackResponse( $provider, $this->mask( sprintf( 'HTTP %d%s', $code, '' !== $message ? ': ' . $message : '' ), $key ), $errorCode, $hint );
		}

		$decoded = json_decode( $body, true );

		if ( ! is_array( $decoded ) || ! is_array( $decoded['data'] ?? null ) ) {
			return $this->fallbackResponse(
				$provider,
				$this->mask( __( 'The API address did not return the list of models in the expected format.', 'lingocanvas' ), $key ),
				'bad_response',
				ProviderErrorHint::badResponseHint()
			);
		}

		$list = self::filterAndSort( $decoded['data'], Settings::PROVIDER_OPENROUTER === $provider );

		set_transient( $cacheKey, $list, self::CACHE_TTL );

		return $this->liveResponse( $provider, $list );
	}

	/**
	 * Оставляет модели, пригодные для перевода текста, новые — первыми.
	 *
	 * @param array<mixed> $data       Элемент `data` из ответа API.
	 * @param bool         $openRouter OpenRouter list: keep text-output models only and pass the prices through.
	 * @return list<array{id: string, created: int, price_in?: float|null, price_out?: float|null}>
	 */
	public static function filterAndSort( array $data, bool $openRouter = false ): array {
		$list = array();

		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || '' === trim( $item['id'] ) ) {
				continue;
			}

			$id    = trim( $item['id'] );
			$lower = strtolower( $id );
			$skip  = false;

			foreach ( self::EXCLUDED_FRAGMENTS as $fragment ) {
				if ( str_contains( $lower, $fragment ) ) {
					$skip = true;
					break;
				}
			}

			if ( $skip ) {
				continue;
			}

			if ( $openRouter ) {
				$outputs = $item['architecture']['output_modalities'] ?? null;

				if ( is_array( $outputs ) && ! in_array( 'text', $outputs, true ) ) {
					continue;
				}
			}

			$list[ $id ] = array(
				'id'      => $id,
				'created' => (int) ( $item['created'] ?? 0 ),
			);

			if ( $openRouter ) {
				$list[ $id ]['price_in']  = self::pricePerMillion( $item['pricing']['prompt'] ?? null );
				$list[ $id ]['price_out'] = self::pricePerMillion( $item['pricing']['completion'] ?? null );
			}
		}

		$list = array_values( $list );

		usort(
			$list,
			static fn( array $a, array $b ): int => array( $b['created'], $a['id'] ) <=> array( $a['created'], $b['id'] )
		);

		return $list;
	}

	/**
	 * OpenRouter price (USD per token, usually a string) as USD per 1M tokens; null when unknown or variable (negative).
	 *
	 * @param mixed $perToken Value of `pricing.prompt` / `pricing.completion`.
	 */
	private static function pricePerMillion( mixed $perToken ): ?float {
		if ( ! is_numeric( $perToken ) || (float) $perToken < 0 ) {
			return null;
		}

		return round( (float) $perToken * 1000000, 4 );
	}

	/**
	 * Human readable provider name.
	 *
	 * @param string $provider Provider id.
	 */
	private static function providerLabel( string $provider ): string {
		if ( Settings::PROVIDER_OPENROUTER === $provider ) {
			return 'OpenRouter';
		}

		return Settings::PROVIDER_DEEPSEEK === $provider ? 'DeepSeek' : 'OpenAI';
	}

	/**
	 * Whether the request asks to skip the cache.
	 *
	 * @param WP_REST_Request $request Запрос.
	 */
	private function wantsRefresh( WP_REST_Request $request ): bool {
		$refresh = (string) $request->get_param( 'refresh' );

		return '' !== $refresh && '0' !== $refresh;
	}

	/**
	 * Live list response.
	 *
	 * @param string                                  $provider Provider id.
	 * @param list<array{id: string, created: int}> $list     Filtered models.
	 */
	private function liveResponse( string $provider, array $list ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'provider'    => $provider,
				'source'      => 'live',
				'models'      => ModelCatalog::annotate( $provider, $list ),
				'error'       => '',
				'error_code'  => '',
				'error_hint'  => '',
				'pricing_url' => ModelCatalog::pricingUrl( $provider ),
			)
		);
	}

	/**
	 * Fallback response (HTTP 200) with a human readable reason.
	 *
	 * @param string $provider Provider id.
	 * @param string $message  Reason; the key must already be masked.
	 * @param string $code     Machine-readable error code.
	 * @param string $hint     Plain-text explanation of what to do.
	 */
	private function fallbackResponse( string $provider, string $message, string $code = 'http', string $hint = '' ): WP_REST_Response {
		$models = array();

		foreach ( ModelCatalog::fallback( $provider ) as $id ) {
			$models[] = array(
				'id'      => $id,
				'created' => 0,
			);
		}

		return new WP_REST_Response(
			array(
				'provider'    => $provider,
				'source'      => 'fallback',
				'models'      => ModelCatalog::annotate( $provider, $models ),
				'error'       => $message,
				'error_code'  => $code,
				'error_hint'  => $hint,
				'pricing_url' => ModelCatalog::pricingUrl( $provider ),
			)
		);
	}

	/**
	 * Short message with the key cut out.
	 *
	 * @param string $message Reason.
	 * @param string $key     Key that must not reach the response.
	 */
	private function mask( string $message, string $key ): string {
		$message = (string) OpenAiProvider::maskKey( $message, $key );

		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 );
	}
}
