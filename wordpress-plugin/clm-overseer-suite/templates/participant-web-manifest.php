<?php
/**
 * Same-origin web app manifest for participant devices.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

if ( Participant_Web_App::is_manifest_prepared() ) {
	Participant_Web_App::render_prepared_manifest();
	return;
}

try {
	$app_url  = Participant_Web_App::app_url();
	$icon_url = Participant_Web_App::asset_url( 'assets/participant-app-icon.svg' );
	$icon_192 = Participant_Web_App::asset_url( 'assets/participant-app-icon-192.png' );
	$icon_512 = Participant_Web_App::asset_url( 'assets/participant-app-icon-512.png' );
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'The participant app manifest is unavailable.', 'clm-overseer-suite' ),
		esc_html__( 'App unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}

$manifest = array(
	'id'                          => $app_url,
	'name'                        => __( 'Congregation Assistant', 'clm-overseer-suite' ),
	'short_name'                  => __( 'Cong. Assistant', 'clm-overseer-suite' ),
	'description'                 => __( 'Congregation assignments, schedules, and tools for iPhone and iPad.', 'clm-overseer-suite' ),
	'start_url'                   => $app_url,
	'scope'                       => $app_url,
	'display'                     => 'standalone',
	'background_color'            => '#f4f7fc',
	'theme_color'                 => '#0e4c8a',
	'prefer_related_applications' => false,
	'icons'                       => array(
		array(
			'src'     => $icon_192,
			'sizes'   => '192x192',
			'type'    => 'image/png',
			'purpose' => 'any',
		),
		array(
			'src'     => $icon_512,
			'sizes'   => '512x512',
			'type'    => 'image/png',
			'purpose' => 'any',
		),
		array(
			'src'     => $icon_url,
			'sizes'   => 'any',
			'type'    => 'image/svg+xml',
			'purpose' => 'any',
		),
		// The PNGs are full-bleed squares with the board inside the safe zone,
		// so Android may crop them to its own icon shape.
		array(
			'src'     => $icon_192,
			'sizes'   => '192x192',
			'type'    => 'image/png',
			'purpose' => 'maskable',
		),
		array(
			'src'     => $icon_512,
			'sizes'   => '512x512',
			'type'    => 'image/png',
			'purpose' => 'maskable',
		),
	),
);

echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
