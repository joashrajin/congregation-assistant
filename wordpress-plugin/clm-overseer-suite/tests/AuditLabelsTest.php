<?php

declare(strict_types=1);

use CLM\OverseerSuite\Audit_Labels;
use CLM\OverseerSuite\Public_Forms;
use PHPUnit\Framework\TestCase;

/** Every action the plugin records reads as plain words on the Audit Log page. */
final class AuditLabelsTest extends TestCase {
	/** Functions that record an action, or pass one on: which argument is the action. */
	private const WRITERS = array(
		'log'                      => 0,
		'audit'                    => 0,
		'require_audit'            => 0,
		'write_audit'              => 0,
		'audit_failure'            => 0,
		'audit_booking'            => 0,
		'audit_skip'               => 0,
		'delete_booking'           => 1,
		'delete_for_territory'     => 2,
		'deprovision_removed_user' => 1,
	);

	/** Actions that are put together, by file and argument. An empty list: the caller's own action is passed on. */
	private const COMPUTED = array(
		'Admin.php|$action'                       => array( 'hall_bridge_pairing_created', 'hall_bridge_peer_linked', 'hall_bridge_peer_disconnected' ),
		'Exports.php|$action'                     => array( 'emergency.export', 'export.stream' ),
		'Hall_Bridge_Admin_Routes.php|$action'    => array( 'hall_bridge_pairing_created', 'hall_bridge_peer_linked', 'hall_bridge_peer_disconnected' ),
		'Internal_Error_Log.php|$stage'           => array( 'system.internal_error' ),
		'Jobs.php|$action'                        => array(),
		'Maintenance.php|\'maintenance.helper_request_\' . $decision' => array( 'maintenance.helper_request_approve', 'maintenance.helper_request_decline' ),
		'Mobile.php|$action'                      => array(),
		'Participants.php|\'participant.bulk_\' . $operation' => array( 'participant.bulk_update', 'participant.bulk_delete', 'participant.bulk_confirm_group' ),
		'Privacy.php|$action'                     => array(),
		'Private_Media.php|$action'               => array(),
		'Public_Forms.php|$action'                => array(),
		'Public_Forms.php|$definition[0]'         => array( 'emergency.public_record_saved', 'emergency.public_deletion_requested', 'talk.public_confirmation_received' ),
		'Public_Forms.php|\'public_form.\' . $category' => array( 'public_form.unknown' ),
		'Public_Witnessing.php|$action'           => array(),
		'Security.php|$action'                    => array(),
		'Sensitive_Access.php|$action'            => array(),
		'Service_Schedule.php|$audit_action'      => array( 'service_schedule.create', 'service_schedule.update' ),
		'Settings.php|$archived ? $audit_scope . \'.month.archive\' : $audit_scope . \'.month.restore\'' => array( 'schedule.month.archive', 'schedule.month.restore', 'support.month.archive', 'support.month.restore', 'service_schedule.month.archive', 'service_schedule.month.restore' ),
		'Shepherding_Calls.php|$action'           => array(),
		'Territory_Allocation_Cycles.php|$action' => array( 'territory.allocation_cycle.complete', 'territory.allocation_cycle.completion_date_correct' ),
		'Territory_Map_Cards.php|$audit_action'   => array(),
	);

	public function test_every_recorded_action_has_a_label(): void {
		$actions = self::recorded_actions();
		self::assertGreaterThan( 250, count( $actions ) );
		foreach ( array( 'attendance.save', 'field_service.write', 'participant.create', 'mobile.auth.failed', 'territory.map_card.delete_cascade' ) as $known ) {
			self::assertContains( $known, $actions, 'The collector has to find what is known to be recorded.' );
		}
		$labels = ( new \ReflectionMethod( Audit_Labels::class, 'action_labels' ) )->invoke( null );
		self::assertSame( array(), array_values( array_diff( $actions, array_keys( $labels ) ) ), 'Give these actions a label in Audit_Labels::action_labels().' );
	}

	public function test_labels_are_short_and_different(): void {
		$labels = ( new \ReflectionMethod( Audit_Labels::class, 'action_labels' ) )->invoke( null );
		$twice  = array_filter( array_count_values( $labels ), static fn ( int $count ): bool => $count > 1 );
		self::assertSame( array(), array_keys( $twice ) );
		foreach ( $labels as $action => $label ) {
			self::assertLessThanOrEqual( 70, strlen( $label ), $action );
			self::assertDoesNotMatchRegularExpression( '/[a-z]_[a-z]/', $label, $action );
		}
	}

	public function test_categories(): void {
		foreach (
			array(
				'event.create'                       => 'schedule',
				'schedule_draft.publish'             => 'schedule',
				'emergency.deletion_request.reveal'  => 'privacy',
				'emergency.record.write'             => 'emergency',
				'private_media.announcement_upload'  => 'notices',
				'private_media.uploaded'             => 'talks',
				'private_media.cleanup_failed'       => 'system',
				'mobile.emergency.list'              => 'mobile',
				'mobile.emergency.self_confirm'      => 'mobile',
				'mobile.families.list'               => 'mobile',
				'emergency_info_request.update'      => 'emergency',
				'something.new'                      => 'system',
			) as $action => $category
		) {
			self::assertSame( $category, Audit_Labels::category( $action ), $action );
		}
	}

	public function test_repeated_lookups_return_consistent_labels_and_cache_resets(): void {
		Audit_Labels::clear_cache();

		$described = Audit_Labels::describe( 'mobile.auth.failed', 'mobile_device', 'failure' );
		self::assertSame(
			array(
				'actionLabel'   => 'Phone sign-in refused',
				'category'      => 'mobile',
				'categoryLabel' => 'Mobile App',
				'objectLabel'   => 'Phone',
				'outcomeLabel'  => 'Failed',
			),
			$described
		);
		self::assertSame( $described, Audit_Labels::describe( 'mobile.auth.failed', 'mobile_device', 'failure' ) );
		self::assertSame( 'Failed', Audit_Labels::describe( 'mobile.auth.failed', 'mobile_device', 'error' )['outcomeLabel'] );
		self::assertSame( 'Custom action', Audit_Labels::describe( 'custom.action', 'custom_object', 'custom_outcome' )['actionLabel'] );
		self::assertSame( 'Custom object', Audit_Labels::describe( 'custom.action', 'custom_object', 'custom_outcome' )['objectLabel'] );
		self::assertSame( 'Custom outcome', Audit_Labels::describe( 'custom.action', 'custom_object', 'custom_outcome' )['outcomeLabel'] );

		$action_search  = Audit_Labels::action_search_text( 'mobile.auth.failed' );
		$object_search  = Audit_Labels::object_search_text( 'mobile_device' );
		$outcome_search = Audit_Labels::outcome_search_text( 'no_change' );
		self::assertSame( 'phone sign-in refused mobile app mobile.auth.failed', $action_search );
		self::assertSame( 'phone mobile_device', $object_search );
		self::assertSame( 'nothing to change no_change', $outcome_search );
		self::assertSame( $action_search, Audit_Labels::action_search_text( 'mobile.auth.failed' ) );
		self::assertSame( $object_search, Audit_Labels::object_search_text( 'mobile_device' ) );
		self::assertSame( $outcome_search, Audit_Labels::outcome_search_text( 'no_change' ) );

		$expected_locale = 'default';
		if ( function_exists( 'determine_locale' ) && '' !== (string) determine_locale() ) {
			$expected_locale = (string) determine_locale();
		} elseif ( function_exists( 'get_locale' ) && '' !== (string) get_locale() ) {
			$expected_locale = (string) get_locale();
		}

		foreach ( array( 'category_labels_cache', 'action_labels_cache', 'object_labels_cache', 'outcome_labels_cache' ) as $property ) {
			$cached = ( new \ReflectionProperty( Audit_Labels::class, $property ) )->getValue();
			self::assertIsArray( $cached );
			self::assertArrayHasKey( $expected_locale, $cached, $property . ' should cache under the active locale key.' );
		}

		Audit_Labels::clear_cache();

		foreach ( array( 'category_labels_cache', 'action_labels_cache', 'object_labels_cache', 'outcome_labels_cache' ) as $property ) {
			self::assertSame( array(), ( new \ReflectionProperty( Audit_Labels::class, $property ) )->getValue(), $property . ' should be empty after clear_cache().' );
		}
	}

	public function test_default_locale_fallback_is_used_when_no_locale_helpers_exist(): void {
		$audit_labels_path = var_export( dirname( __DIR__ ) . '/includes/Audit_Labels.php', true );
		$script            = <<<PHP
declare(strict_types=1);
define('ABSPATH', '/tmp/');
\$GLOBALS['calls'] = 0;

function __(string \$text, string \$domain = 'default'): string {
	++\$GLOBALS['calls'];
	return \$text;
}
function remove_accents(string \$text): string {
	return \$text;
}

require_once {$audit_labels_path};
use CLM\\OverseerSuite\\Audit_Labels;

\$first = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'success');
\$calls_after_first = \$GLOBALS['calls'];
\$second = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'success');
\$calls_after_second = \$GLOBALS['calls'];

\$keys = array();
foreach (array('category_labels_cache', 'action_labels_cache', 'object_labels_cache', 'outcome_labels_cache') as \$property) {
	\$keys[\$property] = array_keys((new ReflectionProperty(Audit_Labels::class, \$property))->getValue());
}

echo json_encode(
	array(
		'same'               => \$first === \$second,
		'calls_after_first'  => \$calls_after_first,
		'calls_after_second' => \$calls_after_second,
		'keys'               => \$keys,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$result = self::run_isolated_php( $script );
		self::assertTrue( $result['same'] );
		self::assertSame( $result['calls_after_first'], $result['calls_after_second'] );
		foreach ( array( 'category_labels_cache', 'action_labels_cache', 'object_labels_cache', 'outcome_labels_cache' ) as $property ) {
			self::assertSame( array( 'default' ), $result['keys'][ $property ] );
		}
	}

	public function test_label_maps_are_memoized_per_locale_and_refreshed_on_clear_cache(): void {
		$audit_labels_path = var_export( dirname( __DIR__ ) . '/includes/Audit_Labels.php', true );
		$script            = <<<PHP
declare(strict_types=1);
define('ABSPATH', '/tmp/');
\$GLOBALS['locale'] = 'en_US';
\$GLOBALS['prefix'] = 'en';
\$GLOBALS['calls']  = 0;

function determine_locale(): string {
	return \$GLOBALS['locale'];
}
function __(string \$text, string \$domain = 'default'): string {
	++\$GLOBALS['calls'];
	return \$GLOBALS['prefix'] . ':' . \$text;
}
function remove_accents(string \$text): string {
	return \$text;
}

require_once {$audit_labels_path};
use CLM\\OverseerSuite\\Audit_Labels;

\$first = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
\$first_action_search = Audit_Labels::action_search_text('mobile.auth.failed');
\$first_object_search = Audit_Labels::object_search_text('mobile_device');
\$first_outcome_search = Audit_Labels::outcome_search_text('error');
\$calls_after_first = \$GLOBALS['calls'];

for (\$i = 0; \$i < 25; ++\$i) {
	\$repeat = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
	if (\$repeat !== \$first) {
		fwrite(STDERR, "Repeated describe() output changed.\\n");
		exit(11);
	}
	if (Audit_Labels::action_search_text('mobile.auth.failed') !== \$first_action_search) {
		fwrite(STDERR, "Repeated action_search_text() output changed.\\n");
		exit(12);
	}
	if (Audit_Labels::object_search_text('mobile_device') !== \$first_object_search) {
		fwrite(STDERR, "Repeated object_search_text() output changed.\\n");
		exit(13);
	}
	if (Audit_Labels::outcome_search_text('error') !== \$first_outcome_search) {
		fwrite(STDERR, "Repeated outcome_search_text() output changed.\\n");
		exit(14);
	}
}
\$calls_after_repeat = \$GLOBALS['calls'];

// Switch locale to fr_FR: must build a separate bucket and return fr translations.
\$GLOBALS['locale'] = 'fr_FR';
\$GLOBALS['prefix'] = 'fr';
\$fr = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
\$calls_after_fr = \$GLOBALS['calls'];
\$fr_repeat = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
\$calls_after_fr_repeat = \$GLOBALS['calls'];

// Switch back to en_US: must reuse cached en_US bucket without new __() calls.
\$GLOBALS['locale'] = 'en_US';
\$GLOBALS['prefix'] = 'en-v2';
\$back_to_en = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
\$calls_after_return_en = \$GLOBALS['calls'];

// clear_cache() must refresh en_US labels with the updated translation filter.
Audit_Labels::clear_cache();
\$refreshed_en = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'failure');
\$calls_after_clear = \$GLOBALS['calls'];

echo json_encode(
	array(
		'first'                 => \$first,
		'fr'                    => \$fr,
		'fr_repeat'             => \$fr_repeat,
		'back_to_en'            => \$back_to_en,
		'refreshed_en'          => \$refreshed_en,
		'calls_after_first'     => \$calls_after_first,
		'calls_after_repeat'    => \$calls_after_repeat,
		'calls_after_fr'        => \$calls_after_fr,
		'calls_after_fr_repeat' => \$calls_after_fr_repeat,
		'calls_after_return_en' => \$calls_after_return_en,
		'calls_after_clear'     => \$calls_after_clear,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$result = self::run_isolated_php( $script );
		self::assertGreaterThan( 400, $result['calls_after_first'] );
		self::assertLessThanOrEqual( 500, $result['calls_after_first'] );
		self::assertSame( $result['calls_after_first'], $result['calls_after_repeat'], 'Repeated lookups in the same locale must not invoke __() again.' );
		self::assertSame( 'en:Phone sign-in refused', $result['first']['actionLabel'] );
		self::assertSame( 'fr:Phone sign-in refused', $result['fr']['actionLabel'] );
		self::assertSame( 'fr:Mobile App', $result['fr']['categoryLabel'] );
		self::assertSame( 'fr:Phone', $result['fr']['objectLabel'] );
		self::assertSame( 'fr:Failed', $result['fr']['outcomeLabel'] );
		self::assertSame( $result['fr'], $result['fr_repeat'] );
		self::assertGreaterThan( $result['calls_after_repeat'], $result['calls_after_fr'] );
		self::assertSame( $result['calls_after_fr'], $result['calls_after_fr_repeat'] );
		self::assertSame( $result['first'], $result['back_to_en'], 'Returning to a previously cached locale should reuse its cached labels.' );
		self::assertSame( $result['calls_after_fr_repeat'], $result['calls_after_return_en'] );
		self::assertSame( 'en-v2:Phone sign-in refused', $result['refreshed_en']['actionLabel'] );
		self::assertGreaterThan( $result['calls_after_return_en'], $result['calls_after_clear'] );
	}

	public function test_get_locale_fallback_is_used_when_determine_locale_is_absent(): void {
		$audit_labels_path = var_export( dirname( __DIR__ ) . '/includes/Audit_Labels.php', true );
		$script            = <<<PHP
declare(strict_types=1);
define('ABSPATH', '/tmp/');
\$GLOBALS['locale'] = 'de_DE';
\$GLOBALS['calls']  = 0;

function get_locale(): string {
	return \$GLOBALS['locale'];
}
function __(string \$text, string \$domain = 'default'): string {
	++\$GLOBALS['calls'];
	return \$GLOBALS['locale'] . ':' . \$text;
}
function remove_accents(string \$text): string {
	return \$text;
}

require_once {$audit_labels_path};
use CLM\\OverseerSuite\\Audit_Labels;

\$de = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'success');
\$calls_after_de = \$GLOBALS['calls'];
\$GLOBALS['locale'] = 'es_ES';
\$es = Audit_Labels::describe('mobile.auth.failed', 'mobile_device', 'success');
\$calls_after_es = \$GLOBALS['calls'];

echo json_encode(
	array(
		'de'             => \$de['actionLabel'],
		'es'             => \$es['actionLabel'],
		'calls_after_de' => \$calls_after_de,
		'calls_after_es' => \$calls_after_es,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$result = self::run_isolated_php( $script );
		self::assertSame( 'de_DE:Phone sign-in refused', $result['de'] );
		self::assertSame( 'es_ES:Phone sign-in refused', $result['es'] );
		self::assertGreaterThan( $result['calls_after_de'], $result['calls_after_es'] );
	}

	/**
	 * Run an isolated PHP snippet and decode its JSON output.
	 *
	 * @param string $script PHP code without opening tag.
	 * @return array<string,mixed>
	 */
	private static function run_isolated_php( string $script ): array {
		$descriptor = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process    = proc_open( array( PHP_BINARY ), $descriptor, $pipes );
		self::assertIsResource( $process );
		fwrite( $pipes[0], "<?php\n" . $script );
		fclose( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		self::assertSame( 0, $exit_code, 'Isolated PHP process failed: ' . $stderr );
		$decoded = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/** @return list<string> */
	private static function recorded_actions(): array {
		$actions = array();
		foreach ( ( new \ReflectionClass( Public_Forms::class ) )->getConstant( 'SECURITY_AUDIT_CATEGORIES' ) as $category ) {
			$actions[] = 'public_form.' . $category;
		}
		foreach ( array( 'includes', 'src' ) as $folder ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__ ) . '/' . $folder, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( 'php' !== $file->getExtension() || in_array( $file->getFilename(), array( 'Audit.php', 'Audit_Labels.php', 'Routes.php' ), true ) ) {
					continue;
				}
				$source = (string) file_get_contents( (string) $file );
				// The events of a batch: 'action' => 'field_service.write'.
				preg_match_all( "/'action'\\s*=>\\s*'([a-z_]+(?:\\.[a-z_]+)+)'/", $source, $batched );
				$actions = array_merge( $actions, $batched[1] );
				foreach ( self::action_arguments( $source ) as $argument ) {
					if ( ! str_contains( $argument, ' . ' ) && preg_match_all( "/'([a-z_]+(?:\\.[a-z_]+)+)'/", $argument, $literal ) ) {
						$actions = array_merge( $actions, $literal[1] );
						continue;
					}
					$key = $file->getFilename() . '|' . $argument;
					self::assertArrayHasKey( $key, self::COMPUTED, 'Say in COMPUTED which actions this can be.' );
					$actions = array_merge( $actions, self::COMPUTED[ $key ] );
				}
			}
		}
		$actions = array_values( array_unique( $actions ) );
		sort( $actions );
		return $actions;
	}

	/** @return list<string> The action argument of every call to a writer. */
	private static function action_arguments( string $source ): array {
		$tokens = array_values( array_filter( \PhpToken::tokenize( $source ), static fn ( \PhpToken $token ): bool => ! $token->is( array( T_COMMENT, T_DOC_COMMENT ) ) ) );
		$found  = array();
		foreach ( $tokens as $index => $token ) {
			if ( ! $token->is( T_STRING ) || ! isset( self::WRITERS[ $token->text ] ) || ! $tokens[ $index - 1 ]->is( T_DOUBLE_COLON ) || '(' !== $tokens[ $index + 1 ]->text ) {
				continue;
			}
			$arguments = array( '' );
			$depth     = 1;
			for ( $at = $index + 2; isset( $tokens[ $at ] ); ++$at ) {
				$text = $tokens[ $at ]->text;
				if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
					++$depth;
				} elseif ( in_array( $text, array( ')', ']', '}' ), true ) && 0 === --$depth ) {
					break;
				} elseif ( ',' === $text && 1 === $depth ) {
					$arguments[] = '';
					continue;
				}
				$arguments[ count( $arguments ) - 1 ] .= $text;
			}
			$found[] = trim( (string) preg_replace( '/\s+/', ' ', $arguments[ self::WRITERS[ $token->text ] ] ) );
		}
		return $found;
	}
}
