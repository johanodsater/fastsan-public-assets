<?php
/**
 * Plugin Name: Fastsan – kakrutans utseende
 * Description: Laddar themes/fastsan/assets/fastsan-samtycke.css, som ger CookieYes kakruta Fastsans färger och typsnitt. Gäller alla besökare. Tas bort genom att radera filen; då visas CookieYes egna utseende igen.
 * Version: 1.0.0
 * Author: Ai Brick AB
 *
 * 1.0.0 (2026-12-01, B): bytet, ägarorder Johan 14:30 "kör byte". Förhandsnyckeln är borttagen.
 * 0.1.0 (2026-12-01, B): utkast bakom förhandsnyckel, ägarorder Johan 13:59 "utkast bannerutseende".
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

add_action(
	'wp_enqueue_scripts',
	static function () {
		$fil = get_template_directory() . '/assets/fastsan-samtycke.css';
		$ver = file_exists( $fil ) ? (string) filemtime( $fil ) : '1.0.0';
		wp_enqueue_style(
			'fastsan-samtycke',
			get_template_directory_uri() . '/assets/fastsan-samtycke.css',
			array(),
			$ver
		);
	},
	100
);
