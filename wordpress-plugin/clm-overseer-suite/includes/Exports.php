<?php
/**
 * Request-bound, explicitly scoped browser exports.
 *
 * Export bytes are assembled only after a fresh authorization check and are
 * streamed from admin-post. Nothing is written to the Media Library or given a
 * reusable download URL.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Group_Builder;
use CLM\OverseerSuite\Domain\Publisher_Records;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roles;

defined( 'ABSPATH' ) || exit;

/** Build and stream bounded, request-bound exports without persistent files. */
final class Exports {
	/** Printed near the title of a schedule with names that wait to be published (Schedule_Drafts). */
	public const DRAFT_LINE = 'Draft, not published yet';

	private const REST_NAMESPACE           = 'clm/v1';
	private const REST_ROUTE               = '/exports/authorize';
	private const ADMIN_ACTION             = 'clm_export';
	private const MAX_ROWS                 = 5000;
	private const MAX_EMERGENCY_ROWS       = 2000;
	private const MAX_EXPORT_BYTES         = 33554432;
	private const MAX_ARCHIVE_SOURCE_BYTES = 12582912;

	/**
	 * Supported export definitions.
	 *
	 * @var array<string,array{dataset:string,format:string,capability:string,period:bool}>
	 */
	private const TYPES = array(
		'schedule-html'                  => array(
			'dataset'    => 'schedule',
			'format'     => 'html',
			'capability' => 'clm_manage_meeting_program',
			'period'     => true,
		),
		'schedule-pdf'                   => array(
			'dataset'    => 'schedule',
			'format'     => 'pdf',
			'capability' => 'clm_manage_meeting_program',
			'period'     => true,
		),
		'schedule-docx'                  => array(
			'dataset'    => 'schedule',
			'format'     => 'docx',
			'capability' => 'clm_manage_meeting_program',
			'period'     => true,
		),
		'schedule-slips-pdf'             => array(
			'dataset'    => 'schedule-slips',
			'format'     => 'pdf',
			'capability' => 'clm_manage_meeting_program',
			'period'     => true,
		),
		'schedule-single-slip-pdf'       => array(
			'dataset'    => 'schedule-single-slip',
			'format'     => 'pdf',
			'capability' => 'clm_manage_meeting_program',
			'period'     => true,
		),
		'support-pdf'                    => array(
			'dataset'    => 'support',
			'format'     => 'pdf',
			'capability' => 'clm_manage_support_roster',
			'period'     => true,
		),
		'service-schedule-pdf'           => array(
			'dataset'    => 'service-schedule',
			'format'     => 'pdf',
			'capability' => 'clm_manage_service_schedule',
			'period'     => true,
		),
		'field-service-xlsx'             => array(
			'dataset'    => 'field-service',
			'format'     => 'xlsx',
			'capability' => 'clm_export_group_data',
			'period'     => true,
		),
		'field-service-sheets-pdf'       => array(
			'dataset'    => 'field-service-sheets',
			'format'     => 'pdf',
			'capability' => 'clm_manage_field_service',
			'period'     => true,
		),
		'group-roster-pdf'               => array(
			'dataset'    => 'group-roster',
			'format'     => 'pdf',
			'capability' => 'clm_export_group_data',
			'period'     => false,
		),
		'group-roster-elders-pdf'        => array(
			'dataset'    => 'group-roster',
			'format'     => 'pdf',
			'capability' => 'clm_export_group_data',
			'period'     => false,
		),
		'group-roster-builder-draft-pdf' => array(
			'dataset'    => 'group-roster',
			'format'     => 'pdf',
			'capability' => 'clm_export_group_data',
			'period'     => false,
		),
		'emergency-csv'                  => array(
			'dataset'    => 'emergency',
			'format'     => 'csv',
			'capability' => 'clm_export_emergency',
			'period'     => false,
		),
		'emergency-xlsx'                 => array(
			'dataset'    => 'emergency',
			'format'     => 'xlsx',
			'capability' => 'clm_export_emergency',
			'period'     => false,
		),
		'territory-cards-pdf'            => array(
			'dataset'    => 'territory-cards',
			'format'     => 'pdf',
			'capability' => 'clm_manage_territories',
			'period'     => false,
		),
		'publisher-record-pdf'           => array(
			'dataset'    => 'publisher-record',
			'format'     => 'pdf',
			'capability' => 'clm_manage_group_members',
			'period'     => false,
		),
		'attendance-record-pdf'          => array(
			'dataset'    => 'attendance-record',
			'format'     => 'pdf',
			'capability' => 'clm_manage_group_members',
			'period'     => false,
		),
		'analysis-report-pdf'            => array(
			'dataset'    => 'analysis-report',
			'format'     => 'pdf',
			'capability' => 'clm_manage_group_members',
			'period'     => false,
		),
		'branch-report-pdf'              => array(
			'dataset'    => 'branch-report',
			'format'     => 'pdf',
			'capability' => 'clm_manage_group_members',
			'period'     => true,
		),
		'territory-record-pdf'           => array(
			'dataset'    => 'territory-record',
			'format'     => 'pdf',
			'capability' => 'clm_manage_territories',
			'period'     => false,
		),
		'public-talks-pdf'               => array(
			'dataset'    => 'public-talks',
			'format'     => 'pdf',
			'capability' => 'clm_manage_public_talks',
			'period'     => true,
		),
	);

	/** Service-year congregation records that share the S-21/S-88 authorization contract. */
	private const CONGREGATION_FORM_DATASETS = array( 'publisher-record', 'attendance-record', 'analysis-report', 'territory-record' );

	/** Register export authorization and streaming hooks. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'admin_post_' . self::ADMIN_ACTION, array( self::class, 'stream' ) );
	}

	/** Register the request-bound export authorization route. */
	public static function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'authorize' ),
				'permission_callback' => static function (): bool|\WP_Error {
					if ( ! self::secure_transport() ) {
						return new \WP_Error( 'clm_https_required', __( 'Exports require HTTPS.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
					}
					if ( ! is_user_logged_in() ) {
						return new \WP_Error( 'clm_authentication_required', __( 'Authentication is required.', 'clm-overseer-suite' ), array( 'status' => 401 ) );
					}
					return true;
				},
			)
		);
	}

	/**
	 * Return only a session-bound nonce and a same-origin POST target.
	 *
	 * @param \WP_REST_Request $request Export authorization request.
	 * @return \WP_REST_Response|\WP_Error Authorization response or denial.
	 */
	public static function authorize( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$input = self::request_input( $request );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$context = self::authorize_context( $input );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$fields = array(
			'action'      => self::ADMIN_ACTION,
			'export_type' => $context['type'],
			'_wpnonce'    => wp_create_nonce( self::nonce_action( $context ) ),
		);
		if ( self::is_group_builder_draft_type( $context['type'] ) ) {
			$fields['builder_version']  = (string) $context['builder_version'];
			$fields['builder_revision'] = (string) $context['builder_revision'];
			$fields['effective_date']   = (string) $context['effective_date'];
		} elseif ( 'group-roster' === $context['definition']['dataset'] ) {
			$fields['effective_date'] = (string) $context['effective_date'];
		} elseif ( in_array( $context['definition']['dataset'], self::CONGREGATION_FORM_DATASETS, true ) ) {
			$fields['service_year'] = (string) $context['service_year'];
			if ( null !== $context['participant_id'] ) {
				$fields['participant_id'] = (string) $context['participant_id'];
			}
			if ( true === ( $context['include_prior_year'] ?? false ) ) {
				$fields['include_prior_year'] = '1';
			}
			if ( null !== $context['group_id'] ) {
				$fields['group_id'] = (string) $context['group_id'];
			}
		} elseif ( 'schedule-single-slip' === $context['definition']['dataset'] ) {
			$fields['week_id']   = (string) $context['week_id'];
			$fields['part_id']   = (string) $context['part_id'];
			$fields['classroom'] = (string) $context['classroom'];
		} elseif ( true === ( $context['congregation_batch'] ?? false ) ) {
			$fields['congregation_batch'] = '1';
		} elseif ( null !== ( $context['allocation_group_id'] ?? null ) ) {
			$fields['allocation_group_id'] = (string) $context['allocation_group_id'];
		} elseif ( 'branch-report' !== $context['definition']['dataset'] ) {
			$fields['group_id'] = (string) $context['group_id'];
		}
		if ( $context['definition']['period'] ) {
			$fields['month'] = (string) $context['month'];
			$fields['year']  = (string) $context['year'];
		}
		if ( null !== ( $context['months'] ?? null ) ) {
			$fields['months'] = (string) $context['months'];
		}
		if ( 'territory-cards' === $context['definition']['dataset'] ) {
			$encoded_ids = wp_json_encode( $context['territory_ids'], JSON_THROW_ON_ERROR );
			if ( ! is_string( $encoded_ids ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The territory-card selection is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$fields['territory_ids'] = $encoded_ids;
		}

		$response = new \WP_REST_Response(
			array(
				'actionUrl' => admin_url( 'admin-post.php' ),
				'method'    => 'POST',
				'fields'    => $fields,
			),
			200
		);
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * Re-authorize and stream an export; this route intentionally never returns.
	 *
	 * @throws \RuntimeException When authorization, auditing, or generation fails.
	 */
	public static function stream(): void {
		self::no_store_headers();
		$context = null;
		try {
			$input = self::post_input();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The value is only forwarded to the stream preparation helpers, which verify it before processing or output.
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
			if ( self::is_group_roster_type( $input['type'] ?? null ) ) {
				$export = self::prepare_group_roster_stream_export( $input, $nonce, $context );
			} else {
				$export = self::prepare_stream_export( $input, $nonce, $context );
			}

			if ( strlen( $export['bytes'] ) > self::MAX_EXPORT_BYTES || headers_sent() ) {
				throw new \RuntimeException( 'Export output is unavailable.' );
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			self::no_store_headers();
			header( 'Content-Type: ' . $export['mime'] );
			header( 'Content-Disposition: attachment; filename="' . $export['filename'] . '"' );
			header( 'Content-Length: ' . strlen( $export['bytes'] ) );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Download-Options: noopen' );
			header( 'Referrer-Policy: no-referrer' );
			if ( 'html' === $context['definition']['format'] ) {
				header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; media-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; sandbox" );
			}
			echo $export['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format builders escape cells; binary formats cannot be escaped.
			exit;
		} catch ( \Throwable $error ) {
			if ( ! $error instanceof Domain\Domain_Error ) {
				do_action( 'clm_overseer_internal_error', 'export_stream', Internal_Error_Log::source( $error ) );
			}
			if ( is_array( $context ) ) {
				$failure_material = $context['type'] . '|' . self::scope_token( $context );
				$failure_metadata = array(
					'kind'   => $context['definition']['dataset'],
					'format' => $context['definition']['format'],
				);
				if ( null !== ( $context['effective_date'] ?? null ) ) {
					$failure_metadata['effective_date'] = $context['effective_date'];
					$failure_material                  .= '|' . $context['effective_date'];
				}
				if ( 'group-roster' === $context['definition']['dataset'] ) {
					$failure_metadata['group_count'] = count( $context['group_ids'] );
					$failure_metadata['variant']     = self::group_roster_variant( $context['type'] );
					$failure_material               .= '|' . hash( 'sha256', implode( "\n", $context['group_ids'] ) );
					if ( self::is_group_builder_draft_type( $context['type'] ) ) {
						$failure_metadata['revision'] = $context['builder_version'];
						$failure_material            .= '|' . $context['builder_version'] . '|' . $context['builder_revision'];
					}
				}
				if ( 'territory-cards' === $context['definition']['dataset'] ) {
					$selection_hash                     = hash( 'sha256', implode( "\n", $context['territory_ids'] ) );
					$failure_material                  .= '|' . $selection_hash;
					$failure_metadata['selection_hash'] = $selection_hash;
					if ( null !== ( $context['allocation_group_id'] ?? null ) ) {
						$failure_metadata['responsible_group_id'] = $context['allocation_group_id'];
					}
				}
				if ( 'schedule-single-slip' === $context['definition']['dataset'] ) {
					$failure_material             .= '|' . (string) $context['week_id'] . '|' . (string) $context['part_id'] . '|' . (string) $context['classroom'];
					$failure_metadata['week_id']   = (string) $context['week_id'];
					$failure_metadata['part_id']   = (string) $context['part_id'];
					$failure_metadata['classroom'] = (string) $context['classroom'];
				}
				Audit::log(
					'export.failed',
					'export',
					hash( 'sha256', $failure_material ),
					$context['group_id'],
					'failure',
					$failure_metadata
				);
			}
			self::export_error();
		}
	}

	/**
	 * Serialize group-roster authorization and snapshot reads under the
	 * provisioning lock, then release the lock before PDF rendering and auditing.
	 *
	 * A concurrent scope revocation still linearizes either before the fresh
	 * permission check or after the bounded roster snapshot has been read,
	 * without holding the global provisioning mutex across Dompdf rendering.
	 *
	 * @param array<string,mixed>      $input   Canonical POST input.
	 * @param string                   $nonce   Submitted request nonce.
	 * @param array<string,mixed>|null $context Receives the authorized context for output/failure handling.
	 * @param-out array<string,mixed> $context
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When authorization, snapshot reading, rendering, or auditing fails.
	 */
	private static function prepare_group_roster_stream_export( array $input, string $nonce, ?array &$context ): array {
		$snapshot = Access::with_provisioning_lock(
			static function () use ( $input, $nonce, &$context ): array {
				$permission = Access::refresh_current_user_permission( Capabilities::EXPORT_GROUP_DATA );
				if ( is_wp_error( $permission ) ) {
					throw new \RuntimeException( 'Authorization failed.' );
				}
				return self::prepare_group_roster_snapshot( $input, $nonce, $context );
			}
		);
		if ( ! is_array( $context ) ) {
			throw new \RuntimeException( 'Authorization failed.' );
		}

		$export = Group_Roster_Export::render_snapshot( $snapshot );
		self::audit_stream_export( $context, $export );
		return $export;
	}

	/**
	 * Re-authorize, verify the request nonce, and read an immutable group-roster snapshot.
	 *
	 * @param array<string,mixed>      $input   Canonical POST input.
	 * @param string                   $nonce   Submitted request nonce.
	 * @param array<string,mixed>|null $context Receives the authorized context for output/failure handling.
	 * @param-out array<string,mixed> $context
	 * @return array{congregation_name:string,date:\DateTimeImmutable,roster:list<array{id:int,label:string,overseer:string,assistant:string,members:list<string>}>,elders_copy:bool,builder_draft:bool,builder_version:int,count:int}
	 * @throws \RuntimeException When authorization, nonce verification, or snapshot reading fails.
	 */
	private static function prepare_group_roster_snapshot( array $input, string $nonce, ?array &$context ): array {
		$authorized = self::authorize_context( $input );
		if ( is_wp_error( $authorized ) ) {
			throw new \RuntimeException( 'Authorization failed.' );
		}
		$context = $authorized;
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $context ) ) ) {
			throw new \RuntimeException( 'Nonce verification failed.' );
		}
		if ( self::is_group_builder_draft_type( $context['type'] ) ) {
			if ( ! is_array( $context['builder_plan'] ?? null ) ) {
				throw new \RuntimeException( 'The saved group-builder draft is unavailable.' );
			}
			return Group_Roster_Export::snapshot_for_builder_draft( (string) $context['effective_date'], $context['builder_plan'] );
		}
		return 'group-roster-elders-pdf' === $context['type']
			? Group_Roster_Export::snapshot_for_elders( (string) $context['effective_date'], $context['group_ids'] )
			: Group_Roster_Export::snapshot( (string) $context['effective_date'], $context['group_ids'] );
	}

	/**
	 * Re-authorize, verify, build, and audit one stream before any bytes leave.
	 *
	 * @param array<string,mixed>      $input   Canonical POST input.
	 * @param string                   $nonce   Submitted request nonce.
	 * @param array<string,mixed>|null $context Receives the authorized context for output/failure handling.
	 * @param-out array<string,mixed> $context
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When authorization, generation, or auditing fails.
	 */
	private static function prepare_stream_export( array $input, string $nonce, ?array &$context ): array {
		$authorized = self::authorize_context( $input );
		if ( is_wp_error( $authorized ) ) {
			throw new \RuntimeException( 'Authorization failed.' );
		}
		$context = $authorized;
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $context ) ) ) {
			throw new \RuntimeException( 'Nonce verification failed.' );
		}

		$export = self::build_export( $context );
		self::audit_stream_export( $context, $export );
		return $export;
	}

	/**
	 * Record the required success audit entry for a prepared export stream.
	 *
	 * @param array<string,mixed>                                       $context Authorized export context.
	 * @param array{mime:string,filename:string,bytes:string,count:int} $export  Prepared export payload.
	 * @throws \RuntimeException When the required audit write fails.
	 */
	private static function audit_stream_export( array $context, array $export ): void {
		$action   = 'emergency' === $context['definition']['dataset'] ? 'emergency.export' : 'export.stream';
		$metadata = array(
			'kind'         => $context['definition']['dataset'],
			'format'       => $context['definition']['format'],
			'record_count' => $export['count'],
		);
		if ( $context['definition']['period'] ) {
			$metadata['period'] = sprintf( '%04d-%02d', $context['year'], $context['month'] );
		}
		$target_material = $context['type'] . '|' . self::scope_token( $context ) . '|' . ( $metadata['period'] ?? 'all' );
		if ( null !== ( $context['effective_date'] ?? null ) ) {
			$metadata['effective_date'] = $context['effective_date'];
			$target_material           .= '|' . $context['effective_date'];
		}
		if ( 'group-roster' === $context['definition']['dataset'] ) {
			$metadata['group_count'] = count( $context['group_ids'] );
			$metadata['variant']     = self::group_roster_variant( $context['type'] );
			$target_material        .= '|' . hash( 'sha256', implode( "\n", $context['group_ids'] ) );
			if ( self::is_group_builder_draft_type( $context['type'] ) ) {
				$metadata['revision'] = $context['builder_version'];
				$target_material     .= '|' . $context['builder_version'] . '|' . $context['builder_revision'];
			}
		}
		if ( in_array( $context['definition']['dataset'], self::CONGREGATION_FORM_DATASETS, true ) ) {
			$metadata['service_year'] = $context['service_year'];
			$metadata['selection']    = null !== $context['participant_id'] ? 'one' : ( null !== $context['group_id'] ? 'group' : 'all' );
			$target_material         .= '|' . $context['service_year'] . '|' . ( $context['participant_id'] ?? 'all' );
			if ( true === ( $context['include_prior_year'] ?? false ) ) {
				$metadata['include_prior_year'] = true;
				$target_material               .= '|2yr';
			}
		}
		if ( 'public-talks' === $context['definition']['dataset'] ) {
			$metadata['months'] = $context['months'];
			$target_material   .= '|months-' . (string) $context['months'];
		}
		if ( 'territory-cards' === $context['definition']['dataset'] ) {
			$selection_hash             = hash( 'sha256', implode( "\n", $context['territory_ids'] ) );
			$metadata['selection_hash'] = $selection_hash;
			$target_material           .= '|' . $selection_hash;
			if ( null !== ( $context['allocation_group_id'] ?? null ) ) {
				$metadata['responsible_group_id'] = $context['allocation_group_id'];
			}
		}
		if ( 'schedule-single-slip' === $context['definition']['dataset'] ) {
			$metadata['week_id']   = (string) $context['week_id'];
			$metadata['part_id']   = (string) $context['part_id'];
			$metadata['classroom'] = (string) $context['classroom'];
			$target_material      .= '|' . (string) $context['week_id'] . '|' . (string) $context['part_id'] . '|' . (string) $context['classroom'];
		}
		if ( Audit::log(
			$action,
			'export',
			hash( 'sha256', $target_material ),
			$context['group_id'],
			'success',
			$metadata
		) === false ) {
			throw new \RuntimeException( 'Required audit write failed.' );
		}
	}

	/**
	 * Decode and validate an export authorization body.
	 *
	 * @param \WP_REST_Request $request Export authorization request.
	 * @return array<string,mixed>|\WP_Error Validated input or a safe error.
	 */
	private static function request_input( \WP_REST_Request $request ): array|\WP_Error {
		$raw = $request->get_body();
		if ( '' === $raw || strlen( $raw ) > 4096 ) {
			return new \WP_Error( 'clm_invalid_export', __( 'The export request is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! str_starts_with( strtolower( (string) $request->get_header( 'content-type' ) ), 'application/json' ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Content-Type must be application/json.', 'clm-overseer-suite' ), array( 'status' => 415 ) );
		}
		try {
			$input = json_decode( $raw, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return new \WP_Error( 'clm_invalid_export', __( 'The export request is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $input ) || array_is_list( $input ) || array_diff( array_keys( $input ), array( 'type', 'groupId', 'allocationGroupId', 'congregationBatch', 'month', 'year', 'effectiveDate', 'territoryIds', 'builderVersion', 'builderRevision', 'serviceYear', 'participantId', 'includePriorYear', 'months', 'weekId', 'partId', 'classroom' ) ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'The export request contains unsupported fields.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		return $input;
	}

	// Reading is required to reconstruct the request-bound nonce action. The
	// caller verifies that nonce before export generation, audit writes, or output.
	// phpcs:disable WordPress.Security.NonceVerification.Missing
	/**
	 * Read sanitized form fields used to reconstruct a nonce-bound context.
	 *
	 * @return array<string,mixed> Sanitized export form fields.
	 * @throws \RuntimeException When unsupported fields are present.
	 */
	private static function post_input(): array {
		$allowed = array( '_wpnonce', 'action', 'export_type', 'group_id', 'allocation_group_id', 'congregation_batch', 'month', 'year', 'effective_date', 'territory_ids', 'builder_version', 'builder_revision', 'service_year', 'participant_id', 'include_prior_year', 'months', 'week_id', 'part_id', 'classroom' );
		if ( array_diff( array_keys( $_POST ), $allowed ) ) {
			throw new \RuntimeException( 'Unsupported export parameter.' );
		}
		$input = array(
			'type' => isset( $_POST['export_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['export_type'] ) ) : '',
		);
		if ( array_key_exists( 'month', $_POST ) ) {
			$input['month'] = (int) wp_unslash( (string) $_POST['month'] );
		}
		if ( array_key_exists( 'year', $_POST ) ) {
			$input['year'] = (int) wp_unslash( (string) $_POST['year'] );
		}
		if ( array_key_exists( 'effective_date', $_POST ) ) {
			$input['effectiveDate'] = sanitize_text_field( wp_unslash( (string) $_POST['effective_date'] ) );
		}
		if ( array_key_exists( 'builder_version', $_POST ) ) {
			$input['builderVersion'] = wp_unslash( (string) $_POST['builder_version'] );
		}
		if ( array_key_exists( 'service_year', $_POST ) ) {
			$input['serviceYear'] = (int) wp_unslash( (string) $_POST['service_year'] );
		}
		if ( array_key_exists( 'months', $_POST ) ) {
			$input['months'] = (int) wp_unslash( (string) $_POST['months'] );
		}
		if ( array_key_exists( 'week_id', $_POST ) ) {
			$input['weekId'] = sanitize_text_field( wp_unslash( (string) $_POST['week_id'] ) );
		}
		if ( array_key_exists( 'part_id', $_POST ) ) {
			$input['partId'] = sanitize_text_field( wp_unslash( (string) $_POST['part_id'] ) );
		}
		if ( array_key_exists( 'classroom', $_POST ) ) {
			$input['classroom'] = sanitize_key( wp_unslash( (string) $_POST['classroom'] ) );
		}
		if ( array_key_exists( 'participant_id', $_POST ) ) {
			$input['participantId'] = sanitize_text_field( wp_unslash( (string) $_POST['participant_id'] ) );
		}
		if ( array_key_exists( 'include_prior_year', $_POST ) ) {
			$raw_prior = wp_unslash( (string) $_POST['include_prior_year'] );
			if ( '1' !== $raw_prior ) {
				throw new \RuntimeException( 'The 2-year publisher record selector is invalid.' );
			}
			$input['includePriorYear'] = true;
		}
		if ( array_key_exists( 'builder_revision', $_POST ) ) {
			$input['builderRevision'] = sanitize_text_field( wp_unslash( (string) $_POST['builder_revision'] ) );
		}
		if ( array_key_exists( 'group_id', $_POST ) ) {
			$raw_group        = wp_unslash( (string) $_POST['group_id'] );
			$input['groupId'] = '' === $raw_group ? null : $raw_group;
		}
		if ( array_key_exists( 'allocation_group_id', $_POST ) ) {
			$input['allocationGroupId'] = wp_unslash( (string) $_POST['allocation_group_id'] );
		}
		if ( array_key_exists( 'congregation_batch', $_POST ) ) {
			$raw_batch = wp_unslash( (string) $_POST['congregation_batch'] );
			if ( '1' !== $raw_batch ) {
				throw new \RuntimeException( 'The congregation batch selector is invalid.' );
			}
			$input['congregationBatch'] = true;
		}
		if ( isset( $_POST['territory_ids'] ) ) {
			$raw = wp_unslash( (string) $_POST['territory_ids'] );
			if ( strlen( $raw ) > 4096 ) {
				throw new \RuntimeException( 'Territory-card selection is too large.' );
			}
			try {
				$input['territoryIds'] = json_decode( $raw, true, 4, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The chained exception is never rendered.
				throw new \RuntimeException( 'Territory-card selection is invalid.', 0, $exception );
			}
		}
		return $input;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/**
	 * Authorize and normalize an export request context.
	 *
	 * @param array<string,mixed> $input Validated request input.
	 * @return array<string,mixed>|\WP_Error Authorized context or denial.
	 */
	private static function authorize_context( array $input ): array|\WP_Error {
		if ( ! self::secure_transport() ) {
			return new \WP_Error( 'clm_https_required', __( 'Exports require HTTPS.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'clm_authentication_required', __( 'Authentication is required.', 'clm-overseer-suite' ), array( 'status' => 401 ) );
		}
		$type = is_string( $input['type'] ?? null ) ? sanitize_key( (string) $input['type'] ) : '';
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new \WP_Error( 'clm_invalid_export_type', __( 'That export type is not available.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		$definition          = self::TYPES[ $type ];
		$is_territory_cards  = 'territory-cards' === $definition['dataset'];
		$is_group_roster     = 'group-roster' === $definition['dataset'];
		$is_report_sheets    = 'field-service-sheets' === $definition['dataset'];
		$is_branch_report    = 'branch-report' === $definition['dataset'];
		$is_publisher_record = 'publisher-record' === $definition['dataset'];
		$is_single_slip      = 'schedule-single-slip' === $definition['dataset'];
		$is_form             = in_array( $definition['dataset'], self::CONGREGATION_FORM_DATASETS, true );
		$service_year        = null;
		$participant_id      = null;
		$include_prior_year  = false;
		$form_group_id       = null;
		$week_id             = null;
		$part_id             = null;
		$classroom           = null;
		$is_builder_draft    = self::is_group_builder_draft_type( $type );
		$allocation_batch    = $is_territory_cards && array_key_exists( 'allocationGroupId', $input );
		$congregation_field  = $is_territory_cards && array_key_exists( 'congregationBatch', $input );
		$congregation_batch  = $congregation_field && true === $input['congregationBatch'];
		$group_selector      = $is_territory_cards && array_key_exists( 'groupId', $input );
		$territory_ids       = array();
		$builder_version     = null;
		$builder_revision    = null;
		if ( ! $is_group_roster && array_key_exists( 'effectiveDate', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'An effective date is accepted only for a congregation roster export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! $is_builder_draft && ( array_key_exists( 'builderVersion', $input ) || array_key_exists( 'builderRevision', $input ) ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Builder version fields are accepted only for a group-builder draft export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! $is_form && array_key_exists( 'serviceYear', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'A service year is accepted only for a congregation record export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		$is_public_talks = 'public-talks' === $definition['dataset'];
		$months          = null;
		if ( $is_public_talks ) {
			// The month and year say where the schedule starts; this, how many months it covers.
			$months = $input['months'] ?? null;
			if ( ! is_int( $months ) || ! in_array( $months, Public_Talk_Schedule_Export::MONTH_COUNTS, true ) ) {
				return new \WP_Error( 'clm_invalid_export_period', __( 'Choose 1, 2 or 3 months.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
		} elseif ( array_key_exists( 'months', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'A number of months is accepted only for a public-talk export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! $is_publisher_record && array_key_exists( 'participantId', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'A publisher is accepted only for a publisher-record export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! $is_publisher_record && array_key_exists( 'includePriorYear', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'A 2-year export is accepted only for a publisher-record export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( ! $is_single_slip && ( array_key_exists( 'weekId', $input ) || array_key_exists( 'partId', $input ) || array_key_exists( 'classroom', $input ) ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Student slip selectors are accepted only for a single-slip export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		if ( $is_single_slip ) {
			$unsupported = array_intersect( array_keys( $input ), array( 'groupId', 'allocationGroupId', 'congregationBatch', 'territoryIds' ) );
			if ( array() !== $unsupported ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The single-slip export contains unsupported fields.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$raw_week_id   = $input['weekId'] ?? null;
			$raw_part_id   = $input['partId'] ?? null;
			$raw_classroom = $input['classroom'] ?? null;
			if ( ! is_string( $raw_week_id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $raw_week_id ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Choose a valid meeting week.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			if ( ! is_string( $raw_part_id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $raw_part_id ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Choose a valid meeting part.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			if ( ! is_string( $raw_classroom ) || ! in_array( $raw_classroom, Schedule::CLASSROOMS, true ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Choose a valid classroom.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$week_id   = $raw_week_id;
			$part_id   = $raw_part_id;
			$classroom = $raw_classroom;
		}
		if ( $is_form ) {
			// Only the S-21 can be limited to one group, so a large congregation can
			// download its cards in batches that fit in the server's memory.
			$form_unsupported = $is_publisher_record
				? array( 'allocationGroupId', 'congregationBatch', 'month', 'year', 'territoryIds' )
				: array( 'groupId', 'allocationGroupId', 'congregationBatch', 'month', 'year', 'territoryIds' );
			$unsupported      = array_intersect( array_keys( $input ), $form_unsupported );
			if ( array() !== $unsupported ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The congregation record export contains unsupported fields.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$service_year = filter_var(
				$input['serviceYear'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 2000,
						'max_range' => 2200,
					),
				)
			);
			if ( false === $service_year ) {
				return new \WP_Error( 'clm_invalid_export_period', __( 'Choose a valid service year.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			if ( array_key_exists( 'participantId', $input ) ) {
				if ( ! is_string( $input['participantId'] ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $input['participantId'] ) ) {
					return new \WP_Error( 'clm_invalid_export', __( 'Choose a valid publisher.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
				$participant_id = $input['participantId'];
			}
			if ( array_key_exists( 'includePriorYear', $input ) ) {
				if ( ! is_bool( $input['includePriorYear'] ) ) {
					return new \WP_Error( 'clm_invalid_export', __( 'The 2-year S-21 option must be a boolean.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
				$include_prior_year = $input['includePriorYear'];
				if ( $include_prior_year && null === $participant_id ) {
					return new \WP_Error( 'clm_invalid_export', __( 'A 2-year S-21 export requires choosing one publisher.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
				if ( $include_prior_year && (int) $service_year < 2001 ) {
					return new \WP_Error( 'clm_invalid_export_period', __( 'Choose a service year with a valid preceding year.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
			}
			if ( $is_publisher_record && null !== ( $input['groupId'] ?? null ) ) {
				$form_group_id = filter_var(
					$input['groupId'],
					FILTER_VALIDATE_INT,
					array(
						'options' => array(
							'min_range' => 1,
							'max_range' => 65535,
						),
					)
				);
				if ( false === $form_group_id || null !== $participant_id ) {
					return new \WP_Error( 'clm_invalid_export', __( 'Choose one publisher or one group, not both.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
			}
		} elseif ( $is_branch_report ) {
			if ( array() !== array_intersect( array_keys( $input ), array( 'groupId', 'allocationGroupId', 'congregationBatch', 'territoryIds' ) ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The branch report export contains unsupported fields.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
		} elseif ( $is_group_roster ) {
			$unsupported = array_intersect( array_keys( $input ), array( 'groupId', 'allocationGroupId', 'congregationBatch', 'month', 'year', 'territoryIds' ) );
			if ( array() !== $unsupported ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The congregation roster export contains unsupported fields.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			if ( $is_builder_draft ) {
				$builder_version = self::canonical_builder_version( $input['builderVersion'] ?? null );
				if ( null === $builder_version ) {
					return new \WP_Error( 'clm_invalid_export', __( 'Choose a saved group-builder draft version.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
				}
				if ( array_key_exists( 'builderRevision', $input ) ) {
					$builder_revision = self::canonical_builder_revision( $input['builderRevision'] );
					if ( null === $builder_revision ) {
						return new \WP_Error( 'clm_invalid_export', __( 'The group-builder draft revision is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
					}
				}
			}
		} elseif ( $is_territory_cards ) {
			$territory_ids = self::canonical_territory_ids( $input['territoryIds'] ?? null );
			if ( is_wp_error( $territory_ids ) ) {
				return $territory_ids;
			}
			if ( $congregation_field && ! $congregation_batch ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The congregation batch selector is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$selector_count = (int) $group_selector + (int) $allocation_batch + (int) $congregation_batch;
			if ( 1 !== $selector_count ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Choose one card, one responsible-group batch, or the all-card batch.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			if ( ! $allocation_batch && ! $congregation_batch && 1 !== count( $territory_ids ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Individual territory-card exports must contain exactly one card.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
		} elseif ( array_key_exists( 'territoryIds', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Territory IDs are accepted only for a territory-card export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		} elseif ( array_key_exists( 'allocationGroupId', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Responsible-group scope is accepted only for a territory-card export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		} elseif ( array_key_exists( 'congregationBatch', $input ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Congregation batch scope is accepted only for a territory-card export.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		// Deliberately require the canonical type-specific capability. Legacy
		// aliases are not accepted for downloadable data. Servant assignments
		// extend the two congregation-wide duties without stored capabilities.
		if ( ! current_user_can( $definition['capability'] ) && ! Special_Assignments::current_user_can_export( (string) $definition['capability'] ) ) {
			return new \WP_Error( 'clm_export_forbidden', __( 'You do not have permission for this export.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		}
		$permission = Access::permission( $definition['capability'] );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$allocation_group_id  = null;
		$authorized_group_ids = null;
		$congregation_scope   = $is_territory_cards && $group_selector && null === $input['groupId'];
		if ( $is_form || $is_branch_report ) {
			// Congregation forms need every active group: the S-21, S-88, S-10, and S-1
			// need roster and field-service management there, the S-13 territory management.
			try {
				$all_groups = 'territory-record' === $definition['dataset']
					? Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES )
					: Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS )
						&& Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The export authorization could not be verified.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( ! $all_groups ) {
				return new \WP_Error( 'clm_congregation_scope_required', __( 'Congregation record exports require access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			// The group label lookup below rejects a group that is not active.
			$group_id = is_int( $form_group_id ) ? $form_group_id : null;
		} elseif ( $is_single_slip ) {
			try {
				$all_groups = Security::can_all_active_groups( Capabilities::MANAGE_MEETING_PROGRAM );
				if ( $all_groups ) {
					$authorized_group_ids = Access::verified_active_group_ids();
					$assigned_group_ids   = Access::verified_user_groups( get_current_user_id() );
					$all_groups           = array() !== $authorized_group_ids
						&& array() === array_diff( $authorized_group_ids, $assigned_group_ids );
				}
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The export authorization could not be verified.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( ! $all_groups ) {
				return new \WP_Error( 'clm_congregation_scope_required', __( 'Single-slip exports require access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$group_id = null;
		} elseif ( $is_group_roster ) {
			try {
				$all_groups = Security::can_all_active_groups( Capabilities::EXPORT_GROUP_DATA );
				if ( $all_groups ) {
					$authorized_group_ids = Access::verified_active_group_ids();
					$assigned_group_ids   = Access::verified_user_groups( get_current_user_id() );
					$all_groups           = array() !== $authorized_group_ids
						&& array() === array_diff( $authorized_group_ids, $assigned_group_ids );
				}
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The export authorization could not be verified.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( ! $all_groups ) {
				return new \WP_Error( 'clm_congregation_scope_required', __( 'The congregation roster export requires access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$group_id = null;
		} elseif ( $allocation_batch ) {
			$allocation_group_id = filter_var(
				$input['allocationGroupId'],
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 65535,
					),
				)
			);
			if ( false === $allocation_group_id ) {
				return new \WP_Error( 'clm_invalid_export', __( 'Choose a valid responsible service group.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			try {
				$all_groups = Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES );
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The export authorization could not be verified.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( ! $all_groups ) {
				return new \WP_Error( 'clm_congregation_scope_required', __( 'Responsible-group batch exports require access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$allocation_group_id = (int) $allocation_group_id;
			$group_id            = $allocation_group_id;
		} elseif ( $congregation_batch || $congregation_scope ) {
			try {
				$all_groups = Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES );
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The export authorization could not be verified.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( ! $all_groups ) {
				return new \WP_Error( 'clm_congregation_scope_required', __( 'This congregation-wide export requires access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$group_id = null;
		} elseif ( $is_report_sheets && null === ( $input['groupId'] ?? null ) ) {
			// Every group the caller may report on, one page each. The domain read
			// re-checks the field-service capability in each of those groups.
			$group_id = null;
		} else {
			$group_id = filter_var(
				$input['groupId'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 65535,
					),
				)
			);
			if ( false === $group_id || ! in_array( (int) $group_id, Access::current_user_groups(), true ) ) {
				return new \WP_Error( 'clm_group_forbidden', __( 'Select one of your active group scopes.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$group_id = (int) $group_id;
		}
		$month          = null;
		$year           = null;
		$effective_date = null;
		if ( $definition['period'] ) {
			$month = filter_var(
				$input['month'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 12,
					),
				)
			);
			$year  = filter_var(
				$input['year'] ?? null,
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 2000,
						'max_range' => 2200,
					),
				)
			);
			if ( false === $month || false === $year ) {
				return new \WP_Error( 'clm_invalid_export_period', __( 'Choose a valid month and year.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
		} elseif ( $is_group_roster ) {
			$effective_date = self::canonical_effective_date( $input['effectiveDate'] ?? null );
			if ( null === $effective_date ) {
				return new \WP_Error( 'clm_invalid_export_period', __( 'Choose a valid effective date.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
		}

		$group_label = $is_group_roster
			? __( 'Congregation-wide group roster', 'clm-overseer-suite' )
			: ( $is_single_slip ? __( 'Congregation-wide student assignment slip', 'clm-overseer-suite' ) : ( $is_form || $is_branch_report ? __( 'Congregation records', 'clm-overseer-suite' ) : ( $is_report_sheets ? __( 'All authorized groups', 'clm-overseer-suite' ) : __( 'Congregation-wide territory cards', 'clm-overseer-suite' ) ) ) );
		if ( null !== $group_id ) {
			global $wpdb;
			$groups      = Installer::table( 'groups' );
			$group_label = $wpdb->get_var( $wpdb->prepare( 'SELECT label FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL', $groups, $group_id ) );
			if ( ! is_string( $group_label ) || '' === $group_label ) {
				return new \WP_Error( 'clm_group_forbidden', __( 'The selected group is not active.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
		}
		$selection_authorized = ! $is_territory_cards
			|| ( $congregation_batch
				? self::territory_congregation_selection_is_authorized( $territory_ids )
				: ( null !== $allocation_group_id
					? self::territory_allocation_selection_is_authorized( $allocation_group_id, $territory_ids )
					: self::territory_selection_is_authorized( $group_id, $territory_ids ) ) );
		if ( ! $selection_authorized ) {
			return new \WP_Error( 'clm_group_forbidden', __( 'One or more selected territories are unavailable in this scope.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		}
		$session = Sensitive_Access::require_browser_session();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$builder_plan = null;
		if ( $is_builder_draft ) {
			try {
				$builder_plan = Group_Builder::export_snapshot( (int) $builder_version );
			} catch ( Domain_Error $error ) {
				return new \WP_Error( 'clm_' . $error->error_code(), $error->getMessage(), array( 'status' => $error->status() ) );
			} catch ( \Throwable ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The saved group-builder draft could not be prepared safely.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			$current_revision = self::canonical_builder_revision( $builder_plan['liveRevision'] ?? null );
			if ( null === $current_revision ) {
				return new \WP_Error( 'clm_export_unavailable', __( 'The saved group-builder draft revision is unavailable.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
			}
			if ( null !== $builder_revision && ! hash_equals( $current_revision, $builder_revision ) ) {
				return new \WP_Error( 'clm_group_builder_conflict', __( 'Live group membership changed. Prepare the draft PDF again.', 'clm-overseer-suite' ), array( 'status' => 409 ) );
			}
			$builder_revision = $current_revision;
		}

		return array(
			'type'                => $type,
			'definition'          => $definition,
			'group_id'            => $group_id,
			'allocation_group_id' => $allocation_group_id,
			'congregation_batch'  => $congregation_batch,
			'group_ids'           => is_array( $authorized_group_ids ) ? $authorized_group_ids : Access::current_user_groups(),
			'group_label'         => $group_label,
			'month'               => null === $month ? null : (int) $month,
			'year'                => null === $year ? null : (int) $year,
			'effective_date'      => $effective_date,
			'territory_ids'       => $territory_ids,
			'builder_version'     => $builder_version,
			'builder_revision'    => $builder_revision,
			'builder_plan'        => $builder_plan,
			'service_year'        => null === $service_year ? null : (int) $service_year,
			'participant_id'      => $participant_id,
			'include_prior_year'  => $include_prior_year,
			'months'              => $months,
			'week_id'             => $week_id,
			'part_id'             => $part_id,
			'classroom'           => $classroom,
		);
	}

	/**
	 * Return one exact, bounded Gregorian date or null for an invalid value.
	 *
	 * @param mixed $value Date candidate.
	 * @return string|null Canonical effective date.
	 */
	private static function canonical_effective_date( mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(20\d{2}|21\d{2}|2200)-(0[1-9]|1[0-2])-([0-2]\d|3[01])\z/D', $value ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $value : null;
	}

	/**
	 * Return one exact positive shared-draft version or null.
	 *
	 * @param mixed $value Version candidate.
	 */
	private static function canonical_builder_version( mixed $value ): ?int {
		$version = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 4294967295,
				),
			)
		);
		return false === $version ? null : (int) $version;
	}

	/**
	 * Return one exact lowercase live revision or null.
	 *
	 * @param mixed $value Revision candidate.
	 */
	private static function canonical_builder_revision( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : null;
	}

	/**
	 * Whether a request names one of the explicitly supported group-roster types.
	 *
	 * @param mixed $type Export type candidate.
	 * @return bool Whether the type is a supported group-roster export.
	 */
	private static function is_group_roster_type( mixed $type ): bool {
		return is_string( $type )
			&& isset( self::TYPES[ $type ] )
			&& 'group-roster' === self::TYPES[ $type ]['dataset'];
	}

	/**
	 * Whether this is the non-live shared group-builder roster variant.
	 *
	 * @param mixed $type Export type candidate.
	 */
	private static function is_group_builder_draft_type( mixed $type ): bool {
		return 'group-roster-builder-draft-pdf' === $type;
	}

	/**
	 * Return a non-personal audit label for one group-roster variant.
	 *
	 * @param mixed $type Export type candidate.
	 * @return string Audit-safe variant label.
	 */
	private static function group_roster_variant( mixed $type ): string {
		return match ( $type ) {
			'group-roster-elders-pdf'        => 'elders_all_current',
			'group-roster-builder-draft-pdf' => 'builder_draft',
			default                            => 'notice_board',
		};
	}

	/**
	 * Normalize a request-bound territory selection.
	 *
	 * The sorted, duplicate-free list is embedded in both the authorized form
	 * and its nonce action so a later request cannot add, remove, or reorder a
	 * card without obtaining a new authorization.
	 *
	 * @param mixed $raw Untrusted territory ID list.
	 * @return list<string>|\WP_Error Canonical IDs or a safe validation error.
	 */
	private static function canonical_territory_ids( mixed $raw ): array|\WP_Error {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw || count( $raw ) > Territory_Card_Export::MAX_CARDS ) {
			return new \WP_Error(
				'clm_invalid_export',
				sprintf(
					/* translators: %d: Maximum territory cards in one PDF. */
					__( 'Select between 1 and %d territories.', 'clm-overseer-suite' ),
					Territory_Card_Export::MAX_CARDS
				),
				array( 'status' => 400 )
			);
		}
		$ids = array();
		foreach ( $raw as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ) {
				return new \WP_Error( 'clm_invalid_export', __( 'The territory-card selection is invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
			}
			$ids[] = $id;
		}
		if ( count( array_unique( $ids, SORT_STRING ) ) !== count( $ids ) ) {
			return new \WP_Error( 'clm_invalid_export', __( 'Select each territory only once.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
		}
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/**
	 * Verify every selected territory still belongs to the authorized group.
	 *
	 * Authorization context calls this during both the REST authorization request
	 * and the separate admin-post stream request. Exact ID comparison prevents a
	 * case-insensitive database collation from broadening the selection.
	 *
	 * @param int|null $group_id Authorized group ID, or null for congregation-wide cards.
	 * @param string[] $ids      Canonical territory IDs.
	 */
	private static function territory_selection_is_authorized( ?int $group_id, array $ids ): bool {
		global $wpdb;
		if ( array() === $ids || count( $ids ) > Territory_Card_Export::MAX_CARDS || ( null !== $group_id && $group_id < 1 ) ) {
			return false;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		if ( null === $group_id ) {
			$scope = 'group_id IS NULL';
			$args  = array_merge( array( Installer::table( 'territories' ) ), $ids, array( Territory_Card_Export::MAX_CARDS + 1 ) );
		} else {
			$scope = 'group_id = %d';
			$args  = array_merge( array( Installer::table( 'territories' ), $group_id ), $ids, array( Territory_Card_Export::MAX_CARDS + 1 ) );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The fixed scope fragment and generated ID fragment contain a counted placeholder for every validated argument.
		$stored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE {$scope} AND id IN ({$placeholders}) ORDER BY BINARY id LIMIT %d",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $stored ) ) {
			return false;
		}
		$stored = array_map( 'strval', $stored );
		sort( $stored, SORT_STRING );
		return $stored === $ids;
	}

	/**
	 * Verify the exact complete active, non-exception congregation selection.
	 *
	 * This runs during both authorization and streaming. Full-congregation access
	 * is checked separately. Comparing against the complete live set ensures a
	 * stale page cannot silently omit a newly added card and a caller cannot turn
	 * the all-card action into an arbitrary subset export.
	 *
	 * @param string[] $ids Canonical territory IDs.
	 */
	private static function territory_congregation_selection_is_authorized( array $ids ): bool {
		global $wpdb;
		if ( array() === $ids || count( $ids ) > Territory_Card_Export::MAX_CARDS ) {
			return false;
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The table identifier remains a prepare argument.
		$stored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE status = 'active' AND is_exception = 0
				 ORDER BY BINARY id LIMIT %d",
				Installer::table( 'territories' ),
				Territory_Card_Export::MAX_CARDS + 1
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( Db::has_error() || ! is_array( $stored ) ) {
			return false;
		}
		$stored = array_map( 'strval', $stored );
		sort( $stored, SORT_STRING );
		return $stored === $ids;
	}

	/**
	 * Verify an exact active selection still belongs to one responsible service group.
	 *
	 * This check is repeated during authorization and streaming. The domain layer
	 * separately revalidates each row's static encrypted-data scope before decrypting
	 * it, because responsibility never changes that scope.
	 *
	 * @param int      $allocation_group_id Responsible service-group identifier.
	 * @param string[] $ids                 Canonical territory IDs.
	 */
	private static function territory_allocation_selection_is_authorized( int $allocation_group_id, array $ids ): bool {
		global $wpdb;
		if ( $allocation_group_id < 1 || array() === $ids || count( $ids ) > Territory_Card_Export::MAX_CARDS ) {
			return false;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args         = array_merge( array( Installer::table( 'territories' ), $allocation_group_id ), $ids, array( Territory_Card_Export::MAX_CARDS + 1 ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The fixed allocation predicates and generated ID fragment contain a counted placeholder for every validated argument.
		$stored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'active' AND is_exception = 0 AND allocation_type = 'service_group' AND allocation_group_id = %d AND id IN ({$placeholders}) ORDER BY BINARY id LIMIT %d",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $stored ) ) {
			return false;
		}
		$stored = array_map( 'strval', $stored );
		sort( $stored, SORT_STRING );
		return $stored === $ids;
	}

	/**
	 * Build the session- and request-bound export nonce action.
	 *
	 * @param array<string,mixed> $context Authorized export context.
	 * @return string Nonce action.
	 */
	private static function nonce_action( array $context ): string {
		$parts = array(
			'clm-export-v1',
			(string) get_current_user_id(),
			$context['type'],
			self::scope_token( $context ),
			(string) ( $context['month'] ?? 0 ),
			(string) ( $context['year'] ?? 0 ),
			(string) ( $context['effective_date'] ?? '' ),
		);
		if ( 'territory-cards' === ( $context['definition']['dataset'] ?? '' ) ) {
			$parts[] = hash( 'sha256', implode( "\n", $context['territory_ids'] ?? array() ) );
		} elseif ( in_array( $context['definition']['dataset'] ?? '', self::CONGREGATION_FORM_DATASETS, true ) ) {
			$parts[] = (string) ( $context['service_year'] ?? 0 );
			$parts[] = (string) ( $context['participant_id'] ?? 'all' );
			if ( true === ( $context['include_prior_year'] ?? false ) ) {
				$parts[] = 'two-year';
			}
		} elseif ( 'public-talks' === ( $context['definition']['dataset'] ?? '' ) ) {
			$parts[] = 'months-' . (string) ( $context['months'] ?? 0 );
		} elseif ( 'schedule-single-slip' === ( $context['definition']['dataset'] ?? '' ) ) {
			$parts[] = (string) ( $context['week_id'] ?? '' );
			$parts[] = (string) ( $context['part_id'] ?? '' );
			$parts[] = (string) ( $context['classroom'] ?? '' );
		} elseif ( 'group-roster' === ( $context['definition']['dataset'] ?? '' ) ) {
			$parts[] = hash( 'sha256', implode( "\n", $context['group_ids'] ?? array() ) );
			if ( self::is_group_builder_draft_type( $context['type'] ?? null ) ) {
				$parts[] = (string) ( $context['builder_version'] ?? 0 );
				$parts[] = (string) ( $context['builder_revision'] ?? '' );
			}
		}
		return implode( ':', $parts );
	}

	/**
	 * Return an unambiguous token for group or congregation export scope.
	 *
	 * @param array<string,mixed> $context Authorized export context.
	 * @throws \LogicException When the authorized context has no canonical scope.
	 */
	private static function scope_token( array $context ): string {
		if ( true === ( $context['congregation_batch'] ?? false ) ) {
			return 'congregation-batch';
		}
		if ( null !== ( $context['allocation_group_id'] ?? null ) ) {
			if ( ! is_int( $context['allocation_group_id'] ) || $context['allocation_group_id'] < 1 ) {
				throw new \LogicException( 'The export scope is invalid.' );
			}
			return 'allocation-group:' . (string) $context['allocation_group_id'];
		}
		if ( ! array_key_exists( 'group_id', $context ) || ( null !== $context['group_id'] && ( ! is_int( $context['group_id'] ) || $context['group_id'] < 1 ) ) ) {
			throw new \LogicException( 'The export scope is invalid.' );
		}
		return null === $context['group_id'] ? 'congregation' : 'group:' . (string) $context['group_id'];
	}

	/**
	 * Build a bounded export in the requested format.
	 *
	 * @param array<string,mixed> $context Authorized export context.
	 * @return array{mime:string,filename:string,bytes:string,count:int} Export response.
	 * @throws \RuntimeException When export generation fails.
	 */
	private static function build_export( array $context ): array {
		$dataset              = $context['definition']['dataset'];
		$format               = $context['definition']['format'];
		$support_contact_note = null;
		$draft                = false;
		if ( 'schedule' === $dataset ) {
			return Schedule_Export::build( $context['group_ids'], $context['month'], $context['year'], $format );
		}
		if ( 'schedule-slips' === $dataset ) {
			return Schedule_Export::build_slips( $context['group_ids'], $context['month'], $context['year'] );
		}
		if ( 'schedule-single-slip' === $dataset ) {
			return Schedule_Export::build_single_slip(
				$context['group_ids'],
				$context['month'],
				$context['year'],
				(string) $context['week_id'],
				(string) $context['part_id'],
				(string) $context['classroom']
			);
		}
		if ( 'group-roster' === $dataset ) {
			if ( self::is_group_builder_draft_type( $context['type'] ) ) {
				if ( ! is_array( $context['builder_plan'] ?? null ) ) {
					throw new \RuntimeException( 'The saved group-builder draft is unavailable.' );
				}
				return Group_Roster_Export::build_for_builder_draft( (string) $context['effective_date'], $context['builder_plan'] );
			}
			return 'group-roster-elders-pdf' === $context['type']
				? Group_Roster_Export::build_for_elders( (string) $context['effective_date'], $context['group_ids'] )
				: Group_Roster_Export::build( (string) $context['effective_date'], $context['group_ids'] );
		}
		if ( 'public-talks' === $dataset ) {
			// Public_Talks::between() rechecks the capability (or the Public Talk
			// Coordinator duty) and decrypts visiting speakers as the screen does.
			return Public_Talk_Schedule_Export::build( (int) $context['month'], (int) $context['year'], (int) $context['months'] );
		}
		if ( 'field-service-sheets' === $dataset ) {
			// Field_Service::list() rechecks the capability and group scope, decrypts
			// the remarks, and writes its own audit event for this disclosure.
			return Field_Service_Sheet_Export::build( (int) $context['month'], (int) $context['year'], $context['group_id'] );
		}
		if ( 'publisher-record' === $dataset ) {
			$service_year = (int) $context['service_year'];
			if ( true === ( $context['include_prior_year'] ?? false ) ) {
				return Publisher_Record_Export::build_two_year( (string) $context['participant_id'], $service_year );
			}
			$ids = null === $context['participant_id']
				? Publisher_Records::export_participant_ids( $service_year, $context['group_id'] )
				: array( (string) $context['participant_id'] );
			return Publisher_Record_Export::build( $ids, $service_year );
		}
		if ( 'attendance-record' === $dataset ) {
			return Attendance_Record_Export::build( (int) $context['service_year'] );
		}
		if ( 'analysis-report' === $dataset ) {
			return Analysis_Report_Export::build( (int) $context['service_year'] );
		}
		if ( 'branch-report' === $dataset ) {
			return Branch_Report_Export::build( (int) $context['month'], (int) $context['year'] );
		}
		if ( 'territory-record' === $dataset ) {
			return Territory_Record_Export::build( (int) $context['service_year'] );
		}
		if ( 'territory-cards' === $dataset ) {
			if ( true === ( $context['congregation_batch'] ?? false ) ) {
				return Territory_Card_Export::build_for_congregation( $context['territory_ids'] );
			}
			if ( null !== ( $context['allocation_group_id'] ?? null ) ) {
				return Territory_Card_Export::build_for_allocation( $context['allocation_group_id'], $context['territory_ids'] );
			}
			return Territory_Card_Export::build( $context['group_id'], $context['territory_ids'] );
		}
		$period = $context['definition']['period'] ? sprintf( '%04d-%02d', $context['year'], $context['month'] ) : 'current';
		$base   = sprintf( 'clm-%s-group-%d-%s', $dataset, $context['group_id'], $period );

		if ( 'support' === $dataset ) {
			[$headers, $rows, $draft] = self::support_rows( $context['group_ids'], $context['month'], $context['year'] );
			$title                    = 'Support roster';

			$support_contact_note = self::support_contact_note( Settings::support_contacts_for_roster() );
		} elseif ( 'service-schedule' === $dataset ) {
			[$headers, $rows, $draft] = self::service_schedule_rows( $context['group_ids'], $context['month'], $context['year'] );
			$title                    = 'Service schedule';
		} elseif ( 'field-service' === $dataset ) {
			[$headers, $rows] = self::field_service_rows( $context['group_id'], $context['month'], $context['year'] );
			$title            = 'Field-service report';
		} else {
			[$headers, $rows] = self::emergency_rows( $context['group_id'] );
			$title            = 'Emergency records';
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			throw new \RuntimeException( 'Export row limit exceeded.' );
		}
		$congregation_wide = in_array( $dataset, array( 'schedule', 'support', 'service-schedule' ), true );
		$subtitle          = ( $congregation_wide ? 'All authorized groups' : $context['group_label'] ) . ( $context['definition']['period'] ? ' — ' . $period : '' );
		if ( 'support' === $dataset ) {
			$subtitle = self::support_roster_month_label( (int) $context['month'], (int) $context['year'] );
		}

		$result = match ( $format ) {
			'html' => array(
				'mime'     => 'text/html; charset=UTF-8',
				'filename' => $base . '.html',
				'bytes'    => self::printable_html( $title, $subtitle, $headers, $rows ),
			),
			'pdf' => array(
				'mime'     => 'application/pdf',
				'filename' => $base . '.pdf',
				'bytes'    => self::support_pdf( $title, $subtitle, $headers, $rows, 'support' !== $dataset, $support_contact_note, $draft ),
			),
			'docx' => array(
				'mime'     => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'filename' => $base . '.docx',
				'bytes'    => self::docx( $title, $subtitle, $headers, $rows ),
			),
			'xlsx' => array(
				'mime'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'filename' => $base . '.xlsx',
				'bytes'    => self::xlsx( $title, $headers, $rows ),
			),
			'csv' => array(
				'mime'     => 'text/csv; charset=UTF-8',
				'filename' => $base . '.csv',
				'bytes'    => self::csv( $headers, $rows ),
			),
			default => throw new \RuntimeException( 'Unsupported export format.' ),
		};
		$result['count'] = count( $rows );
		return $result;
	}

	/**
	 * Compose the duty-contact note shown only on Support Roster exports.
	 *
	 * A phone number without its corresponding name is intentionally omitted.
	 * Section names follow the congregation profile so renamed Security/Sound
	 * blocks use the same labels in the roster and its contact instructions.
	 *
	 * @param array<string,string> $contacts Decrypted, validated contact settings.
	 * @return string Contact instruction suitable for escaped PDF rendering.
	 */
	private static function support_contact_note( array $contacts ): string {
		$security_contact = trim( $contacts['supportSecurityContact'] );
		$security_phone   = trim( $contacts['supportSecurityPhone'] );
		$sound_contact    = trim( $contacts['supportSoundContact'] );
		$sound_phone      = trim( $contacts['supportSoundPhone'] );

		if ( '' === $security_contact && '' === $sound_contact ) {
			return 'Please notify the brother on duty if you cannot serve on the week assigned to you.';
		}

		$labels         = \CLM\OverseerSuite\Domain\Congregation_Profile::support_section_labels();
		$security_label = '' !== trim( $labels['security'] ) ? trim( $labels['security'] ) : 'Security';
		$sound_label    = '' !== trim( $labels['sound'] ) ? trim( $labels['sound'] ) : 'Sound';
		$security       = '' === $security_contact
			? 'the brother on duty'
			: $security_contact . ( '' !== $security_phone ? ' (' . $security_phone . ')' : '' );
		$sound          = '' === $sound_contact
			? 'the brother on duty'
			: $sound_contact . ( '' !== $sound_phone ? ' (' . $sound_phone . ')' : '' );

		return sprintf(
			'If you cannot serve on the week assigned to you, please notify %s for %s or %s for %s.',
			$security,
			$security_label,
			$sound,
			$sound_label
		);
	}

	/**
	 * Format the owning Support Roster month without exposing group scope.
	 *
	 * Monday-start roster periods may include a boundary week from the following
	 * calendar month, so the requested export period remains authoritative.
	 *
	 * @param int $month Requested roster month.
	 * @param int $year  Requested roster year.
	 * @return string Uppercase English month label.
	 * @throws \RuntimeException When the period cannot be formatted safely.
	 */
	private static function support_roster_month_label( int $month, int $year ): string {
		$period = \DateTimeImmutable::createFromFormat(
			'!Y-m-d',
			sprintf( '%04d-%02d-01', $year, $month ),
			new \DateTimeZone( 'UTC' )
		);
		if ( false === $period ) {
			throw new \RuntimeException( 'The Support Roster export month could not be formatted safely.' );
		}

		return strtoupper( $period->format( 'F' ) );
	}

	/**
	 * Build support-roster export rows.
	 *
	 * @param int[] $group_ids Authorized active group IDs for assignment ownership.
	 * @param int   $month    Monday-start roster month.
	 * @param int   $year     Monday-start roster year.
	 * @return array{0:list<string>,1:list<list<mixed>>,2:bool} Headers, rows, and whether a name in them waits to be published.
	 * @throws \RuntimeException When group scope or a bounded export read is unavailable.
	 */
	private static function support_rows( array $group_ids, int $month, int $year ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			throw new \RuntimeException( 'No active group scope is available for the support-roster export.' );
		}
		$support      = Installer::table( 'support_assignments' );
		$participants = Installer::table( 'participants' );
		$week_rows    = Schedule::period_week_rows( $month, $year, false );
		if ( array() === $week_rows ) {
			return array( array_merge( array( 'Meeting date' ), array_values( Support_Roles::enabled_labels() ) ), array(), false );
		}

		$week_ids        = array_map( static fn( array $week ): string => (string) $week['id'], $week_rows );
		$week_in         = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$group_in        = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$assignment_args = array_merge( array( $support, $participants ), $group_ids, $week_ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Generated placeholder lists only; all values remain prepare arguments.
		$assignment_rows = self::db_rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values and selected week IDs.
			$wpdb->prepare(
				'SELECT sa.meeting_week_id,sa.role,sa.is_draft,p.first_name,p.last_name
				 FROM %i sa
				 INNER JOIN %i p ON p.id = sa.participant_id
				 WHERE sa.group_id IN (' . $group_in . ')
				 AND sa.meeting_week_id IN (' . $week_in . ')
				 ORDER BY BINARY sa.meeting_week_id,sa.role LIMIT 5001',
				...$assignment_args
			),
			self::MAX_ROWS
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$by_week = array();
		$waiting = array();
		foreach ( $assignment_rows as $assignment ) {
			$by_week[ (string) $assignment['meeting_week_id'] ][ (string) $assignment['role'] ] = self::person_name( $assignment );
			if ( ! empty( $assignment['is_draft'] ) ) {
				$waiting[ (string) $assignment['meeting_week_id'] ][ (string) $assignment['role'] ] = true;
			}
		}
		$roles         = Support_Roles::roster_labels(
			array_values( array_unique( array_map( static fn( array $assignment ): string => (string) $assignment['role'], $assignment_rows ) ) )
		);
		$headers       = array_merge( array( 'Meeting date' ), array_values( $roles ) );
		$nominal_dates = array();
		foreach ( $week_rows as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null === $dates ) {
				throw new \RuntimeException( 'A support-roster week could not be resolved safely.' );
			}
			$nominal_dates[ (string) $week['id'] ] = $dates;
		}
		$calendar_states = Support_Digests::operational_week_states( $nominal_dates );
		$rows            = array();
		$draft           = false;
		foreach ( $week_rows as $week ) {
			$calendar = $calendar_states[ (string) $week['id'] ];
			$date     = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $calendar['meeting'], new \DateTimeZone( 'UTC' ) );
			if ( false === $date ) {
				throw new \RuntimeException( 'A support-roster meeting date could not be formatted safely.' );
			}
			$row = array( strtoupper( $date->format( 'F j' ) ) );
			foreach ( array_keys( $roles ) as $role ) {
				$scope = (string) ( Support_Roles::definition( (string) $role )['meetingScope'] ?? 'both' );
				if ( null === Support_Digests::held_scope( $scope, $calendar ) ) {
					$row[] = '-';
					continue;
				}
				$row[] = $by_week[ (string) $week['id'] ][ $role ] ?? '';
				$draft = $draft || isset( $waiting[ (string) $week['id'] ][ $role ] );
			}
			$rows[] = $row;
		}
		return array( $headers, $rows, $draft );
	}

	/**
	 * Build a privacy-minimized service-schedule export, including empty enabled slots.
	 *
	 * The service-schedule capability is congregation-wide. The non-empty active
	 * scope check below proves that authorization was normalized before this
	 * builder runs, while retained assignments from inactive groups remain visible
	 * for an archived historical month just as they do in the management console.
	 *
	 * @param int[] $group_ids Authorized active group IDs.
	 * @param int   $month     Calendar month.
	 * @param int   $year      Calendar year.
	 * @return array{0:list<string>,1:list<list<mixed>>,2:bool} Headers, rows, and whether a name in them waits to be published.
	 * @throws \RuntimeException When group scope, configuration, or a bounded read is unavailable.
	 */
	private static function service_schedule_rows( array $group_ids, int $month, int $year ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			throw new \RuntimeException( 'No active group scope is available for the service-schedule export.' );
		}

		$month_start  = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		$month_end    = $month_start->modify( '+1 month' );
		$weekly_start = $month_start->modify( sprintf( '-%d days', (int) $month_start->format( 'N' ) - 1 ) );
		$last_day     = $month_end->modify( '-1 day' );
		$weekly_end   = $last_day->modify( sprintf( '+%d days', 8 - (int) $last_day->format( 'N' ) ) );

		$assignments  = Installer::table( 'service_schedule_assignments' );
		$groups       = Installer::table( 'groups' );
		$participants = Installer::table( 'participants' );
		$stored_rows  = self::db_rows(
			$wpdb->prepare(
				'SELECT a.id,a.kind,a.slot_key,a.assignment_date,a.group_id,a.participant_id,a.is_draft,a.row_version,
				        g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at,
				        p.group_id AS participant_group_id,p.first_name,p.last_name,p.active AS participant_active,p.is_elder,p.is_ministerial_servant,
				        p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted
				 FROM %i a
				 INNER JOIN %i g ON g.id = a.group_id
				 LEFT JOIN %i p ON p.id = a.participant_id
				 WHERE (
				   (a.kind = %s AND a.assignment_date >= %s AND a.assignment_date < %s)
				   OR (a.kind IN (%s,%s) AND a.assignment_date >= %s AND a.assignment_date < %s)
				 )
				 ORDER BY a.assignment_date,a.kind,a.id LIMIT 201',
				$assignments,
				$groups,
				$participants,
				Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD,
				$month_start->format( 'Y-m-d' ),
				$month_end->format( 'Y-m-d' ),
				Service_Schedule::CART_GROUP,
				Service_Schedule::WEEKDAY_GROUP_LEAD,
				$weekly_start->format( 'Y-m-d' ),
				$weekly_end->format( 'Y-m-d' )
			),
			200
		);

		$by_kind = array();
		$draft   = false;
		foreach ( $stored_rows as $stored_row ) {
			$draft      = $draft || ! empty( $stored_row['is_draft'] );
			$assignment = Service_Schedule::export_projection( $stored_row );
			$by_kind[ $assignment['kind'] ][ $assignment['slotKey'] ] = $assignment;
		}

		$profile     = \CLM\OverseerSuite\Domain\Congregation_Profile::values();
		$definitions = \CLM\OverseerSuite\Domain\Congregation_Profile::service_schedule_kinds();
		$ordered     = array(
			Service_Schedule::CART_GROUP,
			Service_Schedule::WEEKDAY_GROUP_LEAD,
			Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD,
		);
		$headers     = array( 'Schedule', 'Date', 'Assignment', 'Status' );
		$rows        = array();

		foreach ( $ordered as $kind ) {
			$definition = $definitions[ $kind ] ?? null;
			if ( ! is_array( $definition ) || ! isset( $definition['label'], $definition['enabled'] ) ) {
				throw new \RuntimeException( 'The service-schedule export configuration is invalid.' );
			}
			$enabled              = true === $definition['enabled'];
			$assignments_for_kind = $by_kind[ $kind ] ?? array();
			if ( ! $enabled && array() === $assignments_for_kind ) {
				continue;
			}
			$label = (string) $definition['label'] . ( $enabled ? '' : ' (disabled)' );

			if ( in_array( $kind, array( Service_Schedule::CART_GROUP, Service_Schedule::WEEKDAY_GROUP_LEAD ), true ) && $enabled ) {
				for ( $week = $weekly_start; $week < $weekly_end; $week = $week->modify( '+7 days' ) ) {
					$slot_key   = $week->format( 'o-\WW' );
					$assignment = $assignments_for_kind[ $slot_key ] ?? null;
					$date       = $week;
					if ( Service_Schedule::CART_GROUP === $kind ) {
						$cart_index = \CLM\OverseerSuite\Domain\Congregation_Profile::weekday_iso( (string) $profile['serviceCartDay'] );
						$date       = $week->modify( sprintf( '+%d days', $cart_index - 1 ) );
					}
					if ( is_array( $assignment ) ) {
						$date = new \DateTimeImmutable( (string) $assignment['date'], new \DateTimeZone( 'UTC' ) );
					}
					$rows[] = self::service_schedule_export_row( $label, $date, is_array( $assignment ) ? $assignment : null );
				}
				continue;
			}

			if ( Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD === $kind && $enabled && array() === $assignments_for_kind ) {
				$rows[] = self::service_schedule_export_row( $label, $month_start, null );
				continue;
			}
			foreach ( $assignments_for_kind as $assignment ) {
				$date   = new \DateTimeImmutable( (string) $assignment['date'], new \DateTimeZone( 'UTC' ) );
				$rows[] = self::service_schedule_export_row( $label, $date, $assignment );
			}
		}

		return array( $headers, $rows, $draft );
	}

	/**
	 * Shape one service-schedule export row.
	 *
	 * @param string                   $label      Configured schedule label.
	 * @param \DateTimeImmutable       $date       Canonical or saved assignment date.
	 * @param array<string,mixed>|null $assignment Saved assignment, when present.
	 * @return list<string> Export row.
	 */
	private static function service_schedule_export_row( string $label, \DateTimeImmutable $date, ?array $assignment ): array {
		if ( null === $assignment ) {
			return array( $label, $date->format( 'D, M j, Y' ), 'UNASSIGNED', 'Unassigned' );
		}
		$assignee = Service_Schedule::CART_GROUP === $assignment['kind']
			? (string) ( $assignment['groupLabel'] ?? '' )
			: trim(
				(string) ( $assignment['participantName'] ?? 'UNASSIGNED' )
				. ' — '
				. (string) ( $assignment['groupLabel'] ?? '' )
			);
		return array(
			$label,
			$date->format( 'D, M j, Y' ),
			$assignee,
			! empty( $assignment['needsReview'] ) ? 'Review required' : 'Assigned',
		);
	}

	/**
	 * Build field-service export rows.
	 *
	 * @param int $group_id Authorized group ID.
	 * @param int $month    Report month.
	 * @param int $year     Report year.
	 * @return array{0:list<string>,1:list<list<mixed>>} Headers and rows.
	 */
	private static function field_service_rows( int $group_id, int $month, int $year ): array {
		global $wpdb;
		$participants = Installer::table( 'participants' );
		$reports      = Installer::table( 'field_service_reports' );
		$month_start  = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		$month_end    = $month_start->modify( 'last day of this month' );
		$db_rows      = self::db_rows(
			$wpdb->prepare(
				'SELECT p.first_name,p.last_name,r.id,r.group_id,r.ministry,r.bible_studies,r.hours,r.credit_hours,r.pioneer_aux,r.remarks,r.private_payload_encrypted
				 FROM %i p
				 LEFT JOIN %i r ON r.participant_id = p.id AND r.month = %d AND r.year = %d
				 WHERE (r.id IS NOT NULL AND r.group_id = %d)
				    OR (r.id IS NULL AND p.active = 1 AND p.group_id = %d
				        AND (p.join_date IS NULL OR p.join_date <= %s)
				        AND (p.leave_date IS NULL OR p.leave_date >= %s))
			 ORDER BY p.last_name,p.first_name LIMIT 5001',
				$participants,
				$reports,
				$month,
				$year,
				$group_id,
				$group_id,
				$month_end->format( 'Y-m-d' ),
				$month_start->format( 'Y-m-d' )
			),
			self::MAX_ROWS
		);
		$rows         = array();
		foreach ( $db_rows as $row ) {
			$remarks = '';
			if ( ! empty( $row['id'] ) && ! empty( $row['private_payload_encrypted'] ) ) {
				$private = self::decrypt_json( (string) $row['private_payload_encrypted'], 'field_service.private', (string) $row['id'], $group_id );
				$remarks = is_scalar( $private['remarks'] ?? null ) ? (string) $private['remarks'] : '';
			} elseif ( ! empty( $row['id'] ) ) {
				$remarks = (string) ( $row['remarks'] ?? '' );
			}
			$exists = ! empty( $row['id'] );
			$rows[] = array(
				self::person_name( $row ),
				$month,
				$year,
				$exists ? ( 1 === (int) $row['ministry'] ? 'Yes' : 'No' ) : '',
				$exists ? (int) $row['bible_studies'] : '',
				$exists && null !== $row['hours'] ? (float) $row['hours'] : '',
				$exists && (float) ( $row['credit_hours'] ?? 0 ) > 0 ? (float) $row['credit_hours'] : '',
				$exists ? ( 1 === (int) $row['pioneer_aux'] ? 'Yes' : 'No' ) : '',
				$remarks,
			);
		}
		return array( array( 'Publisher', 'Month', 'Year', 'Shared in ministry', 'Bible studies', 'Hours', 'Credit hours', 'Auxiliary pioneer', 'Remarks' ), $rows );
	}

	/**
	 * Build sensitive emergency export rows.
	 *
	 * @param int $group_id Authorized group ID.
	 * @return array{0:list<string>,1:list<list<mixed>>} Headers and rows.
	 */
	private static function emergency_rows( int $group_id ): array {
		global $wpdb;
		$families     = Installer::table( 'emergency_families' );
		$records      = Installer::table( 'emergency_records' );
		$members      = Installer::table( 'emergency_family_members' );
		$participants = Installer::table( 'participants' );
		$db_rows      = self::db_rows(
			$wpdb->prepare(
				'SELECT f.id family_id,f.name family_name,f.notes family_notes,f.private_payload_encrypted family_private,
			 r.id record_id,r.encrypted_payload,r.consent_version,r.consented_at,r.updated_at record_updated_at
			 FROM %i f
			 LEFT JOIN %i r ON r.family_id = f.id AND r.group_id = %d AND r.deleted_at IS NULL
			 WHERE f.group_id = %d ORDER BY f.name,f.id LIMIT 2001',
				$families,
				$records,
				$group_id,
				$group_id
			),
			self::MAX_EMERGENCY_ROWS
		);
		$member_rows  = self::db_rows(
			$wpdb->prepare(
				'SELECT fm.family_id,fm.relationship,fm.is_primary_contact,p.first_name,p.last_name
			 FROM %i fm
			 INNER JOIN %i f ON f.id = fm.family_id AND f.group_id = %d
			 INNER JOIN %i p ON p.id = fm.participant_id AND p.group_id = %d
			 ORDER BY fm.family_id,fm.is_primary_contact DESC,p.last_name,p.first_name LIMIT 5001',
				$members,
				$families,
				$group_id,
				$participants,
				$group_id
			),
			self::MAX_ROWS
		);
		$by_family    = array();
		foreach ( $member_rows as $member ) {
			$description = self::person_name( $member );
			$details     = array();
			if ( (string) ( $member['relationship'] ?? '' ) !== '' ) {
				$details[] = (string) $member['relationship'];
			}
			if ( 1 === (int) $member['is_primary_contact'] ) {
				$details[] = 'primary';
			}
			$by_family[ (string) $member['family_id'] ][] = $description . ( $details ? ' (' . implode( ', ', $details ) . ')' : '' );
		}

		$headers = array(
			'Family',
			'Family members',
			'Family notes',
			'Record on file',
			'Contact name',
			'Contact phone',
			'Contact email',
			'Current address line 1',
			'Current address line 2',
			'Unit',
			'Suburb',
			'City',
			'State / province / region',
			'Postal code',
			'Country',
			'Latitude',
			'Longitude',
			'Emergency contact name',
			'Relationship',
			'Emergency contact phone',
			'Emergency contact email',
			'Emergency address line 1',
			'Emergency address line 2',
			'Emergency unit',
			'Emergency suburb',
			'Emergency city',
			'Emergency province',
			'Emergency postal code',
			'Emergency country',
			'Emergency latitude',
			'Emergency longitude',
			'Additional notes',
			'Consent name',
			'Consent version',
			'Consented at',
			'Record updated at',
		);
		$rows    = array();
		foreach ( $db_rows as $row ) {
			$family_notes = (string) ( $row['family_notes'] ?? '' );
			if ( ! empty( $row['family_private'] ) ) {
				$family_private = self::decrypt_json( (string) $row['family_private'], 'emergency.family', (string) $row['family_id'], $group_id );
				$family_notes   = is_scalar( $family_private['notes'] ?? null ) ? (string) $family_private['notes'] : '';
			}
			$payload = array();
			if ( ! empty( $row['record_id'] ) ) {
				$payload = self::decrypt_json( (string) $row['encrypted_payload'], 'emergency_record', (string) $row['record_id'], $group_id );
			}
			$current   = self::address( $payload, 'currentAddress', 'current_address' );
			$emergency = self::address( $payload, 'emergencyAddress', 'emergency_address' );
			$rows[]    = array(
				$row['family_name'],
				implode( '; ', $by_family[ (string) $row['family_id'] ] ?? array() ),
				$family_notes,
				empty( $row['record_id'] ) ? 'No' : 'Yes',
				self::payload_value( $payload, 'contactName', 'contact_name' ),
				self::payload_value( $payload, 'contactPhone', 'contact_phone' ),
				self::payload_value( $payload, 'contactEmail', 'contact_email' ),
				$current['line1'],
				$current['line2'],
				$current['unit'],
				$current['suburb'],
				$current['city'],
				$current['province'],
				$current['postalCode'],
				$current['country'],
				$current['latitude'],
				$current['longitude'],
				self::payload_value( $payload, 'emergencyContactName', 'emergency_contact_name' ),
				self::payload_value( $payload, 'emergencyContactRelationship', 'emergency_contact_relationship' ),
				self::payload_value( $payload, 'emergencyContactPhone', 'emergency_contact_phone' ),
				self::payload_value( $payload, 'emergencyContactEmail', 'emergency_contact_email' ),
				$emergency['line1'],
				$emergency['line2'],
				$emergency['unit'],
				$emergency['suburb'],
				$emergency['city'],
				$emergency['province'],
				$emergency['postalCode'],
				$emergency['country'],
				$emergency['latitude'],
				$emergency['longitude'],
				self::payload_value( $payload, 'additionalNotes', 'additional_notes' ),
				self::payload_value( $payload, 'consentName', 'consent_name' ),
				(string) ( $row['consent_version'] ?? '' ),
				(string) ( $row['consented_at'] ?? '' ),
				(string) ( $row['record_updated_at'] ?? '' ),
			);
		}
		return array( $headers, $rows );
	}

	/**
	 * Decrypt and decode one private export payload.
	 *
	 * @param string $envelope  Authenticated encryption envelope.
	 * @param string $purpose   Cryptographic context.
	 * @param string $record_id Record identifier.
	 * @param int    $group_id  Owning group ID.
	 * @return array<string,mixed> Decoded object payload.
	 * @throws \RuntimeException When the decrypted payload is not an object.
	 */
	private static function decrypt_json( string $envelope, string $purpose, string $record_id, int $group_id ): array {
		$plain = Crypto::decrypt( $envelope, $purpose, $record_id, $group_id );
		$value = json_decode( $plain, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $value ) || array_is_list( $value ) ) {
			throw new \RuntimeException( 'Decrypted export payload is invalid.' );
		}
		return $value;
	}

	/**
	 * Normalize an address from supported payload key styles.
	 *
	 * @param array<string,mixed> $payload Decrypted record payload.
	 * @param string              $camel   Camel-case address key.
	 * @param string              $snake   Snake-case address key.
	 * @return array<string,mixed> Normalized address fields.
	 */
	private static function address( array $payload, string $camel, string $snake ): array {
		$value = $payload[ $camel ] ?? $payload[ $snake ] ?? array();
		$value = is_array( $value ) && ! array_is_list( $value ) ? $value : array();
		return array(
			'line1'      => self::payload_value( $value, 'line1', 'line_1' ),
			'line2'      => self::payload_value( $value, 'line2', 'line_2' ),
			'unit'       => self::payload_value( $value, 'unit' ),
			'suburb'     => self::payload_value( $value, 'suburb' ),
			'city'       => self::payload_value( $value, 'city' ),
			'province'   => self::payload_value( $value, 'province' ),
			'postalCode' => self::payload_value( $value, 'postalCode', 'postal_code' ),
			'country'    => self::payload_value( $value, 'country' ),
			'latitude'   => self::payload_value( $value, 'latitude' ),
			'longitude'  => self::payload_value( $value, 'longitude' ),
		);
	}

	/**
	 * Return the first scalar payload value for a supported key alias.
	 *
	 * @param array<string,mixed> $payload Decrypted payload.
	 * @param string              ...$keys Ordered key aliases.
	 * @return mixed Scalar value or an empty string.
	 */
	private static function payload_value( array $payload, string ...$keys ): mixed {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $payload ) && ( is_scalar( $payload[ $key ] ) || null === $payload[ $key ] ) ) {
				return $payload[ $key ] ?? '';
			}
		}
		return '';
	}

	/**
	 * Fetch an already prepared bounded export query.
	 *
	 * @param string $sql Prepared SQL query.
	 * @param int    $max Maximum permitted rows.
	 * @return list<array<string,mixed>> Database rows.
	 * @throws \RuntimeException When the query fails or exceeds its bound.
	 */
	private static function db_rows( string $sql, int $max ): array {
		global $wpdb;
		Db::clear_error();
		// Every caller passes the result of wpdb::prepare(); this bounded helper
		// cannot re-prepare an already escaped query without corrupting percent data.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Export query failed.' );
		}
		if ( count( $rows ) > $max ) {
			throw new \RuntimeException( 'Export row limit exceeded.' );
		}
		return $rows;
	}

	/**
	 * Format a participant name from a database row.
	 *
	 * @param array<string,mixed> $row Participant row.
	 * @return string Display name.
	 */
	private static function person_name( array $row ): string {
		return trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
	}

	/**
	 * Render a self-contained printable HTML table.
	 *
	 * @param string              $title    Export title.
	 * @param string              $subtitle Export subtitle.
	 * @param array<string>       $headers  Column labels.
	 * @param array<array<mixed>> $rows     Export rows.
	 * @return string Printable HTML document.
	 */
	private static function printable_html( string $title, string $subtitle, array $headers, array $rows ): string {
		$head = '';
		foreach ( $headers as $header ) {
			$head .= '<th scope="col">' . self::html( $header ) . '</th>';
		}
		$body = '';
		foreach ( $rows as $row ) {
			$body .= '<tr>';
			foreach ( $row as $cell ) {
				$body .= '<td>' . nl2br( self::html( self::cell_text( $cell ) ), false ) . '</td>';
			}
			$body .= '</tr>';
		}
		if ( array() === $rows ) {
			$body = '<tr><td colspan="' . count( $headers ) . '">No records for this period.</td></tr>';
		}
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; style-src &apos;unsafe-inline&apos;; img-src &apos;none&apos;; media-src &apos;none&apos;; object-src &apos;none&apos;; base-uri &apos;none&apos;; form-action &apos;none&apos;">'
			. '<title>' . self::html( $title ) . '</title><style>'
			. 'body{font:12px/1.4 system-ui,-apple-system,sans-serif;color:#111;margin:24px}h1{font-size:22px;margin:0 0 4px}.meta{color:#444;margin:0 0 18px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #777;padding:5px;text-align:left;vertical-align:top}th{background:#eee}tbody tr:nth-child(even){background:#f8f8f8}@page{size:landscape;margin:10mm}@media print{body{margin:0}thead{display:table-header-group}tr{break-inside:avoid}}'
			. '</style></head><body><h1>' . self::html( $title ) . '</h1><p class="meta">' . self::html( $subtitle ) . ' · Generated ' . self::html( gmdate( 'Y-m-d H:i' ) . ' UTC' ) . '</p>'
			. '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></body></html>';
	}

	/**
	 * Render a landscape A4 support roster PDF.
	 *
	 * @param string              $title    Export title.
	 * @param string              $subtitle Export subtitle.
	 * @param array<string>       $headers  Column labels.
	 * @param array<array<mixed>> $rows     Export rows.
	 * @param bool                $private_footer      Whether to retain the private-roster footer label.
	 * @param string|null         $support_contact_note Decrypted contact note for Support Roster PDFs only.
	 * @param bool                $draft               Whether a name in the rows waits to be published.
	 * @return string PDF bytes.
	 */
	private static function support_pdf( string $title, string $subtitle, array $headers, array $rows, bool $private_footer = true, ?string $support_contact_note = null, bool $draft = false ): string {
		return Form_Pdf::render(
			self::support_pdf_html( $title, $subtitle, $headers, $rows, $private_footer, $support_contact_note, $draft ),
			'landscape',
			'DejaVu Sans',
			'Support roster PDF generation failed.'
		);
	}

	/**
	 * Build the self-contained support roster PDF source.
	 *
	 * @param string              $title    Export title.
	 * @param string              $subtitle Export subtitle.
	 * @param array<string>       $headers  Column labels.
	 * @param array<array<mixed>> $rows     Export rows.
	 * @param bool                $private_footer      Whether to retain the private-roster footer label.
	 * @param string|null         $support_contact_note Decrypted contact note for Support Roster PDFs only.
	 * @param bool                $draft               Whether a name in the rows waits to be published.
	 * @return string Escaped HTML.
	 */
	private static function support_pdf_html( string $title, string $subtitle, array $headers, array $rows, bool $private_footer = true, ?string $support_contact_note = null, bool $draft = false ): string {
		$head = '';
		foreach ( $headers as $index => $header ) {
			$class = 0 === $index ? ' class="week"' : '';
			$head .= '<th scope="col"' . $class . '>' . self::html( $header ) . '</th>';
		}

		$body = '';
		foreach ( $rows as $row ) {
			$body .= '<tr>';
			foreach ( $row as $index => $cell ) {
				$value = trim( self::cell_text( $cell ) );
				$class = 0 === $index ? ' class="week"' : ( '' === $value ? ' class="unassigned"' : '' );
				$body .= '<td' . $class . '>' . ( '' === $value ? 'UNASSIGNED' : self::html( $value ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		if ( array() === $rows ) {
			$body = '<tr><td class="empty" colspan="' . count( $headers ) . '">No assignments are available for this period.</td></tr>';
		}

		$clean_subtitle = str_replace( array( "\u{2013}", "\u{2014}" ), '-', $subtitle );
		$generated      = gmdate( 'Y-m-d H:i' ) . ' UTC';
		$footer         = 'Generated ' . $generated . ( $private_footer ? ' - Private congregation roster' : '' );
		$contact        = null === $support_contact_note
			? ''
			: '<div class="contact-note">' . self::html( $support_contact_note ) . '</div>';
		// The page gets the margin then, not the body: the fixed line stands in it above the title, and again on every further page.
		$draft_style = $draft ? '@page{margin:10mm}html{margin:10mm}body{margin:0}.draft{position:fixed;top:-6mm;left:0;right:0;text-align:center;color:#9b1c1c;font-size:10pt;font-weight:bold;line-height:1}' : '';
		$draft_line  = $draft ? '<div class="draft">' . self::html( self::DRAFT_LINE ) . '</div>' : '';
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:0}html{margin:0;padding:0;color:#1f2933}body{box-sizing:border-box;margin:10mm;padding:0;color:#1f2933;font-family:"DejaVu Sans",sans-serif;font-size:10pt}'
			. '.header{text-align:center;margin-bottom:12pt}.header h1{font-size:19pt;line-height:1.15;margin:0 0 4pt;text-transform:uppercase;letter-spacing:.6pt}.meta{font-size:10pt;color:#52606d;margin:0}'
			. 'table{border-collapse:collapse;table-layout:fixed;width:100%}thead{display:table-header-group}tr{page-break-inside:avoid}th,td{border:1pt solid #9aa5b1;padding:6pt 4pt;text-align:center;vertical-align:middle;overflow-wrap:break-word}'
			. 'th{background:#243b53;color:#fff;font-size:9pt;font-weight:bold;line-height:1.15}th.week,td.week{width:12%;text-align:left;font-weight:bold}tbody tr:nth-child(even) td{background:#f4f7fa}'
			. 'td{height:28pt;line-height:1.2}.unassigned{color:#9b1c1c;font-size:9pt;font-style:italic}.empty{height:46pt;color:#52606d;font-style:italic}'
			. '.export-footer{margin-top:8pt;padding-top:5pt;border-top:.5pt solid #cbd2d9;page-break-inside:avoid}'
			. '.contact-note{color:#364152;font-size:8.5pt;line-height:1.25;text-align:center;overflow-wrap:break-word}'
			. '.footer{color:#616e7c;font-size:7.5pt;text-align:right}.contact-note+.footer{margin-top:2pt}'
			. $draft_style
			. '</style></head><body>' . $draft_line . '<div class="header"><h1>' . self::html( $title ) . '</h1><p class="meta">' . self::html( $clean_subtitle ) . '</p></div>'
			. '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>'
			. '<div class="export-footer">' . $contact . '<div class="footer">' . self::html( $footer ) . '</div></div></body></html>';
	}

	/**
	 * Render a spreadsheet-safe CSV document.
	 *
	 * @param array<string>       $headers Column labels.
	 * @param array<array<mixed>> $rows    Export rows.
	 * @return string CSV bytes.
	 * @throws \RuntimeException When the CSV cannot be built safely.
	 */
	private static function csv( array $headers, array $rows ): string {
		// WP_Filesystem cannot expose the bounded in-memory stream required here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$stream = fopen( 'php://memory', 'w+b' );
		if ( ! is_resource( $stream ) ) {
			throw new \RuntimeException( 'CSV stream could not be opened.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $stream, "\xEF\xBB\xBF" );
		self::csv_row( $stream, $headers );
		foreach ( $rows as $row ) {
			self::csv_row( $stream, $row );
		}
		rewind( $stream );
		$bytes = stream_get_contents( $stream );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream );
		if ( ! is_string( $bytes ) || strlen( $bytes ) > self::MAX_EXPORT_BYTES ) {
			throw new \RuntimeException( 'CSV export is too large.' );
		}
		return $bytes;
	}

	/**
	 * Write one spreadsheet-safe CSV row.
	 *
	 * @param resource     $stream In-memory CSV stream.
	 * @param array<mixed> $row    Export cells.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	private static function csv_row( $stream, array $row ): void {
		$clean = array_map( static fn( mixed $cell ): string => self::spreadsheet_text( self::cell_text( $cell ) ), $row );
		if ( fputcsv( $stream, $clean, ',', '"', '' ) === false ) {
			throw new \RuntimeException( 'CSV export could not be written.' );
		}
	}

	/**
	 * Render an inline-string XLSX workbook.
	 *
	 * @param string              $sheet_name Worksheet name.
	 * @param array<string>       $headers    Column labels.
	 * @param array<array<mixed>> $rows       Export rows.
	 * @return string XLSX bytes.
	 * @throws \RuntimeException When archive generation fails.
	 */
	private static function xlsx( string $sheet_name, array $headers, array $rows ): string {
		$all        = array_merge( array( $headers ), $rows );
		$sheet_rows = '';
		foreach ( $all as $row_index => $row ) {
			$cells = '';
			foreach ( $row as $column_index => $cell ) {
				$reference = self::column_name( $column_index + 1 ) . ( $row_index + 1 );
				if ( $row_index > 0 && ( is_int( $cell ) || is_float( $cell ) ) && is_finite( (float) $cell ) ) {
					$cells .= '<c r="' . $reference . '"><v>' . self::xml( (string) $cell ) . '</v></c>';
				} else {
					$text   = self::spreadsheet_text( self::cell_text( $cell ) );
					$style  = 0 === $row_index ? ' s="1"' : '';
					$cells .= '<c r="' . $reference . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . self::xml( $text ) . '</t></is></c>';
				}
			}
			$sheet_rows .= '<row r="' . ( $row_index + 1 ) . '">' . $cells . '</row>';
		}
		$last_column = self::column_name( max( 1, count( $headers ) ) );
		$last_row    = max( 1, count( $all ) );
		$sheet_xml   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:' . $last_column . $last_row . '"/>'
			. '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			. '<sheetFormatPr defaultRowHeight="15"/><cols><col min="1" max="' . count( $headers ) . '" width="20" customWidth="1"/></cols><sheetData>' . $sheet_rows . '</sheetData>'
			. '<autoFilter ref="A1:' . $last_column . $last_row . '"/></worksheet>';
		$files       = array(
			'[Content_Types].xml'        => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
			'_rels/.rels'                => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
			'xl/workbook.xml'            => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . self::xml( self::sheet_name( $sheet_name ) ) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
			'xl/worksheets/sheet1.xml'   => $sheet_xml,
			'xl/styles.xml'              => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
		);
		return self::zip( $files );
	}

	/**
	 * Render a minimal DOCX table document.
	 *
	 * @param string              $title    Document title.
	 * @param string              $subtitle Document subtitle.
	 * @param array<string>       $headers  Column labels.
	 * @param array<array<mixed>> $rows     Export rows.
	 * @return string DOCX bytes.
	 * @throws \RuntimeException When archive generation fails.
	 */
	private static function docx( string $title, string $subtitle, array $headers, array $rows ): string {
		$table_rows = '<w:tr>';
		foreach ( $headers as $header ) {
			$table_rows .= self::docx_cell( $header, true );
		}
		$table_rows .= '</w:tr>';
		foreach ( $rows as $row ) {
			$table_rows .= '<w:tr>';
			foreach ( $row as $cell ) {
				$table_rows .= self::docx_cell( self::cell_text( $cell ), false );
			}
			$table_rows .= '</w:tr>';
		}
		if ( array() === $rows ) {
			$table_rows .= '<w:tr>' . self::docx_cell( 'No records for this period.', false ) . '</w:tr>';
		}
		$document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
			. '<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>' . self::xml( $title ) . '</w:t></w:r></w:p>'
			. '<w:p><w:r><w:t>' . self::xml( $subtitle ) . '</w:t></w:r></w:p>'
			. '<w:tbl><w:tblPr><w:tblBorders><w:top w:val="single" w:sz="4"/><w:left w:val="single" w:sz="4"/><w:bottom w:val="single" w:sz="4"/><w:right w:val="single" w:sz="4"/><w:insideH w:val="single" w:sz="4"/><w:insideV w:val="single" w:sz="4"/></w:tblBorders></w:tblPr>' . $table_rows . '</w:tbl>'
			. '<w:sectPr><w:pgSz w:w="15840" w:h="12240" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720"/></w:sectPr></w:body></w:document>';
		return self::zip(
			array(
				'[Content_Types].xml'          => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
				'_rels/.rels'                  => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
				'word/document.xml'            => $document,
				'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
				'word/styles.xml'              => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:rPr><w:sz w:val="20"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:rPr><w:b/><w:sz w:val="32"/></w:rPr></w:style></w:styles>',
			)
		);
	}

	/**
	 * Render one escaped DOCX table cell.
	 *
	 * @param string $text   Cell text.
	 * @param bool   $header Whether this is a header cell.
	 * @return string WordprocessingML cell.
	 */
	private static function docx_cell( string $text, bool $header ): string {
		$run = $header ? '<w:rPr><w:b/></w:rPr>' : '';
		return '<w:tc><w:tcPr><w:tcMar><w:top w:w="60" w:type="dxa"/><w:left w:w="60" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:right w:w="60" w:type="dxa"/></w:tcMar></w:tcPr><w:p><w:r>' . $run . '<w:t xml:space="preserve">' . self::xml( $text ) . '</w:t></w:r></w:p></w:tc>';
	}

	/**
	 * Build a small standards-compliant ZIP archive entirely in memory.
	 *
	 * @param array<string,string> $files Archive path to content map.
	 * @return string ZIP archive bytes.
	 * @throws \RuntimeException When an entry or archive bound is invalid.
	 */
	private static function zip( array $files ): string {
		$source_bytes = array_sum( array_map( 'strlen', $files ) );
		if ( $source_bytes > self::MAX_ARCHIVE_SOURCE_BYTES ) {
			throw new \RuntimeException( 'Archive source is too large.' );
		}
		$local    = '';
		$central  = '';
		$offset   = 0;
		$now      = getdate();
		$dos_time = ( ( $now['hours'] & 0x1f ) << 11 ) | ( ( $now['minutes'] & 0x3f ) << 5 ) | ( (int) ( $now['seconds'] / 2 ) & 0x1f );
		$dos_date = ( ( ( max( 1980, $now['year'] ) - 1980 ) & 0x7f ) << 9 ) | ( ( $now['mon'] & 0x0f ) << 5 ) | ( $now['mday'] & 0x1f );
		foreach ( $files as $name => $data ) {
			if ( ! preg_match( '~^[A-Za-z0-9_.\[\]/-]{1,180}$~', $name ) || str_contains( $name, '..' ) ) {
				throw new \RuntimeException( 'Invalid archive entry.' );
			}
			$compressed = gzdeflate( $data, 6 );
			if ( ! is_string( $compressed ) ) {
				throw new \RuntimeException( 'Archive compression failed.' );
			}
			$crc          = crc32( $data );
			$local_header = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 8, $dos_time, $dos_date, $crc, strlen( $compressed ), strlen( $data ), strlen( $name ), 0 );
			$local       .= $local_header . $name . $compressed;
			$central     .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, $dos_time, $dos_date, $crc, strlen( $compressed ), strlen( $data ), strlen( $name ), 0, 0, 0, 0, 0, $offset ) . $name;
			$offset      += strlen( $local_header ) + strlen( $name ) + strlen( $compressed );
		}
		$archive = $local . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $files ), count( $files ), strlen( $central ), strlen( $local ), 0 );
		if ( strlen( $archive ) > self::MAX_EXPORT_BYTES ) {
			throw new \RuntimeException( 'Archive export is too large.' );
		}
		return $archive;
	}

	/**
	 * Neutralize spreadsheet formula prefixes in clean Unicode text.
	 *
	 * @param string $value Cell text.
	 * @return string Spreadsheet-safe text.
	 */
	private static function spreadsheet_text( string $value ): string {
		$value = self::xml_text( $value );
		// Inline-string XLSX cells cannot become formulas, but the apostrophe is
		// also applied for defence in depth and for CSV consumers that reparse.
		if ( preg_match( '/^[\x{FEFF}\p{Z}\s]*[=+\-@]/u', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Convert a supported export cell to plain text.
	 *
	 * @param mixed $value Cell value.
	 * @return string Plain text.
	 */
	private static function cell_text( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Escape clean text for an HTML document.
	 *
	 * @param string $value Text value.
	 * @return string Escaped HTML text.
	 */
	private static function html( string $value ): string {
		return htmlspecialchars( self::xml_text( $value ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Escape clean text for an XML document.
	 *
	 * @param string $value Text value.
	 * @return string Escaped XML text.
	 */
	private static function xml( string $value ): string {
		return htmlspecialchars( self::xml_text( $value ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Remove code points forbidden by XML 1.0.
	 *
	 * @param string $value Source text.
	 * @return string XML-compatible text.
	 */
	private static function xml_text( string $value ): string {
		$clean = preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value );
		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Convert a one-based column number to an XLSX column name.
	 *
	 * @param int $number One-based column number.
	 * @return string Column name.
	 */
	private static function column_name( int $number ): string {
		$name = '';
		while ( $number > 0 ) {
			--$number;
			$name   = chr( 65 + ( $number % 26 ) ) . $name;
			$number = intdiv( $number, 26 );
		}
		return $name;
	}

	/**
	 * Sanitize and bound an XLSX worksheet name.
	 *
	 * @param string $value Requested worksheet name.
	 * @return string Safe worksheet name.
	 */
	private static function sheet_name( string $value ): string {
		$value = preg_replace( '~[\\\\/*?:\[\]]~', ' ', $value ) ?? 'Export';
		$value = trim( $value, " '\t\r\n" );
		if ( '' === $value ) {
			$value = 'Export';
		}
		return mb_substr( $value, 0, 31 );
	}

	/** Return whether sensitive exports may use the current transport. */
	private static function secure_transport(): bool {
		return Security_Hardening::request_is_https() || Security_Hardening::insecure_local_development_allowed();
	}

	/** Send private no-store response headers. */
	private static function no_store_headers(): void {
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
	}

	/** Terminate an export request with a generic escaped error. */
	private static function export_error(): never {
		self::no_store_headers();
		wp_die(
			esc_html__( 'The export could not be produced. Confirm that your WordPress login and export access are still current, then retry.', 'clm-overseer-suite' ),
			esc_html__( 'Export unavailable', 'clm-overseer-suite' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}
}
