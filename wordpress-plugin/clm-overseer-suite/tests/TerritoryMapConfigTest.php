<?php

declare(strict_types=1);

use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use CLM\OverseerSuite\Domain\Territory_Road_Lookup;
use CLM\OverseerSuite\Territory_Card_Export;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class TerritoryMapConfigTest extends TestCase {
	protected function setUp(): void {
		unset(
			$GLOBALS['clm_test_filters']['clm_overseer_territory_tile_url'],
			$GLOBALS['clm_test_filters']['clm_overseer_territory_overpass_url'],
			$GLOBALS['clm_test_filters']['clm_overseer_territory_default_latitude'],
			$GLOBALS['clm_test_filters']['clm_overseer_territory_default_longitude'],
			$GLOBALS['clm_test_filters']['clm_overseer_territory_default_zoom']
		);
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	public function test_a_congregation_without_a_saved_view_opens_on_the_whole_world(): void {
		$config = $this->config();

		self::assertSame(array('center' => array('lat' => 0.0, 'lng' => 0.0), 'zoom' => 2), $config['defaultView']);
		self::assertFalse($config['defaultViewFiltered']);

		// The plugin ships to every congregation, so no one place may be built in.
		$admin = (string) file_get_contents(dirname(__DIR__) . '/includes/Admin.php');
		self::assertDoesNotMatchRegularExpression('/\'(?:lat|lng|center_lat|center_lng)\'\s*=>\s*-?\d+\.\d{2,}/', $admin);
	}

	public function test_the_saved_congregation_view_is_the_default_and_reaches_the_filters(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'territoryMapDefaultView' => array('lat' => 51.5072, 'lng' => -0.1276, 'zoom' => 12),
		);
		$unfiltered = $this->config();
		self::assertSame(array('center' => array('lat' => 51.5072, 'lng' => -0.1276), 'zoom' => 12), $unfiltered['defaultView']);
		self::assertFalse($unfiltered['defaultViewFiltered']);

		$received = array();
		add_filter('clm_overseer_territory_default_latitude', static function (float $latitude) use (&$received): float {
			$received['lat'] = $latitude;
			return $latitude;
		});
		add_filter('clm_overseer_territory_default_longitude', static function (float $longitude) use (&$received): float {
			$received['lng'] = $longitude;
			return $longitude;
		});
		add_filter('clm_overseer_territory_default_zoom', static function (int $zoom) use (&$received): int {
			$received['zoom'] = $zoom;
			return $zoom;
		});

		$config = $this->config();

		self::assertSame(array('center' => array('lat' => 51.5072, 'lng' => -0.1276), 'zoom' => 12), $config['defaultView']);
		self::assertSame(array('lat' => 51.5072, 'lng' => -0.1276, 'zoom' => 12), $received);
		self::assertTrue($config['defaultViewFiltered'], 'Any registered filter can change the view, so the settings page must say so.');
	}

	public function test_a_filter_pinning_the_current_value_still_counts_as_filtered(): void {
		// With nothing saved the view is the world at zoom 2, so a filter that
		// pins zoom 2 returns the same value. Saving zoom 13 would then appear to
		// work until the next page load, when the filter forces 2 again.
		add_filter('clm_overseer_territory_default_zoom', static fn(): int => 2);

		$config = $this->config();

		self::assertSame(array('center' => array('lat' => 0.0, 'lng' => 0.0), 'zoom' => 2), $config['defaultView']);
		self::assertTrue($config['defaultViewFiltered']);
	}

	public function test_an_out_of_range_filter_falls_back_to_the_saved_view(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'territoryMapDefaultView' => array('lat' => -33.9249, 'lng' => 18.4241, 'zoom' => 14),
		);
		add_filter('clm_overseer_territory_default_latitude', static fn(): float => 91.0);
		add_filter('clm_overseer_territory_default_longitude', static fn(): string => 'east');
		add_filter('clm_overseer_territory_default_zoom', static fn(): int => 25);

		$config = $this->config();

		self::assertSame(array('center' => array('lat' => -33.9249, 'lng' => 18.4241), 'zoom' => 14), $config['defaultView']);
		self::assertTrue($config['defaultViewFiltered']);
	}

	public function test_an_unreadable_profile_still_opens_the_world_view(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'territoryMapDefaultView' => array('lat' => 120, 'lng' => 0, 'zoom' => 12),
		);

		$config = $this->config();

		self::assertSame(array('center' => array('lat' => 0.0, 'lng' => 0.0), 'zoom' => 2), $config['defaultView']);
	}

	public function test_map_editor_bootstrap_uses_https_tiles_same_origin_road_lookup_and_visible_attribution(): void {
		$config = $this->config();

		self::assertSame('https://tile.openstreetmap.org/{z}/{x}/{y}.png', $config['tileUrl']);
		self::assertTrue($config['roadLookupEnabled']);
		self::assertSame(Territory_Map_Cards::RENDERER_REVISION, $config['rendererRevision']);
		self::assertSame(Territory_Card_Export::MAX_CARDS, $config['exportCardLimit']);
		self::assertArrayNotHasKey('overpassUrl', $config);
		self::assertSame('https://overpass-api.de/api/interpreter', Territory_Road_Lookup::configured_url());
		self::assertSame('© OpenStreetMap contributors', $config['attributionText']);
		self::assertStringContainsString('ODbL', $config['printAttribution']);
		self::assertStringContainsString('openstreetmap.org/copyright', $config['printAttribution']);
		self::assertSame('https://www.openstreetmap.org/fixthemap', $config['reportIssueUrl']);
	}

	public function test_invalid_provider_overrides_fail_closed_without_exposing_credentials_or_javascript_urls(): void {
		add_filter('clm_overseer_territory_tile_url', static fn(): string => 'javascript:alert(1)');
		add_filter('clm_overseer_territory_overpass_url', static fn(): string => 'https://user:secret@attacker.example/roads');

		$config = $this->config();

		self::assertSame('', $config['tileUrl']);
		self::assertFalse($config['roadLookupEnabled']);
		self::assertArrayNotHasKey('overpassUrl', $config);
	}

	#[RunInSeparateProcess]
	public function test_non_string_provider_constants_fail_closed_instead_of_using_public_defaults(): void {
		define('CLM_TERRITORY_TILE_URL', false);
		define('CLM_TERRITORY_OVERPASS_URL', false);
		add_filter('clm_overseer_territory_tile_url', static fn(string $url): string => $url);
		add_filter('clm_overseer_territory_overpass_url', static fn(string $url): string => $url);

		$config = $this->config();

		self::assertSame('', $config['tileUrl']);
		self::assertFalse($config['roadLookupEnabled']);
	}

	public function test_tile_override_rejects_an_unrecognized_placeholder(): void {
		add_filter('clm_overseer_territory_tile_url', static fn(): string => 'https://maps.example.test/{z}/{x}/{y}/{s}.png');

		self::assertSame('', $this->config()['tileUrl']);
	}

	public function test_provider_and_default_view_can_be_safely_reconfigured(): void {
		add_filter('clm_overseer_territory_tile_url', static fn(): string => 'https://maps.example.test/tiles/{z}/{x}/{y}.png?key=public-browser-key');
		add_filter('clm_overseer_territory_overpass_url', static fn(): string => 'https://roads.example.test/interpreter');
		add_filter('clm_overseer_territory_default_latitude', static fn(): float => -29.8);
		add_filter('clm_overseer_territory_default_longitude', static fn(): float => 10.9);
		add_filter('clm_overseer_territory_default_zoom', static fn(): int => 15);

		$config = $this->config();

		self::assertSame('https://maps.example.test/tiles/{z}/{x}/{y}.png?key=public-browser-key', $config['tileUrl']);
		self::assertTrue($config['roadLookupEnabled']);
		self::assertSame('https://roads.example.test/interpreter', Territory_Road_Lookup::configured_url());
		self::assertArrayNotHasKey('overpassUrl', $config);
		self::assertSame(array('center' => array('lat' => -29.8, 'lng' => 10.9), 'zoom' => 15), $config['defaultView']);
		self::assertTrue($config['defaultViewFiltered'], 'The settings page must be told that a filter overrides its starting view.');
	}

	/** @return array<string,mixed> */
	private function config(): array {
		$method = new ReflectionMethod(Admin::class, 'territory_map_config');
		return $method->invoke(null);
	}
}
