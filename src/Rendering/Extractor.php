<?php
/**
 * Извлечение переводимых строк из DOM.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Rendering;

use LingoCanvas\Support\Hash;
use LingoCanvas\Support\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Обходит документ и собирает всё, что можно перевести (ТЗ 4.3–4.4).
 *
 * Обход итеративный, со стеком: рекурсия на глубоких деревьях страниц
 * конструкторов легко упирается в лимит вложенности PHP.
 */
final class Extractor {

	/** Тип узла: элемент. */
	private const NODE_ELEMENT = 1;

	/** Тип узла: текст. */
	private const NODE_TEXT = 3;

	/**
	 * Теги, внутрь которых не заходим совсем.
	 *
	 * Здесь либо код, либо графика: перевод сломает разметку или потратит
	 * время впустую. `script` и `style` исключаются до разбора по ТЗ 4.3.
	 */
	private const SKIP_SUBTREE = array(
		'script',
		'style',
		'noscript',
		'template',
		'svg',
		'math',
		'iframe',
		'object',
		'embed',
		'canvas',
		'code',
		'pre',
		'kbd',
		'samp',
		'var',
		'textarea',
	);

	/**
	 * Элементы служебного интерфейса WordPress по id.
	 */
	private const SKIP_IDS = array( 'wpadminbar' );

	/**
	 * Атрибуты, переводимые у любого элемента.
	 */
	private const GLOBAL_ATTRIBUTES = array( 'title', 'alt', 'placeholder', 'aria-label' );

	/**
	 * Адрес ссылки. Собирается только у `<a>` и по своим правилам.
	 *
	 * Нужен, чтобы ссылку можно было направить в разное место на разных
	 * языках: болгарскую кнопку — на болгарский лендинг, английскую — на
	 * английский. Без этого перевести можно было только НАДПИСЬ ссылки, а
	 * вёл бы он всё равно на одну и ту же страницу.
	 */
	private const LINK_ATTRIBUTE = 'href';

	/**
	 * Classes of the plugin's own language switcher (NavMenu, LanguageSwitcher).
	 *
	 * An element with any of them is skipped with its whole subtree: language
	 * names and codes ("DE", "Deutsch") and the switch URLs (recalculated for
	 * every page) are not content anyone would translate.
	 *
	 * The first one is also `Frontend\InternalLinks::SWITCHER_CLASS`; duplicated
	 * rather than reused because `Rendering` is below `Frontend` in the layering.
	 */
	private const SWITCHER_CLASSES = array(
		'mlp-language-item',
		'mlp-language-switcher',
		'mlp-language-switcher-trigger',
	);

	/**
	 * Типы input, у которых `value` — это надпись на кнопке, а не данные.
	 */
	private const BUTTON_TYPES = array( 'submit', 'button', 'reset' );

	/**
	 * Теги служебных данных: их атрибуты адресованы машине, а не человеку.
	 *
	 * `<link>` и `<base>` ничего не показывают на странице вовсе — их
	 * `title` читают агрегаторы лент и браузер, но не посетитель. `<meta>`
	 * сюда не входит: его `content` — это как раз человекочитаемые
	 * описания и заголовки для соцсетей, за них отвечает TRANSLATABLE_META.
	 */
	private const METADATA_TAGS = array( 'link', 'base' );

	/**
	 * Значения `name`/`property` тегов `<meta>`, чьё содержимое переводится.
	 *
	 * Точный список, без масок вида `twitter:*`: сравнение ниже — строгий
	 * `in_array()`. Поле, которого нет в списке (например `twitter:card`,
	 * `twitter:site`, `og:type`), не переводится и не подменяется — плагин
	 * его не трогает вообще. Только человекочитаемый текст. Адреса
	 * (`og:url`, `twitter:url`) и локаль (`og:locale`) сюда не входят: их
	 * не переводят, а подменяют — этим занимается SeoMeta.
	 *
	 * `twitter:label1`/`twitter:label2`/`twitter:data2` — подписи
	 * дополнительных полей карточки («Written by», «Est. reading time»,
	 * «5 minutes») и переводятся как обычный текст. `twitter:data1` в
	 * списке нет намеренно: Yoast и Rank Math кладут туда имя автора —
	 * это имя собственное, а не текст для читателя (см.
	 * JsonLdRules::NAME_IS_PROPER_NOUN про имена брендов).
	 *
	 * `og:site_name` в списке НЕТ намеренно, хотя по формату это такой же
	 * человекочитаемый текст, как и остальные: по спецификации Open Graph
	 * это название сайта целиком («CenterAI»), т.е. то же самое имя бренда,
	 * что и `name` у `Organization`/`WebSite` в JSON-LD — а оно уже защищено
	 * от перевода (JsonLdRules::NAME_IS_PROPER_NOUN). Если оставить
	 * `og:site_name` переводимым, название бренда осталось бы доступно для
	 * правки в «Переводе строк» и могло случайно смениться на другом языке
	 * ровно там, где JSON-LD того же названия защищён.
	 */
	private const TRANSLATABLE_META = array(
		'description',
		'og:title',
		'og:description',
		'og:image:alt',
		'article:section',
		'article:tag',
		'twitter:title',
		'twitter:description',
		'twitter:image:alt',
		'twitter:label1',
		'twitter:label2',
		'twitter:data2',
	);

	/**
	 * Meta-поля, дублирующие заголовок записи, а не собственный текст.
	 *
	 * `og:title`/`twitter:title` в подавляющем большинстве конфигураций
	 * SEO-плагина несут ТОТ ЖЕ текст, что и заголовок записи (H1, `<title>`).
	 * Свои они по природе, а не по случайности: должны получать один и тот же
	 * перевод, а не расходиться в формулировках оттого, что кто-то перевёл
	 * их порознь. См. makeSegment() и jsonLdSegments().
	 */
	private const TITLE_META = array( 'og:title', 'twitter:title' );

	/**
	 * Инлайновые теги: их присутствие внутри абзаца не мешает перевести его
	 * целиком одним блоком.
	 */
	private const INLINE_TAGS = array(
		'a',
		'abbr',
		'b',
		'br',
		'cite',
		'del',
		'em',
		'i',
		'img',
		'ins',
		'mark',
		'q',
		's',
		'small',
		'span',
		'strong',
		'sub',
		'sup',
		'u',
		'wbr',
	);

	/**
	 * Нормализованные тексты текущего документа; заполняется в extract().
	 *
	 * @var array<string, true>|null
	 */
	private ?array $pageTexts = null;

	/**
	 * Собирает переводимые единицы документа.
	 *
	 * @param HtmlDocument        $document    Разобранный документ.
	 * @param string              $locale      Исходный язык сайта.
	 * @param array<string, true> $blockHashes Хеши известных translation blocks.
	 * @param bool                $markBlockCandidates Помечать ли кандидатов в блоки
	 *                                                 (только для предпросмотра).
	 * @param array<string, true> $skipTexts   Нормализованные тексты, которые уже
	 *                                         обслужил gettext-контур: их нельзя
	 *                                         заводить второй раз (см. skips()).
	 * @param list<string>        $skipPatterns Регулярные выражения числовых gettext-шаблонов
	 *                                         («%d minutes» → «13 minutes»), см.
	 *                                         GettextFragments::numericPattern().
	 * @return list<Segment>
	 */
	public function extract(
		HtmlDocument $document,
		string $locale,
		array $blockHashes = array(),
		bool $markBlockCandidates = false,
		array $skipTexts = array(),
		array $skipPatterns = array()
	): array {
		$root = $document->root();

		if ( null === $root ) {
			return array();
		}

		$contextHash     = Hash::of( '' );
		$segments        = array();
		$stack           = array( $root );
		$this->pageTexts = $this->collectPageTexts( $root );

		while ( array() !== $stack ) {
			$node = array_pop( $stack );

			if ( self::NODE_TEXT === $node->nodeType ) {
				$segment = $this->textSegment( $node, $locale, $contextHash, $skipTexts, $skipPatterns );

				if ( null !== $segment ) {
					$segments[] = $segment;
				}

				continue;
			}

			if ( self::NODE_ELEMENT !== $node->nodeType ) {
				continue;
			}

			if ( $this->isSkipped( $node ) ) {
				continue;
			}

			foreach ( $this->attributeSegments( $node, $locale, $contextHash, $skipTexts, $skipPatterns ) as $segment ) {
				$segments[] = $segment;
			}

			if ( in_array( strtolower( (string) $node->nodeName ), self::SKIP_SUBTREE, true ) ) {
				// `script` пропускается целиком, но структурированные данные
				// внутри него — это текст для поисковика, а не код.
				foreach ( $this->jsonLdSegments( $node, $locale, $contextHash, $skipPatterns ) as $segment ) {
					$segments[] = $segment;
				}

				continue;
			}

			if ( $this->isBlockCandidate( $node ) ) {
				$block = $this->blockSegment( $node, $document, $locale, $contextHash, $blockHashes );

				if ( null !== $block ) {
					// Внутрь блока не спускаемся: он переводится целиком.
					$segments[] = $block;

					continue;
				}

				if ( $markBlockCandidates ) {
					$node->setAttribute( 'data-lingocanvas-block', '1' );
				}
			}

			/*
			 * Стек — LIFO: чтобы дети снимались в том же порядке, в котором
			 * стоят в разметке (а не в обратном), на стек их нужно класть
			 * в обратном порядке. Раньше это было не важно — Translator и
			 * EditorMarkers работают с каждым сегментом через его собственную
			 * ссылку на узел, порядок списка им не нужен. Но RawContentPatcher
			 * (см. Rendering/RawContentPatcher.php) склеивает перевод в
			 * исходную строку, двигаясь по ней только вперёд, — ему порядок
			 * уже необходим.
			 */
			for ( $i = $node->childNodes->length - 1; $i >= 0; $i-- ) {
				$stack[] = $node->childNodes->item( $i );
			}
		}

		return $segments;
	}

	/**
	 * Строки из блока структурированных данных.
	 *
	 * @param object $element     Элемент DOM.
	 * @param string $locale      Исходный язык.
	 * @param string $contextHash Хеш контекста.
	 * @param list<string> $skipPatterns Числовые шаблоны gettext (регулярные выражения).
	 * @return list<Segment>
	 */
	private function jsonLdSegments( object $element, string $locale, string $contextHash, array $skipPatterns = array() ): array {
		if ( 'script' !== strtolower( (string) $element->nodeName ) ) {
			return array();
		}

		$type = strtolower( trim( (string) $element->getAttribute( 'type' ) ) );

		if ( 'application/ld+json' !== $type ) {
			return array();
		}

		$json = JsonLdDocument::fromNode( $element );

		if ( null === $json ) {
			return array();
		}

		$segments = array();

		foreach ( $json->fields() as $field ) {
			$normalized = Text::normalize( $field->value );

			if ( ! Text::isTranslatable( $normalized ) || $this->isServed( $normalized, array(), $skipPatterns ) ) {
				continue;
			}

			// `caption` картинки в JSON-LD — заголовок вложения, часто имя файла.
			if ( 'caption' === $field->key() && Text::looksLikeFileName( $normalized ) ) {
				continue;
			}

			/*
			 * `headline` — заголовок записи внутри структурированных данных
			 * (ТЗ 8.4), тот же текст, что и H1/`<title>`/og:title. Хеш
			 * считается как у обычного текста (см. TITLE_META в
			 * attributeSegments()), чтобы одна и та же фраза везде получала
			 * один и тот же перевод, а не расходилась по формулировкам.
			 */
			$hashKind = 'headline' === $field->key() ? Segment::KIND_TEXT : '';

			$segments[] = $this->makeSegment(
				$field,
				Segment::KIND_SEO,
				null,
				$normalized,
				'',
				'',
				$locale,
				$contextHash,
				$hashKind
			);
		}

		return $segments;
	}

	/**
	 * Может ли элемент стать translation block.
	 *
	 * Кандидат — элемент, чей текст разорван инлайновыми тегами: в нём есть
	 * непустой текст и хотя бы один дочерний элемент, но нет блочной вёрстки
	 * внутри. Такой абзац бессмысленно переводить по кускам.
	 *
	 * @param object $element Элемент DOM.
	 */
	private function isBlockCandidate( object $element ): bool {
		$hasText    = false;
		$hasInline  = false;

		foreach ( $element->childNodes as $child ) {
			if ( self::NODE_TEXT === $child->nodeType ) {
				$hasText = $hasText || '' !== trim( (string) $child->nodeValue );

				continue;
			}

			if ( self::NODE_ELEMENT !== $child->nodeType ) {
				continue;
			}

			if ( ! in_array( strtolower( (string) $child->nodeName ), self::INLINE_TAGS, true ) ) {
				return false;
			}

			$hasInline = true;
		}

		return $hasText && $hasInline;
	}

	/**
	 * Строит сегмент блока, если такой блок заведён.
	 *
	 * @param object              $element     Элемент DOM.
	 * @param HtmlDocument        $document    Разобранный документ.
	 * @param string              $locale      Исходный язык.
	 * @param string              $contextHash Хеш контекста.
	 * @param array<string, true> $blockHashes Хеши известных блоков.
	 */
	private function blockSegment(
		object $element,
		HtmlDocument $document,
		string $locale,
		string $contextHash,
		array $blockHashes
	): ?Segment {
		if ( array() === $blockHashes ) {
			return null;
		}

		$html = BlockSanitizer::sanitize( $document->innerHtml( $element ) );
		$hash = Hash::of( $html );

		if ( ! isset( $blockHashes[ $hash ] ) ) {
			return null;
		}

		return $this->makeSegment(
			$element,
			Segment::KIND_HTML_BLOCK,
			null,
			$html,
			'',
			'',
			$locale,
			$contextHash
		);
	}

	/**
	 * Не переводить это поддерево?
	 *
	 * @param object $element Элемент DOM.
	 */
	private function isSkipped( object $element ): bool {
		if ( $element->hasAttribute( 'data-no-translation' ) ) {
			return true;
		}

		if ( 'no' === strtolower( (string) $element->getAttribute( 'translate' ) ) ) {
			return true;
		}

		foreach ( self::SWITCHER_CLASSES as $class ) {
			if ( $this->hasClass( $element, $class ) ) {
				return true;
			}
		}

		return in_array( strtolower( (string) $element->getAttribute( 'id' ) ), self::SKIP_IDS, true );
	}

	/**
	 * Строит сегмент для текстового узла.
	 *
	 * @param object              $node        Текстовый узел.
	 * @param string              $locale      Исходный язык.
	 * @param string              $contextHash Хеш контекста.
	 * @param array<string, true> $skipTexts   Уже обслуженные gettext-контуром.
	 * @param list<string>        $skipPatterns Числовые шаблоны gettext (регулярные выражения).
	 */
	private function textSegment( object $node, string $locale, string $contextHash, array $skipTexts = array(), array $skipPatterns = array() ): ?Segment {
		$raw = (string) $node->nodeValue;

		if ( '' === trim( $raw ) ) {
			return null;
		}

		list( $prefix, $core, $suffix ) = Text::splitEdges( $raw );

		$normalized = Text::normalize( $core );

		if ( ! Text::isTranslatable( $normalized ) || $this->isServed( $normalized, $skipTexts, $skipPatterns ) ) {
			return null;
		}

		return $this->makeSegment( $node, Segment::KIND_TEXT, null, $normalized, $prefix, $suffix, $locale, $contextHash );
	}

	/**
	 * Строит сегменты для переводимых атрибутов элемента.
	 *
	 * @param object              $element     Элемент DOM.
	 * @param string              $locale      Исходный язык.
	 * @param string              $contextHash Хеш контекста.
	 * @param array<string, true> $skipTexts   Уже обслуженные gettext-контуром.
	 * @param list<string>        $skipPatterns Числовые шаблоны gettext (регулярные выражения).
	 * @return list<Segment>
	 */
	private function attributeSegments( object $element, string $locale, string $contextHash, array $skipTexts = array(), array $skipPatterns = array() ): array {
		$segments = array();
		$isMeta   = 'meta' === strtolower( (string) $element->nodeName );

		foreach ( $this->translatableAttributes( $element ) as $attribute ) {
			if ( ! $element->hasAttribute( $attribute ) ) {
				continue;
			}

			$raw = (string) $element->getAttribute( $attribute );

			if ( self::LINK_ATTRIBUTE === $attribute ) {
				/*
				 * Адрес ссылки живёт по своим правилам: у него своя
				 * проверка (см. LinkTarget) и только обрезка краёв вместо
				 * нормализации — схлопни в адресе хоть один символ, и он
				 * поведёт на другую страницу. Набор gettext здесь тоже ни
				 * при чём: языковые пакеты адресов не отдают.
				 */
				$href = LinkTarget::normalize( $raw );

				// Проверяется уже очищенный адрес: ссылка, от которой после
				// удаления параметров редактора ничего не осталось, не страница.
				if ( ! LinkTarget::isTranslatable( $href ) ) {
					continue;
				}

				$segments[] = $this->makeSegment(
					$element,
					Segment::KIND_ATTRIBUTE,
					$attribute,
					$href,
					'',
					'',
					$locale,
					$contextHash
				);

				continue;
			}

			$normalized = Text::normalize( $raw );

			/*
			 * Атрибуты отсеиваются по тому же набору, что и текстовые узлы:
			 * `placeholder` и `aria-label` сплошь и рядом выводятся через
			 * esc_attr_e(), то есть это ровно такие же gettext-строки, и
			 * дубль в «Контенте» получился бы точно так же.
			 */
			if ( ! Text::isTranslatable( $normalized ) || $this->isServed( $normalized, $skipTexts, $skipPatterns ) ) {
				continue;
			}

			// Заголовок вложения как alt картинки — имя файла, а не текст для людей.
			if ( $this->isImageText( $element, $attribute, $isMeta ) && Text::looksLikeFileName( $normalized ) ) {
				continue;
			}

			/*
			 * og:title/twitter:title — заголовок записи, продублированный в
			 * meta для соцсетей (ТЗ 8.2), тот же текст, что и H1/`<title>`/
			 * JSON-LD headline. Хешируется как обычный текст (см. TITLE_META),
			 * а не как атрибут, — иначе один и тот же заголовок получал бы
			 * два независимых, расходящихся друг с другом перевода.
			 */
			$hashKind = ( $isMeta && 'content' === $attribute && in_array( $this->metaKey( $element ), self::TITLE_META, true ) )
				? Segment::KIND_TEXT
				: '';

			/*
			 * `title` ссылки/картинки в карточке темы повторяет заголовок записи,
			 * но тема дописывает к нему номер карточки в списке («MCP … 10»).
			 * Такой атрибут иначе оседал бы в словаре отдельной непереведённой
			 * строкой-«дублем с цифрой на конце». Если очищенный от номера
			 * текст есть на самой странице (H1, карточка), атрибут становится
			 * тем же текстом и делит с ним перевод, как og:title.
			 */
			if ( 'title' === $attribute ) {
				$shared = $this->sharedPageText( $normalized, $skipTexts );

				if ( null !== $shared ) {
					$normalized = $shared;
					$hashKind   = Segment::KIND_TEXT;
				}
			}

			/*
			 * `aria-label` and `alt` that repeat a visible text exactly (a card's
			 * link label and its title) share that text's translation. No
			 * trailing-number stripping here, unlike `title`.
			 */
			$fallbackKind = '';

			if ( ( 'aria-label' === $attribute || 'alt' === $attribute )
				&& isset( $this->pageTexts[ $normalized ] )
				&& ! isset( $skipTexts[ $normalized ] )
			) {
				$hashKind = Segment::KIND_TEXT;
				// Translations saved before the sharing are stored under the attribute hash.
				$fallbackKind = Segment::KIND_ATTRIBUTE;
			}

			$segments[] = $this->makeSegment(
				$element,
				Segment::KIND_ATTRIBUTE,
				$attribute,
				$normalized,
				'',
				'',
				$locale,
				$contextHash,
				$hashKind,
				$fallbackKind
			);
		}

		return $segments;
	}

	/**
	 * Обслужен ли текст gettext-контуром: точное совпадение либо числовой шаблон.
	 *
	 * @param string              $normalized   Нормализованный текст.
	 * @param array<string, true> $skipTexts    Точные тексты.
	 * @param list<string>        $skipPatterns Регулярные выражения числовых шаблонов.
	 */
	private function isServed( string $normalized, array $skipTexts, array $skipPatterns ): bool {
		if ( isset( $skipTexts[ $normalized ] ) ) {
			return true;
		}

		// Шаблон требует хотя бы одного числа — без цифр регулярки не гоняем.
		if ( array() === $skipPatterns || 1 !== preg_match( '/[0-9]/', $normalized ) ) {
			return false;
		}

		foreach ( $skipPatterns as $pattern ) {
			// Выражения строит GettextFragments::numericPattern(); ошибка PCRE (false) — «не совпало».
			if ( 1 === preg_match( $pattern, $normalized ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Описывает ли атрибут картинку: alt/title у `<img>`, og:image:alt и
	 * twitter:image:alt у `<meta>`.
	 *
	 * @param object $element   Элемент DOM.
	 * @param string $attribute Имя атрибута.
	 * @param bool   $isMeta    Это тег `<meta>`.
	 */
	private function isImageText( object $element, string $attribute, bool $isMeta ): bool {
		if ( $isMeta ) {
			return 'content' === $attribute
				&& in_array( $this->metaKey( $element ), array( 'og:image:alt', 'twitter:image:alt' ), true );
		}

		return 'img' === strtolower( (string) $element->nodeName ) && in_array( $attribute, array( 'alt', 'title' ), true );
	}

	/**
	 * Текст страницы, с которым совпадает значение `title` (с точностью до
	 * хвостового номера), либо null, если совпадения нет.
	 *
	 * Если на странице нет подходящего текста, null: настоящее «Windows 11»
	 * в `title` остаётся как есть.
	 *
	 * @param string              $title     Нормализованное значение `title`.
	 * @param array<string, true> $skipTexts Уже обслуженные gettext-контуром.
	 */
	private function sharedPageText( string $title, array $skipTexts ): ?string {
		$texts = $this->pageTexts ?? array();

		if ( isset( $texts[ $title ] ) ) {
			return $title;
		}

		if ( 1 !== preg_match( '/^(.+?)\s+\d+$/u', $title, $match ) ) {
			return null;
		}

		$base = $match[1];

		return isset( $texts[ $base ] ) && ! isset( $skipTexts[ $base ] ) ? $base : null;
	}

	/**
	 * Множество нормализованных текстов страницы — один проход на документ.
	 *
	 * Обход повторяет основной (те же пропуски поддеревьев), поэтому в
	 * множество попадает ровно то, что станет текстовыми сегментами или
	 * частью блока, — но без построения самих сегментов.
	 *
	 * @param object $root Корень документа.
	 * @return array<string, true>
	 */
	private function collectPageTexts( object $root ): array {
		$texts = array();
		$stack = array( $root );

		while ( array() !== $stack ) {
			$node = array_pop( $stack );

			if ( self::NODE_TEXT === $node->nodeType ) {
				list( , $core ) = Text::splitEdges( (string) $node->nodeValue );

				$normalized = Text::normalize( $core );

				if ( Text::isTranslatable( $normalized ) ) {
					$texts[ $normalized ] = true;
				}

				continue;
			}

			if ( self::NODE_ELEMENT !== $node->nodeType || $this->isSkipped( $node ) ) {
				continue;
			}

			if ( in_array( strtolower( (string) $node->nodeName ), self::SKIP_SUBTREE, true ) ) {
				continue;
			}

			foreach ( $node->childNodes as $child ) {
				$stack[] = $child;
			}
		}

		return $texts;
	}

	/**
	 * Несёт ли элемент указанный класс. Точное совпадение токена, а не
	 * поиск подстроки: `mlp-language-item` не должен сработать на
	 * `mlp-language-items-wrapper`.
	 *
	 * @param object $element Элемент DOM.
	 * @param string $class   Искомый класс.
	 */
	private function hasClass( object $element, string $class ): bool {
		if ( ! $element->hasAttribute( 'class' ) ) {
			return false;
		}

		$classes = preg_split( '/\s+/', trim( (string) $element->getAttribute( 'class' ) ) );

		return in_array( $class, $classes ?: array(), true );
	}

	/**
	 * Какие атрибуты этого элемента переводимы.
	 *
	 * @param object $element Элемент DOM.
	 * @return list<string>
	 */
	private function translatableAttributes( object $element ): array {
		$attributes = self::GLOBAL_ATTRIBUTES;
		$tag        = strtolower( (string) $element->nodeName );

		if ( in_array( $tag, self::METADATA_TAGS, true ) ) {
			/*
			 * У `<link>` собственного текста нет вовсе, а `title` — это
			 * подпись для машины: `<link rel="alternate" type="application/
			 * rss+xml" title="CenterAI » Feed">` читает агрегатор, а не
			 * посетитель. В словаре такие строки только мешают: их десятки
			 * (по одной на каждую рубрику, метку и запись), они лезут в
			 * список наравне с настоящим текстом страницы, а перевод
			 * ничего не меняет ни на экране, ни в выдаче.
			 */
			return array();
		}

		// `value` — надпись только у кнопок; у текстовых полей это данные посетителя.
		if ( 'input' === $tag
			&& in_array( strtolower( (string) $element->getAttribute( 'type' ) ), self::BUTTON_TYPES, true )
		) {
			$attributes[] = 'value';
		}

		if ( 'a' === $tag ) {
			$attributes[] = self::LINK_ATTRIBUTE;
		}

		if ( 'meta' === $tag && $this->isTranslatableMeta( $element ) ) {
			$attributes[] = 'content';
		}

		return $attributes;
	}

	/**
	 * Переводимо ли содержимое тега `<meta>`.
	 *
	 * Именно эти поля показывают превью ссылки в соцсетях и мессенджерах —
	 * без них расшаренная английская страница выглядела бы русской.
	 *
	 * Проверяются оба атрибута: стандарт Open Graph требует `property`,
	 * Twitter — `name`, а SEO-плагины (Yoast, Rank Math) в разных версиях
	 * выводят twitter-теги то так, то так.
	 *
	 * @param object $element Элемент `<meta>`.
	 */
	private function isTranslatableMeta( object $element ): bool {
		return in_array( $this->metaKey( $element ), self::TRANSLATABLE_META, true );
	}

	/**
	 * Ключ тега `<meta>`: `property` (Open Graph) или, если пуст, `name`
	 * (Twitter Card, обычные meta). Общий для isTranslatableMeta() и
	 * attributeSegments() — там нужно тем же способом узнать og:title/
	 * twitter:title среди прочих meta, не дублируя разбор атрибутов.
	 *
	 * @param object $element Элемент `<meta>`.
	 */
	private function metaKey( object $element ): string {
		$key = strtolower( trim( (string) $element->getAttribute( 'property' ) ) );

		if ( '' === $key ) {
			$key = strtolower( trim( (string) $element->getAttribute( 'name' ) ) );
		}

		return $key;
	}

	/**
	 * Считает хеши и собирает сегмент.
	 *
	 * @param object      $node        Узел DOM.
	 * @param string      $kind        Segment::KIND_* — что реально хранится
	 *                                 и показывается в «Переводе строк».
	 * @param string|null $attribute   Имя атрибута.
	 * @param string      $text        Нормализованный текст.
	 * @param string      $prefix      Отступ слева.
	 * @param string      $suffix      Отступ справа.
	 * @param string      $locale      Исходный язык.
	 * @param string      $contextHash Хеш контекста.
	 * @param string      $hashKind    Значение вместо $kind ТОЛЬКО для расчёта
	 *                                 uniq_hash — пусто, если считать по $kind.
	 *                                 Нужно полям, дублирующим заголовок записи
	 *                                 (og:title/twitter:title/JSON-LD headline):
	 *                                 они хранятся как есть (attribute/seo), но
	 *                                 хешируются как KIND_TEXT — так же, как
	 *                                 H1/`<title>` — чтобы одинаковый текст
	 *                                 везде находил один и тот же перевод.
	 */
	private function makeSegment(
		object $node,
		string $kind,
		?string $attribute,
		string $text,
		string $prefix,
		string $suffix,
		string $locale,
		string $contextHash,
		string $hashKind = '',
		string $fallbackKind = ''
	): Segment {
		$sourceHash = Hash::of( $text );
		$hashKind   = '' !== $hashKind ? $hashKind : $kind;

		/*
		 * Порядок частей повторяет уникальный индекс из ТЗ 6.1. domain,
		 * gettext_context и plural_key на Этапе 1 всегда пустые: gettext-контур
		 * появится позже, и тогда они начнут различать одинаковые строки.
		 */
		$uniqHash = Hash::ofParts(
			array( $locale, $hashKind, $sourceHash, $contextHash, '', '', '' )
		);

		$fallbackHash = '' !== $fallbackKind
			? Hash::ofParts( array( $locale, $fallbackKind, $sourceHash, $contextHash, '', '', '' ) )
			: '';

		return new Segment( $node, $kind, $attribute, $text, $prefix, $suffix, $sourceHash, $uniqHash, $fallbackHash );
	}
}
