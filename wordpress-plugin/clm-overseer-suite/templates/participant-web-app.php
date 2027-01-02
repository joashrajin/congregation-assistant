<?php
/**
 * Standalone, data-empty participant web-app shell.
 *
 * This intentionally omits wp_head() and wp_footer() so themes, analytics,
 * remote fonts, and unrelated plugin scripts cannot enter the trusted shell.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

$version = defined( 'CLM_OVERSEER_SUITE_VERSION' ) ? CLM_OVERSEER_SUITE_VERSION : '0.1.352';

try {
	$nonce              = Participant_Web_App::csp_nonce();
	$app_url            = Participant_Web_App::app_url();
	$manifest_url       = Participant_Web_App::manifest_url();
	$service_worker_url = Participant_Web_App::service_worker_url();
	$rest_root          = Participant_Web_App::rest_root_url();
	$script_url         = Participant_Web_App::script_url();
	$core_url           = Participant_Web_App::core_url();
	$stylesheet_url     = Participant_Web_App::asset_url( 'assets/participant-web-app.css' );
	$icon_url           = Participant_Web_App::asset_url( 'assets/participant-app-icon.svg' );
	$touch_icon_url     = Participant_Web_App::asset_url( 'assets/participant-app-icon-180.png' );
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'The participant app could not verify its secure site address.', 'clm-overseer-suite' ),
		esc_html__( 'Secure app unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="color-scheme" content="light dark">
	<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
	<meta name="theme-color" content="#f4f7fc" media="(prefers-color-scheme: light)">
	<meta name="theme-color" content="#0b1420" media="(prefers-color-scheme: dark)">
	<meta name="mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-status-bar-style" content="default">
	<meta name="apple-mobile-web-app-title" content="<?php esc_attr_e( 'Cong. Assistant', 'clm-overseer-suite' ); ?>">
	<title><?php esc_html_e( 'Congregation Assistant', 'clm-overseer-suite' ); ?></title>
	<link rel="canonical" href="<?php echo esc_url( $app_url ); ?>">
	<link rel="manifest" href="<?php echo esc_url( $manifest_url ); ?>">
	<link rel="icon" href="<?php echo esc_url( $icon_url ); ?>" type="image/svg+xml">
	<link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url( $touch_icon_url ); ?>">
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone shell deliberately bypasses theme and unrelated plugin hooks. ?>
	<link rel="stylesheet" href="<?php echo esc_url( add_query_arg( 'ver', rawurlencode( $version ), $stylesheet_url ) ); ?>">
	<link rel="modulepreload" nonce="<?php echo esc_attr( $nonce ); ?>" href="<?php echo esc_url( $script_url ); ?>">
	<link rel="modulepreload" nonce="<?php echo esc_attr( $nonce ); ?>" href="<?php echo esc_url( $core_url ); ?>">
</head>
<body>
	<a class="clm-app-skip-link" href="#clm-participant-content"><?php esc_html_e( 'Skip to main content', 'clm-overseer-suite' ); ?></a>
	<main
		class="clm-participant-shell clm-app-shell"
		data-rest-root="<?php echo esc_url( $rest_root ); ?>"
		data-app-url="<?php echo esc_url( $app_url ); ?>"
		data-android-store-url="<?php echo esc_url( Mobile::ANDROID_STORE_URL ); ?>"
		data-service-worker-url="<?php echo esc_url( $service_worker_url ); ?>"
		data-app-version="<?php echo esc_attr( $version ); ?>"
	>
		<header class="clm-app-header">
			<img class="clm-app-icon" src="<?php echo esc_url( $icon_url ); ?>" width="80" height="80" alt="">
			<p class="clm-app-eyebrow"><?php esc_html_e( 'Congregation Assistant', 'clm-overseer-suite' ); ?></p>
			<h1><?php esc_html_e( 'My assignments', 'clm-overseer-suite' ); ?></h1>
			<p class="clm-app-summary"><?php esc_html_e( 'A clear overview of your upcoming congregation assignments.', 'clm-overseer-suite' ); ?></p>
		</header>

		<div id="clm-participant-content">
		<p id="clm-app-message" class="clm-app-status" role="status" aria-live="polite" tabindex="-1">
			<?php esc_html_e( 'Preparing the secure app…', 'clm-overseer-suite' ); ?>
		</p>

		<section
			id="clm-install-panel"
			class="clm-app-card"
			aria-labelledby="clm-install-title"
			data-copy-success="<?php esc_attr_e( 'App address copied.', 'clm-overseer-suite' ); ?>"
			data-copy-success-ios="<?php esc_attr_e( 'App address copied. Open Safari and paste it in the address bar.', 'clm-overseer-suite' ); ?>"
			data-copy-fallback="<?php esc_attr_e( 'Select and copy the app address below.', 'clm-overseer-suite' ); ?>"
			data-install-dismissed="<?php esc_attr_e( 'Installation was dismissed. You can still install the app from your browser menu below.', 'clm-overseer-suite' ); ?>"
			data-install-accepted="<?php esc_attr_e( 'Installing… Open the new Cong. Assistant icon when it appears.', 'clm-overseer-suite' ); ?>"
			data-install-complete="<?php esc_attr_e( 'App installed. Open the new Cong. Assistant icon to connect securely.', 'clm-overseer-suite' ); ?>"
		>
			<div class="clm-install-tile-preview">
				<div class="clm-install-tile-icon-wrap">
					<img class="clm-install-tile-icon" src="<?php echo esc_url( $touch_icon_url ); ?>" width="64" height="64" alt="">
				</div>
				<span class="clm-install-tile-label"><?php esc_html_e( 'Cong. Assistant', 'clm-overseer-suite' ); ?></span>
			</div>
			<h2 id="clm-install-title" tabindex="-1"><?php esc_html_e( 'Install this app first', 'clm-overseer-suite' ); ?></h2>

			<p data-clm-install-intro="ios-safari"><?php esc_html_e( 'To connect this iPhone or iPad, first add this app to your Home Screen:', 'clm-overseer-suite' ); ?></p>
			<p data-clm-install-intro="ios-other" hidden><?php esc_html_e( 'Adding this app to your Home Screen works best in Safari. Copy the app address below and open it in Safari.', 'clm-overseer-suite' ); ?></p>
			<p data-clm-install-intro="android" hidden><?php esc_html_e( 'On an Android phone or tablet, use the Congregation Assistant app from Google Play. A connection code made for an Android phone works only there.', 'clm-overseer-suite' ); ?></p>
			<p data-clm-install-intro="desktop-chromium" hidden><?php esc_html_e( 'Install this app on your computer to connect securely and view your assignments.', 'clm-overseer-suite' ); ?></p>
			<p data-clm-install-intro="desktop-other" hidden><?php esc_html_e( 'Open this address in Chrome, Edge, or Safari on iPhone or iPad to install the standalone app.', 'clm-overseer-suite' ); ?></p>

			<div id="clm-install-prompt-actions" class="clm-install-actions" hidden>
				<button id="clm-install-prompt-btn" class="clm-install-btn clm-install-btn--primary" type="button">
					<svg class="clm-install-btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0-4-4m4 4 4-4M5 17v2a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-2"/></svg>
					<span><?php esc_html_e( 'Install app', 'clm-overseer-suite' ); ?></span>
				</button>
			</div>
			<p id="clm-install-prompt-status" class="clm-install-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>

			<div id="clm-install-copy-actions" class="clm-install-actions" hidden>
				<button id="clm-install-copy-btn" class="clm-install-btn clm-install-btn--primary" type="button">
					<svg class="clm-install-btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M9 9h10a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2Zm-4 6H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v1"/></svg>
					<span><?php esc_html_e( 'Copy app address', 'clm-overseer-suite' ); ?></span>
				</button>
				<p id="clm-install-copy-status" class="clm-install-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
				<div id="clm-install-copy-fallback" class="clm-install-copy-fallback" hidden>
					<label for="clm-install-url-input"><?php esc_html_e( 'App address', 'clm-overseer-suite' ); ?></label>
					<input
						id="clm-install-url-input"
						class="clm-install-url-input"
						type="text"
						readonly
						autocomplete="off"
						spellcheck="false"
						value="<?php echo esc_attr( $app_url ); ?>"
					>
				</div>
			</div>

			<div id="clm-install-complete-panel" class="clm-install-complete" hidden>
				<p id="clm-install-complete-message" role="status" aria-live="polite" aria-atomic="true"></p>
			</div>

			<div data-clm-install-details="ios-safari">
				<p class="clm-app-help"><?php esc_html_e( 'iPhone and iPad keep Safari and Home Screen apps separate. Add this icon first so your saved connection stays on your Home Screen.', 'clm-overseer-suite' ); ?></p>
				<p class="clm-app-help"><?php esc_html_e( 'Requires iOS or iPadOS 16.4 or newer in Safari.', 'clm-overseer-suite' ); ?></p>
				<ol class="clm-app-steps">
					<li>
						<span class="clm-install-step-row">
							<svg class="clm-install-step-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0-12-4 4m4-4 4 4M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg>
							<span><?php esc_html_e( 'Tap Share in Safari.', 'clm-overseer-suite' ); ?></span>
						</span>
					</li>
					<li>
						<span class="clm-install-step-row">
							<svg class="clm-install-step-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm7 5v8m-4-4h8"/></svg>
							<span><?php esc_html_e( 'Choose Add to Home Screen.', 'clm-overseer-suite' ); ?></span>
						</span>
					</li>
					<li><?php esc_html_e( 'If Open as Web App is shown, leave it on, then tap Add.', 'clm-overseer-suite' ); ?></li>
					<li><?php esc_html_e( 'Open the new Cong. Assistant icon to scan a pairing QR code or paste your connect link.', 'clm-overseer-suite' ); ?></li>
				</ol>
				<p class="clm-app-help"><?php esc_html_e( 'Using another browser on iPhone or iPad? Copy this address below and open it in Safari to add the Home Screen icon.', 'clm-overseer-suite' ); ?></p>
			</div>

			<div data-clm-install-details="ios-other" hidden>
				<ol class="clm-app-steps">
					<li><?php esc_html_e( 'Open Safari and paste the copied address.', 'clm-overseer-suite' ); ?></li>
					<li><?php esc_html_e( 'Tap Share, choose Add to Home Screen, then open the new Cong. Assistant icon.', 'clm-overseer-suite' ); ?></li>
				</ol>
			</div>

			<div data-clm-install-details="android" hidden>
				<div class="clm-install-actions">
					<a
						id="clm-install-android-store"
						class="clm-install-btn clm-install-btn--primary"
						href="<?php echo esc_url( Mobile::ANDROID_STORE_URL ); ?>"
						rel="noopener noreferrer"
					><?php esc_html_e( 'Get the Android app on Google Play', 'clm-overseer-suite' ); ?></a>
				</div>
				<p class="clm-app-help"><?php esc_html_e( 'Only if your administrator told you to use this web app instead: open your browser menu, choose Install app or Add to Home screen, then open the new icon.', 'clm-overseer-suite' ); ?></p>
			</div>

			<div data-clm-install-details="desktop-chromium" hidden>
				<p id="clm-install-desktop-prompt-fallback" class="clm-app-help" hidden><?php esc_html_e( 'Or use the install icon in your browser address bar or menu.', 'clm-overseer-suite' ); ?></p>
				<ol id="clm-install-desktop-manual-steps" class="clm-app-steps">
					<li><?php esc_html_e( 'Open your browser menu or click the install icon in the address bar and choose Install app.', 'clm-overseer-suite' ); ?></li>
					<li><?php esc_html_e( 'Open the installed Cong. Assistant icon before entering a connection code.', 'clm-overseer-suite' ); ?></li>
				</ol>
			</div>

			<div data-clm-install-details="desktop-other" hidden>
				<p class="clm-app-help"><?php esc_html_e( 'If your browser offers Add to Dock or Install app in its menu, you can also install it there, then open the installed icon to connect.', 'clm-overseer-suite' ); ?></p>
			</div>

			<p class="clm-app-help clm-install-footer-note"><?php esc_html_e( 'Already installed? Open the Home Screen icon to continue.', 'clm-overseer-suite' ); ?></p>
		</section>

		<section id="clm-pairing-panel" class="clm-app-card" aria-labelledby="clm-pairing-title" hidden>
			<h2 id="clm-pairing-title"><?php esc_html_e( 'Connect this device', 'clm-overseer-suite' ); ?></h2>
			<p><?php esc_html_e( 'Scan a pairing QR code, paste a connect link, or enter a connection code from an administrator.', 'clm-overseer-suite' ); ?></p>
			<div id="clm-qr-scan-actions" class="clm-pairing-scan-actions">
				<button id="clm-scan-qr-btn" class="clm-install-btn clm-install-btn--primary" type="button">
					<svg class="clm-install-btn-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M4 7V5a1 1 0 0 1 1-1h2m10 0h2a1 1 0 0 1 1 1v2m0 10v2a1 1 0 0 1-1 1h-2M7 20H5a1 1 0 0 1-1-1v-2M8 8h3v3H8zm5 0h3v3h-3zM8 13h3v3H8zm5 2h3m-1.5-2v4"/></svg>
					<span><?php esc_html_e( 'Scan pairing QR code', 'clm-overseer-suite' ); ?></span>
				</button>
			</div>
			<div id="clm-qr-scanner" class="clm-qr-scanner" hidden>
				<div class="clm-qr-viewport">
					<video id="clm-qr-video" class="clm-qr-video" playsinline muted autoplay></video>
				</div>
				<p id="clm-qr-status" class="clm-app-help" role="status" aria-live="polite"><?php esc_html_e( 'Point the camera at the pairing QR code.', 'clm-overseer-suite' ); ?></p>
				<button id="clm-qr-cancel" class="clm-install-btn clm-install-btn--secondary" type="button"><?php esc_html_e( 'Cancel scanning', 'clm-overseer-suite' ); ?></button>
			</div>
			<div id="clm-pairing-confirm" class="clm-pairing-confirm" hidden>
				<h3 id="clm-pairing-confirm-title"><?php esc_html_e( 'Participant connection', 'clm-overseer-suite' ); ?></h3>
				<p id="clm-pairing-confirm-host" class="clm-pairing-confirm-host"></p>
				<p class="clm-app-help"><?php esc_html_e( 'Check that this is your congregation’s website before you connect.', 'clm-overseer-suite' ); ?></p>
				<div class="clm-pairing-confirm-actions">
					<button id="clm-pairing-confirm-btn" class="clm-install-btn clm-install-btn--primary" type="button"><?php esc_html_e( 'Confirm and connect', 'clm-overseer-suite' ); ?></button>
					<button id="clm-pairing-confirm-cancel" class="clm-install-btn clm-install-btn--secondary" type="button"><?php esc_html_e( 'Cancel', 'clm-overseer-suite' ); ?></button>
				</div>
			</div>
			<form id="clm-pairing-form" class="clm-app-form">
				<label for="clm-pairing-code"><?php esc_html_e( 'Connection code', 'clm-overseer-suite' ); ?></label>
				<input
					id="clm-pairing-code"
					name="pairingCode"
					type="text"
					inputmode="text"
					autocomplete="one-time-code"
					autocapitalize="characters"
					autocorrect="off"
					spellcheck="false"
					enterkeyhint="go"
					maxlength="1000"
					placeholder="XXXX-XXXX-XXXX"
					aria-describedby="clm-pairing-code-help"
					required
				>
				<p id="clm-pairing-code-help" class="clm-app-help"><?php esc_html_e( 'To paste a copied code or link, press and hold in the box, then tap Paste. Capitals and dashes don’t matter.', 'clm-overseer-suite' ); ?></p>
				<button type="submit"><?php esc_html_e( 'Connect securely', 'clm-overseer-suite' ); ?></button>
			</form>
			<div id="clm-connection-recovery" class="clm-app-form clm-app-card--warning" hidden>
				<h3><?php esc_html_e( 'Reset an unusable connection', 'clm-overseer-suite' ); ?></h3>
				<p><?php esc_html_e( 'This removes only the saved connection on this device. If WordPress still lists this device under Mobile App, an administrator should disconnect it there before you use a new connection code.', 'clm-overseer-suite' ); ?></p>
				<button id="clm-reset-unusable-connection" class="clm-app-button--danger" type="button"><?php esc_html_e( 'Reset saved connection', 'clm-overseer-suite' ); ?></button>
			</div>
		</section>
		</div>

		<section id="clm-connected-panel" class="clm-app-connected" aria-label="<?php esc_attr_e( 'Participant app', 'clm-overseer-suite' ); ?>" hidden>
			<header class="clm-topbar">
				<button id="clm-participant-back" class="clm-topbar-back" type="button" aria-label="<?php esc_attr_e( 'Back to More', 'clm-overseer-suite' ); ?>" hidden>
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6"/></svg>
					<span><?php esc_html_e( 'More', 'clm-overseer-suite' ); ?></span>
				</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-participant-title" class="clm-topbar-title"><?php esc_html_e( 'Overview', 'clm-overseer-suite' ); ?></h1>
					<p id="clm-participant-subtitle" class="clm-topbar-sub" hidden></p>
				</div>
				<button id="clm-inbox-btn" class="clm-topbar-inbox" type="button" data-clm-view="inbox" aria-current="false" aria-label="<?php esc_attr_e( 'Inbox', 'clm-overseer-suite' ); ?>">
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9m-4.27 13a2 2 0 0 1-3.46 0"/></svg>
					<span id="clm-inbox-badge" class="clm-topbar-badge" aria-hidden="true" hidden></span>
					<span class="clm-sr-only"><?php esc_html_e( 'Inbox', 'clm-overseer-suite' ); ?></span>
				</button>
				<button id="clm-refresh" class="clm-topbar-refresh" type="button" aria-label="<?php esc_attr_e( 'Refresh assignments', 'clm-overseer-suite' ); ?>">
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M20 12a8 8 0 1 1-2.34-5.66L20 8.5M20 4v4.5h-4.5"/></svg>
					<span class="clm-sr-only"><?php esc_html_e( 'Refresh assignments', 'clm-overseer-suite' ); ?></span>
				</button>
			</header>

			<div id="clm-participant-main">
			<div id="clm-overview-content"></div>
			<div id="clm-schedule-content" hidden></div>
			<?php // Says which week the Schedule shows after ‹, › or a week button; the week row itself is redrawn, so it cannot. ?>
			<p id="clm-schedule-announcer" class="clm-sr-only" aria-live="polite"></p>
			<div id="clm-inbox-content" hidden></div>
			<?php // Pages opened from More: the Notice board, the hall cleaning plan and the talk outlines a person can give. ?>
			<div id="clm-notices-content" hidden></div>
			<div id="clm-hall-cleaning-content" hidden></div>
			<div id="clm-outlines-content" hidden></div>
			<div id="clm-report-content" hidden></div>
			<div id="clm-shepherding-content" hidden></div>
			<div id="clm-attendance-content" hidden></div>
			<div id="clm-territories-content" class="clm-territories" hidden></div>
			<div id="clm-public-witnessing-content" class="clm-public-witnessing" hidden></div>
			<div id="clm-maintenance-content" class="clm-maintenance" hidden></div>
			<div id="clm-more-content" class="clm-more-section" hidden></div>
			<div id="clm-settings-content" hidden></div>
			<section id="clm-settings-actions" class="clm-settings-card clm-settings-danger-card" hidden>
				<h2 class="clm-section-title"><?php esc_html_e( 'Disconnect', 'clm-overseer-suite' ); ?></h2>
				<p class="clm-help"><?php esc_html_e( 'Remove the saved connection from this device. You will need a new connection code to connect again.', 'clm-overseer-suite' ); ?></p>
				<button id="clm-disconnect" class="clm-app-button--danger" type="button"><?php esc_html_e( 'Disconnect this device', 'clm-overseer-suite' ); ?></button>
			</section>
			</div>

			<nav class="clm-app-nav clm-bottom-nav" aria-label="<?php esc_attr_e( 'App sections', 'clm-overseer-suite' ); ?>">
				<button type="button" data-clm-view="overview" aria-current="page">
					<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>
					<span class="clm-bottom-nav-label"><?php esc_html_e( 'Overview', 'clm-overseer-suite' ); ?></span>
				</button>
				<?php // The read-only congregation schedule (since plugin 0.1.221); hidden again when the site has no route for it. ?>
				<button id="clm-schedule-nav" type="button" data-clm-view="schedule" aria-current="false">
					<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M7 3v3m10-3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z"/></svg>
					<span class="clm-bottom-nav-label"><?php esc_html_e( 'Schedule', 'clm-overseer-suite' ); ?></span>
				</button>
				<button type="button" data-clm-view="report" aria-current="false">
					<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5h6M9 12h6M9 16h4"/></svg>
					<span class="clm-bottom-nav-label"><?php esc_html_e( 'Service', 'clm-overseer-suite' ); ?></span>
				</button>
				<?php // Shown once WordPress confirms there is something in it: a territory servant's tools, or the person's own cards. ?>
				<button id="clm-territories-nav" type="button" data-clm-view="territories" aria-current="false" hidden>
					<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M9 18 3 21V6l6-3 6 3 6-3v15l-6 3-6-3Zm0-15v15m6-12v15"/></svg>
					<span class="clm-bottom-nav-label"><?php esc_html_e( 'Maps', 'clm-overseer-suite' ); ?></span>
				</button>
				<?php // Everything else, Settings too: for everyone, so the bar is the same for all. ?>
				<button id="clm-more-nav" type="button" data-clm-view="more" aria-current="false">
					<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round" d="M5 12h.01M12 12h.01M19 12h.01"/></svg>
					<span class="clm-bottom-nav-label"><?php esc_html_e( 'More', 'clm-overseer-suite' ); ?></span>
				</button>
			</nav>
		</section>

		<section id="clm-admin-panel" class="clm-app-connected" aria-label="<?php esc_attr_e( 'Administrator app', 'clm-overseer-suite' ); ?>" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden>
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6"/></svg>
					<span><?php esc_html_e( 'More', 'clm-overseer-suite' ); ?></span>
				</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title"><?php esc_html_e( 'Congregation Assistant', 'clm-overseer-suite' ); ?></h1>
					<p id="clm-admin-status" class="clm-topbar-sub" role="status" aria-live="polite"></p>
				</div>
				<button id="clm-admin-inbox-btn" class="clm-topbar-inbox" type="button" aria-label="<?php esc_attr_e( 'Inbox', 'clm-overseer-suite' ); ?>" hidden>
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9m-4.27 13a2 2 0 0 1-3.46 0"/></svg>
					<span id="clm-admin-inbox-badge" class="clm-topbar-badge" aria-hidden="true" hidden></span>
					<span class="clm-sr-only"><?php esc_html_e( 'Inbox', 'clm-overseer-suite' ); ?></span>
				</button>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button" aria-label="<?php esc_attr_e( 'Refresh section', 'clm-overseer-suite' ); ?>">
					<svg class="clm-topbar-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M20 12a8 8 0 1 1-2.34-5.66L20 8.5M20 4v4.5h-4.5"/></svg>
					<span class="clm-sr-only"><?php esc_html_e( 'Refresh section', 'clm-overseer-suite' ); ?></span>
				</button>
			</header>

			<div id="clm-admin-main">
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" class="clm-settings-card clm-settings-danger-card" hidden>
				<h2 class="clm-section-title"><?php esc_html_e( 'Disconnect', 'clm-overseer-suite' ); ?></h2>
				<p class="clm-help"><?php esc_html_e( 'Remove the saved connection from this device. You will need a new connection code to connect again.', 'clm-overseer-suite' ); ?></p>
				<button id="clm-admin-disconnect" class="clm-app-button--danger" type="button"><?php esc_html_e( 'Disconnect this device', 'clm-overseer-suite' ); ?></button>
			</section>
			</div>

			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav" aria-label="<?php esc_attr_e( 'Administrator sections', 'clm-overseer-suite' ); ?>"></nav>
		</section>

		<div id="clm-app-toast" class="clm-app-toast clm-admin-toast" data-clm-admin-toast="1" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden>
			<p id="clm-app-toast-text" class="clm-app-toast-text"></p>
			<button id="clm-app-toast-dismiss" class="clm-app-toast-dismiss" type="button" hidden><?php esc_html_e( 'Dismiss', 'clm-overseer-suite' ); ?></button>
		</div>

		<p id="clm-app-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>

		<noscript>
			<section class="clm-app-card clm-app-card--warning" role="alert">
				<h2><?php esc_html_e( 'JavaScript is required', 'clm-overseer-suite' ); ?></h2>
				<p><?php esc_html_e( 'Enable JavaScript to connect this device and view assignments securely.', 'clm-overseer-suite' ); ?></p>
			</section>
		</noscript>
	</main>
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Nonced standalone module deliberately bypasses theme and unrelated plugin hooks. ?>
	<script type="module" nonce="<?php echo esc_attr( $nonce ); ?>" src="<?php echo esc_url( $script_url ); ?>"></script>
</body>
</html>
