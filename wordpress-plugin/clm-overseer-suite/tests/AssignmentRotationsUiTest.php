<?php
/**
 * Assignment-rotation settings UI regression tests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Protect the accessible name-based assignment-rotation controls. */
final class AssignmentRotationsUiTest extends TestCase {
	/**
	 * Complete admin client source.
	 *
	 * @var string
	 */
	private string $client;

	/**
	 * Complete admin stylesheet source.
	 *
	 * @var string
	 */
	private string $styles;

	/**
	 * Rotation-editor helper source.
	 *
	 * @var string
	 */
	private string $editor;

	/**
	 * Settings-renderer source.
	 *
	 * @var string
	 */
	private string $settings;

	/** Load the local UI sources and isolate the relevant functions. */
	protected function setUp(): void {
		$plugin = dirname( __DIR__ );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture reads a trusted local source file.
		$this->client = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture reads a trusted local source file.
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );

		$editor_start = strpos( $this->client, 'function createAssignmentRotationEditor' );
		$editor_end   = strpos( $this->client, 'async function api', false === $editor_start ? 0 : $editor_start );
		self::assertNotFalse( $editor_start );
		self::assertNotFalse( $editor_end );
		$this->editor = substr( $this->client, (int) $editor_start, (int) $editor_end - (int) $editor_start );

		$settings_start = strpos( $this->client, 'async function renderSettings' );
		$settings_end   = strpos( $this->client, 'async function renderAudit', false === $settings_start ? 0 : $settings_start );
		self::assertNotFalse( $settings_start );
		self::assertNotFalse( $settings_end );
		$this->settings = substr( $this->client, (int) $settings_start, (int) $settings_end - (int) $settings_start );
	}

	/** Friendly participant names replace the former raw-ID textarea. */
	public function test_settings_uses_named_rotation_editors_instead_of_raw_participant_ids(): void {
		self::assertStringContainsString( 'Array.isArray(data.assignmentRotationCandidates)', $this->settings );
		self::assertStringContainsString( 'Assignment rotation participants could not be loaded safely.', $this->settings );
		self::assertStringContainsString( "text: 'Assignment rotations'", $this->settings );
		self::assertStringContainsString( "label: 'Midweek chairman'", $this->settings );
		self::assertStringContainsString( "label: 'Congregation Bible Study conductor'", $this->settings );
		self::assertStringContainsString( 'The CBS reader uses the normal fair-assignment order.', $this->settings );
		self::assertStringNotContainsString( 'Chairman order — participant IDs, one per line', $this->settings );
		self::assertStringNotContainsString( "name: 'chairmanOrder', rows:", $this->settings );
	}

	/** Mouse drag is editor-scoped and every action has a button fallback. */
	public function test_rotation_editor_has_scoped_drag_and_accessible_button_fallbacks(): void {
		self::assertStringContainsString( "event.dataTransfer.setData('text/plain', JSON.stringify({ rotation: key, participantId }))", $this->editor );
		self::assertStringContainsString( 'payload?.rotation !== key', $this->editor );
		self::assertStringContainsString( "handle.addEventListener('dragstart'", $this->editor );
		self::assertStringContainsString( "row.addEventListener('drop'", $this->editor );
		self::assertStringContainsString( 'dragGripIcon()', $this->editor );
		self::assertStringNotContainsString( "text: '⋮⋮'", $this->editor );
		self::assertStringContainsString( "button('Move up'", $this->editor );
		self::assertStringContainsString( "button('Move down'", $this->editor );
		self::assertStringContainsString( "button('Remove'", $this->editor );
		self::assertStringContainsString( "button('Add to rotation'", $this->editor );
		self::assertStringContainsString( "'aria-posinset': index + 1", $this->editor );
		self::assertStringContainsString( "'aria-setsize': ids.length", $this->editor );
		self::assertStringContainsString( "liveStatus.setAttribute('aria-live', 'polite')", $this->editor );
		self::assertStringContainsString( 'focusControl(moved, action);', $this->editor );
		self::assertStringContainsString( "[...actions, 'remove', 'move-up', 'move-down']", $this->editor );
	}

	/** Stale saved entries remain understandable and deliberately removable. */
	public function test_stale_entries_are_visible_removable_and_block_an_ambiguous_save(): void {
		self::assertStringContainsString( "fullName(participant).trim() || 'Unavailable participant'", $this->editor );
		self::assertStringContainsString( "' is-stale'", $this->editor );
		self::assertStringContainsString( 'This saved participant is no longer available. Remove this entry before saving.', $this->editor );
		self::assertStringContainsString( 'const invalidIds = () => ids.filter', $this->editor );
		self::assertStringContainsString( 'editor.invalidIds().length > 0', $this->settings );
		self::assertStringContainsString( 'focusFirstInvalid()', $this->settings );
	}

	/** Persisted IDs come only from controlled editor state. */
	public function test_settings_payload_comes_from_editor_state_and_disables_drag_during_save(): void {
		self::assertStringContainsString( 'chairmanOrder: chairmanRotation.getIds()', $this->settings );
		self::assertStringContainsString( 'cbsConductorOrder: cbsConductorRotation.getIds()', $this->settings );
		self::assertStringContainsString( 'chairmanRotation.setDisabled(pending);', $this->settings );
		self::assertStringContainsString( 'cbsConductorRotation.setDisabled(pending);', $this->settings );
		self::assertStringContainsString( "wrapper.setAttribute('aria-busy', 'true')", $this->editor );
		self::assertStringContainsString( "wrapper.removeAttribute('aria-busy')", $this->editor );
	}

	/** Reordering remains visibly dirty until WordPress confirms a dedicated save. */
	public function test_rotation_changes_have_a_nearby_confirmed_save_and_leave_warning(): void {
		self::assertStringContainsString( 'onChange = () => {}', $this->editor );
		self::assertStringContainsString( 'onChange();', $this->editor );
		self::assertStringContainsString( "button('Save rotation orders', () => saveRotationOrders(false))", $this->settings );
		self::assertStringContainsString( "'Unsaved rotation changes — saving automatically…'", $this->settings );
		self::assertStringContainsString( 'scheduleRotationSave();', $this->settings );
		self::assertStringContainsString( 'void saveRotationOrders(true);', $this->settings );
		self::assertStringContainsString( "window.addEventListener('beforeunload', warnOnUnsavedRotation)", $this->settings );
		self::assertStringContainsString( "window.removeEventListener('beforeunload', warnOnUnsavedRotation)", $this->settings );
		self::assertStringContainsString( "api('settings/assignment-rotations'", $this->settings );
		self::assertStringContainsString( 'expectedRevision: rotationRevision', $this->settings );
		self::assertStringContainsString( 'ordersMatch(saved?.chairmanOrder, payload.chairmanOrder)', $this->settings );
		self::assertStringContainsString( 'ordersMatch(saved?.cbsConductorOrder, payload.cbsConductorOrder)', $this->settings );
		self::assertStringContainsString( "notice('Rotation orders saved and confirmed by WordPress.')", $this->settings );
		self::assertStringContainsString( '.clm-rotation-save-bar {', $this->styles );
		self::assertStringContainsString( '.clm-rotation-save-status {', $this->styles );
	}

	/** The general form cannot overwrite rotations and legacy empty ratings render as an object. */
	public function test_general_settings_save_is_separate_and_normalizes_empty_ratings(): void {
		self::assertStringContainsString( '!Array.isArray(data.partTypeMinRatings)', $this->settings );
		self::assertStringContainsString( 'collectPartTypeMinRatings', $this->settings );
		self::assertStringNotContainsString( 'JSON.stringify(partTypeMinRatings, null, 2)', $this->settings );
		$submit_start = strpos( $this->settings, "form.addEventListener('submit'" );
		self::assertNotFalse( $submit_start );
		$payload_start = strpos( $this->settings, 'const payload = {', (int) $submit_start );
		$payload_end   = strpos( $this->settings, 'settingsSaving = true;', false === $payload_start ? 0 : $payload_start );
		self::assertNotFalse( $payload_start );
		self::assertNotFalse( $payload_end );
		$general_payload = substr( $this->settings, (int) $payload_start, (int) $payload_end - (int) $payload_start );
		self::assertStringNotContainsString( 'chairmanOrder:', $general_payload );
		self::assertStringNotContainsString( 'cbsConductorOrder:', $general_payload );
	}

	/** Rotation cards retain large controls and one-column flow on small screens. */
	public function test_rotation_layout_is_clear_and_touch_friendly(): void {
		self::assertStringContainsString( '.clm-assignment-rotations {', $this->styles );
		self::assertMatchesRegularExpression(
			'/\.clm-rotation-editor\s*\{[^}]*display:\s*flex;[^}]*flex-direction:\s*column;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-rotation-add\s*\{[^}]*margin-top:\s*auto;[^}]*padding-top:\s*12px;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-rotation-editor > \.clm-muted\s*\{\s*margin:\s*4px 0 0;/',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-rotation-help\s*\{\s*margin:\s*10px 0 0;/',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-rotation-list\s*\{[^}]*margin:\s*12px 0 0;/s',
			$this->styles
		);
		self::assertStringContainsString( '.clm-rotation-row.is-drop-before::before', $this->styles );
		self::assertStringContainsString( '.clm-rotation-row.is-stale {', $this->styles );
		self::assertStringContainsString( '.clm-rotation-drag-handle:not(.is-disabled):hover', $this->styles );
		self::assertStringContainsString( '.clm-drag-grip-icon {', $this->styles );
		self::assertStringContainsString( '.clm-rotation-actions .button {', $this->styles );
		self::assertMatchesRegularExpression(
			'/@media \\(max-width: 782px\\)[\\s\\S]+?\\.clm-rotation-actions \\.button \\{[\\s\\S]+?min-height: 44px;/',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media \\(max-width: 782px\\)[\\s\\S]+?\\.clm-rotation-add \\{\\s*grid-template-columns: minmax\\(0, 1fr\\);/',
			$this->styles
		);
	}
}
