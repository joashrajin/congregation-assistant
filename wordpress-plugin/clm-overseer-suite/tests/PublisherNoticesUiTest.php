<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PublisherNoticesUiTest extends TestCase {
	private string $script;
	private string $styles;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->script = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );
	}

	public function test_each_notice_shows_the_parts_weekday_beside_its_name_and_when_it_was_sent(): void {
		$view = $this->section( 'function renderPublisherNotices', 'function mobileAdminScopeSummary' );
		self::assertStringContainsString( 'assignmentNoticeDateLabel(item.date)', $view );
		self::assertStringContainsString( "class: 'clm-notice-assignment-date'", $view );
		self::assertStringContainsString( "class: 'clm-notice-part-line'", $view );
		self::assertStringContainsString( 'noticeSentLabel(item.sentAt)', $view );
		self::assertStringNotContainsString( 'participantDateLabel(item.date)', $view );

		$date = $this->section( 'function assignmentNoticeDateLabel', 'function noticeSentLabel' );
		self::assertStringContainsString( "weekday: 'long'", $date );
		self::assertStringContainsString( "month: 'long'", $date );
		self::assertStringContainsString( "timeZone: 'UTC'", $date );

		$sent = $this->section( 'function noticeSentLabel', 'function participantDateLabel' );
		self::assertStringContainsString( 'return `Sent ${parsed.toLocaleString', $sent );

		self::assertStringContainsString( '.clm-notice-assignment-date', $this->styles );
		self::assertStringContainsString( '.clm-notice-part-line', $this->styles );
	}

	private function section( string $start, string $end ): string {
		$from = strpos( $this->script, $start );
		$to   = strpos( $this->script, $end );
		self::assertNotFalse( $from, $start );
		self::assertNotFalse( $to, $end );
		self::assertLessThan( $to, $from );
		return substr( $this->script, $from, $to - $from );
	}
}
