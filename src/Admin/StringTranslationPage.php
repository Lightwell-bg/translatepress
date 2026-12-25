<?php
/**
 * Админ-страница «Перевод строк».
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Admin;

use LingoCanvas\I18n\GettextKey;
use LingoCanvas\Rendering\Segment;
use LingoCanvas\Rest\EditorPagesController;
use LingoCanvas\Rest\TranslationsController;
use LingoCanvas\Settings\Language;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Storage\GettextRepository;
use LingoCanvas\Storage\OccurrenceRepository;
use LingoCanvas\Storage\PostLanguageVisibility;
use LingoCanvas\Storage\SourceRepository;
use LingoCanvas\Storage\TranslationCache;
use LingoCanvas\Storage\TranslationRepository;
use LingoCanvas\Storage\TranslationStatus;
use LingoCanvas\Support\Assets;
use LingoCanvas\Support\Hookable;
use LingoCanvas\Support\Locale;
use LingoCanvas\Translation\ProviderFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Таблица найденных строк с полем ручного перевода.
 *
 * Разметка серверная, а сохранение — один fetch к REST: визуальный редактор
 * Этапа 2 всё равно заменит этот экран, поэтому сборщика и React здесь нет.
 */
final class StringTranslationPage implements Hookable {

	public const MENU_SLUG   = 'lingocanvas-strings';
	public const CAPABILITY  = 'manage_options';
	public const ACTION_PURGE = 'lingocanvas_purge_translations';

	/**
	 * Чистка собранных строк интерфейса без перевода.
	 */
	public const ACTION_CLEAN_GETTEXT = 'lingocanvas_clean_gettext';

	/**
	 * Вкладка «Контент» — тексты сайта: записи, страницы, меню, виджеты.
	 */
	public const TAB_CONTENT = 'content';

	/**
	 * Вкладка «SEO/GEO» — meta description, Open Graph, Twitter, JSON-LD.
	 */
	public const TAB_SEO = 'seo';

	/**
	 * Вкладка «Интерфейс» — строки WordPress, темы и плагинов (gettext).
	 */
	public const TAB_INTERFACE = 'interface';

	/**
	 * Вкладка «Ссылки» — адреса, куда ведут ссылки на каждом языке.
	 */
	public const TAB_LINKS = 'links';

	private const PER_PAGE = 20;

	/**
	 * @param Settings              $settings     Настройки плагина.
	 * @param SourceRepository      $sources      Исходные строки.
	 * @param TranslationRepository $translations Переводы.
	 * @param TranslationCache      $cache        Кэш переводов.
	 * @param ProviderFactory        $providers    Доступы к провайдеру перевода.
	 * @param OccurrenceRepository   $occurrences  Места использования строк.
	 * @param InterfaceStringsScreen $interface    Вкладка «Интерфейс».
	 * @param GettextRepository      $gettext      Gettext-часть словаря.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly SourceRepository $sources,
		private readonly TranslationRepository $translations,
		private readonly TranslationCache $cache,
		private readonly ProviderFactory $providers,
		private readonly OccurrenceRepository $occurrences,
		private readonly InterfaceStringsScreen $interface,
		private readonly GettextRepository $gettext
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION_PURGE, array( $this, 'handlePurge' ) );
		add_action( 'admin_post_' . self::ACTION_CLEAN_GETTEXT, array( $this, 'handleCleanGettext' ) );
	}

	/**
	 * Удаляет все переводы выбранного языка.
	 *
	 * Операция необратимая, поэтому кроме capability и nonce на кнопке висит
	 * подтверждение в браузере, а язык берётся из формы, а не из GET-параметра.
	 */
	public function handlePurge(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to delete translations.', 'lingocanvas' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_PURGE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce проверен выше.
		$locale   = isset( $_POST['lingocanvas_locale'] ) ? Locale::normalize( sanitize_text_field( wp_unslash( (string) $_POST['lingocanvas_locale'] ) ) ) : '';
		$language = $this->settings->get( $locale );

		if ( null === $language || $language->isDefault ) {
			wp_die( esc_html__( 'This additional language is not in the settings.', 'lingocanvas' ), '', array( 'response' => 400 ) );
		}

		$deleted = $this->translations->deleteAllForLocale( $language->locale );
		$this->cache->flush();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'lingocanvas_locale'  => $language->locale,
					'lingocanvas-purged'  => (string) $deleted,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Убирает собранные строки интерфейса, которые никто не переводил.
	 *
	 * Отдельно от «удалить все переводы»: там удаляются переводы и
	 * остаются исходные строки, а здесь наоборот — уходят сами строки,
	 * но только те, что никто не трогал руками. Для gettext это
	 * безопасно: они собираются заново сами при следующем показе страницы.
	 */
	public function handleCleanGettext(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions.', 'lingocanvas' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_CLEAN_GETTEXT );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce проверен выше.
		$locale = isset( $_POST['lingocanvas_locale'] ) ? Locale::normalize( sanitize_text_field( wp_unslash( (string) $_POST['lingocanvas_locale'] ) ) ) : '';
		$tab    = self::parseTab( isset( $_POST['lingocanvas_tab'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['lingocanvas_tab'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		/*
		 * Чистим ровно то, что показано на этой вкладке. Иначе кнопка на
		 * «Контенте» молча снесла бы и SEO-строки — а это разные списки с
		 * разной ценой ошибки.
		 */
		if ( self::TAB_INTERFACE === $tab ) {
			$deleted = $this->gettext->deleteUntranslated();
		} else {
			$deleted = $this->sources->deleteUntranslated( self::cleanableKinds( $tab ) );
		}

		$this->cache->flush();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'lingocanvas_tab'     => $tab,
					'lingocanvas_locale'  => $locale,
					'lingocanvas-cleaned' => (string) $deleted,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Какие виды строк чистит кнопка на этой вкладке. Чистая функция.
	 *
	 * SEO-строки и контент лежат в одних и тех же `kind`, различает их
	 * только `attribute_name = 'content'` в местах использования, поэтому
	 * «почистить только SEO» отдельным запросом не выйдет — и обе вкладки
	 * чистят один и тот же набор видов. Это честнее, чем делать вид, что
	 * кнопка на «SEO/GEO» трогает только его.
	 *
	 * @param string $tab Текущая вкладка.
	 * @return list<string>
	 */
	public static function cleanableKinds( string $tab ): array {
		if ( self::TAB_INTERFACE === $tab ) {
			return array( GettextKey::KIND );
		}

		if ( self::TAB_LINKS === $tab ) {
			return array( SourceRepository::TYPE_LINK );
		}

		return array(
			SourceRepository::TYPE_TEXT,
			SourceRepository::TYPE_ATTRIBUTE,
			SourceRepository::TYPE_BLOCK,
			SourceRepository::TYPE_SEO,
		);
	}

	/**
	 * Добавляет пункт подменю.
	 */
	public function addMenu(): void {
		add_submenu_page(
			SettingsPage::MENU_SLUG,
			__( 'String translation', 'lingocanvas' ),
			__( 'String translation', 'lingocanvas' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Подключает скрипт только на своей странице.
	 *
	 * @param string $hook Идентификатор текущего экрана.
	 */
	public function enqueue( $hook ): void {
		if ( ! is_string( $hook ) || ! str_contains( $hook, self::MENU_SLUG ) ) {
			return;
		}

		$ui = Assets::enqueueAdminUi();

		wp_enqueue_style( 'lingocanvas-admin', Assets::url( 'assets/admin.css' ), array( $ui ), Assets::version( 'assets/admin.css' ) );
		wp_enqueue_script( 'lingocanvas-admin', Assets::url( 'assets/admin.js' ), array(), Assets::version( 'assets/admin.js' ), true );

		wp_localize_script(
			'lingocanvas-admin',
			'lingocanvasAdmin',
			array(
				'root'  => esc_url_raw( rest_url( TranslationsController::NAMESPACE . '/translations/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'pagesRoot' => esc_url_raw( rest_url( EditorPagesController::NAMESPACE . '/editor/pages' ) ),
					'i18n'  => array(
						'pickerLoading' => __( 'Searching…', 'lingocanvas' ),
						'pickerEmpty'   => __( 'Nothing found', 'lingocanvas' ),
						'pickerError'   => __( 'Search failed', 'lingocanvas' ),
					'saving'        => __( 'Saving…', 'lingocanvas' ),
					'saved'         => __( 'Saved', 'lingocanvas' ),
					'failed'        => __( 'Save error', 'lingocanvas' ),
					'deleting'      => __( 'Deleting…', 'lingocanvas' ),
					'confirmDelete' => __( 'Delete the translation of this string?', 'lingocanvas' ),
					'translating'   => __( 'Translating with AI…', 'lingocanvas' ),
					'aiSuggested'   => __( 'Suggested by AI — review and save', 'lingocanvas' ),
					'aiFailed'      => __( 'AI could not translate', 'lingocanvas' ),
				),
			)
		);
	}

	/**
	 * Выводит страницу.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$secondary = $this->settings->secondary();

		if ( array() === $secondary ) {
			printf(
				'<div class="wrap"><h1>%s</h1><div class="notice notice-warning"><p>%s</p></div></div>',
				esc_html__( 'String translation', 'lingocanvas' ),
				esc_html__( 'First add at least one additional language on the “Languages” page.', 'lingocanvas' )
			);

			return;
		}

		$filters = $this->readFilters( $secondary );
		$tab     = self::parseTab( $this->rawTab() );

		?>
		<div class="wrap wp-mlp-strings lingocanvas-ui mlp-accent-<?php echo esc_attr( Settings::sanitizeProvider( $this->settings->provider(), Settings::PROVIDER_OPENAI ) ); ?>">
			<h1><?php esc_html_e( 'String translation', 'lingocanvas' ); ?></h1>

			<?php $this->renderTabs( $tab, $filters['locale'] ); ?>
			<?php echo wp_kses( $this->progressHtml( $tab, $filters['locale'], $filters['scope'] ), AllowedHtml::progressStrip() ); ?>
			<?php $this->renderPurgeNotice(); ?>
			<?php $this->renderAiNotice(); ?>

			<?php $this->renderCleanNotice(); ?>

			<?php if ( self::TAB_INTERFACE === $tab ) : ?>
				<?php $this->renderInterfaceTab( $secondary[ $filters['locale'] ], $secondary, $filters ); ?>
			<?php else : ?>
				<?php $this->renderStringsTab( $tab, $secondary, $filters ); ?>
			<?php endif; ?>

			<?php $this->renderCleanForm( $tab, $filters['locale'] ); ?>
		</div>
		<?php
	}

	/**
	 * "Translated N of M" strip for the selected language of the current tab.
	 *
	 * Reuses SourceRepository::paginate() with one row per page: two COUNT queries (all strings
	 * and strings without a translation) for the selected language only, not for every language.
	 * The "Interface" tab is skipped: its strings come from language packs, "translated" means
	 * something else there.
	 *
	 * @param string $tab    Current tab.
	 * @param string $locale Selected language.
	 * @param string $scope  Current scope filter; only SCOPE_ANY affects the strip (hidden pages are counted then).
	 * @return string Escaped markup (pass through wp_kses with AllowedHtml::progressStrip()), empty when not shown.
	 */
	private function progressHtml( string $tab, string $locale, string $scope = SourceRepository::SCOPE_ALL ): string {
		if ( self::TAB_INTERFACE === $tab ) {
			return '';
		}

		if ( self::TAB_SEO === $tab ) {
			$type = SourceRepository::TYPE_SEO;
		} elseif ( self::TAB_LINKS === $tab ) {
			$type = SourceRepository::TYPE_LINK;
		} else {
			$type = SourceRepository::TYPE_CONTENT;
		}

		// The strip is always site-wide, so only "including hidden" changes what it counts.
		$base  = array(
			'locale'           => $locale,
			'type'             => $type,
			'per_page'         => 1,
			'visible_meta_key' => $this->visibleMetaKey(
				$locale,
				SourceRepository::SCOPE_ANY === $scope ? SourceRepository::SCOPE_ANY : SourceRepository::SCOPE_ALL
			),
		);
		$total = (int) $this->sources->paginate( $base )['total'];

		if ( $total < 1 ) {
			return '';
		}

		$missing = (int) $this->sources->paginate( array_merge( $base, array( 'status' => TranslationStatus::MISSING ) ) )['total'];

		return self::progressMarkup( max( 0, $total - $missing ), $total );
	}

	/**
	 * Post meta key that limits the list to pages shown in the language, or '' when
	 * the filter does not apply (automatic mode, "including hidden", a specific post).
	 *
	 * @param string $locale Selected language.
	 * @param string $scope  Current scope filter.
	 */
	private function visibleMetaKey( string $locale, string $scope ): string {
		if ( ! $this->settings->isManualPostVisibility()
			|| SourceRepository::SCOPE_ANY === $scope
			|| SourceRepository::SCOPE_OBJECT === $scope
		) {
			return '';
		}

		return PostLanguageVisibility::metaKey( $locale );
	}

	/**
	 * Markup of the progress strip. Pure function; all values are numbers or escaped text.
	 *
	 * @param int $done  Translated strings.
	 * @param int $total All strings.
	 */
	public static function progressMarkup( int $done, int $total ): string {
		$done  = max( 0, min( $done, $total ) );
		$label = sprintf(
			/* translators: 1: number of translated strings, 2: total number of strings */
			__( 'Translated %1$s of %2$s', 'lingocanvas' ),
			number_format_i18n( $done ),
			number_format_i18n( $total )
		);

		return '<div class="mlp-progress-strip" role="group">'
			. '<span class="mlp-progress-strip__label">' . esc_html( $label ) . '</span>'
			. '<progress class="mlp-progress" max="' . esc_attr( (string) $total ) . '" value="' . esc_attr( (string) $done ) . '" aria-label="' . esc_attr( $label ) . '"></progress>'
			. '</div>';
	}

	/**
	 * Вкладка «Интерфейс» — делегируется отдельному экрану: у gettext-строк
	 * свои колонки (домен, контекст, официальный перевод) и свои фильтры.
	 *
	 * @param Language                                                                                     $language Целевой язык.
	 * @param array{locale: string, status: string, search: string, domain: string, page: int} $filters  Текущие фильтры.
	 */
	private function renderInterfaceTab( Language $language, array $secondary, array $filters ): void {
		$this->interface->render(
			$language,
			$secondary,
			array(
				'domain' => $filters['domain'],
				'status' => $filters['status'],
				'search' => $filters['search'],
				'page'   => $filters['page'],
			),
			self::PER_PAGE,
			function ( int $total, int $page ) use ( $filters ): void {
				$filters['page'] = $page;

				$this->renderTableNav( $total, $filters, 'top' );
			}
		);
	}

	/**
	 * Вкладки «Контент» и «SEO/GEO» — один и тот же список строк из DOM,
	 * отличается только тем, какие виды строк в него попадают.
	 *
	 * @param string                                                                                       $tab       Текущая вкладка.
	 * @param array<string, Language>                                                                      $secondary Дополнительные языки.
	 * @param array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int} $filters Текущие фильтры.
	 */
	private function renderStringsTab( string $tab, array $secondary, array $filters ): void {
		/*
		 * Вкладка решает, какие виды строк показывать, а не пользователь:
		 * SEO/GEO и строки интерфейса живут на своих экранах, и «все типы»
		 * на вкладке «Контент» означает «всё содержимое», а не буквально всё.
		 */
		if ( self::TAB_SEO === $tab ) {
			$type = SourceRepository::TYPE_SEO;
		} elseif ( self::TAB_LINKS === $tab ) {
			$type = SourceRepository::TYPE_LINK;
		} else {
			$type = '' !== $filters['type'] ? $filters['type'] : SourceRepository::TYPE_CONTENT;
		}

		$result = $this->sources->paginate(
			array(
				'locale'    => $filters['locale'],
				'status'    => $filters['status'],
				'search'    => $filters['search'],
				'scope'     => $filters['scope'],
				'object_id' => $filters['object_id'],
				'type'      => $type,
				'page'      => $filters['page'],
				'per_page'  => self::PER_PAGE,
				'visible_meta_key' => $this->visibleMetaKey( $filters['locale'], $filters['scope'] ),
			)
		);

		?>
		<p class="description">
			<?php if ( self::TAB_SEO === $tab ) : ?>
				<?php esc_html_e( 'Fields for search engines and social previews: meta description, Open Graph, Twitter Card and JSON-LD text fields. They are not visible on the page itself — Google and messengers read them when someone shares a link.', 'lingocanvas' ); ?>
				<br>
				<?php esc_html_e( 'You do not need to translate the post title here: it is shared with the H1 and is translated once in the “Content” tab.', 'lingocanvas' ); ?>
			<?php elseif ( self::TAB_LINKS === $tab ) : ?>
				<?php esc_html_e( 'Where links lead in this language. On the left is the address from the original; on the right you can set a different one: for example, point the Bulgarian button to a Bulgarian landing page and the English one to an English page.', 'lingocanvas' ); ?>
				<br>
				<?php esc_html_e( 'Leave the field empty — the link stays as is and gets the language prefix automatically, as before. Fill it in only where the address must differ.', 'lingocanvas' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'What you wrote yourself: post and page text, titles, menu items, image captions, widget texts. This is the main tab — start here.', 'lingocanvas' ); ?>
				<br>
				<?php esc_html_e( 'Strings do not appear here right away: the plugin learns a page’s text only when the page is actually displayed. Open the page in an additional language and its strings will show up in the list.', 'lingocanvas' ); ?>
			<?php endif; ?>
		</p>

		<?php $this->renderFilters( $secondary, $filters, $result['total'], $tab ); ?>
		<?php $this->renderTableNav( $result['total'], $filters, 'top' ); ?>

		<table class="widefat striped wp-mlp-table">
			<thead>
				<tr>
					<th scope="col" class="wp-mlp-col-source"><?php esc_html_e( 'Source string', 'lingocanvas' ); ?></th>
					<th scope="col" class="wp-mlp-col-kind"><?php esc_html_e( 'Type', 'lingocanvas' ); ?></th>
					<th scope="col" class="wp-mlp-col-translation"><?php esc_html_e( 'Translation', 'lingocanvas' ); ?></th>
					<th scope="col" class="wp-mlp-col-status"><?php esc_html_e( 'Status', 'lingocanvas' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( array() === $result['items'] ) : ?>
					<tr>
						<td colspan="4"><?php esc_html_e( 'No strings found.', 'lingocanvas' ); ?></td>
					</tr>
				<?php endif; ?>

				<?php foreach ( $result['items'] as $row ) : ?>
					<?php $this->renderRow( $row, $filters['locale'] ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php $this->renderTableNav( $result['total'], $filters, 'bottom' ); ?>
		<?php
	}

	/**
	 * Кнопка чистки собранных строк интерфейса.
	 *
	 * @param string $locale Текущий язык — вернуться на ту же вкладку.
	 */
	private function renderCleanForm( string $tab, string $locale ): void {
		$isInterface = self::TAB_INTERFACE === $tab;
		$count       = $isInterface
			? $this->gettext->countUntranslated()
			: $this->sources->countUntranslated( self::cleanableKinds( $tab ) );

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wp-mlp-purge">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CLEAN_GETTEXT ); ?>">
			<input type="hidden" name="lingocanvas_locale" value="<?php echo esc_attr( $locale ); ?>">
			<input type="hidden" name="lingocanvas_tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php wp_nonce_field( self::ACTION_CLEAN_GETTEXT ); ?>

			<button type="submit" class="button" <?php disabled( 0 === $count ); ?>
				data-lingocanvas-confirm="<?php echo esc_attr( sprintf( /* translators: %s: number of strings */ __( 'Delete %s strings without a translation? Translations will not be affected; the strings will come back if you open these pages again.', 'lingocanvas' ), number_format_i18n( $count ) ) ); ?>">
				<?php echo esc_html( sprintf( /* translators: %s: number of strings */ __( 'Delete strings without a translation (%s)', 'lingocanvas' ), number_format_i18n( $count ) ) ); ?>
			</button>
			<span class="description">
				<?php if ( $isInterface ) : ?>
					<?php esc_html_e( 'Useful if the list got cluttered with strings collected before the language pack was installed. Strings with your translation are not deleted.', 'lingocanvas' ); ?>
				<?php elseif ( self::TAB_LINKS === $tab ) : ?>
					<?php esc_html_e( 'Removes link addresses only. Useful if the list got cluttered with technical addresses (for example, collected before this update). Links with your translation are not deleted.', 'lingocanvas' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Cleans up “Content” and “SEO/GEO” at once — they live in one table. Useful if interface strings collected before the “Interface” tab existed ended up in the list. Translated strings are not deleted; the rest will be collected again.', 'lingocanvas' ); ?>
				<?php endif; ?>
			</span>
		</form>
		<?php
	}

	/**
	 * Сообщение о результате чистки.
	 */
	private function renderCleanNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- только чтение счётчика из URL.
		if ( ! isset( $_GET['lingocanvas-cleaned'] ) ) {
			return;
		}

		$deleted = absint( wp_unslash( $_GET['lingocanvas-cleaned'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of deleted strings */
					__( 'Strings deleted: %s.', 'lingocanvas' ),
					number_format_i18n( $deleted )
				)
			)
		);
	}

	/**
	 * Переключатель вкладок в оформлении ядра WordPress.
	 *
	 * @param string $current Текущая вкладка.
	 * @param string $locale  Выбранный язык — переносится между вкладками.
	 */
	private function renderTabs( string $current, string $locale ): void {
		$tabs = array(
			self::TAB_CONTENT   => __( 'Content', 'lingocanvas' ),
			self::TAB_SEO       => __( 'SEO/GEO', 'lingocanvas' ),
			self::TAB_INTERFACE => __( 'Interface', 'lingocanvas' ),
			self::TAB_LINKS     => __( 'Links', 'lingocanvas' ),
		);

		echo '<nav class="nav-tab-wrapper wp-clearfix">';

		foreach ( $tabs as $tab => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url(
					add_query_arg(
						array(
							'page'       => self::MENU_SLUG,
							'lingocanvas_tab'    => $tab,
							'lingocanvas_locale' => $locale,
						),
						admin_url( 'admin.php' )
					)
				),
				esc_attr( $tab === $current ? ' nav-tab-active' : '' ),
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * Сырое значение вкладки из адресной строки.
	 */
	private function rawTab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- значение проходит через allowlist.
		return isset( $_GET['lingocanvas_tab'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_tab'] ) ) : '';
	}

	/**
	 * Проверяет значение вкладки по allowlist. Чистая функция.
	 *
	 * @param string $value Сырое значение параметра.
	 */
	public static function parseTab( string $value ): string {
		$allowed = array( self::TAB_CONTENT, self::TAB_SEO, self::TAB_INTERFACE, self::TAB_LINKS );

		return in_array( $value, $allowed, true ) ? $value : self::TAB_CONTENT;
	}

	/**
	 * Строка таблицы.
	 *
	 * @param array<string, mixed> $row    Данные строки.
	 * @param string               $locale Целевой язык.
	 */
	/**
	 * Строка списка — это адрес ссылки (`href`). Чистая функция.
	 *
	 * Языковой модели такую строку не показываем: она переводит то, что
	 * видит, — `/o-nas/` станет `/about-us/`, параметры перемешаются, и
	 * ссылка молча поведёт в никуда, а перевод будет выглядеть успешным
	 * (та же причина, что и в PostTranslationController::isLinkTarget() и
	 * в редакторе — см. assets/editor.js). Список строк отдаёт кнопку на
	 * каждой строке отдельно от одиночного редактора, поэтому проверка
	 * нужна и здесь.
	 *
	 * @param array<string, mixed> $row Строка из SourceRepository::paginate().
	 */
	public static function isLinkRow( array $row ): bool {
		return Segment::KIND_ATTRIBUTE === (string) ( $row['kind'] ?? '' )
			&& 'href' === (string) ( $row['attribute_name'] ?? '' );
	}

	private function renderRow( array $row, string $locale ): void {
		$status = (string) ( $row['status'] ?? '' );
		$text   = (string) ( $row['translated_text'] ?? '' );

		if ( '' === $text ) {
			$status = TranslationStatus::MISSING;
		}

		$isLink = self::isLinkRow( $row );

		?>
		<tr>
			<td class="wp-mlp-col-source"><?php echo esc_html( (string) $row['source_text'] ); ?></td>
			<td class="wp-mlp-col-kind">
				<?php
				echo esc_html(
					$this->kindLabel(
						(string) $row['kind'],
						isset( $row['attribute_name'] ) && '' !== (string) $row['attribute_name'] ? (string) $row['attribute_name'] : null
					)
				);
				?>
			</td>
			<td class="wp-mlp-col-translation">
				<label class="screen-reader-text" for="mlp-input-<?php echo esc_attr( (string) $row['id'] ); ?>">
					<?php esc_html_e( 'Translation', 'lingocanvas' ); ?>
				</label>
				<textarea
					id="mlp-input-<?php echo esc_attr( (string) $row['id'] ); ?>"
					class="wp-mlp-input"
					rows="2"
					data-source-id="<?php echo esc_attr( (string) $row['id'] ); ?>"
					data-locale="<?php echo esc_attr( $locale ); ?>"><?php echo esc_textarea( $text ); ?></textarea>
				<button type="button" class="button button-secondary wp-mlp-save">
					<?php esc_html_e( 'Save', 'lingocanvas' ); ?>
				</button>
				<?php if ( $this->providers->isReady() && ! $isLink ) : ?>
					<button type="button" class="button wp-mlp-translate"
						title="<?php esc_attr_e( 'Fill the field with an AI translation — does not save automatically', 'lingocanvas' ); ?>">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php esc_html_e( 'Translate with AI', 'lingocanvas' ); ?>
					</button>
				<?php endif; ?>
				<?php if ( '' !== $text ) : ?>
					<button type="button" class="button-link wp-mlp-delete"
						title="<?php esc_attr_e( 'Delete translation', 'lingocanvas' ); ?>">
						<?php esc_html_e( 'Delete', 'lingocanvas' ); ?>
					</button>
				<?php endif; ?>
			</td>
			<td class="wp-mlp-col-status">
				<span class="wp-mlp-status wp-mlp-status--<?php echo esc_attr( $status ); ?>">
					<?php echo esc_html( TranslationStatus::label( $status ) ); ?>
				</span>
			</td>
		</tr>
		<?php
	}

	/**
	 * Фильтры над таблицей.
	 *
	 * @param array<string, Language>                                     $secondary Дополнительные языки.
	 * @param array{locale: string, status: string, search: string, page: int} $filters Текущие фильтры.
	 * @param int                                                         $total     Всего строк.
	 */
	private function renderFilters( array $secondary, array $filters, int $total, string $tab = self::TAB_CONTENT ): void {
		?>
		<div class="mlp-panel mlp-panel--filters mlp-panel--toolbar">
		<form method="get" class="wp-mlp-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
			<input type="hidden" name="lingocanvas_tab" value="<?php echo esc_attr( $tab ); ?>">

			<label for="mlp-locale" class="screen-reader-text"><?php esc_html_e( 'Language', 'lingocanvas' ); ?></label>
			<select name="lingocanvas_locale" id="mlp-locale">
				<?php foreach ( $secondary as $language ) : ?>
					<option value="<?php echo esc_attr( $language->locale ); ?>" <?php selected( $language->locale, $filters['locale'] ); ?>>
						<?php echo esc_html( sprintf( '%s (%s)', $language->label, $language->locale ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label for="mlp-status" class="screen-reader-text"><?php esc_html_e( 'Status', 'lingocanvas' ); ?></label>
			<select name="lingocanvas_status" id="mlp-status">
				<option value=""><?php esc_html_e( 'All statuses', 'lingocanvas' ); ?></option>
				<?php foreach ( TranslationStatus::all() as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $status, $filters['status'] ); ?>>
						<?php echo esc_html( TranslationStatus::label( $status ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<?php
			$scopeTitle = SourceRepository::SCOPE_OBJECT === $filters['scope'] && $filters['object_id'] > 0
				? trim( wp_strip_all_tags( (string) get_the_title( $filters['object_id'] ) ) )
				: '';
			// Разметка собрана и экранирована внутри scopeControlHtml().
			echo wp_kses( self::scopeControlHtml( $filters['scope'], $filters['object_id'], $scopeTitle, $this->settings->isManualPostVisibility() ), AllowedHtml::scopeControl() );
			?>

			<?php if ( self::TAB_SEO !== $tab && self::TAB_LINKS !== $tab ) : ?>
				<?php /* На SEO/GEO и «Ссылках» выбирать нечего: вкладка сама и есть тип. */ ?>
				<label for="mlp-type" class="screen-reader-text"><?php esc_html_e( 'String type', 'lingocanvas' ); ?></label>
				<select name="lingocanvas_type" id="mlp-type">
					<option value=""><?php esc_html_e( 'All content', 'lingocanvas' ); ?></option>
					<option value="<?php echo esc_attr( SourceRepository::TYPE_TEXT ); ?>" <?php selected( SourceRepository::TYPE_TEXT, $filters['type'] ); ?>>
						<?php esc_html_e( 'Text', 'lingocanvas' ); ?>
					</option>
					<option value="<?php echo esc_attr( SourceRepository::TYPE_ATTRIBUTE ); ?>" <?php selected( SourceRepository::TYPE_ATTRIBUTE, $filters['type'] ); ?>>
						<?php esc_html_e( 'Attribute (alt, title, placeholder)', 'lingocanvas' ); ?>
					</option>
					<option value="<?php echo esc_attr( SourceRepository::TYPE_BLOCK ); ?>" <?php selected( SourceRepository::TYPE_BLOCK, $filters['type'] ); ?>>
						<?php esc_html_e( 'Block (paragraph with markup)', 'lingocanvas' ); ?>
					</option>
				</select>
			<?php endif; ?>

			<label for="mlp-search" class="screen-reader-text"><?php esc_html_e( 'Search', 'lingocanvas' ); ?></label>
			<input type="search" name="s" id="mlp-search" value="<?php echo esc_attr( $filters['search'] ); ?>"
				placeholder="<?php esc_attr_e( 'Search the source and the translation', 'lingocanvas' ); ?>"
				title="<?php esc_attr_e( '* — any characters: *blog/en/ means “ends with”, blog/en/* means “starts with”. More details in “Help” at the top right.', 'lingocanvas' ); ?>">

			<?php submit_button( __( 'Show', 'lingocanvas' ), 'secondary', '', false ); ?>

			<span class="wp-mlp-total">
				<?php
				printf(
					/* translators: %s: number of strings */
					esc_html__( 'Strings found: %s', 'lingocanvas' ),
					esc_html( number_format_i18n( $total ) )
				);
				?>
			</span>
		</form>

		<?php if ( '' !== $this->visibleMetaKey( $filters['locale'], $filters['scope'] ) ) : ?>
			<p class="description">
				<?php esc_html_e( 'Strings from pages that are not shown in this language are hidden.', 'lingocanvas' ); ?>
				<a href="<?php echo esc_url( $this->filteredUrl( array_merge( $filters, array( 'scope' => SourceRepository::SCOPE_ANY ) ), 1 ) ); ?>"><?php esc_html_e( 'Show them too', 'lingocanvas' ); ?></a>
			</p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wp-mlp-purge">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PURGE ); ?>">
			<input type="hidden" name="lingocanvas_locale" value="<?php echo esc_attr( $filters['locale'] ); ?>">
			<?php wp_nonce_field( self::ACTION_PURGE ); ?>

			<button type="submit" class="button button-link-delete"
				data-lingocanvas-confirm="<?php echo esc_attr( $this->purgeConfirmation( $secondary, $filters['locale'] ) ); ?>">
				<?php
				printf(
					/* translators: %s: language code */
					esc_html__( 'Delete all translations for the language “%s”', 'lingocanvas' ),
					esc_html( $filters['locale'] )
				);
				?>
			</button>
			<span class="description">
				<?php esc_html_e( 'Source strings will stay — only translations into this language will be deleted.', 'lingocanvas' ); ?>
			</span>
		</form>
		</div>
		<?php
	}

	/**
	 * Текст подтверждения для массового удаления.
	 *
	 * @param array<string, Language> $secondary Дополнительные языки.
	 * @param string                  $locale    Выбранный язык.
	 */
	private function purgeConfirmation( array $secondary, string $locale ): string {
		$label = $secondary[ $locale ]->label ?? $locale;

		return sprintf(
			/* translators: 1: language label, 2: language code */
			__( 'Delete ALL translations for the language “%1$s” (%2$s)? This action cannot be undone.', 'lingocanvas' ),
			$label,
			$locale
		);
	}

	/**
	 * Объясняет, почему кнопки «Перевести с ИИ» нет.
	 *
	 * Сообщение обязано называть недостающее поле поимённо. Общая фраза
	 * «ключ не настроен» уже один раз отправила владельца сайта проверять
	 * ключ, который на самом деле был сохранён, — не хватало модели.
	 */
	private function renderAiNotice(): void {
		$missing = $this->providers->missing();

		if ( array() === $missing ) {
			return;
		}

		$active = $this->providers->activeOwnKeyProvider();

		if ( Settings::PROVIDER_DEEPSEEK === $active ) {
			$keyName   = _x( 'DeepSeek key', 'mid-sentence', 'lingocanvas' );
			$modelName = _x( 'DeepSeek model', 'mid-sentence', 'lingocanvas' );
		} elseif ( Settings::PROVIDER_OPENROUTER === $active ) {
			$keyName   = _x( 'OpenRouter key', 'mid-sentence', 'lingocanvas' );
			$modelName = _x( 'OpenRouter model', 'mid-sentence', 'lingocanvas' );
		} else {
			$keyName   = _x( 'OpenAI key', 'mid-sentence', 'lingocanvas' );
			$modelName = _x( 'OpenAI model', 'mid-sentence', 'lingocanvas' );
		}

		$names = array(
			ProviderFactory::FIELD_KEY   => $keyName,
			ProviderFactory::FIELD_MODEL => $modelName,
			ProviderFactory::FIELD_CLOUD_TOKEN   => _x( 'connection to LingoCanvas Cloud', 'mid-sentence', 'lingocanvas' ),
			ProviderFactory::FIELD_CLOUD_CONSENT => _x( 'consent to send texts to LingoCanvas Cloud', 'mid-sentence', 'lingocanvas' ),
		);

		$cloudMissing = array() !== array_intersect( $missing, array( ProviderFactory::FIELD_CLOUD_TOKEN, ProviderFactory::FIELD_CLOUD_CONSENT ) );
		$settingsUrl  = admin_url( 'admin.php?page=' . AiSettingsPage::MENU_SLUG ) . ( $cloudMissing ? '#' . CloudSection::ANCHOR : '' );

		$labels = array();

		foreach ( $missing as $field ) {
			$labels[] = $names[ $field ] ?? $field;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			wp_kses(
				sprintf(
					/* translators: 1: comma-separated list of missing fields, 2: link to the settings page */
					__( 'The “Translate with AI” button is not available: missing — %1$s. Fill it in on the %2$s page.', 'lingocanvas' ),
					'<strong>' . esc_html( implode( ', ', $labels ) ) . '</strong>',
					'<a href="' . esc_url( $settingsUrl ) . '">' . esc_html__( 'Multilingual → AI translation', 'lingocanvas' ) . '</a>'
				),
				array(
					'a'      => array( 'href' => array() ),
					'strong' => array(),
				)
			)
		);
	}

	/**
	 * Сообщение о результате массового удаления.
	 */
	private function renderPurgeNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- только чтение счётчика из URL.
		if ( ! isset( $_GET['lingocanvas-purged'] ) ) {
			return;
		}

		$deleted = absint( wp_unslash( $_GET['lingocanvas-purged'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of deleted translations */
					__( 'Translations deleted: %s.', 'lingocanvas' ),
					number_format_i18n( $deleted )
				)
			)
		);
	}

	/**
	 * Постраничная навигация в оформлении списков WordPress.
	 *
	 * Раньше здесь был голый `paginate_links()`: ссылки шли слитно, без
	 * отступов и без указания текущей страницы, и попасть по нужной цифре
	 * было тяжело. Разметка ниже повторяет структуру `WP_List_Table`, поэтому
	 * подхватывает стили ядра и даёт кнопки перехода плюс поле с номером.
	 *
	 * @param int                                                                                          $total    Всего строк.
	 * @param array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int} $filters  Текущие фильтры.
	 * @param string                                                                                       $position `top` или `bottom`.
	 */
	private function renderTableNav( int $total, array $filters, string $position ): void {
		$pages   = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$current = min( max( 1, $filters['page'] ), $pages );

		?>
		<div class="tablenav <?php echo esc_attr( $position ); ?>">
			<div class="tablenav-pages<?php echo esc_attr( $pages < 2 ? ' one-page' : '' ); ?>">
				<span class="displaying-num">
					<?php
					printf(
						esc_html( /* translators: %s: number of strings. */ _n( '%s string', '%s strings', $total, 'lingocanvas' ) ),
						esc_html( number_format_i18n( $total ) )
					);
					?>
				</span>

				<?php if ( $pages > 1 ) : ?>
					<span class="pagination-links">
						<?php
						$this->renderPageLink( '&laquo;', 1, $filters, $current > 1, 'first-page' );
						$this->renderPageLink( '&lsaquo;', $current - 1, $filters, $current > 1, 'prev-page' );
						?>

						<span class="paging-input">
							<form method="get" class="wp-mlp-paging-form">
								<?php $this->renderHiddenFilters( $filters ); ?>
								<label class="screen-reader-text" for="mlp-page-<?php echo esc_attr( $position ); ?>">
									<?php esc_html_e( 'Current page', 'lingocanvas' ); ?>
								</label>
								<input class="current-page" id="mlp-page-<?php echo esc_attr( $position ); ?>"
									type="number" name="paged" min="1" max="<?php echo esc_attr( (string) $pages ); ?>"
									value="<?php echo esc_attr( (string) $current ); ?>" size="2">
								<span class="tablenav-paging-text">
									<?php esc_html_x( 'of', 'pagination: page X of Y', 'lingocanvas' ); ?>
									<span class="total-pages"><?php echo esc_html( number_format_i18n( $pages ) ); ?></span>
								</span>
							</form>
						</span>

						<?php
						$this->renderPageLink( '&rsaquo;', $current + 1, $filters, $current < $pages, 'next-page' );
						$this->renderPageLink( '&raquo;', $pages, $filters, $current < $pages, 'last-page' );
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Кнопка перехода на страницу списка.
	 *
	 * @param string                                                                                       $label   Символ на кнопке.
	 * @param int                                                                                          $page    Целевая страница.
	 * @param array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int} $filters Текущие фильтры.
	 * @param bool                                                                                         $enabled Активна ли кнопка.
	 * @param string                                                                                       $class   Класс кнопки из ядра.
	 */
	private function renderPageLink( string $label, int $page, array $filters, bool $enabled, string $class ): void {
		if ( ! $enabled ) {
			printf(
				'<span class="tablenav-pages-navspan button disabled" aria-hidden="true">%s</span>',
				esc_html( html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) )
			);

			return;
		}

		printf(
			'<a class="%1$s button" href="%2$s">%3$s</a>',
			esc_attr( $class ),
			esc_url( $this->filteredUrl( $filters, $page ) ),
			esc_html( html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) )
		);
	}

	/**
	 * Адрес страницы списка с сохранением всех фильтров.
	 *
	 * @param array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int} $filters Текущие фильтры.
	 * @param int                                                                                                       $page    Целевая страница.
	 */
	private function filteredUrl( array $filters, int $page ): string {
		return add_query_arg(
			array(
				'page'       => self::MENU_SLUG,
				'lingocanvas_tab'    => self::parseTab( $this->rawTab() ),
				'lingocanvas_locale' => $filters['locale'],
				'lingocanvas_status' => $filters['status'],
				'lingocanvas_scope'  => self::scopeValue( $filters ),
				'lingocanvas_type'   => $filters['type'],
				'lingocanvas_domain' => $filters['domain'] ?? '',
				's'          => $filters['search'],
				'paged'      => (string) max( 1, $page ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Значение фильтра области в том же виде, в каком его отдаёт `<select>`.
	 *
	 * Один формат и для формы, и для ссылок пагинации: иначе при переходе
	 * на вторую страницу выбранная запись потерялась бы.
	 *
	 * @param array{scope: string, object_id: int} $filters Текущие фильтры.
	 */
	private static function scopeValue( array $filters ): string {
		if ( SourceRepository::SCOPE_OBJECT === $filters['scope'] && $filters['object_id'] > 0 ) {
			return SourceRepository::SCOPE_OBJECT . ':' . $filters['object_id'];
		}

		return in_array( $filters['scope'], array( SourceRepository::SCOPE_GLOBAL, SourceRepository::SCOPE_ANY ), true )
			? $filters['scope']
			: '';
	}

	/**
	 * Разметка фильтра «Где встречается»: список из трёх пунктов и поле поиска записи.
	 *
	 * Записи в список не выводятся (на сайте их могут быть тысячи): запись
	 * ищется через REST `lingocanvas/v1/editor/pages`, а выбранная записывается в
	 * значение пункта «Отдельная запись…» скриптом admin.js. Так форма
	 * отправляет один-единственный `lingocanvas_scope`, а без JS «Весь сайт» и
	 * «Общие элементы» работают как раньше. Чистая функция.
	 *
	 * @param string $scope    Название области (`SourceRepository::SCOPE_*`).
	 * @param int    $objectId Идентификатор записи для области «запись».
	 * @param string $title    Заголовок выбранной записи для поля поиска.
	 * @param bool   $manual   Manual post visibility mode: adds the "including hidden pages" option.
	 */
	public static function scopeControlHtml( string $scope, int $objectId, string $title, bool $manual = false ): string {
		$isObject    = SourceRepository::SCOPE_OBJECT === $scope && $objectId > 0;
		$isAny       = $manual && SourceRepository::SCOPE_ANY === $scope;
		$objectValue = SourceRepository::SCOPE_OBJECT . ':' . ( $isObject ? (string) $objectId : '' );
		$selected    = static fn( bool $on ): string => $on ? ' selected="selected"' : '';

		$html  = '<label for="mlp-scope" class="screen-reader-text">' . esc_html__( 'Where it appears', 'lingocanvas' ) . '</label>';
		$html .= '<select name="lingocanvas_scope" id="mlp-scope">';
		$wholeSite = $manual ? __( 'Whole site (pages shown in this language)', 'lingocanvas' ) : __( 'Whole site', 'lingocanvas' );
		$html     .= '<option value=""' . $selected( ! $isObject && ! $isAny && SourceRepository::SCOPE_GLOBAL !== $scope ) . '>' . esc_html( $wholeSite ) . '</option>';

		if ( $manual ) {
			$html .= '<option value="' . esc_attr( SourceRepository::SCOPE_ANY ) . '"' . $selected( $isAny ) . '>'
				. esc_html__( 'Whole site, including pages hidden in this language', 'lingocanvas' ) . '</option>';
		}

		$html .= '<option value="' . esc_attr( SourceRepository::SCOPE_GLOBAL ) . '"' . $selected( SourceRepository::SCOPE_GLOBAL === $scope ) . '>'
			. esc_html__( 'Shared elements (menu, header, footer)', 'lingocanvas' ) . '</option>';
		$html .= '<option value="' . esc_attr( $objectValue ) . '" data-lingocanvas-object="1"' . $selected( $isObject ) . '>'
			. esc_html__( 'A specific post…', 'lingocanvas' ) . '</option>';
		$html .= '</select>';

		$html .= '<span class="wp-mlp-scope-picker wp-mlp-editor-picker" id="mlp-scope-picker"' . ( $isObject ? '' : ' hidden' ) . '>';
		$html .= '<input type="text" id="mlp-scope-search" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="mlp-scope-list"'
			. ' value="' . esc_attr( $isObject ? $title : '' ) . '"'
			. ' placeholder="' . esc_attr( __( 'Start typing a post title', 'lingocanvas' ) ) . '">';
		$html .= '<ul class="wp-mlp-editor-picker__list" id="mlp-scope-list" role="listbox" hidden></ul>';
		$html .= '</span>';

		return $html;
	}

	/**
	 * Из публичных типов записей — те, что достойны своей строки в списке
	 * «Где встречается». Чистая функция.
	 *
	 * `attachment` — единственное системное исключение: вложения
	 * зарегистрированы публичными (у них есть собственный адрес страницы),
	 * но выбирать медиафайл как «запись, где искать строки» не имеет
	 * смысла — там нет вашего текста, только файл.
	 *
	 * @param list<string> $publicPostTypes Результат `get_post_types(['public' => true])`.
	 * @return list<string>
	 */
	public static function scopeDropdownPostTypes( array $publicPostTypes ): array {
		return array_values( array_diff( $publicPostTypes, array( 'attachment' ) ) );
	}

	/**
	 * Скрытые поля, сохраняющие фильтры при переходе по страницам.
	 *
	 * @param array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int} $filters Текущие фильтры.
	 */
	private function renderHiddenFilters( array $filters ): void {
		$fields = array(
			'page'       => self::MENU_SLUG,
			'lingocanvas_tab'    => self::parseTab( $this->rawTab() ),
			'lingocanvas_locale' => $filters['locale'],
			'lingocanvas_status' => $filters['status'],
			'lingocanvas_scope'  => self::scopeValue( $filters ),
			'lingocanvas_type'   => $filters['type'],
			'lingocanvas_domain' => $filters['domain'] ?? '',
			's'          => $filters['search'],
		);

		foreach ( $fields as $name => $value ) {
			printf(
				'<input type="hidden" name="%s" value="%s">',
				esc_attr( $name ),
				esc_attr( (string) $value )
			);
		}
	}

	/**
	 * Читает фильтры из адресной строки.
	 *
	 * @param array<string, Language> $secondary Дополнительные языки.
	 * @return array{locale: string, status: string, search: string, scope: string, object_id: int, type: string, page: int}
	 */
	private function readFilters( array $secondary ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- фильтры только читают данные.
		$locale = isset( $_GET['lingocanvas_locale'] ) ? Locale::normalize( sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_locale'] ) ) ) : '';
		$status = isset( $_GET['lingocanvas_status'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$scope  = isset( $_GET['lingocanvas_scope'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_scope'] ) ) : '';
		$type   = isset( $_GET['lingocanvas_type'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_type'] ) ) : '';
		$domain = isset( $_GET['lingocanvas_domain'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['lingocanvas_domain'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! isset( $secondary[ $locale ] ) ) {
			$locale = (string) array_key_first( $secondary );
		}

		list( $scopeName, $objectId ) = self::parseScope( $scope );

		/*
		 * Статус на вкладке «Интерфейс» свой: там фильтруют не по стадии
		 * готовности перевода, а по тому, есть ли вообще наше
		 * переопределение поверх языкового пакета.
		 */
		$isInterface = self::TAB_INTERFACE === self::parseTab( $this->rawTab() );

		return array(
			'locale'    => $locale,
			'status'    => $this->parseStatus( $status, $isInterface ),
			'search'    => $search,
			'scope'     => $scopeName,
			'object_id' => $objectId,
			'type'      => self::parseType( $type ),
			'domain'    => $domain,
			'page'      => max( 1, $page ),
		);
	}

	/**
	 * Проверяет значение фильтра статуса по allowlist нужной вкладки.
	 *
	 * @param string $value       Сырое значение параметра.
	 * @param bool   $isInterface Вкладка «Интерфейс» — у неё свои статусы.
	 */
	private function parseStatus( string $value, bool $isInterface ): string {
		if ( $isInterface ) {
			$allowed = array( GettextRepository::STATUS_MISSING, GettextRepository::STATUS_OVERRIDDEN );

			return in_array( $value, $allowed, true ) ? $value : '';
		}

		return TranslationStatus::isValid( $value ) ? $value : '';
	}

	/**
	 * Проверяет значение фильтра типа. Чистая функция.
	 *
	 * Значение приходит из адресной строки, поэтому всё, чего нет в
	 * allowlist, схлопывается в «любой тип» — так же, как parseScope()
	 * поступает с областью поиска.
	 *
	 * @param string $value Сырое значение параметра.
	 */
	public static function parseType( string $value ): string {
		$allowed = array(
			SourceRepository::TYPE_SEO,
			SourceRepository::TYPE_TEXT,
			SourceRepository::TYPE_ATTRIBUTE,
			SourceRepository::TYPE_BLOCK,
		);

		return in_array( $value, $allowed, true ) ? $value : SourceRepository::TYPE_ALL;
	}

	/**
	 * Разбирает значение фильтра области. Чистая функция.
	 *
	 * Принимает `` (весь сайт), `any` (весь сайт вместе со скрытыми на языке
	 * страницами), `global` (общие элементы) и `object:123` (конкретная запись). Всё остальное трактуется как «весь сайт»:
	 * значение приходит из адресной строки и доверять ему нельзя.
	 *
	 * @param string $value Сырое значение параметра.
	 * @return array{0: string, 1: int} Название области и идентификатор записи.
	 */
	public static function parseScope( string $value ): array {
		if ( SourceRepository::SCOPE_GLOBAL === $value ) {
			return array( SourceRepository::SCOPE_GLOBAL, 0 );
		}

		if ( SourceRepository::SCOPE_ANY === $value ) {
			return array( SourceRepository::SCOPE_ANY, 0 );
		}

		$prefix = SourceRepository::SCOPE_OBJECT . ':';

		if ( str_starts_with( $value, $prefix ) ) {
			$id = substr( $value, strlen( $prefix ) );

			/*
			 * Только цифры целиком. absint() взял бы ведущее число и превратил
			 * `object:-5` в запись 5, а `object:1 OR 1=1` — в запись 1: до SQL
			 * это не дошло бы (значение уходит через %d), но фильтр молча
			 * показывал бы не то, что просили.
			 */
			if ( '' !== $id && ctype_digit( $id ) && (int) $id > 0 ) {
				return array( SourceRepository::SCOPE_OBJECT, (int) $id );
			}
		}

		return array( SourceRepository::SCOPE_ALL, 0 );
	}

	/**
	 * Название вида строки.
	 *
	 * `content`-атрибут — это meta-тег (SEO/GEO), не обычный атрибут вроде
	 * `alt` или `placeholder`, поэтому у него отдельная подпись, хотя в
	 * колонке `kind` он хранится как `attribute` — своего вида в таблице
	 * `sources` для meta-тегов нет.
	 *
	 * @param string      $kind          Значение колонки kind.
	 * @param string|null $attributeName Имя атрибута из occurrences, если есть.
	 */
	private function kindLabel( string $kind, ?string $attributeName = null ): string {
		if ( Segment::KIND_SEO === $kind || ( Segment::KIND_ATTRIBUTE === $kind && 'content' === $attributeName ) ) {
			return __( 'SEO/GEO', 'lingocanvas' );
		}

		if ( Segment::KIND_HTML_BLOCK === $kind ) {
			return __( 'Block', 'lingocanvas' );
		}

		return Segment::KIND_ATTRIBUTE === $kind
			? __( 'Attribute', 'lingocanvas' )
			: __( 'Text', 'lingocanvas' );
	}
}
