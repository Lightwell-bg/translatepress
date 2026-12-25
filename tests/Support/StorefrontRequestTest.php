<?php
/**
 * Recognition of the EDD checkout requests that answer the buyer.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Support\StorefrontRequest;

#[CoversClass( StorefrontRequest::class )]
final class StorefrontRequestTest extends TestCase {

	protected function setUp(): void {
		lingocanvas_test_request( array() );
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_REFERER'] );
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	protected function tearDown(): void {
		lingocanvas_test_request( array() );
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['REQUEST_METHOD'] );
	}

	/**
	 * @return array<string, array{mixed, bool}>
	 */
	public static function ajaxActions(): array {
		return array(
			'edd prefix'        => array( 'edd_recalculate_taxes', true ),
			'stripe prefix'     => array( 'edds_create_intent', true ),
			'checkout login'    => array( 'checkout_login', true ),
			'checkout register' => array( 'checkout_register', true ),
			'other action'      => array( 'heartbeat', false ),
			'prefix in middle'  => array( 'my_edd_action', false ),
			'empty'             => array( '', false ),
			'array value'       => array( array( 'edd_add_to_cart' ), false ),
		);
	}

	/**
	 * @param mixed $action Value of the `action` request field.
	 */
	#[DataProvider( 'ajaxActions' )]
	public function testIsAjax( $action, bool $expected ): void {
		lingocanvas_test_request( array( 'ajax' => true ) );
		$_REQUEST['action'] = $action;

		$this->assertSame( $expected, StorefrontRequest::isAjax() );
	}

	public function testIsAjaxNeedsAnAjaxRequest(): void {
		$_REQUEST['action'] = 'edd_add_to_cart';

		$this->assertFalse( StorefrontRequest::isAjax() );
	}

	public function testIsAjaxWithoutAction(): void {
		lingocanvas_test_request( array( 'ajax' => true ) );

		$this->assertFalse( StorefrontRequest::isAjax() );
	}

	/**
	 * @return array<string, array{array<string, mixed>, bool}>
	 */
	public static function formPosts(): array {
		return array(
			'purchase'        => array( array( 'edd_action' => 'purchase' ), true ),
			'gateway select'  => array( array( 'edd_action' => 'gateway_select' ), true ),
			'user login'      => array( array( 'edd_action' => 'user_login' ), true ),
			'user register'   => array( array( 'edd_action' => 'user_register' ), true ),
			'hyphen name'     => array( array( 'edd-action' => 'purchase' ), true ),
			'unknown action'  => array( array( 'edd_action' => 'delete_payment' ), false ),
			'no field'        => array( array( 'comment' => 'purchase' ), false ),
			'array value'     => array( array( 'edd_action' => array( 'purchase' ) ), false ),
			'array hyphen'    => array( array( 'edd-action' => array( 'purchase' ) ), false ),
		);
	}

	/**
	 * @param array<string, mixed> $post Request body.
	 */
	#[DataProvider( 'formPosts' )]
	public function testIsFormPost( array $post, bool $expected ): void {
		$_POST = $post;

		$this->assertSame( $expected, StorefrontRequest::isFormPost() );
	}

	public function testGetIsNotAFormPost(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['edd_action']       = 'purchase';

		$this->assertFalse( StorefrontRequest::isFormPost() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function serviceContexts(): array {
		return array(
			'wp-admin' => array( 'is_admin' ),
			'ajax'     => array( 'ajax' ),
			'cron'     => array( 'cron' ),
		);
	}

	#[DataProvider( 'serviceContexts' )]
	public function testServiceContextIsNotAFormPost( string $flag ): void {
		lingocanvas_test_request( array( $flag => true ) );
		$_POST['edd_action'] = 'purchase';

		$this->assertFalse( StorefrontRequest::isFormPost() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function serviceConstants(): array {
		return array(
			'rest'    => array( 'REST_REQUEST' ),
			'xml-rpc' => array( 'XMLRPC_REQUEST' ),
			'wp-cli'  => array( 'WP_CLI' ),
		);
	}

	#[DataProvider( 'serviceConstants' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testServiceConstantIsNotAFormPost( string $constant ): void {
		$_POST['edd_action'] = 'purchase';
		define( $constant, true );

		$this->assertFalse( StorefrontRequest::isFormPost() );
	}

	public function testReferer(): void {
		$this->assertSame( '', StorefrontRequest::referer() );

		$_SERVER['HTTP_REFERER'] = 'https://site.example/en/checkout/';

		$this->assertSame( 'https://site.example/en/checkout/', StorefrontRequest::referer() );
	}
}
