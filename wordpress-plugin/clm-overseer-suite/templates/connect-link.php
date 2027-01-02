<?php
/**
 * Standalone connect-link landing page.
 *
 * A connect link is https://<site>/clm/connect/#c=<one-time code>&r=<REST path>,
 * with "&m=a" added for an administrator's link (since plugin 0.1.230).
 * The part after "#" never reaches this server, so the page holds no secret:
 * its inline script reads the code in the browser and removes it from the
 * address bar and history. On Android it offers an "Open in the app" link that
 * only the Congregation Assistant Android app can answer; the app then shows
 * the website and waits for a tap before it connects. On a computer it draws a
 * QR code of the link in the browser itself, and on iPhone and iPad it points
 * to the web app.
 *
 * This intentionally omits wp_head() and wp_footer() so themes, analytics and
 * unrelated plugin scripts cannot see the page.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

try {
	$clm_connect_nonce = Participant_Web_App::csp_nonce();
	$clm_connect_icon  = Participant_Web_App::asset_url( 'assets/participant-app-icon.svg' );
	$clm_app_url       = Participant_Web_App::app_url();
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'This connect page could not verify its secure site address.', 'clm-overseer-suite' ),
		esc_html__( 'Connect link unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}
$clm_connect_server = '';
try {
	$clm_connect_server = Mobile::connect_link_server_url();
} catch ( \Throwable $error ) {
	// The page then explains that connect links are unavailable on this site.
	$clm_connect_server = '';
}
$clm_connect_script = Participant_Web_App::connect_script();
$clm_connect_host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="light dark">
	<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
	<meta name="referrer" content="no-referrer">
	<title><?php esc_html_e( 'Connect Congregation Assistant', 'clm-overseer-suite' ); ?></title>
	<link rel="icon" href="<?php echo esc_url( $clm_connect_icon ); ?>" type="image/svg+xml">
	<style nonce="<?php echo esc_attr( $clm_connect_nonce ); ?>">
		:root { color-scheme: light dark; --bg: #f8f9ff; --surface: #fff; --text: #0b1c30; --muted: #434655; --border: #c4c5d7; --input-border: #76778a; --accent: #1d4ed8; --accent-hover: #eff4ff; --accent-text: #fff; --focus: #d33f00; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 16px; line-height: 1.5; }
		@media (prefers-color-scheme: dark) { :root { --bg: #101820; --surface: #182430; --text: #eef3f8; --muted: #b8c6d4; --border: #4b5d70; --input-border: #73889e; --accent: #8cc4ff; --accent-hover: #213145; --accent-text: #0b1620; --focus: #ffb38a; } }
		* { box-sizing: border-box; }
		/* The classes below set "display", which would otherwise undo "hidden". */
		[hidden] { display: none !important; }
		body { margin: 0; min-height: 100vh; background: var(--bg); color: var(--text); display: flex; flex-direction: column; justify-content: center; align-items: center; padding: 2rem 1.25rem; }
		main { width: 100%; max-width: 32.5rem; }
		header { text-align: center; margin-bottom: 1.5rem; }
		.brand-icon { width: 56px; height: 56px; display: block; margin: 0 auto 0.85rem; }
		h1 { font-size: 1.5rem; line-height: 1.3; font-weight: 600; letter-spacing: -0.015em; margin: 0 0 0.35rem; }
		h2 { font-size: 1.25rem; line-height: 1.35; font-weight: 600; letter-spacing: -0.01em; margin: 0 0 0.5rem; }
		h3 { font-size: 1rem; line-height: 1.4; font-weight: 600; margin: 0 0 0.75rem; }
		p { margin: 0 0 0.9rem; }
		p:last-child { margin-bottom: 0; }
		.card { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 1.75rem; }
		.center { text-align: center; }
		.muted { color: var(--muted); font-size: 0.9rem; }
		.small { font-size: 0.85rem; }
		.divider { border: 0; border-top: 1px solid var(--border); margin: 1.5rem 0; }
		.qr-frame { display: inline-flex; align-items: center; justify-content: center; background: #fff; border: 1px solid var(--border); border-radius: 12px; padding: 1rem; margin: 1rem auto 0.25rem; max-width: 100%; }
		.qr-frame svg { display: block; width: 192px; height: 192px; max-width: 100%; height: auto; }
		.copy-row { display: flex; align-items: stretch; gap: 0.75rem; flex-wrap: wrap; }
		.link-input { flex: 1 1 14rem; min-width: 0; background: var(--surface); color: var(--text); border: 1px solid var(--input-border); border-radius: 8px; padding: 0.65rem 0.85rem; font: inherit; font-size: 0.9rem; }
		.button { display: inline-flex; align-items: center; justify-content: center; width: 100%; min-height: 3.1rem; padding: 0.75rem 1.25rem; border: 2px solid transparent; border-radius: 999px; background: var(--accent); color: var(--accent-text); font: inherit; font-size: 0.95rem; font-weight: 600; text-align: center; text-decoration: none; cursor: pointer; }
		.button.secondary { background: transparent; color: var(--accent); border: 1.5px solid var(--accent); }
		.button.secondary:hover { background: var(--accent-hover); }
		.button.inline-copy { width: auto; min-height: 2.75rem; padding: 0.6rem 1.25rem; flex: 0 0 auto; white-space: nowrap; }
		.status { min-height: 1.25em; margin-top: 0.65rem; }
		.fallback-field { margin-top: 0.75rem; }
		.fallback-field .link-input { width: 100%; }
		.inline-link { color: var(--accent); font-weight: 500; text-underline-offset: 2px; }
		.steps { margin: 0 0 1rem; padding-left: 1.35rem; }
		.steps li { margin-bottom: 0.5rem; }
		.steps .copy-row { margin-top: 0.5rem; }
		.steps li:last-child { margin-bottom: 0; }
		.footer-note { text-align: center; margin-top: 1.5rem; }
		a:focus-visible, button:focus-visible, input:focus-visible, summary:focus-visible { outline: 3px solid var(--focus); outline-offset: 2px; }
		summary { cursor: pointer; font-weight: 600; min-height: 2.75rem; padding: 0.5rem 0; }
		@media (max-width: 480px) { .card { padding: 1.25rem; } .button.inline-copy { width: 100%; } }
		@media (forced-colors: active) { .button, .button.secondary { border-color: ButtonBorder; } a.button { border-color: LinkText; } a.button:hover, a.button:focus-visible { text-decoration: underline; } a:focus-visible, button:focus-visible, input:focus-visible, summary:focus-visible { outline-color: Highlight; } }
	</style>
</head>
<body>
	<main>
		<header>
			<img class="brand-icon" src="<?php echo esc_url( $clm_connect_icon ); ?>" width="56" height="56" alt="">
			<h1><?php esc_html_e( 'Connect Congregation Assistant', 'clm-overseer-suite' ); ?></h1>
			<p class="muted">
				<?php
				/* translators: %s: this website's host name, for example example.org */
				echo esc_html( sprintf( __( 'This link is from %s.', 'clm-overseer-suite' ), $clm_connect_host ) );
				?>
			</p>
		</header>

		<section id="clm-connect-ready" class="card" hidden>
			<p><?php esc_html_e( 'Tap the button to open the app on this phone. The app shows this website and asks you to confirm before it connects.', 'clm-overseer-suite' ); ?></p>
			<p id="clm-connect-admin" hidden><?php esc_html_e( 'This link connects the app as an administrator. Update Congregation Assistant to the latest version first: older versions cannot open this link. The phone needs Android 10 or newer and a screen lock (PIN, pattern or password).', 'clm-overseer-suite' ); ?></p>
			<p><a id="clm-connect-open" class="button" href="#"><?php esc_html_e( 'Open in the app', 'clm-overseer-suite' ); ?></a></p>
			<p class="muted"><?php esc_html_e( 'No app yet? The button opens Google Play. Install Congregation Assistant, then tap the link in your message again.', 'clm-overseer-suite' ); ?></p>
			<details>
				<summary><?php esc_html_e( 'The button does nothing?', 'clm-overseer-suite' ); ?></summary>
				<p><?php esc_html_e( 'Copy the link, open Congregation Assistant, tap Advanced, and paste it under “Paste a connect link”.', 'clm-overseer-suite' ); ?></p>
				<p><button id="clm-connect-copy" class="button secondary" type="button"><?php esc_html_e( 'Copy link', 'clm-overseer-suite' ); ?></button></p>
				<p id="clm-connect-copied" class="muted status" role="status" aria-live="polite"></p>
				<div id="clm-connect-copy-fallback" class="fallback-field" hidden>
					<input id="clm-connect-link-input" class="link-input" type="text" readonly autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Connect link', 'clm-overseer-suite' ); ?>">
				</div>
			</details>
		</section>

		<section id="clm-connect-desktop" class="card" hidden>
			<div class="center">
				<div id="clm-connect-desktop-publisher" hidden>
					<h2><?php esc_html_e( 'Scan with your phone or iPad', 'clm-overseer-suite' ); ?></h2>
					<p class="muted"><?php esc_html_e( 'Open Congregation Assistant on your phone or iPad, choose Scan pairing QR code, and point the camera at this code.', 'clm-overseer-suite' ); ?></p>
					<p class="muted small">
						<?php
						printf(
							/* translators: %s: link to the Congregation Assistant web app */
							esc_html__( 'On an iPhone or iPad, first open the %s in Safari and add it to the Home Screen.', 'clm-overseer-suite' ),
							'<a class="inline-link" href="' . esc_url( $clm_app_url ) . '">' . esc_html__( 'Congregation Assistant web app', 'clm-overseer-suite' ) . '</a>'
						);
						?>
					</p>
				</div>
				<div id="clm-connect-desktop-admin" hidden>
					<h2><?php esc_html_e( 'Scan with your Android phone', 'clm-overseer-suite' ); ?></h2>
					<p class="muted"><?php esc_html_e( 'Open Congregation Assistant on your Android phone, choose Scan pairing QR code, and point the camera at this code.', 'clm-overseer-suite' ); ?></p>
					<p class="muted"><?php esc_html_e( 'This link connects the app as an administrator. Update Congregation Assistant to the latest version first: older versions cannot open this link. The phone needs Android 10 or newer and a screen lock (PIN, pattern or password).', 'clm-overseer-suite' ); ?></p>
					<p class="muted small"><?php esc_html_e( 'This link does not work on an iPhone or iPad. Ask whoever sent it for a connection code instead.', 'clm-overseer-suite' ); ?></p>
				</div>
				<div id="clm-connect-qr-frame" class="qr-frame" hidden>
					<div id="clm-connect-qr"></div>
				</div>
			</div>
			<hr class="divider">
			<div>
				<h3><?php esc_html_e( 'Or send the link to that device', 'clm-overseer-suite' ); ?></h3>
				<div class="copy-row">
					<input id="clm-connect-desktop-input" class="link-input" type="text" readonly autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Connect link', 'clm-overseer-suite' ); ?>">
					<button id="clm-connect-desktop-copy" class="button secondary inline-copy" type="button"><?php esc_html_e( 'Copy link', 'clm-overseer-suite' ); ?></button>
				</div>
				<p id="clm-connect-desktop-status" class="muted small status" role="status" aria-live="polite"></p>
			</div>
		</section>

		<section id="clm-connect-ios" class="card" hidden>
			<h2><?php esc_html_e( 'Connect on iPhone or iPad', 'clm-overseer-suite' ); ?></h2>
			<ol class="steps">
				<li>
					<?php esc_html_e( 'Tap Copy link.', 'clm-overseer-suite' ); ?>
					<div class="copy-row">
						<input id="clm-connect-ios-input" class="link-input" type="text" readonly autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Connect link', 'clm-overseer-suite' ); ?>">
						<button id="clm-connect-ios-copy" class="button inline-copy" type="button"><?php esc_html_e( 'Copy link', 'clm-overseer-suite' ); ?></button>
					</div>
					<p id="clm-connect-ios-status" class="muted small status" role="status" aria-live="polite"></p>
				</li>
				<li><?php esc_html_e( 'Open Cong. Assistant from your Home Screen.', 'clm-overseer-suite' ); ?></li>
				<li><?php esc_html_e( 'Press and hold in the code box, then tap Paste.', 'clm-overseer-suite' ); ?></li>
			</ol>
			<hr class="divider">
			<p><?php esc_html_e( 'No icon yet? Open the web app in Safari and add it to your Home Screen first. Then tap the link in your message again.', 'clm-overseer-suite' ); ?></p>
			<p><a id="clm-connect-ios-app" class="button secondary" href="<?php echo esc_url( $clm_app_url ); ?>"><?php esc_html_e( 'Open the web app', 'clm-overseer-suite' ); ?></a></p>
		</section>

		<section id="clm-connect-ios-admin" class="card" hidden>
			<h2><?php esc_html_e( 'This link is for an Android phone', 'clm-overseer-suite' ); ?></h2>
			<p><?php esc_html_e( 'It connects an administrator and works only in the Android app. For an iPhone or iPad, ask whoever sent it for a connection code.', 'clm-overseer-suite' ); ?></p>
			<p><a class="button secondary" href="<?php echo esc_url( $clm_app_url ); ?>"><?php esc_html_e( 'Open the web app', 'clm-overseer-suite' ); ?></a></p>
		</section>

		<section id="clm-connect-invalid" class="card" hidden>
			<p><?php esc_html_e( 'This link is incomplete or was changed. Ask whoever sent it for a new link.', 'clm-overseer-suite' ); ?></p>
		</section>

		<section id="clm-connect-unavailable" class="card" hidden>
			<p><?php esc_html_e( 'Connect links are not available on this website right now. Ask whoever sent it for a QR code instead.', 'clm-overseer-suite' ); ?></p>
		</section>

		<noscript>
			<p class="card"><?php esc_html_e( 'Turn on JavaScript to use this link, or open Congregation Assistant, tap Advanced, and paste the link.', 'clm-overseer-suite' ); ?></p>
		</noscript>

		<p class="muted small footer-note"><?php esc_html_e( 'Each link works once and stops working 24 hours after it was made.', 'clm-overseer-suite' ); ?></p>
	</main>
	<div
		id="clm-connect-config"
		hidden
		data-server="<?php echo esc_url( $clm_connect_server ); ?>"
		data-package="<?php echo esc_attr( Mobile::ANDROID_PACKAGE ); ?>"
		data-store="<?php echo esc_url( Mobile::ANDROID_STORE_URL ); ?>"
		data-qr-label="<?php esc_attr_e( 'Pairing QR code for Congregation Assistant', 'clm-overseer-suite' ); ?>"
		data-copied="<?php esc_attr_e( 'Link copied. Paste it in the app under Advanced.', 'clm-overseer-suite' ); ?>"
		data-copied-forward="<?php esc_attr_e( 'Link copied. Send it to the device you want to connect.', 'clm-overseer-suite' ); ?>"
		data-copied-ios="<?php esc_attr_e( 'Link copied. Now open Cong. Assistant from your Home Screen.', 'clm-overseer-suite' ); ?>"
		data-copy-fallback="<?php esc_attr_e( 'Select and copy the link below, then paste it in the app under Advanced.', 'clm-overseer-suite' ); ?>"
		data-copy-fallback-forward="<?php esc_attr_e( 'Select and copy the link above, then send it to the device you want to connect.', 'clm-overseer-suite' ); ?>"
		data-copy-fallback-ios="<?php esc_attr_e( 'Select and copy the link above, then open Cong. Assistant from your Home Screen.', 'clm-overseer-suite' ); ?>"
	></div>
	<?php if ( is_string( $clm_connect_script ) ) : ?>
		<script nonce="<?php echo esc_attr( $clm_connect_nonce ); ?>">
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed, size-checked plugin asset that cannot close this element.
		echo $clm_connect_script;
		?>
		</script>
	<?php endif; ?>
</body>
</html>
