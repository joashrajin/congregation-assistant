<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The WordPress console's "Auxiliary pioneer applications" panel on the Field
 * Service page (assets/admin-app.js), tied to the shared contract and to the
 * routes and the page flag WordPress really registers.
 */
final class AuxiliaryPioneerAdminUiTest extends TestCase {
	private string $script;
	private string $styles;

	/**
	 * The shared contract.
	 *
	 * @var array<string,mixed>
	 */
	private array $fixture;

	protected function setUp(): void {
		$plugin        = dirname( __DIR__ );
		$this->script  = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles  = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-auxiliary-pioneer-v1.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_the_panel_shows_only_when_wordpress_says_the_account_may_answer(): void {
		$flag = (string) $this->fixture['wordpressPageFlag'];
		self::assertSame( 'canDecideAuxiliaryPioneer', $flag );
		self::assertStringContainsString( "return config.{$flag} === true;", $this->section( 'function canDecideAuxiliaryPioneer', 'function auxiliaryApplicationsPanel' ) );

		$page = $this->section( 'async function renderFieldService', 'function fieldServiceAuxiliaryDefault' );
		self::assertStringContainsString( 'const applicationsPanel = canDecideAuxiliaryPioneer() ? auxiliaryApplicationsPanel() : null;', $page );
		self::assertStringContainsString( 'const applicationsRequest = applicationsPanel ? auxiliaryApplicationsRequest() : null;', $page );
		self::assertStringContainsString( '...(applicationsPanel ? [applicationsPanel] : []),', $page );

		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin.php' );
		self::assertStringContainsString( "'{$flag}'", $admin );
		self::assertStringContainsString( 'Domain\Auxiliary_Pioneer::can_decide_current_user()', $admin );
	}

	public function test_the_panel_calls_the_three_wordpress_routes_of_the_contract(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		$panel  = $this->section( 'function auxiliaryApplicationsRequest', 'function weekDialog' );
		$list   = substr( (string) $this->fixture['wordpressRoutes']['applications']['path'], strlen( '/clm/v1/' ) );
		self::assertSame( 'auxiliary-pioneer/applications', $list );
		self::assertSame( 'GET', $this->fixture['wordpressRoutes']['applications']['method'] );
		self::assertStringContainsString( "api('{$list}')", $panel );
		self::assertStringContainsString( "'/{$list}'", $routes );
		foreach ( array( 'approve', 'decline' ) as $answer ) {
			self::assertSame( "/clm/v1/{$list}/{id}/{$answer}", $this->fixture['wordpressRoutes'][ $answer ]['path'] );
			self::assertSame( 'POST', $this->fixture['wordpressRoutes'][ $answer ]['method'] );
			self::assertStringContainsString( "/{$list}/(?P<id>[A-Za-z0-9_-]{1,64})/{$answer}'", $routes );
		}
		self::assertStringContainsString( "api(`{$list}/\${encodeURIComponent(String(item?.id || ''))}/\${approve ? 'approve' : 'decline'}`, { method: 'POST', body: '{}' })", $panel );
		// An answer is never sent without asking first.
		$answer = $this->section( 'async function answerAuxiliaryApplication', 'function weekDialog' );
		self::assertLessThan( strpos( $answer, 'await api(' ), strpos( $answer, 'openConfirmDialog(' ) );
	}

	public function test_the_panel_uses_the_contract_wording(): void {
		$panel   = $this->section( 'function auxiliaryApplicationsPanel', 'function weekDialog' );
		$wording = $this->fixture['wording'];
		self::assertSame( 3, substr_count( $panel, "node('h2', { text: '{$wording['approverSection']}' })" ) );
		self::assertStringContainsString( "button('{$wording['approve']}', ", $panel );
		self::assertStringContainsString( "button('{$wording['decline']}', ", $panel );
		self::assertStringContainsString( "item?.status === 'approved' ? badge('{$wording['statuses']['approved']}', 'active') : badge('{$wording['statuses']['declined']}', 'inactive')", $panel );
		self::assertStringContainsString( 'No application is waiting for an answer.', $panel );

		// The publisher linked to this account: the sentence, not the two buttons.
		self::assertSame( $wording['ownApplication'], $this->fixture['refusals']['ownApplication']['body']['message'] );
		$own = strpos( $panel, 'if (item?.own === true) {' );
		self::assertNotFalse( $own );
		self::assertLessThan( strpos( $panel, "button('{$wording['approve']}', " ), $own );
		self::assertStringContainsString( "text: '{$wording['ownApplication']}'", $panel );
		self::assertStringContainsString( '.clm-auxiliary-own', $this->styles );

		// Continuous service is ticked when the approved month starts, and the panel says so.
		$pending = strtr(
			(string) $wording['continuousPending'],
			array(
				'{name}'  => '${name}',
				'{month}' => '${month}',
			)
		);
		self::assertStringContainsString( "} else if (data?.continuousPending === true) {\n", $panel );
		self::assertStringContainsString( "notice(`Application approved. {$pending}`);", $panel );
		self::assertLessThan( strpos( $panel, 'data?.continuousSet === true' ), strpos( $panel, 'data?.continuousPending === true' ) );
		self::assertStringNotContainsString( 'will also be ticked on their record.', $panel );
		self::assertStringContainsString( '.clm-auxiliary-applications', $this->styles );
	}

	public function test_an_approved_month_is_ticked_only_for_a_report_not_saved_yet(): void {
		self::assertStringContainsString(
			"return Boolean(row?.pioneerAux) || (!row?.id && row?.auxiliaryApproved === true && row?.pioneerStatus === 'none');",
			$this->section( 'function fieldServiceAuxiliaryDefault', 'function canDecideAuxiliaryPioneer' )
		);
		$page = $this->section( 'async function renderFieldService', 'function fieldServiceAuxiliaryDefault' );
		self::assertStringContainsString( 'checked: auxiliaryDefault,', $page );
		// The tick alone is not an entry: no report is written for it.
		self::assertStringContainsString( 'const shown = { ...normalizeFieldServiceValues(row), pioneerAux: fieldServiceAuxiliaryDefault(row) };', $page );
		self::assertStringContainsString( 'if (fieldServiceValuesMatch(shown, values)) return [];', $page );
		self::assertSame( true, $this->fixture['fieldServiceRow']['auxiliaryApproved'] );
		self::assertNull( $this->fixture['fieldServiceRow']['id'] );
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
