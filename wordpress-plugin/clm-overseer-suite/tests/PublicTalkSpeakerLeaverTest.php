<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use PHPUnit\Framework\TestCase;

/** wpdb double that keeps each prepared query and returns one participant row. */
final class PublicTalkSpeakerLeaverWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var array<string,mixed>|null */
	public ?array $row = null;
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared[] = array(
			'query' => $query,
			'args'  => $args,
		);
		return 'prepared_' . ( count( $this->prepared ) - 1 );
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = null ): ?array {
		unset( $token, $output );
		return $this->row;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = null ): array {
		unset( $token, $output );
		return array();
	}
}

/**
 * The public talk programme treats a brother past his leave date (the inclusive
 * last day, in site time) as gone, even while his Active tick is still on.
 */
final class PublicTalkSpeakerLeaverTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;
	private string $originalTimezone;
	private PublicTalkSpeakerLeaverWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb          = $GLOBALS['wpdb'];
		$this->originalNow           = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone      = (string) $GLOBALS['clm_test_timezone'];
		$GLOBALS['clm_test_now']      = '2030-01-07 09:00:00';
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$this->db                    = new PublicTalkSpeakerLeaverWpdb();
		$GLOBALS['wpdb']             = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']              = $this->originalWpdb;
		$GLOBALS['clm_test_now']      = $this->originalNow;
		$GLOBALS['clm_test_timezone'] = $this->originalTimezone;
	}

	public function test_the_speaker_list_keeps_a_departed_brother_only_while_something_is_left_to_take_away(): void {
		( new ReflectionMethod( Public_Talk_Outlines::class, 'speaker_rows' ) )->invoke( null );

		self::assertCount( 1, $this->db->prepared );
		$query = (string) preg_replace( '/\s+/', ' ', $this->db->prepared[0]['query'] );
		self::assertStringContainsString(
			'AND ( (p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)) OR p.is_approved_public_speaker = 1 OR EXISTS (SELECT 1 FROM %i link WHERE link.participant_id = p.id) )',
			$query
		);
		self::assertSame( array( 'wp_clm_participants', '2030-01-07', 'wp_clm_public_talk_speaker_outlines' ), $this->db->prepared[0]['args'] );
	}

	public function test_a_listed_departed_brother_is_marked_not_current(): void {
		$shape = new ReflectionMethod( Public_Talk_Outlines::class, 'shape_speaker' );
		$row   = array(
			'first_name' => 'Terence',
			'last_name'  => 'Gone',
		) + $this->elder( '2030-01-06' );

		self::assertFalse( $shape->invoke( null, $row, array( 'outline-1' ) )['active'] );
		self::assertTrue( $shape->invoke( null, array( 'leave_date' => '2030-01-07' ) + $row, array() )['active'] );
	}

	public function test_a_save_that_keeps_the_approval_is_not_an_approval(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Outlines.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin source in a test.
		// The WordPress dialog and app 0.43.0 send the approval with every save of outlines.
		self::assertStringContainsString(
			"if ( null !== \$approved && ( 1 === (int) \$row['is_approved_public_speaker'] ) !== \$approved ) {",
			$source
		);
	}

	public function test_the_publisher_form_newly_approves_only_a_current_brother(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$approve   = array( 'isApprovedPublicSpeaker' => true );

		try {
			$validated->invoke( null, $approve, false, $this->elder( '2030-01-06' ) );
			self::fail( 'A brother past his last day was approved from the publisher form.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'public_speaker_approval', $error->error_code() );
		}
		try {
			$validated->invoke( null, $approve, false, array( 'active' => 0 ) + $this->elder( null ) );
			self::fail( 'An inactive brother was approved from the publisher form.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'public_speaker_approval', $error->error_code() );
		}

		// On his last day, or with the leave date cleared in the same save, he can be.
		self::assertSame( 1, $validated->invoke( null, $approve, false, $this->elder( '2030-01-07' ) )['is_approved_public_speaker'] );
		self::assertSame( 1, $validated->invoke( null, $approve + array( 'leaveDate' => null ), false, $this->elder( '2030-01-06' ) )['is_approved_public_speaker'] );
		// An approval he already holds does not stop other edits to his record.
		$held = $validated->invoke( null, array( 'isApprovedPublicSpeaker' => true, 'isElder' => true ), false, array( 'is_approved_public_speaker' => 1 ) + $this->elder( '2030-01-06' ) );
		self::assertSame( 1, $held['is_approved_public_speaker'] );
	}

	public function test_a_departed_brothers_pending_suggestions_leave_the_review_list(): void {
		( new ReflectionMethod( Public_Talk_Outlines::class, 'pending_suggestions' ) )->invoke( null );

		self::assertStringContainsString( 'AND participant.active = 1 AND (participant.leave_date IS NULL OR participant.leave_date >= %s)', $this->db->prepared[0]['query'] );
		self::assertSame( array( 'wp_clm_public_talk_outline_suggestions', 'wp_clm_participants', '2030-01-07' ), $this->db->prepared[0]['args'] );
	}

	public function test_suggestions_use_the_current_publisher_rule_under_the_lock(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Outlines.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin source in a test.
		$submit = substr( $source, (int) strpos( $source, 'public static function submit_own(' ), 2500 );
		$review = substr( $source, (int) strpos( $source, 'public static function review_suggestion(' ), 2500 );

		// Sending one rechecks the locked row; accepting one applies save_speaker's rule.
		self::assertStringContainsString( "1 !== (int) \$row['is_approved_public_speaker'] || ! self::is_current( \$row )", $submit );
		self::assertStringContainsString( 'self::assert_can_link_speaker( self::lock_participant( $participant_id ), $outline_ids );', $review );
	}

	public function test_a_brother_counts_until_the_end_of_his_last_day(): void {
		$current = new ReflectionMethod( Public_Talk_Outlines::class, 'is_current' );

		self::assertTrue( $current->invoke( null, $this->elder( null ) ) );
		self::assertTrue( $current->invoke( null, $this->elder( '2030-01-07' ) ) );
		self::assertFalse( $current->invoke( null, $this->elder( '2030-01-06' ) ) );
		self::assertFalse( $current->invoke( null, array( 'active' => 0 ) + $this->elder( null ) ) );
	}

	public function test_a_brother_past_his_last_day_cannot_be_approved(): void {
		$approve = new ReflectionMethod( Public_Talk_Outlines::class, 'assert_can_approve' );
		$approve->invoke( null, $this->elder( '2030-01-07' ), true );
		// Taking the approval away always works.
		$approve->invoke( null, $this->elder( '2030-01-06' ), false );

		try {
			$approve->invoke( null, $this->elder( '2030-01-06' ), true );
			self::fail( 'A brother past his last day was approved.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'speaker_not_eligible', $error->error_code() );
		}
	}

	public function test_outlines_cannot_be_linked_to_a_brother_past_his_last_day(): void {
		$link = new ReflectionMethod( Public_Talk_Outlines::class, 'assert_can_link_speaker' );
		$link->invoke( null, $this->elder( '2030-01-07' ), array( 'outline-1' ) );
		// Clearing his outlines always works.
		$link->invoke( null, $this->elder( '2030-01-06' ), array() );

		try {
			$link->invoke( null, $this->elder( '2030-01-06' ), array( 'outline-1' ) );
			self::fail( 'Outlines were linked to a brother past his last day.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'participant_inactive', $error->error_code() );
		}
	}

	public function test_a_departed_approved_speaker_loses_outline_self_service(): void {
		$this->db->row = array( 'is_approved_public_speaker' => 1 ) + $this->elder( '2030-01-07' );
		self::assertTrue( Public_Talk_Outlines::is_approved( 'speaker-1' ) );

		$this->db->row = array( 'is_approved_public_speaker' => 1 ) + $this->elder( '2030-01-06' );
		self::assertFalse( Public_Talk_Outlines::is_approved( 'speaker-1' ) );

		$this->db->row = array( 'is_approved_public_speaker' => 0 ) + $this->elder( null );
		self::assertFalse( Public_Talk_Outlines::is_approved( 'speaker-1' ) );

		$this->db->row = null;
		self::assertFalse( Public_Talk_Outlines::is_approved( 'speaker-1' ) );
	}

	/**
	 * An active elder, still ticked Active, with the given leave date.
	 *
	 * @return array<string,mixed>
	 */
	private function elder( ?string $leave_date ): array {
		return array(
			'id'                         => 'speaker-1',
			'group_id'                   => 3,
			'gender'                     => 'M',
			'active'                     => 1,
			'is_elder'                   => 1,
			'is_ministerial_servant'     => 0,
			'is_approved_public_speaker' => 0,
			'leave_date'                 => $leave_date,
		);
	}
}
