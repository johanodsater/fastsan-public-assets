<?php
/**
 * Plugin Name: Fastsan – kakrutans utseende (utkast)
 * Description: Laddar themes/fastsan/assets/fastsan-samtycke.css, som ger CookieYes kakruta Fastsans färger och typsnitt. Utkast: stilmallen laddas bara när adressen bär rätt nyckel (?fs_stil=<nyckel>). Nyckeln är de 24 första hex-tecknen av HMAC-SHA256('fs-stil-samtycke', aib_deployer_secret) och sparas inte. Förhandsvisningen får noindex och ingen sidcache. Vanliga besökare påverkas inte. Tas bort genom att radera filen.
 * Version: 0.1.0
 * Author: Ai Brick AB
 *
 * 0.1.0 (2026-12-01, B): utkast, ägarorder Johan 13:59 "utkast bannerutseende".
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

function fastsan_samtycke_stil_forhand() {
	static $ok = null;
	if ( null !== $ok ) {
		return $ok;
	}
	$ok  = false;
	$got = isset( $_GET['fs_stil'] ) ? (string) $_GET['fs_stil'] : '';
	$sec = (string) get_option( 'aib_deployer_secret' );
	if ( '' === $got || '' === $sec ) {
		return $ok;
	}
	$ok = hash_equals( substr( hash_hmac( 'sha256', 'fs-stil-samtycke', $sec ), 0, 24 ), $got );
	return $ok;
}

add_action(
	'template_redirect',
	static function () {
		if ( ! fastsan_samtycke_stil_forhand() ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'fastsan kakruta utkast' );
	},
	0
);

add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( ! fastsan_samtycke_stil_forhand() ) {
			return;
		}
		$fil = get_template_directory() . '/assets/fastsan-samtycke.css';
		$ver = file_exists( $fil ) ? (string) filemtime( $fil ) : '0.1.0';
		wp_enqueue_style(
			'fastsan-samtycke',
			get_template_directory_uri() . '/assets/fastsan-samtycke.css',
			array(),
			$ver
		);
	},
	100
);
