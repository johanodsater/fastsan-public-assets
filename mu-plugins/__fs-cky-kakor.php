<?php
/**
 * Plugin Name: __FS CookieYes-kakor (engångs)
 * Description: Registrerar kakorna som kakpolicyn (sida 64) listar i CookieYes, med CookieYes egen kakklass. Utan kakor tar CookieYes bort reglaget i varje kategori. Körs på ?fs_os=cky-kakor&steg=<lage|en|alla|tabort>&k=<nyckel> och svarar JSON. Nyckeln = första 24 hex av HMAC-SHA256('fs-cky-kakor', aib_deployer_secret). Tas bort med deploy_dt.py tabort när den kört.
 * Version: 1.0.0
 * Author: Ai Brick AB (B, Johan 2026-12-01 15:12 "kör A")
 *
 * steg=lage   läser bara: raderna i kaktabellen och sparade id.
 * steg=en     lägger in den första kakan (cookieyes-consent), för provet av fälten.
 * steg=alla   lägger in de kakor som saknas. En kaka som redan finns (samma namn) hoppas över.
 * steg=tabort reträtt: tar bort exakt de rader skriptet skapat (id i fastsan_cky_kakor_ids).
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

add_action( 'wp_loaded', static function () {
	if ( ! isset( $_GET['fs_os'] ) || 'cky-kakor' !== $_GET['fs_os'] ) {
		return;
	}
	$secret = (string) get_option( 'aib_deployer_secret', '' );
	$nyckel = substr( hash_hmac( 'sha256', 'fs-cky-kakor', $secret ), 0, 24 );
	if ( '' === $secret || ! isset( $_GET['k'] ) || ! hash_equals( $nyckel, (string) $_GET['k'] ) ) {
		status_header( 404 );
		exit;
	}
	nocache_headers();

	global $wpdb;
	$tabell = $wpdb->prefix . 'cky_cookies';
	$klass  = '\\CookieYes\\Lite\\Admin\\Modules\\Cookies\\Includes\\Cookie';
	$cache  = '\\CookieYes\\Lite\\Includes\\Cache';
	$steg   = isset( $_GET['steg'] ) ? sanitize_key( wp_unslash( $_GET['steg'] ) ) : 'lage';

	// Texterna ur kakpolicyn, sida 64 (fastsan.se/cookies/). Kategori-id: 1 Nödvändiga, 3 Analys, 5 Marknadsföring.
	$kakor = array(
		array(
			'name'        => 'cookieyes-consent',
			'category'    => 1,
			'description' => 'Lagrar ditt val i cookie-bannern. Leverantör: CookieYes.',
			'duration'    => '1 år',
		),
		array(
			'name'        => '_ga',
			'category'    => 3,
			'description' => 'Skiljer besökare åt i Google Analytics. Leverantör: Google Ireland Ltd.',
			'duration'    => '2 år',
		),
		array(
			'name'        => '_ga_CB3PLTJ06B',
			'category'    => 3,
			'description' => 'Håller reda på ditt besök i Google Analytics. Leverantör: Google Ireland Ltd.',
			'duration'    => '2 år',
		),
		array(
			'name'        => '_fbp',
			'category'    => 5,
			'description' => 'Identifierar din webbläsare för Meta Pixel så vi kan mäta annons-effekt. Leverantör: Meta Platforms Ireland Ltd.',
			'duration'    => '90 dagar',
		),
	);

	$logg = array(
		'tid'          => gmdate( 'c' ),
		'steg'         => $steg,
		'klass_finns'  => class_exists( $klass ),
		'cache_finns'  => class_exists( $cache ),
	);
	$ids = get_option( 'fastsan_cky_kakor_ids', array() );
	if ( ! is_array( $ids ) ) {
		$ids = array();
	}

	if ( in_array( $steg, array( 'en', 'alla', 'tabort' ), true ) && ! class_exists( $klass ) ) {
		$logg['fel'] = 'CookieYes kakklass saknas';
		wp_send_json( $logg, 500 );
	}

	if ( 'en' === $steg || 'alla' === $steg ) {
		$urval = ( 'en' === $steg ) ? array_slice( $kakor, 0, 1 ) : $kakor;
		foreach ( $urval as $k ) {
			$finns = $wpdb->get_var( $wpdb->prepare( "SELECT cookie_id FROM `{$tabell}` WHERE name = %s", $k['name'] ) ); // phpcs:ignore WordPress.DB
			if ( $finns ) {
				$logg['hoppad'][] = $k['name'] . '=' . (int) $finns;
				continue;
			}
			$c = new $klass();
			$c->set_multi_item_data(
				array(
					'name'        => $k['name'],
					'slug'        => $k['name'],
					'description' => array( 'en' => $k['description'] ),
					'duration'    => array( 'en' => $k['duration'] ),
					'domain'      => '',
					'category'    => $k['category'],
					'type'        => 0,
					'discovered'  => false,
					'url_pattern' => '',
					'meta'        => array(),
				)
			);
			$id                  = (int) $c->save();
			$ids[ $k['name'] ]   = $id;
			$logg['skapad'][]    = $k['name'] . '=' . $id;
		}
		update_option( 'fastsan_cky_kakor_ids', $ids, false );
	} elseif ( 'tabort' === $steg ) {
		foreach ( $ids as $namn => $id ) {
			$c = new $klass( (int) $id );
			$c->delete();
			$logg['borttagen'][] = $namn . '=' . (int) $id;
		}
		delete_option( 'fastsan_cky_kakor_ids' );
	}

	if ( 'lage' !== $steg && class_exists( $cache ) ) {
		foreach ( array( 'categories', 'cookies', 'banners' ) as $grupp ) {
			$cache::delete( $grupp );
		}
		$logg['cache_tomd'] = array( 'categories', 'cookies', 'banners' );
	}

	$logg['rader'] = $wpdb->get_results( "SELECT cookie_id, name, slug, category, type, domain, discovered, description, duration FROM `{$tabell}` ORDER BY cookie_id", ARRAY_A ); // phpcs:ignore WordPress.DB
	$logg['ids']   = get_option( 'fastsan_cky_kakor_ids', array() );
	update_option( 'fastsan_cky_kakor_logg', $logg, false );
	error_log( '[AIB] __fs-cky-kakor: ' . wp_json_encode( $logg ) );
	wp_send_json( $logg );
}, 99 );
