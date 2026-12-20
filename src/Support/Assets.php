<?php
/**
 * Адреса и версии файлов стилей и скриптов.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Считает версию ассета по времени изменения файла.
 *
 * Одной константы версии плагина мало: сайт обновляют копированием файлов,
 * не меняя номер версии, — и тогда адрес `admin.js?ver=0.1.0` остаётся тем же,
 * браузер отдаёт скрипт из кэша, а разметку PHP рендерит уже новую. Внешне это
 * выглядит как «кнопка не работает»: обработчика в старом файле просто нет.
 *
 * Время изменения файла решает это раз и навсегда, без ручного бампа версии.
 */
final class Assets {

	/**
	 * Полный URL файла в папке плагина.
	 *
	 * @param string $relativePath Путь относительно корня плагина, например `assets/admin.js`.
	 */
	public static function url( string $relativePath ): string {
		return LINGOCANVAS_URL . ltrim( $relativePath, '/' );
	}

	/**
	 * Enqueues the shared admin look (tokens, panels, pills, banner) used by every LingoCanvas admin page.
	 *
	 * @return string Handle of the shared stylesheet, to list as a dependency.
	 */
	public static function enqueueAdminUi(): string {
		wp_enqueue_style(
			'lingocanvas-admin-ui',
			self::url( 'assets/admin-ui.css' ),
			array( 'dashicons' ),
			self::version( 'assets/admin-ui.css' )
		);

		return 'lingocanvas-admin-ui';
	}

	/**
	 * Версия для параметра `ver`.
	 *
	 * @param string $relativePath Путь относительно корня плагина.
	 */
	public static function version( string $relativePath ): string {
		$path = LINGOCANVAS_DIR . ltrim( $relativePath, '/' );

		if ( ! is_readable( $path ) ) {
			return LINGOCANVAS_VERSION;
		}

		$modified = filemtime( $path );

		return false !== $modified ? LINGOCANVAS_VERSION . '.' . $modified : LINGOCANVAS_VERSION;
	}
}
