<?php
/**
 * Подмена локали WordPress на дополнительных языках.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\I18n;

use LingoCanvas\Routing\LanguageResolver;
use LingoCanvas\Settings\Language;
use LingoCanvas\Support\FrontendRequest;
use LingoCanvas\Support\Hookable;
use LingoCanvas\Support\StorefrontRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Говорит WordPress, что текущая страница — на целевом языке, и ядро,
 * тема и плагины сами отдают свои строки из официального языкового пакета.
 *
 * Это самый дешёвый способ перевести интерфейс и главный рычаг всей
 * задачи: «Ответить», «Ваш адрес email не будет опубликован», кнопки
 * корзины и сотни других строк уже переведены сообществом WordPress и
 * лежат в `wp-content/languages/`. Переводить их своими руками (или, тем
 * более, платить за это токенами OpenAI) — значит переводить переведённое.
 * Поэтому подмена локали идёт ПЕРВОЙ, до собственного gettext-словаря:
 * тот нужен только для того, что осталось непокрытым (см. GettextRegistry).
 *
 * Регистрируется на `plugins_loaded` (приоритет 5, см. lingocanvas.php) — это
 * важно по времени: `load_default_textdomain()` ядра, `load_theme_textdomain()`
 * темы и `load_plugin_textdomain()` плагинов вызываются ПОЗЖЕ, уже после
 * `plugins_loaded`, и к этому моменту фильтры должны стоять. Плагин,
 * который грузит свой домен раньше нас, останется непереведённым — это
 * известное ограничение, лечится только загрузкой ещё раньше (mu-plugin).
 *
 * Чего этот класс НЕ делает:
 *
 * - не трогает админку, ajax, cron, REST и CLI (см. FrontendRequest) —
 *   иначе wp-admin внезапно стал бы англоязычным для владельца сайта;
 * - не трогает POST-запросы, а значит и транзакционные письма, которые
 *   WordPress шлёт при отправке форм (ТЗ 11): язык писем в этой версии
 *   не меняется вовсе;
 * - the only exception to both rules is the Easy Digital Downloads checkout
 *   (see StorefrontRequest): its replies are read by the buyer. Emails stay in
 *   the site language there too, see pause();
 * - ничего не пишет в базу и не знает про наш словарь переводов.
 *
 * Побочные эффекты смены локали — ожидаемые и правильные: вместе с языком
 * меняются формат даты, названия месяцев и направление текста
 * (`is_rtl()`), потому что всё это часть локали, а не отдельная настройка.
 */
final class LocaleSwitcher implements Hookable {

	/**
	 * Фильтры, через которые WordPress спрашивает «какая сейчас локаль».
	 *
	 * `locale` отвечает за ядро и за общий ответ `get_locale()`,
	 * `plugin_locale` и `theme_locale` — за загрузку доменов конкретного
	 * плагина и темы. Последние два формально получают уже посчитанное
	 * значение из `determine_locale()`, но фильтруются отдельно: плагин
	 * вправе загрузить свой домен принудительно для другой локали, и тогда
	 * до `locale` дело не дойдёт.
	 */
	private const LOCALE_FILTERS = array( 'locale', 'plugin_locale', 'theme_locale' );

	/**
	 * EDD actions during which emails and order records are produced.
	 *
	 * EDD normally sends emails from cron, but runs these inline when its
	 * `edd_use_after_payment_actions` filter or a legacy email filter says so.
	 */
	private const SITE_LANGUAGE_ACTIONS = array(
		'edd_complete_purchase',
		'edd_after_order_actions',
		'edd_after_payment_actions',
		'edd_insert_user',
		'edd_update_payment_status',
		'edd_transition_order_status',
		'edd_pre_complete_purchase',
		'edd_insert_payment',
		'edd_refund_order',
		'edds_payment_complete',
	);

	/**
	 * Site locale of a storefront request, see register().
	 */
	private ?string $siteLocale = null;

	/**
	 * False when WordPress could not switch back to the site locale, see register().
	 */
	private bool $buyerLanguageAllowed = true;

	/**
	 * Nesting depth of pause() calls.
	 */
	private int $paused = 0;

	/**
	 * Did pause() really switch WordPress to the site locale.
	 */
	private bool $switched = false;

	/**
	 * Language of the page that sent the EDD AJAX call; false — not computed yet.
	 */
	private Language|null|false $ajaxLanguage = false;

	/**
	 * @param LanguageResolver $resolver Язык текущего запроса.
	 */
	public function __construct( private readonly LanguageResolver $resolver ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		$storefront = StorefrontRequest::isAjax() || StorefrontRequest::isFormPost();

		if ( $storefront ) {
			/*
			 * Read before our filters are added: wp-settings.php later stores the filtered
			 * get_locale() in the global $locale, so asking again would give the buyer's locale.
			 */
			$this->siteLocale = get_locale();

			/*
			 * switch_to_locale() only knows en_US and installed packs. Without a way back
			 * the emails would go out in the buyer's language, so the whole request stays
			 * in the site language.
			 */
			$this->buyerLanguageAllowed = 'en_US' === $this->siteLocale || in_array( $this->siteLocale, get_available_languages(), true );
		}

		foreach ( self::LOCALE_FILTERS as $filter ) {
			add_filter( $filter, array( $this, 'filterLocale' ) );
		}

		if ( ! $storefront ) {
			return;
		}

		// admin-ajax.php counts as admin, where WordPress takes the profile language of a logged-in buyer.
		add_filter( 'determine_locale', array( $this, 'filterLocale' ) );

		foreach ( self::SITE_LANGUAGE_ACTIONS as $action ) {
			add_action( $action, array( $this, 'pause' ), PHP_INT_MIN, 0 );
			add_action( $action, array( $this, 'resume' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * Returns to the site language until resume(): an email is about to be built.
	 *
	 * `switch_to_locale()` is what reloads the already loaded translation files;
	 * it has to run while our filters still answer with the buyer's locale,
	 * otherwise WordPress sees no difference and does nothing.
	 */
	public function pause(): void {
		++$this->paused;

		if ( 1 !== $this->paused ) {
			return;
		}

		$this->paused   = 0;
		$this->switched = null !== $this->siteLocale && null !== $this->targetLocale() && switch_to_locale( $this->siteLocale );
		$this->paused   = 1;
	}

	/**
	 * Goes back to the buyer's language after pause().
	 */
	public function resume(): void {
		if ( 0 === $this->paused || 0 !== --$this->paused ) {
			return;
		}

		if ( $this->switched ) {
			$this->switched = false;
			restore_previous_locale();
		}
	}

	/**
	 * Is the site language temporarily in force (see pause()).
	 */
	public function isPaused(): bool {
		return $this->paused > 0;
	}

	/**
	 * Возвращает локаль целевого языка вместо локали сайта.
	 *
	 * @param mixed $locale Локаль, которую посчитал WordPress.
	 */
	public function filterLocale( $locale ): string {
		$target = $this->targetLocale();

		return null !== $target ? $target : (string) $locale;
	}

	/**
	 * Язык, на который нужно переключиться, или null — если не нужно.
	 *
	 * Единственное место, где вообще принимается решение «переключаемся ли
	 * мы сейчас». Публичное, потому что на тот же ответ опирается
	 * gettext-контур ({@see GettextRegistry}): решай эти двое по-разному —
	 * и получится страница, где половина строк переведена, а половина нет.
	 *
	 * Возвращается весь язык, а не одна локаль: gettext-словарь адресуется
	 * коротким кодом (`bg`), а файлы переводов WordPress — полной локалью
	 * (`bg_BG`), и оба значения нужны из одного источника.
	 */
	public function targetLanguage(): ?Language {
		if ( $this->paused > 0 ) {
			return null;
		}

		if ( ! $this->buyerLanguageAllowed && ( StorefrontRequest::isAjax() || StorefrontRequest::isFormPost() ) ) {
			return null;
		}

		if ( StorefrontRequest::isAjax() ) {
			if ( false === $this->ajaxLanguage ) {
				$this->ajaxLanguage = $this->resolver->secondaryLanguageOf( StorefrontRequest::referer() );
			}

			return null !== $this->ajaxLanguage && '' !== $this->ajaxLanguage->wpLocale ? $this->ajaxLanguage : null;
		}

		if ( ! FrontendRequest::isPublicRender() && ! StorefrontRequest::isFormPost() ) {
			return null;
		}

		$language = $this->resolver->current();

		if ( $language->isDefault ) {
			// Язык по умолчанию — это и есть локаль сайта, менять нечего.
			return null;
		}

		return '' !== $language->wpLocale ? $language : null;
	}

	/**
	 * Локаль WordPress целевого языка, или null — если переключаться не нужно.
	 */
	public function targetLocale(): ?string {
		$language = $this->targetLanguage();

		return null !== $language ? $language->wpLocale : null;
	}
}
