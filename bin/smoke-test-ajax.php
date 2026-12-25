<?php
/**
 * Runs the real wp-admin/admin-ajax.php for one anonymous EDD-like POST inside Playground (no
 * HTTP loopback from a blueprint step, so the request globals are filled in here). The blueprint
 * sets $MLP_SMOKE_PAGE and $MLP_SMOKE_REFERER_PATH before requiring this file.
 * Writes the reply to /out/ajax-<name>.json.
 */

$lingocanvas_name = (string) ( $GLOBALS['MLP_SMOKE_PAGE'] ?? 'ajax' );
$lingocanvas_host = is_readable( '/out/site-host.txt' ) ? trim( (string) file_get_contents( '/out/site-host.txt' ) ) : 'localhost';

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST']      = $lingocanvas_host;
$_SERVER['REQUEST_URI']    = '/wp-admin/admin-ajax.php';
$_SERVER['HTTP_REFERER']   = 'http://' . $lingocanvas_host . (string) ( $GLOBALS['MLP_SMOKE_REFERER_PATH'] ?? '/' );
$_GET                      = array();
$_POST                     = array( 'action' => 'edd_lc_probe' );
$_REQUEST                  = $_POST;
$_COOKIE                   = array();

ob_start(
	static function ( string $body ) use ( $lingocanvas_name ): string {
		file_put_contents( '/out/ajax-' . $lingocanvas_name . '.json', $body );

		return '';
	}
);

require '/wordpress/wp-admin/admin-ajax.php';
