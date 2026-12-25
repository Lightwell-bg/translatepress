<?php
/**
 * Тесты подмены локали WordPress.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\I18n;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use LingoCanvas\I18n\LocaleSwitcher;
use LingoCanvas\Routing\LanguageResolver;
use LingoCanvas\Settings\Settings;
use LingoCanvas\Support\FrontendRequest;

#[CoversClass( LocaleSwitcher::class )]
#[CoversClass( FrontendRequest::class )]
final class LocaleSwitcherTest extends TestCase {

	protected function setUp(): void {
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'default_locale' => 'ru',
					'languages'      => array(
						'ru' => array( 'locale' => 'ru', 'slug' => 'ru', 'status' => 'published', 'wp_locale' => 'ru_RU' ),
						'en' => array( 'locale' => 'en', 'slug' => 'en', 'status' => 'published', 'wp_locale' => 'en_US' ),
						'bg' => array( 'locale' => 'bg', 'slug' => 'bg', 'status' => 'published', 'wp_locale' => 'bg_BG' ),
					),
				),
				'home' => 'https://site.example',
			)
		);

		lingocanvas_test_request( array() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array();
		$_REQUEST                  = array();
		unset( $GLOBALS['lingocanvas_test_filters'], $GLOBALS['lingocanvas_test_added_actions'], $GLOBALS['lingocanvas_test_locale_calls'] );
	}

	protected function tearDown(): void {
		lingocanvas_test_options( array() );
		lingocanvas_test_request( array() );
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_REFERER'] );
		unset( $GLOBALS['lingocanvas_test_filters'], $GLOBALS['lingocanvas_test_added_actions'], $GLOBALS['lingocanvas_test_locale_calls'] );
	}

	/**
	 * Свежий переключатель для указанного адреса: LanguageResolver
	 * мемоизирует разбор пути, поэтому на каждый запрос нужен новый.
	 */
	private function switcherFor( string $requestUri ): LocaleSwitcher {
		$_SERVER['REQUEST_URI'] = $requestUri;

		return new LocaleSwitcher( new LanguageResolver( new Settings() ) );
	}

	public function testSecondaryLanguageSwitchesToItsWordPressLocale(): void {
		$switcher = $this->switcherFor( '/en/about/' );

		$this->assertSame( 'en_US', $switcher->targetLocale() );
		$this->assertSame( 'en_US', $switcher->filterLocale( 'ru_RU' ) );
	}

	public function testEachLanguageGetsItsOwnLocale(): void {
		$this->assertSame( 'bg_BG', $this->switcherFor( '/bg/about/' )->targetLocale() );
		$this->assertSame( 'en_US', $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	/**
	 * На языке по умолчанию менять нечего: локаль сайта и так его локаль.
	 * Фильтр обязан вернуть значение WordPress нетронутым.
	 */
	public function testDefaultLanguageLeavesTheLocaleAlone(): void {
		$switcher = $this->switcherFor( '/about/' );

		$this->assertNull( $switcher->targetLocale() );
		$this->assertSame( 'ru_RU', $switcher->filterLocale( 'ru_RU' ) );
	}

	/**
	 * Главная проверка раздела 7: в админке подмены быть не должно, иначе
	 * wp-admin у владельца сайта внезапно станет англоязычным.
	 */
	public function testAdminIsNeverSwitched(): void {
		lingocanvas_test_request( array( 'is_admin' => true ) );

		$switcher = $this->switcherFor( '/en/about/' );

		$this->assertNull( $switcher->targetLocale() );
		$this->assertSame( 'ru_RU', $switcher->filterLocale( 'ru_RU' ) );
	}

	public function testAjaxIsNeverSwitched(): void {
		lingocanvas_test_request( array( 'ajax' => true ) );

		$this->assertNull( $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	public function testCronIsNeverSwitched(): void {
		lingocanvas_test_request( array( 'cron' => true ) );

		$this->assertNull( $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	/**
	 * POST не переключается намеренно: именно на нём WordPress шлёт
	 * транзакционные письма (уведомление о комментарии), и подмена языка
	 * не должна в них протечь — язык писем в этой версии не меняется.
	 */
	public function testPostRequestIsNeverSwitched(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertNull( $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	public function testHeadRequestIsSwitchedLikeGet(): void {
		$_SERVER['REQUEST_METHOD'] = 'HEAD';

		$this->assertSame( 'en_US', $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	/**
	 * Язык, у которого локаль почему-то пуста (повреждённые настройки),
	 * не должен подменять локаль на пустую строку — WordPress от такого
	 * значения не найдёт вообще никаких переводов, включая исходные.
	 */
	public function testEmptyWordPressLocaleFallsBackToTheSiteLocale(): void {
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'default_locale' => 'ru',
					'languages'      => array(
						'ru' => array( 'locale' => 'ru', 'slug' => 'ru', 'status' => 'published' ),
						// Пустая строка тут не сохранится через sanitize(), но
						// настройки могли прийти из импорта или чужого кода.
						'en' => array( 'locale' => 'en', 'slug' => 'en', 'status' => 'published', 'wp_locale' => '' ),
					),
				),
				'home' => 'https://site.example',
			)
		);

		// Language::fromArray() выводит локаль из кода, когда её нет, —
		// поэтому даже здесь получается осмысленное значение, а не пустота.
		$this->assertSame( 'en_US', $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	/**
	 * Черновой язык публичного адреса не имеет вовсе (LanguageResolver
	 * отдаёт для него язык по умолчанию), значит и локаль не меняется.
	 */
	public function testDraftLanguageDoesNotSwitchTheLocale(): void {
		lingocanvas_test_options(
			array(
				Settings::optionName() => array(
					'default_locale' => 'ru',
					'languages'      => array(
						'ru' => array( 'locale' => 'ru', 'slug' => 'ru', 'status' => 'published', 'wp_locale' => 'ru_RU' ),
						'de' => array( 'locale' => 'de', 'slug' => 'de', 'status' => 'draft', 'wp_locale' => 'de_DE' ),
					),
				),
				'home' => 'https://site.example',
			)
		);

		$this->assertNull( $this->switcherFor( '/de/about/' )->targetLocale() );
	}

	/**
	 * Simulates an EDD call to admin-ajax.php sent by the page at $referer.
	 */
	private function ajaxSwitcher( ?string $referer, mixed $action = 'edd_recalculate_taxes' ): LocaleSwitcher {
		lingocanvas_test_request( array( 'ajax' => true, 'is_admin' => true, 'languages' => array( 'ru_RU' ) ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_REQUEST['action']        = $action;

		if ( null === $referer ) {
			unset( $_SERVER['HTTP_REFERER'] );
		} else {
			$_SERVER['HTTP_REFERER'] = $referer;
		}

		return $this->switcherFor( '/wp-admin/admin-ajax.php' );
	}

	public function testEddAjaxUsesTheLanguageOfTheReferringPage(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/?step=1' );

		$this->assertSame( 'en_US', $switcher->targetLocale() );
		$this->assertSame( 'en_US', $switcher->filterLocale( 'ru_RU' ) );
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public static function referersKeepingTheSiteLanguage(): array {
		return array(
			'default language page' => array( 'https://site.example/checkout/' ),
			'foreign host'          => array( 'https://evil.example/en/checkout/' ),
			'wp-admin'              => array( 'https://site.example/wp-admin/edit.php' ),
			'no referer'            => array( null ),
			'empty referer'         => array( '' ),
			'other port'            => array( 'https://site.example:8443/en/checkout/' ),
		);
	}

	public function testDefaultPortsAreTreatedAsNone(): void {
		foreach ( array( 'http://site.example/en/', 'https://site.example:443/en/', 'http://site.example:80/en/' ) as $referer ) {
			$this->assertSame( 'en_US', $this->ajaxSwitcher( $referer )->targetLocale(), $referer );
		}
	}

	public function testHomeWithACustomPortNeedsTheSamePort(): void {
		$options         = lingocanvas_test_options();
		$options['home'] = 'http://site.example:8080';
		lingocanvas_test_options( $options, true );

		$this->assertSame( 'en_US', $this->ajaxSwitcher( 'http://site.example:8080/en/' )->targetLocale() );
		$this->assertNull( $this->ajaxSwitcher( 'http://site.example/en/' )->targetLocale() );
	}

	#[DataProvider( 'referersKeepingTheSiteLanguage' )]
	public function testEddAjaxKeepsTheSiteLanguage( ?string $referer ): void {
		$this->assertNull( $this->ajaxSwitcher( $referer )->targetLocale() );
	}

	public function testEddAjaxFromADraftLanguageKeepsTheSiteLanguage(): void {
		$options                                                   = lingocanvas_test_options();
		$options[ Settings::optionName() ]['languages']['en']['status'] = 'draft';
		lingocanvas_test_options( $options, true );

		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/en/checkout/' )->targetLocale() );
	}

	public function testEddAjaxWithHomeInASubfolder(): void {
		$options         = lingocanvas_test_options();
		$options['home'] = 'https://site.example/blog';
		lingocanvas_test_options( $options, true );

		$this->assertSame( 'en_US', $this->ajaxSwitcher( 'https://site.example/blog/en/checkout/' )->targetLocale() );
		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/blog/checkout/' )->targetLocale() );
		// Outside the home folder: another site on the same host.
		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/en/checkout/' )->targetLocale() );
		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/blogger/en/' )->targetLocale() );
	}

	public function testOtherAjaxActionsKeepTheSiteLanguage(): void {
		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/en/', 'heartbeat' )->targetLocale() );
	}

	public function testArrayValuedActionIsIgnored(): void {
		$this->assertNull( $this->ajaxSwitcher( 'https://site.example/en/', array( 'edd_add_to_cart' ) )->targetLocale() );
	}

	public function testEddFormPostUsesTheLanguageOfThePage(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['edd_action']       = 'purchase';

		$this->assertSame( 'en_US', $this->switcherFor( '/en/checkout/' )->targetLocale() );
		$this->assertNull( $this->switcherFor( '/checkout/' )->targetLocale() );
	}

	public function testEddFormPostInWpAdminIsNotSwitched(): void {
		lingocanvas_test_request( array( 'is_admin' => true ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['edd_action']       = 'purchase';

		$this->assertNull( $this->switcherFor( '/en/about/' )->targetLocale() );
	}

	public function testArrayValuedFormActionIsIgnored(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['edd_action']       = array( 'purchase' );

		$this->assertNull( $this->switcherFor( '/en/checkout/' )->targetLocale() );
	}

	public function testStorefrontHooksAreRegisteredForEddRequests(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/' );
		$switcher->register();

		$this->assertSame( array( $switcher, 'filterLocale' ), $GLOBALS['lingocanvas_test_filters']['determine_locale'][0][0] );
		$this->assertSame( array( array( array( $switcher, 'pause' ), PHP_INT_MIN ), array( array( $switcher, 'resume' ), PHP_INT_MAX ) ), $GLOBALS['lingocanvas_test_added_actions']['edd_insert_user'] );

		$actions = array(
			'edd_complete_purchase',
			'edd_after_order_actions',
			'edd_after_payment_actions',
			'edd_update_payment_status',
			'edd_transition_order_status',
			'edd_pre_complete_purchase',
			'edd_insert_payment',
			'edd_refund_order',
			'edds_payment_complete',
		);

		foreach ( $actions as $action ) {
			$this->assertCount( 2, $GLOBALS['lingocanvas_test_added_actions'][ $action ] );
		}
	}

	/**
	 * @return array<string, array{string, list<string>, bool}>
	 */
	public static function siteLocales(): array {
		return array(
			'en_US needs no pack'  => array( 'en_US', array(), true ),
			'installed pack'       => array( 'de_DE', array( 'de_DE' ), true ),
			'no pack to return to' => array( 'de_DE', array( 'ru_RU' ), false ),
		);
	}

	/**
	 * @param list<string> $installed Installed language packs.
	 */
	#[DataProvider( 'siteLocales' )]
	public function testStorefrontNeedsAWayBackToTheSiteLocale( string $siteLocale, array $installed, bool $allowed ): void {
		$expected = $allowed ? 'bg_BG' : null;

		$switcher = $this->ajaxSwitcher( 'https://site.example/bg/checkout/' );
		lingocanvas_test_request( array( 'ajax' => true, 'is_admin' => true, 'site_locale' => $siteLocale, 'languages' => $installed ) );
		$switcher->register();

		$this->assertSame( $expected, $switcher->targetLocale() );

		// A form post behaves the same, an ordinary page view is never affected.
		unset( $GLOBALS['lingocanvas_test_filters'] );
		lingocanvas_test_request( array( 'site_locale' => $siteLocale, 'languages' => $installed ) );
		$_POST['edd_action'] = 'purchase';

		$form = $this->switcherFor( '/bg/checkout/' );
		$form->register();
		$this->assertSame( $expected, $form->targetLocale() );

		unset( $GLOBALS['lingocanvas_test_filters'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$page = $this->switcherFor( '/bg/checkout/' );
		$page->register();
		$this->assertSame( 'bg_BG', $page->targetLocale() );
	}

	public function testStorefrontHooksAreNotRegisteredForOrdinaryRequests(): void {
		$this->switcherFor( '/en/about/' )->register();

		$this->assertArrayNotHasKey( 'determine_locale', $GLOBALS['lingocanvas_test_filters'] );
		$this->assertArrayNotHasKey( 'edd_insert_user', $GLOBALS['lingocanvas_test_added_actions'] ?? array() );
		$this->assertCount( 1, $GLOBALS['lingocanvas_test_filters']['locale'] );
	}

	public function testPauseSwitchesToTheSiteLocaleAndResumeRestores(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/' );
		$switcher->register();

		// As in real WordPress: after plugins_loaded get_locale() already answers with the buyer's
		// locale (wp-settings.php stores it in the global), so the site locale is taken in register().
		lingocanvas_test_request( array( 'ajax' => true, 'is_admin' => true, 'site_locale' => 'en_US' ) );

		$switcher->pause();

		$this->assertTrue( $switcher->isPaused() );
		$this->assertNull( $switcher->targetLocale() );
		// The site locale, not the buyer's one that our own `locale` filter answers with.
		$this->assertSame( array( 'switch:ru_RU' ), $GLOBALS['lingocanvas_test_locale_calls'] );

		$switcher->resume();

		$this->assertFalse( $switcher->isPaused() );
		$this->assertSame( 'en_US', $switcher->targetLocale() );
		$this->assertSame( array( 'switch:ru_RU', 'restore' ), $GLOBALS['lingocanvas_test_locale_calls'] );
	}

	public function testNestedPauseSwitchesOnce(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/' );
		$switcher->register();

		$switcher->pause();
		$switcher->pause();
		$switcher->resume();

		$this->assertTrue( $switcher->isPaused() );
		$this->assertCount( 1, $GLOBALS['lingocanvas_test_locale_calls'] );

		$switcher->resume();

		$this->assertFalse( $switcher->isPaused() );
		$this->assertCount( 2, $GLOBALS['lingocanvas_test_locale_calls'] );
	}

	public function testResumeWithoutPauseDoesNothing(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/' );

		$switcher->resume();

		$this->assertFalse( $switcher->isPaused() );
		$this->assertSame( array(), $GLOBALS['lingocanvas_test_locale_calls'] ?? array() );
		$this->assertSame( 'en_US', $switcher->targetLocale() );
	}

	public function testRefusedSwitchIsNotRestored(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/en/checkout/' );
		$switcher->register();
		lingocanvas_test_request( array( 'ajax' => true, 'is_admin' => true, 'switch_result' => false ) );

		$switcher->pause();
		$switcher->resume();

		$this->assertSame( array( 'switch:ru_RU' ), $GLOBALS['lingocanvas_test_locale_calls'] );
	}

	public function testNothingIsSwitchedWithoutATargetLanguage(): void {
		$switcher = $this->ajaxSwitcher( 'https://site.example/checkout/' );
		$switcher->register();

		$switcher->pause();

		$this->assertTrue( $switcher->isPaused() );

		$switcher->resume();

		$this->assertSame( array(), $GLOBALS['lingocanvas_test_locale_calls'] ?? array() );
	}
}
