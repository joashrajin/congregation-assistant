<?php
/**
 * Standalone, dependency-free public form shell.
 *
 * Intentionally does not call wp_head()/wp_footer(): a sensitive invite page
 * must not inherit theme, analytics, embeds, remote fonts, or unrelated plugin
 * scripts. All visible invite-specific data arrives only after the fragment
 * token has been exchanged.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

$purpose              = Public_Forms::current_page_purpose();
$is_emergency         = 'emergency' === $purpose;
$page_title           = $is_emergency ? __( 'Emergency information', 'clm-overseer-suite' ) : __( 'Public talk confirmation', 'clm-overseer-suite' );
$version              = defined( 'CLM_OVERSEER_SUITE_VERSION' ) ? CLM_OVERSEER_SUITE_VERSION : '0.1.353';
$wordpress_com_hosted = Security_Hardening::wordpress_com_hosted();
try {
	$session_url        = Public_Forms::public_rest_url( 'clm/v1/public/session' );
	$session_extend_url = Public_Forms::public_rest_url( 'clm/v1/public/session/extend' );
	$emergency_url      = Public_Forms::public_rest_url( 'clm/v1/public/emergency' );
	$deletion_url       = Public_Forms::public_rest_url( 'clm/v1/public/emergency/deletion-request' );
	$talk_url           = Public_Forms::public_rest_url( 'clm/v1/public/talk-confirmation' );
	$privacy_url        = Public_Forms::require_privacy_policy_url();
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'This secure form is unavailable until the site has a safely configured HTTPS origin and a public, unpassworded Privacy Policy.', 'clm-overseer-suite' ),
		esc_html__( 'Secure form unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}
try {
	$profile           = Domain\Congregation_Profile::values();
	$default_country   = (string) ( $profile['defaultCountry'] ?? '' );
	$congregation_name = Domain\Congregation_Profile::congregation_name();
} catch ( \Throwable $error ) {
	wp_die(
		esc_html__( 'This secure form is unavailable because the congregation workflow settings could not be read safely. Ask the site administrator to repair the configuration.', 'clm-overseer-suite' ),
		esc_html__( 'Secure form configuration unavailable', 'clm-overseer-suite' ),
		array( 'response' => 503 )
	);
}
$render_required_note = static function (): void {
	echo '<p class="clm-required-note">' . esc_html__( 'Fields marked with an asterisk are required.', 'clm-overseer-suite' ) . '</p>';
};
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
	<title><?php echo esc_html( $page_title ); ?></title>
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone form deliberately bypasses theme and unrelated plugin hooks. ?>
	<link rel="stylesheet" href="<?php echo esc_url( add_query_arg( 'ver', rawurlencode( $version ), Public_Forms::asset_url( 'assets/public-forms.css' ) ) ); ?>">
</head>
<body>
	<a class="clm-skip-link" href="#clm-form-content"><?php esc_html_e( 'Skip to form', 'clm-overseer-suite' ); ?></a>
	<main
		id="clm-form-content"
		class="clm-public-shell"
		data-purpose="<?php echo esc_attr( $purpose ); ?>"
		data-session-url="<?php echo esc_url( $session_url ); ?>"
		data-session-extend-url="<?php echo esc_url( $session_extend_url ); ?>"
		data-emergency-url="<?php echo esc_url( $emergency_url ); ?>"
		data-deletion-url="<?php echo esc_url( $deletion_url ); ?>"
		data-talk-url="<?php echo esc_url( $talk_url ); ?>"
	>
		<header class="clm-public-header">
			<p class="clm-eyebrow"><?php echo esc_html( $congregation_name ); ?></p>
			<h1><?php echo esc_html( $page_title ); ?></h1>
			<p id="clm-target-summary" class="clm-summary"><?php esc_html_e( 'Checking your secure invitation…', 'clm-overseer-suite' ); ?></p>
		</header>

		<div id="clm-public-message" class="clm-notice" tabindex="-1">
			<?php if ( $wordpress_com_hosted ) : ?>
				<?php esc_html_e( 'This page does not use tracking tools, ads, or external fonts. WordPress.com hosts this site and may process standard hosting and security details as described in the Privacy Policy.', 'clm-overseer-suite' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'This page does not use tracking tools, ads, or external fonts. The site’s hosting provider may process standard hosting and security details as described in the Privacy Policy.', 'clm-overseer-suite' ); ?>
			<?php endif; ?>
		</div>

		<p id="clm-public-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
		<p id="clm-public-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>

		<p id="clm-session-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
		<p id="clm-session-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>

		<div id="clm-session-warning" class="clm-notice clm-notice--warning clm-session-banner" hidden>
			<p id="clm-session-warning-text" class="clm-session-banner__text"></p>
			<button type="button" id="clm-extend-session" class="clm-secondary-button clm-session-banner__action" hidden><?php esc_html_e( 'Extend session (+15 min)', 'clm-overseer-suite' ); ?></button>
		</div>

		<noscript>
			<div class="clm-notice clm-notice--error" role="alert">
				<?php esc_html_e( 'JavaScript is required to open and encrypt this secure form. Contact the person who sent the invitation if you need another way to respond.', 'clm-overseer-suite' ); ?>
			</div>
		</noscript>

		<?php if ( $is_emergency ) : ?>
			<form id="clm-emergency-form" class="clm-public-form" hidden novalidate>
				<?php $render_required_note(); ?>
				<fieldset>
					<legend><?php esc_html_e( 'Family contact', 'clm-overseer-suite' ); ?></legend>
					<div class="clm-form-grid">
						<div class="clm-field">
							<label for="clm-contact-name"><?php esc_html_e( 'Contact name', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-contact-name" name="contactName" required maxlength="120" autocomplete="name">
						</div>
						<div class="clm-field">
							<label for="clm-contact-phone"><?php esc_html_e( 'Contact phone', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-contact-phone" name="contactPhone" required maxlength="40" autocomplete="tel" inputmode="tel" aria-describedby="clm-contact-phone-hint">
							<span id="clm-contact-phone-hint" class="clm-field-hint"><?php esc_html_e( 'Example: +1 (555) 014-8200', 'clm-overseer-suite' ); ?></span>
						</div>
						<div class="clm-field clm-full-width">
							<label for="clm-contact-email"><?php esc_html_e( 'Contact email (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-contact-email" name="contactEmail" type="email" maxlength="120" autocomplete="email">
						</div>
					</div>
				</fieldset>

				<fieldset data-address="current">
					<legend><?php esc_html_e( 'Current address', 'clm-overseer-suite' ); ?></legend>
					<p class="clm-help"><?php esc_html_e( 'Enter your address manually. Nothing you type is sent to an external map service.', 'clm-overseer-suite' ); ?></p>
					<div class="clm-form-grid">
						<div class="clm-field clm-full-width">
							<label for="clm-current-line1"><?php esc_html_e( 'Address line 1', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-current-line1" name="current_line1" required maxlength="160" autocomplete="address-line1">
						</div>
						<div class="clm-field clm-full-width">
							<label for="clm-current-line2"><?php esc_html_e( 'Address line 2 (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-current-line2" name="current_line2" maxlength="160" autocomplete="address-line2">
						</div>
						<div class="clm-field">
							<label for="clm-current-unit"><?php esc_html_e( 'Unit or apartment (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-current-unit" name="current_unit" maxlength="80">
						</div>
						<div class="clm-field">
							<label for="clm-current-suburb"><?php esc_html_e( 'Suburb (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-current-suburb" name="current_suburb" maxlength="80" autocomplete="address-level3">
						</div>
						<div class="clm-field">
							<label for="clm-current-city"><?php esc_html_e( 'City', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-current-city" name="current_city" required maxlength="80" autocomplete="address-level2">
						</div>
						<div class="clm-field">
							<label for="clm-current-province"><?php esc_html_e( 'State / province / region (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-current-province" name="current_province" maxlength="80" autocomplete="address-level1">
						</div>
						<div class="clm-field">
							<label for="clm-current-postal-code"><?php esc_html_e( 'Postal code (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-current-postal-code" name="current_postalCode" maxlength="20" autocomplete="postal-code">
						</div>
						<div class="clm-field">
							<label for="clm-current-country"><?php esc_html_e( 'Country', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-current-country" name="current_country" required maxlength="80" value="<?php echo esc_attr( $default_country ); ?>" autocomplete="country-name">
						</div>
					</div>
					<details class="clm-details">
						<summary><?php esc_html_e( 'Optional coordinates', 'clm-overseer-suite' ); ?></summary>
						<p class="clm-help"><?php esc_html_e( 'Precise coordinates are sensitive. Leave both blank unless they are needed for emergency response and you choose to provide them.', 'clm-overseer-suite' ); ?></p>
						<div class="clm-form-grid">
							<div class="clm-field">
								<label for="clm-current-latitude"><?php esc_html_e( 'Latitude', 'clm-overseer-suite' ); ?></label>
								<input id="clm-current-latitude" name="current_latitude" type="number" step="any" min="-90" max="90" inputmode="decimal">
							</div>
							<div class="clm-field">
								<label for="clm-current-longitude"><?php esc_html_e( 'Longitude', 'clm-overseer-suite' ); ?></label>
								<input id="clm-current-longitude" name="current_longitude" type="number" step="any" min="-180" max="180" inputmode="decimal">
							</div>
						</div>
					</details>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Emergency contact', 'clm-overseer-suite' ); ?></legend>
					<p class="clm-help"><?php esc_html_e( 'Please tell the person you name here that their details will be used for emergency preparedness and response.', 'clm-overseer-suite' ); ?></p>
					<div class="clm-form-grid">
						<div class="clm-field">
							<label for="clm-emergency-contact-name"><?php esc_html_e( 'Emergency contact name', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-emergency-contact-name" name="emergencyContactName" required maxlength="120">
						</div>
						<div class="clm-field">
							<label for="clm-emergency-contact-relationship"><?php esc_html_e( 'Relationship (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-emergency-contact-relationship" name="emergencyContactRelationship" maxlength="80">
						</div>
						<div class="clm-field">
							<label for="clm-emergency-contact-phone"><?php esc_html_e( 'Emergency contact phone', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-emergency-contact-phone" name="emergencyContactPhone" autocomplete="off" required maxlength="40" inputmode="tel" aria-describedby="clm-emergency-contact-phone-hint">
							<span id="clm-emergency-contact-phone-hint" class="clm-field-hint"><?php esc_html_e( 'Example: +1 (555) 014-8200', 'clm-overseer-suite' ); ?></span>
						</div>
						<div class="clm-field">
							<label for="clm-emergency-contact-email"><?php esc_html_e( 'Emergency contact email (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-emergency-contact-email" name="emergencyContactEmail" type="email" maxlength="120">
						</div>
					</div>
				</fieldset>

				<fieldset data-address="emergency">
					<legend><?php esc_html_e( 'Emergency address', 'clm-overseer-suite' ); ?></legend>
					<div class="clm-checkbox-card">
						<input id="clm-same-as-current-address" name="sameAsCurrentAddress" type="checkbox" aria-describedby="clm-same-address-hint">
						<div class="clm-checkbox-card__body">
							<label class="clm-checkbox-card__title" for="clm-same-as-current-address"><?php esc_html_e( 'Same as current address', 'clm-overseer-suite' ); ?></label>
							<span id="clm-same-address-hint" class="clm-checkbox-card__hint"><?php esc_html_e( 'Check this box to use your current address as your emergency address.', 'clm-overseer-suite' ); ?></span>
						</div>
					</div>
					<div id="clm-emergency-address-fields" class="clm-emergency-address-fields">
						<div class="clm-form-grid">
							<div class="clm-field clm-full-width">
								<label for="clm-emergency-line1"><?php esc_html_e( 'Address line 1', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
								<input id="clm-emergency-line1" name="emergency_line1" required maxlength="160">
							</div>
							<div class="clm-field clm-full-width">
								<label for="clm-emergency-line2"><?php esc_html_e( 'Address line 2 (optional)', 'clm-overseer-suite' ); ?></label>
								<input id="clm-emergency-line2" name="emergency_line2" maxlength="160">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-unit"><?php esc_html_e( 'Unit or apartment (optional)', 'clm-overseer-suite' ); ?></label>
								<input id="clm-emergency-unit" name="emergency_unit" maxlength="80">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-suburb"><?php esc_html_e( 'Suburb (optional)', 'clm-overseer-suite' ); ?></label>
								<input id="clm-emergency-suburb" name="emergency_suburb" maxlength="80">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-city"><?php esc_html_e( 'City', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
								<input id="clm-emergency-city" name="emergency_city" required maxlength="80">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-province"><?php esc_html_e( 'State / province / region (optional)', 'clm-overseer-suite' ); ?></label>
								<input id="clm-emergency-province" name="emergency_province" maxlength="80">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-postal-code"><?php esc_html_e( 'Postal code (optional)', 'clm-overseer-suite' ); ?></label>
								<input id="clm-emergency-postal-code" name="emergency_postalCode" maxlength="20">
							</div>
							<div class="clm-field">
								<label for="clm-emergency-country"><?php esc_html_e( 'Country', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
								<input id="clm-emergency-country" name="emergency_country" required maxlength="80" value="<?php echo esc_attr( $default_country ); ?>">
							</div>
						</div>
						<details class="clm-details">
							<summary><?php esc_html_e( 'Optional coordinates', 'clm-overseer-suite' ); ?></summary>
							<div class="clm-form-grid">
								<div class="clm-field">
									<label for="clm-emergency-latitude"><?php esc_html_e( 'Latitude', 'clm-overseer-suite' ); ?></label>
									<input id="clm-emergency-latitude" name="emergency_latitude" type="number" step="any" min="-90" max="90" inputmode="decimal">
								</div>
								<div class="clm-field">
									<label for="clm-emergency-longitude"><?php esc_html_e( 'Longitude', 'clm-overseer-suite' ); ?></label>
									<input id="clm-emergency-longitude" name="emergency_longitude" type="number" step="any" min="-180" max="180" inputmode="decimal">
								</div>
							</div>
						</details>
					</div>
				</fieldset>

				<div class="clm-field">
					<label for="clm-additional-notes"><?php esc_html_e( 'Additional notes (optional)', 'clm-overseer-suite' ); ?></label>
					<textarea id="clm-additional-notes" name="additionalNotes" maxlength="2000" rows="4"></textarea>
				</div>

				<section class="clm-consent" aria-labelledby="clm-consent-heading">
					<h2 id="clm-consent-heading"><?php esc_html_e( 'Notice and consent', 'clm-overseer-suite' ); ?></h2>
					<p id="clm-consent-text"><?php esc_html_e( 'Loading the approved notice…', 'clm-overseer-suite' ); ?></p>
					<div class="clm-field">
						<label for="clm-consent-name"><?php esc_html_e( 'Print name of person giving consent', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
						<input id="clm-consent-name" name="consentName" required maxlength="120" autocomplete="name">
					</div>
					<label class="clm-checkbox"><input name="consentAccepted" type="checkbox" required disabled> <span><?php esc_html_e( 'I consent to the notice above and confirm that I am authorized to provide the information submitted.', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></span></label>
				</section>

				<button type="submit" class="clm-primary-button"><?php esc_html_e( 'Submit emergency information securely', 'clm-overseer-suite' ); ?></button>
			</form>

			<form id="clm-deletion-form" class="clm-public-form clm-public-form--secondary" hidden novalidate>
				<?php $render_required_note(); ?>
				<fieldset>
					<legend><?php esc_html_e( 'Request deletion', 'clm-overseer-suite' ); ?></legend>
					<p class="clm-help"><?php esc_html_e( 'Use this form to ask the responsible party to verify and delete emergency information associated with this invitation.', 'clm-overseer-suite' ); ?></p>
					<div class="clm-form-grid">
						<div class="clm-field">
							<label for="clm-requester-name"><?php esc_html_e( 'Requester name', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-requester-name" name="requesterName" required maxlength="120" autocomplete="name">
						</div>
						<div class="clm-field">
							<label for="clm-requester-contact"><?php esc_html_e( 'Phone or email for verification', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-requester-contact" name="requesterContact" required maxlength="160">
						</div>
						<div class="clm-field clm-full-width">
							<label for="clm-deletion-reason"><?php esc_html_e( 'Reason (optional)', 'clm-overseer-suite' ); ?></label>
							<textarea id="clm-deletion-reason" name="reason" maxlength="1000" rows="3"></textarea>
						</div>
					</div>
				</fieldset>
				<button type="submit" class="clm-secondary-button"><?php esc_html_e( 'Send deletion request securely', 'clm-overseer-suite' ); ?></button>
			</form>
		<?php else : ?>
			<form id="clm-talk-form" class="clm-public-form" hidden novalidate>
				<?php $render_required_note(); ?>
				<fieldset>
					<legend><?php esc_html_e( 'Talk details', 'clm-overseer-suite' ); ?></legend>
					<div class="clm-form-grid">
						<div class="clm-field">
							<label for="clm-talk-number"><?php esc_html_e( 'Talk number (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-talk-number" name="talkNumber" type="number" min="1" max="500" step="1" inputmode="numeric">
						</div>
						<div class="clm-field clm-full-width">
							<label for="clm-talk-title"><?php esc_html_e( 'Talk title', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-talk-title" name="title" required maxlength="200">
						</div>
						<div class="clm-field">
							<label for="clm-talk-song-number"><?php esc_html_e( 'Opening song', 'clm-overseer-suite' ); ?><span aria-hidden="true"> *</span></label>
							<input id="clm-talk-song-number" name="songNumber" type="number" min="1" max="200" step="1" inputmode="numeric" required>
						</div>
						<div class="clm-field">
							<label for="clm-talk-contact"><?php esc_html_e( 'Contact detail (optional)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-talk-contact" name="contact" maxlength="160" autocomplete="email">
						</div>
					</div>
				</fieldset>

				<fieldset>
					<legend><?php esc_html_e( 'Arrangements', 'clm-overseer-suite' ); ?></legend>
					<label class="clm-checkbox"><input name="hasMedia" type="checkbox"> <span><?php esc_html_e( 'I plan to use media', 'clm-overseer-suite' ); ?></span></label>
					<div id="clm-media-fields" class="clm-media-fields" hidden>
						<div class="clm-field">
							<label for="clm-media-notes"><?php esc_html_e( 'Media description (required if using media)', 'clm-overseer-suite' ); ?></label>
							<textarea id="clm-media-notes" name="mediaNotes" maxlength="300" rows="3"></textarea>
						</div>
						<div id="clm-media-upload-row" class="clm-field" hidden>
							<label for="clm-media-file"><?php esc_html_e( 'Private media file (optional, maximum 8 MiB)', 'clm-overseer-suite' ); ?></label>
							<input id="clm-media-file" name="mediaFile" type="file" disabled>
						</div>
						<p id="clm-media-message" class="clm-help clm-private-media-note"><?php esc_html_e( 'Checking whether private encrypted file storage is available…', 'clm-overseer-suite' ); ?></p>
					</div>
					<label class="clm-checkbox"><input name="hospitality" type="checkbox"> <span><?php esc_html_e( 'I will stay for hospitality', 'clm-overseer-suite' ); ?></span></label>
					<div class="clm-field">
						<label for="clm-talk-notes"><?php esc_html_e( 'Other notes (optional)', 'clm-overseer-suite' ); ?></label>
						<textarea id="clm-talk-notes" name="notes" maxlength="800" rows="4"></textarea>
					</div>
				</fieldset>

				<p class="clm-privacy-copy"><?php esc_html_e( 'Your response is encrypted in this browser before submission and encrypted again for restricted storage. Providing it is voluntary. Contact the talk coordinator to request access, correction, or deletion.', 'clm-overseer-suite' ); ?></p>
				<button type="submit" class="clm-primary-button"><?php esc_html_e( 'Confirm talk securely', 'clm-overseer-suite' ); ?></button>
			</form>
		<?php endif; ?>

		<section class="clm-public-privacy" aria-labelledby="clm-public-privacy-heading">
			<h2 id="clm-public-privacy-heading"><?php esc_html_e( 'How your information is protected', 'clm-overseer-suite' ); ?></h2>
			<?php if ( $wordpress_com_hosted ) : ?>
				<p><?php esc_html_e( 'Your details are encrypted in this browser before they are sent. In Congregation Assistant only people the congregation has authorized can open them, sensitive actions are recorded, and the most sensitive details are also encrypted where they are stored on WordPress.com managed hosting. No online service can guarantee absolute security, and the people who run the website or its hosting may be able to reach stored information.', 'clm-overseer-suite' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Your details are encrypted in this browser before they are sent. In Congregation Assistant only people the congregation has authorized can open them, sensitive actions are recorded, and the most sensitive details are also encrypted where they are stored. The Privacy Policy lists the site’s hosting provider and safeguards. No online service can guarantee absolute security, and the people who run the website or its hosting may be able to reach stored information.', 'clm-overseer-suite' ); ?></p>
			<?php endif; ?>
			<p><a href="<?php echo esc_url( $privacy_url ); ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"><?php esc_html_e( 'Read our Privacy Policy (opens in a new tab)', 'clm-overseer-suite' ); ?></a></p>
		</section>
	</main>
	<?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Standalone form deliberately bypasses theme and unrelated plugin hooks. ?>
	<script src="<?php echo esc_url( add_query_arg( 'ver', rawurlencode( $version ), Public_Forms::asset_url( 'assets/public-forms.js' ) ) ); ?>" defer></script>
</body>
</html>
