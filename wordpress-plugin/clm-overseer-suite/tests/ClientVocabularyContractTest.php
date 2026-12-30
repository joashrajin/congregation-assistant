<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The phone and the participant web app each keep their own copy of the server's closed
 * vocabularies (assignment types and statuses, territory allocation types, roles) and reject
 * a whole screen when one value is unknown. A value added on the server alone would blank
 * that screen on every installed client, so each copy must name every value the server emits.
 */
final class ClientVocabularyContractTest extends TestCase {
	private string $mobile;
	private string $kotlin;
	private string $web;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->mobile = (string) file_get_contents( $plugin . '/includes/Mobile.php' );
		$this->web    = (string) file_get_contents( $plugin . '/assets/participant-web-core-v1.mjs' );
		$this->kotlin = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt' );
	}

	public function test_assignment_overview_types_and_statuses_match_on_server_web_and_android(): void {
		// The first argument is an expression ('meeting:' . $id); the type is the literal on the next line.
		preg_match_all( "/assignment_overview_item\\(\\s*\\n[^\\n]*,\\n\\s*'([a-z_]+)',/", $this->mobile, $server_types );
		$server_types = array_values( array_unique( $server_types[1] ) );
		self::assertGreaterThanOrEqual( 4, count( $server_types ), 'The assignment overview scan stopped finding item types.' );

		self::assertSame( $this->sorted( $server_types ), $this->sorted( $this->js_set( 'OVERVIEW_TYPES' ) ), 'The web app and the server disagree on assignment types.' );
		self::assertSame( $this->sorted( $server_types ), $this->sorted( $this->kotlin_set( 'OVERVIEW_TYPES' ) ), 'Android and the server disagree on assignment types.' );

		$statuses = array( 'active', 'cancelled', 'needs_review' );
		foreach ( $statuses as $status ) {
			self::assertStringContainsString( "'$status'", $this->mobile, "The server no longer emits the $status status." );
		}
		self::assertSame( $statuses, $this->sorted( $this->js_set( 'OVERVIEW_STATUSES' ) ), 'The web app status list changed; align it with the server.' );
		self::assertSame( $statuses, $this->sorted( $this->kotlin_set( 'OVERVIEW_STATUSES' ) ), 'The Android status list changed; align it with the server.' );
	}

	public function test_android_knows_every_territory_allocation_type_and_purpose_the_server_sends(): void {
		$cards = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Territory_Map_Cards.php' );
		self::assertSame( 1, preg_match( "/in_array\\(\\s*\\\$allocation_type,\\s*array\\(([^)]*)\\)/", $cards, $types ), 'The allocation type check moved; update this contract test.' );
		preg_match_all( "/'([a-z_]+)'/", $types[1], $server_types );
		self::assertSame( $this->sorted( $server_types[1] ), $this->sorted( $this->kotlin_set( 'TERRITORY_ALLOCATION_TYPES' ) ) );

		$cycles = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Territory_Allocation_Cycles.php' );
		self::assertSame( 1, preg_match( '/private const PURPOSES\\s*=\\s*array\\(([^)]*)\\)/', $cycles, $purposes ), 'The allocation purposes moved; update this contract test.' );
		preg_match_all( "/'([a-z_]+)'/", $purposes[1], $server_purposes );
		self::assertSame( $this->sorted( $server_purposes[1] ), $this->sorted( $this->kotlin_set( 'TERRITORY_ALLOCATION_PURPOSES' ) ) );
	}

	/**
	 * The phone leaves out, one by one, a notice of a kind or status it doesn't know and a
	 * part it can't name, so a mismatch hides notices without any error: each copy must
	 * match the server.
	 */
	public function test_android_knows_every_notice_kind_status_and_target_the_server_sends(): void {
		self::assertSame(
			$this->sorted( array_keys( \CLM\OverseerSuite\Domain\Assignment_Notices::KIND_CAPABILITIES ) ),
			$this->sorted( $this->kotlin_named_set( 'NOTICE_KINDS' ) ),
			'Android and the server disagree on notice kinds.'
		);

		$notices = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Assignment_Notices.php' );
		self::assertSame( 1, preg_match( "/'status'\\s*=> null === \\\$row\\['handled_at'\\] \\? '([a-z]+)' : '([a-z]+)'/", $notices, $status ), 'The notice status moved; update this contract test.' );
		self::assertSame( $this->sorted( array( $status[1], $status[2] ) ), $this->sorted( $this->kotlin_named_set( 'NOTICE_STATUSES' ) ) );

		// Android accepts exactly the targets the server does.
		self::assertSame( 1, preg_match( '/val NOTICE_TARGET_PATTERN =\s*Regex\("([^"]+)"\)/', $this->kotlin, $kotlin ), 'The Android target pattern moved; update this contract test.' );
		$android  = '/^(?:' . str_replace( '\\\\', '\\', $kotlin[1] ) . ')$/D';
		$ids      = array( 'a-1', 'A_z9', str_repeat( 'x', 64 ), str_repeat( 'x', 65 ), 'a.b', 'a b', '' );
		$suffixes = array( '', ':midweek', ':weekend', ':speaker', ':chairman', ':watchtower_reader', ':host', ':midweek:x' );
		$accepted = 0;
		foreach ( array( 'meeting', 'support', 'service', 'talk', 'hall' ) as $prefix ) {
			foreach ( $ids as $id ) {
				foreach ( $suffixes as $suffix ) {
					$target = $prefix . ':' . $id . $suffix;
					$server = null !== \CLM\OverseerSuite\Domain\Assignment_Notices::parse_target( $target );
					self::assertSame( $server, 1 === preg_match( $android, $target ), "Android and the server disagree on the target $target." );
					$accepted += $server ? 1 : 0;
				}
			}
		}
		self::assertGreaterThan( 10, $accepted, 'The target samples stopped reaching valid targets.' );
		// A field service meeting's date, the one target that names a day.
		foreach ( $ids as $id ) {
			foreach ( array( '', ':2027-01-16', ':2027-1-16', ':midweek', ':2027-01-16:x' ) as $suffix ) {
				$target = 'fsm:' . $id . $suffix;
				$server = null !== \CLM\OverseerSuite\Domain\Assignment_Notices::parse_target( $target );
				self::assertSame( $server, 1 === preg_match( $android, $target ), "Android and the server disagree on the target $target." );
				self::assertSame( ':2027-01-16' === $suffix && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $id ), $server );
			}
		}
	}

	/**
	 * Away-date and notice refusals that the phone shows in WordPress's own words must be
	 * ones the server still sends; a renamed code would fall back to a vague message.
	 */
	public function test_android_shows_only_self_service_refusals_the_server_sends(): void {
		$client = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		self::assertSame( 1, preg_match( '/val SELF_SERVICE_MESSAGE_CODES = setOf\((.*?)\)/s', $client, $match ), 'The Android self-service codes moved; update this contract test.' );
		preg_match_all( '/"clm_([a-z_]+)"/', $match[1], $codes );
		self::assertGreaterThan( 10, count( $codes[1] ) );
		$server = '';
		foreach ( array( 'Away_Self_Service', 'Assignment_Notices', 'Participants' ) as $class ) {
			$server .= (string) file_get_contents( dirname( __DIR__ ) . "/includes/Domain/$class.php" );
		}
		foreach ( $codes[1] as $code ) {
			self::assertStringContainsString( "'$code'", $server, "Android shows WordPress's message for clm_$code, which the server no longer sends." );
		}
	}

	/**
	 * A 409 the phone doesn't list falls back to "The schedule changed. Reload it before
	 * trying again.", which hides a clash the person has to resolve. An away talk that clashes
	 * with a local duty, and a local duty given to a brother who is away, must use a code the
	 * phone shows in WordPress's words. Only version_conflict means "changed since you opened it".
	 */
	public function test_android_shows_away_talk_clashes_in_wordpress_words(): void {
		$client = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		self::assertSame( 1, preg_match( '/val PUBLIC_TALK_MESSAGE_CODES = setOf\((.*?)\n\)/s', $client, $match ), 'The Android public-talk codes moved; update this contract test.' );
		preg_match_all( '/"clm_([a-z_]+)"/', $match[1], $codes );

		$away = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Away.php' );
		preg_match_all( "/409, '([a-z_]+)'/", $away, $away_codes );
		$clashes = array_values( array_diff( $away_codes[1], array( 'version_conflict' ) ) );
		self::assertNotSame( array(), $clashes, 'The away-talk clash refusal moved; update this contract test.' );

		$talks = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertSame( 1, preg_match( "/giving a public talk away on this date\\.', 409, '([a-z_]+)'/", $talks, $reverse ), 'The away clash on a local duty moved; update this contract test.' );
		$clashes[] = $reverse[1];

		foreach ( $clashes as $code ) {
			self::assertContains( $code, $codes[1], "Android shows \"The schedule changed\" for clm_$code instead of WordPress's message." );
		}
	}

	/**
	 * The phone leaves out an application whose status it doesn't know, and words each reason
	 * a publisher cannot apply, so its copies must name every value the server sends.
	 */
	public function test_android_knows_every_auxiliary_pioneer_status_and_reason_the_server_sends(): void {
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::STATUSES ),
			$this->sorted( $this->kotlin_named_set( 'AUXILIARY_PIONEER_STATUSES' ) ),
			'Android and the server disagree on auxiliary pioneer application statuses.'
		);
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::REASONS ),
			$this->sorted( $this->kotlin_named_set( 'AUXILIARY_PIONEER_REASONS' ) ),
			'Android and the server disagree on why a publisher cannot apply to auxiliary pioneer.'
		);
	}

	/**
	 * Pioneer-hours and auxiliary-pioneer refusals that the phone shows in WordPress's own words
	 * must be ones the server still sends, and every refusal those two features send must be one
	 * the phone shows that way: any other 403 or 409 falls back to "This phone is not allowed to
	 * perform that action." or "The schedule changed.", which says nothing a pioneer can act on.
	 */
	public function test_android_shows_pioneer_refusals_in_wordpress_words(): void {
		$client = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		self::assertSame( 1, preg_match( '/val PIONEER_MESSAGE_CODES = setOf\((.*?)\)/s', $client, $match ), 'The Android pioneer codes moved; update this contract test.' );
		preg_match_all( '/"clm_([a-z_]+)"/', $match[1], $codes );
		$server = '';
		foreach ( array( 'Pioneer_Hours', 'Auxiliary_Pioneer' ) as $class ) {
			$server .= (string) file_get_contents( dirname( __DIR__ ) . "/includes/Domain/$class.php" );
		}
		preg_match_all( "/\d{3}, '((?:pioneer_hours|auxiliary_pioneer)_[a-z_]+)'/", $server, $sent );
		self::assertGreaterThan( 10, count( array_unique( $sent[1] ) ), 'The pioneer refusal scan stopped finding codes.' );
		self::assertSame( $this->sorted( $sent[1] ), $this->sorted( $codes[1] ), 'Android and the server disagree on the pioneer refusals shown in WordPress\'s words.' );
	}

	/**
	 * The web app leaves out an inbox item whose kind or category it does not know, and an
	 * application whose status it does not know, and words each reason a publisher cannot
	 * apply: its copies must name every value the server sends.
	 */
	public function test_web_app_knows_every_inbox_kind_and_auxiliary_pioneer_value_the_server_sends(): void {
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Notifications::KINDS ),
			$this->sorted( $this->js_set( 'INBOX_KINDS' ) ),
			'The web app and the server disagree on inbox kinds.'
		);
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Notifications::CATEGORIES ),
			$this->sorted( $this->js_set( 'INBOX_CATEGORIES' ) ),
			'The web app and the server disagree on inbox categories.'
		);
		$ops = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-web-ops.mjs' );
		self::assertSame( 1, preg_match( "/const AUXILIARY_STATUSES = \\[(.*?)\\];/s", $ops, $statuses ), 'The web auxiliary pioneer statuses moved; update this contract test.' );
		preg_match_all( "/'([a-z_]+)'/", $statuses[1], $status_values );
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::STATUSES ),
			$this->sorted( $status_values[1] ),
			'The web app and the server disagree on auxiliary pioneer application statuses.'
		);
		self::assertSame( 1, preg_match( '/const AUXILIARY_REASONS = \\{(.*?)\\};/s', $ops, $reasons ), 'The web auxiliary pioneer reasons moved; update this contract test.' );
		preg_match_all( '/^\s*([a-z_]+): \'/m', $reasons[1], $reason_values );
		self::assertSame(
			$this->sorted( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::REASONS ),
			$this->sorted( $reason_values[1] ),
			'The web app and the server disagree on why a publisher cannot apply to auxiliary pioneer.'
		);
	}

	/**
	 * The web app keeps its own copy of the assignments credit hours can be for, used when an
	 * answer carries no list and to name a day's assignment: the same kinds in the same order
	 * (the order is the one they are offered in), each with the server's label.
	 */
	public function test_web_app_offers_the_credit_assignments_in_the_server_order(): void {
		$ops = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-web-ops.mjs' );
		self::assertSame( 1, preg_match( "/export const PIONEER_CREDIT_KINDS = \\[(.*?)\\];/s", $ops, $kinds ), 'The web credit kinds moved; update this contract test.' );
		preg_match_all( "/'([a-z_]+)'/", $kinds[1], $kind_values );
		self::assertSame(
			array_keys( \CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS ),
			$kind_values[1],
			'The web app and the server disagree on the credit assignments or their order.'
		);
		self::assertSame( 1, preg_match( '/^  creditKinds: \\{\\n(.*?)^  \\},$/ms', $ops, $labels ), 'The web credit kind labels moved; update this contract test.' );
		preg_match_all( "/^\\s*([a-z_]+): '([^']+)',$/m", $labels[1], $label_values );
		self::assertSame(
			\CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS,
			array_combine( $label_values[1], $label_values[2] ),
			'The web app and the server disagree on the names of the credit assignments.'
		);
	}

	/**
	 * The Android app keeps its own copy of the assignments credit hours can be for, used when
	 * an answer carries no list: the same kinds in the same order (the order is the one they
	 * are offered in), each with the server's label.
	 */
	public function test_android_offers_the_credit_assignments_in_the_server_order(): void {
		self::assertSame( 1, preg_match( '/val PIONEER_CREDIT_KINDS = listOf\(([^)]*)\)/', $this->kotlin, $kinds ), 'The Android credit kinds moved; update this contract test.' );
		preg_match_all( '/"([a-z_]+)"/', $kinds[1], $kind_values );
		self::assertSame(
			array_keys( \CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS ),
			$kind_values[1],
			'Android and the server disagree on the credit assignments or their order.'
		);

		$models = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/PioneerModels.kt' );
		self::assertSame( 1, preg_match( '/const val PIONEER_OTHER_CREDIT_KIND = "([a-z_]+)"/', $models, $other ), 'The Android name of the last credit kind moved; update this contract test.' );
		self::assertSame( 1, preg_match( '/const val PIONEER_UNKNOWN_CREDIT_KIND_LABEL = "([^"]+)"/', $models, $unknown ), 'The Android label of an unknown credit kind moved; update this contract test.' );
		self::assertSame( 1, preg_match( '/val PIONEER_CREDIT_KIND_LABELS: Map<String, String> = mapOf\(\n(.*?)^\)$/ms', $models, $labels ), 'The Android credit kind labels moved; update this contract test.' );
		preg_match_all( '/^\s*(?:"([a-z_]+)"|(PIONEER_OTHER_CREDIT_KIND)) to (?:"([^"]+)"|(PIONEER_UNKNOWN_CREDIT_KIND_LABEL)),$/m', $labels[1], $rows, PREG_SET_ORDER );
		$android = array();
		foreach ( $rows as $row ) {
			$kind             = '' !== $row[1] ? $row[1] : $other[1];
			$android[ $kind ] = isset( $row[4] ) && '' !== $row[4] ? $unknown[1] : $row[3];
		}
		self::assertSame(
			\CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS,
			$android,
			'Android and the server disagree on the names of the credit assignments.'
		);
		// Every label fits what the app accepts in the list WordPress sends; a longer one would be left out.
		self::assertSame( 1, preg_match( '/const val MAX_PIONEER_CREDIT_KIND_LABEL_CODE_POINTS = (\d+)/', $this->kotlin, $limit ), 'The Android credit kind label limit moved; update this contract test.' );
		self::assertSame( 1, preg_match( '/val PIONEER_CREDIT_KIND_PATTERN = Regex\("([^"]+)"\)/', $this->kotlin, $pattern ), 'The Android credit kind pattern moved; update this contract test.' );
		foreach ( \CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS as $kind => $label ) {
			self::assertLessThanOrEqual( (int) $limit[1], mb_strlen( $label ), "Android would leave out the credit assignment $kind." );
			self::assertSame( 1, preg_match( '/^(?:' . $pattern[1] . ')$/D', (string) $kind ), "Android would not read the credit assignment $kind." );
		}
		// A kind the app does not know is shown as the last one, which the server must keep.
		self::assertSame( $unknown[1], \CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS[ $other[1] ] ?? null );
	}

	public function test_android_knows_every_wordpress_role_the_server_can_report(): void {
		$capabilities = (string) file_get_contents( dirname( __DIR__ ) . '/src/Capabilities.php' );
		preg_match_all( "/public const ROLE_[A-Z_]+\\s*=\\s*'(clm_[a-z_]+)';/", $capabilities, $roles );
		self::assertGreaterThanOrEqual( 4, count( $roles[1] ) );
		self::assertSame( $this->sorted( $roles[1] ), $this->sorted( $this->kotlin_named_set( 'KNOWN_WP_ROLES' ) ) );
	}

	/**
	 * @param array<int,string> $values Values to order.
	 * @return array<int,string>
	 */
	private function sorted( array $values ): array {
		$values = array_values( array_unique( $values ) );
		sort( $values );
		return $values;
	}

	/** @return array<int,string> */
	private function js_set( string $name ): array {
		self::assertSame( 1, preg_match( '/const ' . preg_quote( $name, '/' ) . ' = new Set\(\[(.*?)\]\)/s', $this->web, $match ), "The web $name set moved; update this contract test." );
		preg_match_all( '/"([^"]+)"/', $match[1], $values );
		return $values[1];
	}

	/** @return array<int,string> */
	private function kotlin_set( string $name ): array {
		return $this->kotlin_named_set( $name );
	}

	/** @return array<int,string> */
	private function kotlin_named_set( string $name ): array {
		self::assertSame( 1, preg_match( '/val ' . preg_quote( $name, '/' ) . ' = setOf\((.*?)\)/s', $this->kotlin, $match ), "The Android $name set moved; update this contract test." );
		preg_match_all( '/"([^"]+)"/', $match[1], $values );
		return $values[1];
	}
}
