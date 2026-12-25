<?php
/**
 * Перевод готового HTML.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Rendering;

use LingoCanvas\Frontend\InternalLinks;
use LingoCanvas\I18n\GettextRegistry;
use LingoCanvas\Settings\Language;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Storage\OccurrenceRepository;
use LingoCanvas\Storage\SourceRepository;
use LingoCanvas\Storage\TranslationCache;
use LingoCanvas\Support\Hash;

defined( 'ABSPATH' ) || exit;

/**
 * Разбирает ответ страницы, подставляет переводы и собирает HTML обратно.
 *
 * Порядок работы повторяет ТЗ 7.2: разбор → извлечение → пакетный поиск
 * переводов → подстановка → сериализация. Запись новых строк в БД отложена
 * на `shutdown`, чтобы не удлинять время ответа посетителю.
 */
final class Translator {

	/**
	 * Объект, к которому привязываются места использования строк.
	 */
	private const OBJECT_TYPE_URL = 'url';

	/**
	 * Тип места использования на странице одиночной записи (object_id — id записи).
	 */
	private const OBJECT_TYPE_POST = 'post';

	/**
	 * Как часто обновлять «строка ещё встречается» для одной и той же страницы.
	 */
	private const TOUCH_INTERVAL = HOUR_IN_SECONDS;

	/**
	 * @param Extractor            $extractor   Извлечение строк из DOM.
	 * @param SourceRepository     $sources     Исходные строки.
	 * @param OccurrenceRepository $occurrences Места использования.
	 * @param TranslationCache     $cache       Объектный кэш переводов.
	 * @param Settings             $settings    Настройки плагина.
	 * @param EditorContext        $editor      Режим визуального редактора.
	 * @param EditorMarkers        $markers     Маркеры узлов для редактора.
	 * @param GettextRegistry      $gettext     Контур строк темы и плагинов.
	 * @param list<DocumentFilter> $filters     Пост-обработчики готового DOM.
	 */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly SourceRepository $sources,
		private readonly OccurrenceRepository $occurrences,
		private readonly TranslationCache $cache,
		private readonly Settings $settings,
		private readonly EditorContext $editor,
		private readonly EditorMarkers $markers,
		private readonly GettextRegistry $gettext,
		private readonly array $filters = array()
	) {
	}

	/**
	 * Переводит готовый HTML. Возвращает null, если разобрать не удалось.
	 *
	 * @param string   $html   Ответ страницы на исходном языке.
	 * @param Language $target Язык, на который переводим.
	 */
	public function translateHtml( string $html, Language $target ): ?string {
		$document = HtmlDocument::parse( $html );

		if ( null === $document ) {
			return null;
		}

		$sourceLocale = $this->settings->defaultLanguage()->locale;
		$editorMode   = $this->editor->isActive();
		$segments     = $this->extractor->extract(
			$document,
			$sourceLocale,
			$this->sources->blockHashes(),
			$editorMode,
			/*
			 * Строки, уже обслуженные gettext-контуром на этом же запросе,
			 * в словарь второй раз не заводим: иначе одна и та же фраза
			 * («Ответить») оказалась бы и в «Интерфейсе», и в «Контенте», и
			 * переводить её пришлось бы дважды, в двух разных экранах.
			 */
			$this->gettext->servedTexts(),
			// Числовые шаблоны («%d minutes» → «13 minutes»), которые точным совпадением не поймать.
			$this->gettext->servedPatterns()
		);

		if ( array() === $segments ) {
			$this->runFilters( $document, $target );

			return $document->html();
		}

		// Одинаковые строки на странице ищем один раз (ТЗ 4.5).
		$unique = SegmentDeduplicator::deduplicate( $segments );

		/*
		 * Old hashes of places that now share the page text's translation. Gathered from all
		 * segments: the deduplicated representative may be the text node without a fallback.
		 */
		$fallbackHashes = array();

		foreach ( $segments as $segment ) {
			if ( '' !== $segment->fallbackHash && ! isset( $unique[ $segment->fallbackHash ] ) ) {
				$fallbackHashes[ $segment->fallbackHash ] = true;
			}
		}

		$hashes = array_merge( array_keys( $unique ), array_keys( $fallbackHashes ) );

		$rows = $editorMode
			? $this->sources->lookup( $hashes, $target->locale )
			: $this->lookup( $hashes, $target->locale );

		// Fallback rows are only read: they get no registration, occurrence or marker.
		$found = array_intersect_key( $rows, $unique );

		if ( $editorMode ) {
			// В редакторе у каждой строки должен быть идентификатор прямо
			// сейчас: без него не на что вешать маркер и нечего сохранять.
			$found += $this->registerNow( array_diff_key( $unique, $found ), $sourceLocale );
		}

		foreach ( $segments as $segment ) {
			$translation = $found[ $segment->uniqHash ]['text'] ?? null;

			if ( ! is_string( $translation ) || '' === $translation ) {
				$translation = '' !== $segment->fallbackHash ? ( $rows[ $segment->fallbackHash ]['text'] ?? null ) : null;
			}

			if ( is_string( $translation ) && '' !== $translation ) {
				$segment->apply( $translation, $document );
				$this->markSubstitutedLink( $segment );
			}
		}

		$this->runFilters( $document, $target );
		$this->clearLinkMarks( $document );

		if ( $editorMode ) {
			$ids = array();

			foreach ( $found as $hash => $row ) {
				$ids[ $hash ] = $row['id'];
			}

			// All strings of the page, not only new ones: a link stored earlier without an
			// occurrence would otherwise never reach the "Links" tab.
			$this->occurrences->insertMany( $this->occurrenceRows( $unique, $ids, Hash::of( $this->currentUrlKey() ) ) );

			$this->markers->mark( $segments, $ids, $document );
			$this->markers->markGettext( $document, $this->gettext->servedTexts() );
		} else {
			$this->scheduleDiscovery( $unique, $found, $sourceLocale );
		}

		return $document->html();
	}

	/**
	 * Записывает новые строки немедленно и возвращает их идентификаторы.
	 *
	 * Обычный показ страницы откладывает запись на `shutdown`, но редактору
	 * идентификаторы нужны до сериализации ответа.
	 *
	 * @param array<string, Segment> $missing Новые строки.
	 * @param string                 $locale  Исходный язык.
	 * @return array<string, array{id: int, text: ?string, status: ?string}>
	 */
	private function registerNow( array $missing, string $locale ): array {
		if ( array() === $missing ) {
			return array();
		}

		$this->sources->insertMissing( $this->sourceRows( $missing, $locale ) );

		$ids  = $this->sources->idsByHashes( array_keys( $missing ) );
		$rows = array();

		foreach ( $ids as $hash => $id ) {
			$rows[ $hash ] = array(
				'id'     => $id,
				'text'   => null,
				'status' => null,
			);
		}

		return $rows;
	}

	/**
	 * Готовит строки для вставки в таблицу источников.
	 *
	 * @param array<string, Segment> $missing Новые строки.
	 * @param string                 $locale  Исходный язык.
	 * @return list<array{locale: string, kind: string, text: string, source_hash: string, context_hash: string, uniq_hash: string}>
	 */
	private function sourceRows( array $missing, string $locale ): array {
		$contextHash = Hash::of( '' );
		$rows        = array();

		foreach ( $missing as $hash => $segment ) {
			$rows[] = array(
				'locale'       => $locale,
				'kind'         => $segment->kind,
				'text'         => $segment->text,
				'source_hash'  => $segment->sourceHash,
				'context_hash' => $contextHash,
				'uniq_hash'    => $hash,
			);
		}

		return $rows;
	}

	/**
	 * Помечает ссылку, адрес которой пришёл из словаря.
	 *
	 * Без пометки правка не доживает до посетителя: сразу за подстановкой
	 * по документу идёт локализатор внутренних ссылок и добавляет префикс
	 * текущего языка — то есть затирает ровно тот адрес, который владелец
	 * сайта задал вручную для этого языка. Ситуация та же, что была с
	 * переключателем языков, и решается так же — признаком «эту ссылку не
	 * трогать» (см. InternalLinks::TRANSLATED_ATTRIBUTE).
	 *
	 * @param Segment $segment Применённая строка.
	 */
	private function markSubstitutedLink( Segment $segment ): void {
		if ( Segment::KIND_ATTRIBUTE !== $segment->kind || 'href' !== $segment->attribute ) {
			return;
		}

		$segment->node->setAttribute( InternalLinks::TRANSLATED_ATTRIBUTE, '1' );
	}

	/**
	 * Убирает служебные пометки, чтобы они не ушли в разметку страницы.
	 *
	 * Чистит именно Translator, а не сам локализатор: тот может не
	 * запуститься вовсе (например, его убрали из списка пост-обработчиков),
	 * и тогда служебный атрибут утёк бы в готовый HTML.
	 *
	 * @param HtmlDocument $document Разобранный документ.
	 */
	private function clearLinkMarks( HtmlDocument $document ): void {
		$links = $document->document()->getElementsByTagName( 'a' );

		// Список живой: снимая атрибут, идём с конца, чтобы не пропускать узлы.
		for ( $i = $links->length - 1; $i >= 0; $i-- ) {
			$links->item( $i )->removeAttribute( InternalLinks::TRANSLATED_ATTRIBUTE );
		}
	}

	/**
	 * Даёт пост-обработчикам доработать готовый DOM.
	 *
	 * @param HtmlDocument $document Разобранный документ.
	 * @param Language     $target   Язык страницы.
	 */
	private function runFilters( HtmlDocument $document, Language $target ): void {
		foreach ( $this->filters as $filter ) {
			$filter->apply( $document, $target );
		}
	}

	/**
	 * Пакетный поиск переводов: сначала объектный кэш, затем один SQL-запрос.
	 *
	 * @param list<string> $hashes Hex-хеши строк страницы.
	 * @param string       $locale Целевой язык.
	 * @return array<string, array{id: int, text: ?string, status: ?string}>
	 */
	private function lookup( array $hashes, string $locale ): array {
		$cached = $this->cache->getMany( $hashes, $locale );

		$found = array_filter( $cached['hits'], static fn( $row ): bool => null !== $row );

		if ( array() === $cached['misses'] ) {
			return $found;
		}

		$fresh = $this->sources->lookup( $cached['misses'], $locale );

		$this->cache->setMany( $fresh, $cached['misses'], $locale );

		return $found + $fresh;
	}

	/**
	 * Откладывает запись новых строк на конец запроса (ТЗ 4.6).
	 *
	 * @param array<string, Segment>                                        $unique Уникальные строки страницы.
	 * @param array<string, array{id: int, text: ?string, status: ?string}> $found  Уже известные строки.
	 * @param string                                                        $locale Исходный язык.
	 */
	private function scheduleDiscovery( array $unique, array $found, string $locale ): void {
		// Вызывается при выводе страницы, после `init`, — пользователь уже известен.
		if ( ! $this->settings->shouldDiscoverForCurrentUser() || $this->isCrawler() ) {
			return;
		}

		if ( array() === $unique ) {
			return;
		}

		add_action(
			'shutdown',
			function () use ( $unique, $found, $locale ): void {
				$this->persist( $unique, $found, $locale );
			},
			100
		);
	}

	/**
	 * Пишет найденное в БД. Выполняется уже после отправки ответа.
	 *
	 * @param array<string, Segment>                                        $unique Все уникальные строки страницы.
	 * @param array<string, array{id: int, text: ?string, status: ?string}> $found  Уже известные строки.
	 * @param string                                                        $locale Исходный язык.
	 */
	private function persist( array $unique, array $found, string $locale ): void {
		$urlHash = Hash::of( $this->currentUrlKey() );
		$missing = array_diff_key( $unique, $found );

		$ids = array();

		foreach ( $found as $hash => $row ) {
			$ids[ $hash ] = $row['id'];
		}

		if ( array() !== $missing ) {
			$this->sources->insertMissing( $this->sourceRows( $missing, $locale ) );

			// Идентификаторы известны только после вставки — они нужны occurrences.
			$ids += $this->sources->idsByHashes( array_keys( $missing ) );
		}

		/*
		 * Раз в час на страницу переписываем места использования всех её строк,
		 * а не только новых. Иначе строка меню, впервые найденная на одной
		 * записи, навсегда осталась бы «строкой этой записи»: второй записи
		 * о ней просто не появилось бы, и отличить общий элемент сайта от
		 * содержимого конкретной страницы было бы нечем.
		 */
		$refresh = false === get_transient( 'lingocanvas_touched_' . $urlHash );
		$record  = $refresh ? $unique : $missing;

		if ( array() !== $record ) {
			$this->occurrences->insertMany( $this->occurrenceRows( $record, $ids, $urlHash ) );
		}

		if ( $refresh ) {
			$this->sources->touch( array_values( $ids ) );
			set_transient( 'lingocanvas_touched_' . $urlHash, 1, self::TOUCH_INTERVAL );
		}
	}

	/**
	 * Готовит записи о местах использования строк.
	 *
	 * @param array<string, Segment> $segments Строки, которые нужно отметить.
	 * @param array<string, int>     $ids      Идентификаторы строк по hex uniq_hash.
	 * @param string                 $urlHash  Хеш адреса страницы.
	 * @return list<array{source_id: int, object_type: string, object_id: ?int, url_hash: ?string, attribute_name: ?string, uniq_hash: string}>
	 */
	private function occurrenceRows( array $segments, array $ids, string $urlHash ): array {
		$objectId = $this->currentObjectId();
		$type     = null === $objectId ? self::OBJECT_TYPE_URL : self::OBJECT_TYPE_POST;
		$rows     = array();

		foreach ( $segments as $hash => $segment ) {
			if ( ! isset( $ids[ $hash ] ) ) {
				continue;
			}

			$rows[] = array(
				'source_id'      => $ids[ $hash ],
				'object_type'    => $type,
				'object_id'      => $objectId,
				'url_hash'       => $urlHash,
				'attribute_name' => $segment->attribute,
				// Хеш всегда от типа «url»: идентичность строки — адрес страницы, а не её разбор.
				'uniq_hash'      => Hash::ofParts(
					array( $ids[ $hash ], self::OBJECT_TYPE_URL, $urlHash, (string) $segment->attribute )
				),
			);
		}

		return $rows;
	}

	/**
	 * Идентификатор текущей записи, только если страница — одиночная запись WordPress.
	 *
	 * Архивы рубрик, меток, авторов и поиск возвращают через
	 * `get_queried_object_id()` идентификатор рубрики или пользователя: он
	 * совпал бы с id какой-нибудь записи, и чужие строки оказались бы
	 * «строками записи». Для них идентификатор не пишется (NULL).
	 */
	private function currentObjectId(): ?int {
		if ( ! did_action( 'wp' ) || ! is_singular() ) {
			return null;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		return $post->ID > 0 ? (int) $post->ID : null;
	}

	/**
	 * Путь текущей страницы — им помечаются места использования строк.
	 */
	private function currentUrlKey(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';

		return (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?? '/' );
	}

	/**
	 * Похож ли посетитель на поискового робота.
	 *
	 * Роботы обходят весь сайт: если разрешить им пополнять словарь, таблицы
	 * вырастут на строках, которых живой человек никогда не увидит (ТЗ 4.6).
	 */
	private function isCrawler(): bool {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';

		if ( '' === $agent ) {
			return false;
		}

		return 1 === preg_match( '/(bot|crawler|crawling|spider|slurp|facebookexternalhit|preview)/', $agent );
	}
}
