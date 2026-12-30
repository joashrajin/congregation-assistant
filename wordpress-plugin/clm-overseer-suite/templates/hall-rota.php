<?php
/**
 * Standalone view-only page for the hall cleaning and gardening rota.
 *
 * The view-only link is https://<site>/clm/hall-rota/#k=<key>. The part after
 * "#" never reaches this server, so the page itself holds no rota and no
 * secret: its inline script reads the key in the browser and asks this site's
 * REST API for the rota (congregation names and dates only) in a request body.
 * See Hall_Rota_Link.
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
	$clm_rota_nonce    = Participant_Web_App::csp_nonce();
	$clm_rota_icon     = Participant_Web_App::asset_url( 'assets/participant-app-icon.svg' );
	$clm_rota_endpoint = Participant_Web_App::rest_root_url() . 'hall-rota';
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'This page could not verify its secure site address.', 'clm-overseer-suite' ),
		esc_html__( 'Hall rota unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}
$clm_rota_script = Participant_Web_App::hall_rota_script();
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="light dark">
	<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
	<meta name="referrer" content="no-referrer">
	<title><?php esc_html_e( 'Kingdom Hall cleaning and gardening', 'clm-overseer-suite' ); ?></title>
	<link rel="icon" href="<?php echo esc_url( $clm_rota_icon ); ?>" type="image/svg+xml">
	<style nonce="<?php echo esc_attr( $clm_rota_nonce ); ?>">
		:root { color-scheme: light dark; --bg: #f7f9fc; --surface: #fff; --text: #17212a; --muted: #455565; --border: #b9c7d4; --band: #eef1f4; --accent: #0b5cad; --accent-text: #fff; --focus: #d33f00; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 18px; line-height: 1.5; }
		@media (prefers-color-scheme: dark) { :root { --bg: #101820; --surface: #182430; --text: #eef3f8; --muted: #b8c6d4; --border: #4b5d70; --band: #223140; --accent: #8cc4ff; --accent-text: #0b1620; --focus: #ffb38a; } }
		* { box-sizing: border-box; }
		body { margin: 0; min-height: 100vh; background: var(--bg); color: var(--text); }
		main { max-width: 46rem; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
		header { text-align: center; }
		h1 { font-size: 1.5rem; line-height: 1.25; margin: 0.5rem 0 0.25rem; }
		.muted { color: var(--muted); }
		.card { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 1rem 1.25rem; margin-top: 1.25rem; }
		table { width: 100%; border-collapse: collapse; margin-top: 1rem; background: var(--surface); }
		th, td { text-align: left; vertical-align: top; padding: 0.6rem 0.5rem; border-bottom: 1px solid var(--border); overflow-wrap: anywhere; }
		thead th { font-size: 0.85rem; color: var(--muted); }
		tr.month th { background: var(--band); font-weight: 600; font-size: 0.9rem; }
		.this-week-label { font-weight: 400; color: var(--muted); }
		th.week { font-weight: 600; white-space: nowrap; }
		.blank { color: var(--muted); }
		.button { display: inline-block; min-height: 3rem; padding: 0.7rem 1.5rem; border: 2px solid var(--accent); border-radius: 999px; background: transparent; color: var(--accent); font: inherit; font-weight: 600; cursor: pointer; }
		.actions { text-align: center; margin-top: 1.5rem; }
		.sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
		button:focus-visible { outline: 3px solid var(--focus); outline-offset: 3px; }
		@media (max-width: 34rem) { th.week { white-space: normal; } th, td { padding: 0.5rem 0.3rem; } }
		@media print { :root { color-scheme: light; --bg: #fff; --surface: #fff; --text: #000; --muted: #333; --border: #999; --band: #eee; font-size: 11pt; } .actions, .no-print { display: none !important; } main { max-width: none; padding: 0; } tr { break-inside: avoid; } }
	</style>
</head>
<body>
	<main>
		<header>
			<img class="no-print" src="<?php echo esc_url( $clm_rota_icon ); ?>" width="64" height="64" alt="">
			<h1><?php esc_html_e( 'Kingdom Hall cleaning and gardening', 'clm-overseer-suite' ); ?></h1>
			<p id="clm-rota-congregations" class="muted"></p>
		</header>

		<p id="clm-rota-status" class="sr-only no-print" role="status" aria-live="polite" aria-atomic="true"></p>
		<p id="clm-rota-alert" class="sr-only no-print" role="alert" aria-atomic="true"></p>

		<p id="clm-rota-loading" class="card" role="status"><?php esc_html_e( 'Loading the rota…', 'clm-overseer-suite' ); ?></p>

		<section id="clm-rota-ready" hidden>
			<table id="clm-rota-weeks">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Week (Monday to Sunday)', 'clm-overseer-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Hall cleaning', 'clm-overseer-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Gardening', 'clm-overseer-suite' ); ?></th>
					</tr>
				</thead>
			</table>
			<p class="muted"><?php esc_html_e( '“Not planned yet” means nobody has been chosen for that week.', 'clm-overseer-suite' ); ?></p>
			<p class="actions"><button id="clm-rota-print" class="button" type="button"><?php esc_html_e( 'Print', 'clm-overseer-suite' ); ?></button></p>
		</section>

		<section id="clm-rota-invalid" class="card" hidden>
			<p><?php esc_html_e( 'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.', 'clm-overseer-suite' ); ?></p>
		</section>

		<section id="clm-rota-unavailable" class="card" hidden>
			<p><?php esc_html_e( 'The rota could not be loaded right now. Check your connection and try again later.', 'clm-overseer-suite' ); ?></p>
			<p class="actions"><button id="clm-rota-retry" class="button" type="button"><?php esc_html_e( 'Try again', 'clm-overseer-suite' ); ?></button></p>
		</section>

		<noscript>
			<p class="card"><?php esc_html_e( 'Turn on JavaScript to see the rota.', 'clm-overseer-suite' ); ?></p>
		</noscript>

		<p class="muted no-print"><?php esc_html_e( 'Anyone with this link can see the rota. It shows congregations and dates only.', 'clm-overseer-suite' ); ?></p>
	</main>
	<div
		id="clm-rota-config"
		hidden
		data-endpoint="<?php echo esc_url( $clm_rota_endpoint ); ?>"
		data-not-planned="<?php esc_attr_e( 'Not planned yet', 'clm-overseer-suite' ); ?>"
		data-this-week="<?php esc_attr_e( 'this week', 'clm-overseer-suite' ); ?>"
		data-status-loading="<?php esc_attr_e( 'Loading the rota…', 'clm-overseer-suite' ); ?>"
		data-status-ready="<?php esc_attr_e( 'Rota loaded.', 'clm-overseer-suite' ); ?>"
		data-status-invalid="<?php esc_attr_e( 'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.', 'clm-overseer-suite' ); ?>"
		data-status-unavailable="<?php esc_attr_e( 'The rota could not be loaded right now. Check your connection and try again later.', 'clm-overseer-suite' ); ?>"
	></div>
	<?php if ( is_string( $clm_rota_script ) ) : ?>
		<script nonce="<?php echo esc_attr( $clm_rota_nonce ); ?>">
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed, size-checked plugin asset that cannot close this element.
		echo $clm_rota_script;
		?>
		</script>
	<?php endif; ?>
</body>
</html>
