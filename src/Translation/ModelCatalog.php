<?php
/**
 * Price/quality hints and a fallback list for AI models.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Translation;

use LingoCanvas\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pure catalog: classifies a model id by name and supplies a built-in list.
 *
 * Tier: 1 = cheap, 2 = mid, 3 = expensive, 0 = unknown. Notes are plain text:
 * the UI must render them through textContent.
 */
final class ModelCatalog {

	public const TIER_UNKNOWN   = 0;
	public const TIER_CHEAP     = 1;
	public const TIER_MID       = 2;
	public const TIER_EXPENSIVE = 3;

	/**
	 * Describes one model.
	 *
	 * @param string $provider Settings::PROVIDER_OPENAI or Settings::PROVIDER_DEEPSEEK.
	 * @param string $id       Model id.
	 * @param float|null $priceIn OpenRouter only: input price in USD per 1M tokens, null when unknown.
	 * @return array{tier: int, note: string, recommended: bool}
	 */
	public static function describe( string $provider, string $id, ?float $priceIn = null ): array {
		$lower = strtolower( trim( $id ) );

		if ( Settings::PROVIDER_OPENROUTER === $provider ) {
			return self::describeOpenRouter( $lower, $priceIn );
		}

		if ( Settings::PROVIDER_DEEPSEEK === $provider ) {
			if ( str_contains( $lower, 'flash' ) ) {
				return self::row( self::TIER_CHEAP, __( 'Fast and very cheap with high quality: the best price/quality for translation', 'lingocanvas' ), true );
			}

			if ( str_contains( $lower, '-pro' ) ) {
				return self::row( self::TIER_EXPENSIVE, __( 'Most capable and more expensive; rarely needed for translation', 'lingocanvas' ), false );
			}

			if ( str_starts_with( $lower, 'deepseek-chat' ) ) {
				return self::row( self::TIER_CHEAP, __( 'Older alias; choose deepseek-flash if it is in the list', 'lingocanvas' ), true );
			}

			if ( str_contains( $lower, 'reasoner' ) ) {
				return self::row( self::TIER_MID, __( 'Thinking mode: slower and more expensive, no gain for translation', 'lingocanvas' ), false );
			}

			return self::unknown();
		}

		if ( str_contains( $lower, 'nano' ) ) {
			return self::row( self::TIER_CHEAP, __( 'Cheapest and fastest; fine for short interface strings, weaker on long texts', 'lingocanvas' ), false );
		}

		if ( 1 === preg_match( '/^o[134]/', $lower ) || str_contains( $lower, 'reason' ) || str_contains( $lower, 'thinking' ) ) {
			return self::row( self::TIER_EXPENSIVE, __( 'Reasoning model: slow and expensive, no gain for translation', 'lingocanvas' ), false );
		}

		if ( str_contains( $lower, '-pro' ) ) {
			return self::row( self::TIER_EXPENSIVE, __( 'Most expensive; not needed for translation', 'lingocanvas' ), false );
		}

		if ( str_contains( $lower, 'mini' ) ) {
			return self::row( self::TIER_CHEAP, __( 'Cheap and fast; good quality for most site texts', 'lingocanvas' ), str_starts_with( $lower, 'gpt-' ) );
		}

		if ( str_starts_with( $lower, 'gpt-3.5' ) ) {
			return self::row( self::TIER_CHEAP, __( 'Outdated: cheap, but noticeably weaker translations', 'lingocanvas' ), false );
		}

		if ( str_starts_with( $lower, 'chatgpt-' ) ) {
			return self::row( self::TIER_MID, __( 'ChatGPT alias that changes without notice; prefer a fixed model', 'lingocanvas' ), false );
		}

		if ( str_starts_with( $lower, 'gpt-' ) ) {
			return self::row( self::TIER_MID, __( 'Best quality, several times more expensive than mini', 'lingocanvas' ), false );
		}

		return self::unknown();
	}

	/**
	 * Built-in list shown when the live list is unavailable.
	 *
	 * @param string $provider Provider name.
	 * @return list<string>
	 */
	public static function fallback( string $provider ): array {
		if ( Settings::PROVIDER_OPENROUTER === $provider ) {
			return array(
				'deepseek/deepseek-chat',
				'openai/gpt-4.1-mini',
				'openai/gpt-4o-mini',
				'google/gemini-2.5-flash',
				'anthropic/claude-sonnet-4.5',
				'meta-llama/llama-3.3-70b-instruct',
			);
		}

		if ( Settings::PROVIDER_DEEPSEEK === $provider ) {
			return array( 'deepseek-flash', 'deepseek-v4-pro', 'deepseek-chat' );
		}

		return array( 'gpt-4.1-mini', 'gpt-4.1-nano', 'gpt-4.1', 'gpt-4o-mini', 'gpt-4o', 'gpt-5-mini', 'gpt-5' );
	}

	/**
	 * Provider price page.
	 *
	 * @param string $provider Provider name.
	 */
	public static function pricingUrl( string $provider ): string {
		if ( Settings::PROVIDER_OPENROUTER === $provider ) {
			return 'https://openrouter.ai/models';
		}

		return Settings::PROVIDER_DEEPSEEK === $provider
			? 'https://api-docs.deepseek.com/quick_start/pricing'
			: 'https://openai.com/api/pricing/';
	}

	/**
	 * Hints for an OpenRouter model: tier from the live input price when known,
	 * otherwise from the underlying OpenAI / DeepSeek model.
	 *
	 * @param string     $lower   Lower-cased model id, "vendor/model[:variant]".
	 * @param float|null $priceIn Input price in USD per 1M tokens, null when unknown.
	 * @return array{tier: int, note: string, recommended: bool}
	 */
	private static function describeOpenRouter( string $lower, ?float $priceIn ): array {
		if ( null !== $priceIn && $priceIn <= 0.0 ) {
			return self::row( self::TIER_CHEAP, __( 'Free, but with strict rate limits and lower reliability', 'lingocanvas' ), false );
		}

		$slash  = strpos( $lower, '/' );
		$vendor = false === $slash ? '' : substr( $lower, 0, $slash );
		$name   = false === $slash ? $lower : substr( $lower, $slash + 1 );
		$inner  = self::unknown();

		if ( 'openai' === $vendor ) {
			$inner = self::describe( Settings::PROVIDER_OPENAI, $name );
		} elseif ( 'deepseek' === $vendor ) {
			$inner = self::describe( Settings::PROVIDER_DEEPSEEK, $name );
		}

		$tier = self::TIER_UNKNOWN;

		if ( null !== $priceIn ) {
			$tier = $priceIn <= 0.5 ? self::TIER_CHEAP : ( $priceIn <= 3.0 ? self::TIER_MID : self::TIER_EXPENSIVE );
		} else {
			$tier = $inner['tier'];
		}

		if ( self::TIER_UNKNOWN === $tier ) {
			return self::unknown();
		}

		$note = self::TIER_UNKNOWN !== $inner['tier']
			? $inner['note']
			: ( self::TIER_CHEAP === $tier
				? __( 'Cheap', 'lingocanvas' )
				: ( self::TIER_MID === $tier ? __( 'Medium price', 'lingocanvas' ) : __( 'Expensive', 'lingocanvas' ) ) );

		$recommended = ( 'deepseek' === $vendor && ( str_starts_with( $name, 'deepseek-chat' ) || 1 === preg_match( '/^deepseek-.*flash/', $name ) ) )
			|| ( 'openai' === $vendor && in_array( $name, array( 'gpt-4.1-mini', 'gpt-4o-mini' ), true ) )
			|| ( 'google' === $vendor && str_contains( $name, 'gemini' ) && str_contains( $name, 'flash' ) && ! str_contains( $name, 'lite' ) );

		return self::row( $tier, $note, $recommended );
	}

	/**
	 * Adds hints to a list of models; recommended models go first, the rest keep their order.
	 *
	 * @param string                                  $provider Provider name.
	 * @param list<array{id: string, created: int, price_in?: float|null, price_out?: float|null}> $models Models in the desired order.
	 * @return list<array<string, mixed>> Rows with id, created, tier, note, recommended (+ price_in, price_out for OpenRouter).
	 */
	public static function annotate( string $provider, array $models ): array {
		$recommended = array();
		$rest        = array();
		$openrouter  = Settings::PROVIDER_OPENROUTER === $provider;

		foreach ( $models as $model ) {
			$priceIn = $model['price_in'] ?? null;
			$row     = array_merge(
				array(
					'id'      => $model['id'],
					'created' => $model['created'],
				),
				self::describe( $provider, $model['id'], $openrouter ? $priceIn : null )
			);

			if ( $openrouter ) {
				$row['price_in']  = $priceIn;
				$row['price_out'] = $model['price_out'] ?? null;
			}

			if ( $row['recommended'] ) {
				$recommended[] = $row;
			} else {
				$rest[] = $row;
			}
		}

		return array_merge( $recommended, $rest );
	}

	/**
	 * @param int    $tier        Tier.
	 * @param string $note        Note.
	 * @param bool   $recommended Recommended flag.
	 * @return array{tier: int, note: string, recommended: bool}
	 */
	private static function row( int $tier, string $note, bool $recommended ): array {
		return array(
			'tier'        => $tier,
			'note'        => $note,
			'recommended' => $recommended,
		);
	}

	/**
	 * @return array{tier: int, note: string, recommended: bool}
	 */
	private static function unknown(): array {
		return self::row( self::TIER_UNKNOWN, __( "No price/quality data for this model; check the provider's price page", 'lingocanvas' ), false );
	}
}
