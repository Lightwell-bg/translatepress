<?php
/**
 * Smoke-test fixture (mu-plugin, mounted by bin/smoke-test.sh for scenario S1 only).
 * Not part of the plugin ZIP.
 *
 * A stand-in for an Easy Digital Downloads AJAX action: it answers with the locale and a core
 * gettext string before, inside and after do_action( 'edd_insert_user' ), one of the actions
 * during which EDD builds emails and LingoCanvas must return to the site language.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Locale state as seen by code running right now.
 *
 * @return array{get_locale:string, determine_locale:string, howdy:string}
 */
function lingocanvas_smoke_edd_state(): array {
	return array(
		'get_locale'       => get_locale(),
		'determine_locale' => determine_locale(),
		'howdy'            => __( 'Howdy' ),
	);
}

$lingocanvas_smoke_edd_probe = static function (): void {
	$inside = null;

	add_action(
		'edd_insert_user',
		static function () use ( &$inside ): void {
			$inside = lingocanvas_smoke_edd_state();
		}
	);

	$before = lingocanvas_smoke_edd_state();
	do_action( 'edd_insert_user' );

	wp_send_json(
		array(
			'before' => $before,
			'inside' => $inside,
			'after'  => lingocanvas_smoke_edd_state(),
		)
	);
};

add_action( 'wp_ajax_nopriv_edd_lc_probe', $lingocanvas_smoke_edd_probe );
add_action( 'wp_ajax_edd_lc_probe', $lingocanvas_smoke_edd_probe );
