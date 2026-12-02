<?php
/**
 * Plugin Name: __FS F4 prov (tillfällig)
 * Description: Under provet av F4 ("Hur hittade du oss?"): förfrågningar vars namn börjar med "PROV F4" mejlas till odsater@gmail.com i stället för Daniel, och robotskyddets takt för adressen nollställs efter varje sådan förfrågan. Andra förfrågningar påverkas inte. Tas bort efter provet. Johan 2026-12-02 17:10 "kör", plan claude/Fastsan_F4_Hur_Hittade_Du_Oss_Plan_2026-12-02.md steg 3.
 * Version: 1.0.0
 * Author: Ai Brick AB (B)
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

add_action(
	'fastsan_lead_created',
	static function ( $lead ) {
		$GLOBALS['fs_f4_prov'] = is_array( $lead ) && 0 === strpos( (string) ( $lead['name'] ?? '' ), 'PROV F4' );
	},
	0,
	1
);

add_filter(
	'fastsan_lead_notify_to',
	static function ( $to ) {
		return ! empty( $GLOBALS['fs_f4_prov'] ) ? 'odsater@gmail.com' : $to;
	},
	99
);

add_action(
	'fastsan_lead_created',
	static function ( $lead ) {
		if ( ! empty( $GLOBALS['fs_f4_prov'] ) && function_exists( 'fastsan_lead_rate_key' ) ) {
			delete_transient( fastsan_lead_rate_key() );
		}
		$GLOBALS['fs_f4_prov'] = false;
	},
	999,
	1
);
