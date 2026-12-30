<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Territory_Map_Source;
use PHPUnit\Framework\TestCase;

final class TerritoryMapSourceTest extends TestCase {
	public function test_namespaced_kml_parses_named_polygon_and_polyline_with_bounds(): void {
		$xml = <<<'KML'
<?xml version="1.0" encoding="UTF-8"?>
<kml xmlns="http://www.opengis.net/kml/2.2">
  <Document>
    <Placemark>
      <name>Mapleridge New</name>
      <Polygon><outerBoundaryIs><LinearRing><coordinates>
        10.808363,-29.869350,0 10.888578,-29.869350,0 10.888578,-29.792770,0 10.808363,-29.869350,0
      </coordinates></LinearRing></outerBoundaryIs></Polygon>
    </Placemark>
    <Placemark>
      <name>Highlighted road</name>
      <LineString><coordinates>10.82,-29.84 10.83,-29.83</coordinates></LineString>
    </Placemark>
  </Document>
</kml>
KML;

		$result = $this->invoke('parse_kml', $xml, 'kml');

		self::assertSame('kml', $result['format']);
		self::assertSame(2, $result['featureCount']);
		self::assertSame(6, $result['pointCount']);
		self::assertSame('Mapleridge New', $result['features'][0]['name']);
		self::assertSame('polygon', $result['features'][0]['type']);
		self::assertSame('polyline', $result['features'][1]['type']);
		self::assertSame(
			array('south' => -29.86935, 'west' => 10.808363, 'north' => -29.79277, 'east' => 10.888578),
			$result['bounds']
		);
	}

	public function test_upload_decoder_requires_canonical_bounded_data_urls_and_matching_content(): void {
		$xml = '<kml xmlns="http://www.opengis.net/kml/2.2"><Placemark><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark></kml>';
		$encoded = base64_encode($xml);

		$result = $this->invoke('decode_upload', 'master-map.KML', 'data:application/vnd.google-earth.kml+xml;base64,' . $encoded);

		self::assertSame('master-map.KML', $result['fileName']);
		self::assertSame('kml', $result['format']);
		self::assertSame($xml, $result['bytes']);
		$this->assertDomainRejected('decode_upload', 'master-map.kml', 'data:application/vnd.google-earth.kml+xml;base64,' . $encoded . "\n");
		$this->assertDomainRejected('decode_upload', '../master-map.kml', 'data:application/vnd.google-earth.kml+xml;base64,' . $encoded);
		$this->assertDomainRejected('decode_upload', 'master-map.kml', 'data:application/vnd.google-earth.kml+xml;base64,' . base64_encode("\0" . $xml));
		$this->assertDomainRejected('decode_upload', 'master-map.kmz', 'data:application/zip;base64,' . $encoded);
	}

	public function test_active_xml_and_remote_link_constructs_are_rejected(): void {
		$polygon = '<Placemark><name>Safe feature</name><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>';
		$documents = array(
			'<!DOCTYPE kml [<!ENTITY secret SYSTEM "file:///etc/passwd">]><kml><Placemark><name>&secret;</name><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark></kml>',
			'<!DOCTYPE kml [<!ENTITY marker "PWNED_BY_ENTITY">]><kml><Placemark><name>&marker;</name><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark></kml>',
			'<!DOCTYPE kml [<!ENTITY % remote SYSTEM "https://example.test/payload.dtd">%remote;]><kml>' . $polygon . '</kml>',
			'<kml><NetworkLink><Link><href>https://example.test/map.kml</href></Link></NetworkLink></kml>',
			'<kml><Document><GroundOverlay><Icon><href>//example.test/image.png</href></Icon></GroundOverlay></Document></kml>',
		);

		foreach ($documents as $index => $xml) {
			try {
				$this->invoke('parse_kml', $xml, 'kml');
				self::fail('Unsafe active XML construct ' . $index . ' was accepted with valid geometry.');
			} catch (Domain_Error $error) {
				if ($index < 3) {
					self::assertStringContainsString('forbidden or oversized declaration', $error->getMessage());
				}
			}
		}
	}

	public function test_markup_and_coordinate_text_are_bounded_before_memory_heavy_parsing(): void {
		$reflection = new ReflectionClass(Territory_Map_Source::class);
		$markupLimit = $reflection->getReflectionConstant('MAX_MARKUP_TOKENS');
		$coordinateLimit = $reflection->getReflectionConstant('MAX_COORDINATE_BYTES');
		self::assertNotFalse($markupLimit);
		self::assertNotFalse($coordinateLimit);

		$xml = '<kml><Document>'
			. str_repeat('<Folder/>', $markupLimit->getValue() + 1)
			. '<Placemark><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>'
			. '</Document></kml>';
		try {
			$this->invoke('parse_kml', $xml, 'kml');
			self::fail('Excessive markup reached SimpleXML.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('too much XML markup', $error->getMessage());
		}

		$pointCount = 0;
		$bounds = null;
		try {
			$arguments = array(
				'1,1 2,1 1,2' . str_repeat(' ', $coordinateLimit->getValue()),
				3,
				&$pointCount,
				&$bounds,
			);
			(new ReflectionMethod(Territory_Map_Source::class, 'coordinate_list'))->invokeArgs(null, $arguments);
			self::fail('Oversized coordinate text reached token parsing.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('safe text limit', $error->getMessage());
		}

		$pointCount = 0;
		$bounds = null;
		$arguments = array(str_repeat('0', 129) . ',1 2,1 1,2', 3, &$pointCount, &$bounds);
		try {
			(new ReflectionMethod(Territory_Map_Source::class, 'coordinate_list'))->invokeArgs(null, $arguments);
			self::fail('An oversized coordinate token reached the numeric parser.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('safe length limit', $error->getMessage());
		}
	}

	public function test_kmz_requires_one_safe_kml_entry(): void {
		if (! class_exists(ZipArchive::class)) {
			self::markTestSkipped('ZipArchive is required for KMZ tests.');
		}
		$xml = $this->validKml();

		$valid = $this->zipBytes(array('doc.kml' => $xml, 'files/icon.png' => 'png'));
		self::assertSame($xml, $this->invoke('kml_from_kmz', $valid));

		$this->assertDomainRejected('kml_from_kmz', $this->zipBytes(array('one.kml' => $xml, 'two.kml' => $xml)));
		$this->assertDomainRejected('kml_from_kmz', $this->zipBytes(array('../doc.kml' => $xml)));
	}

	public function test_kmz_rejects_a_high_compression_ratio_with_valid_geometry(): void {
		if (! class_exists(ZipArchive::class)) {
			self::markTestSkipped('ZipArchive is required for KMZ tests.');
		}

		$xml = $this->validKml('<description>' . str_repeat('A', 1_100_000) . '</description>');
		try {
			$this->invoke('kml_from_kmz', $this->zipBytes(array('doc.kml' => $xml)));
			self::fail('A high-ratio KMZ entry with otherwise valid KML geometry was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('expands beyond safe limits', $error->getMessage());
		}
	}

	public function test_kmz_rejects_a_symbolic_link_entry(): void {
		if (! class_exists(ZipArchive::class) || ! defined('ZipArchive::OPSYS_UNIX')) {
			self::markTestSkipped('ZipArchive with Unix external attributes is required for this KMZ test.');
		}

		$bytes = $this->zipBytes(
			array('doc.kml' => $this->validKml(), 'linked-entry' => 'target'),
			static function (ZipArchive $zip): void {
				self::assertTrue($zip->setExternalAttributesName('linked-entry', ZipArchive::OPSYS_UNIX, 0120777 << 16));
			}
		);
		try {
			$this->invoke('kml_from_kmz', $bytes);
			self::fail('A KMZ containing a symbolic-link entry was accepted.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('symbolic links', $error->getMessage());
		}
	}

	public function test_kmz_rejects_an_encrypted_entry(): void {
		if (
			! class_exists(ZipArchive::class)
			|| ! method_exists(ZipArchive::class, 'setEncryptionName')
			|| ! defined('ZipArchive::EM_AES_256')
		) {
			self::markTestSkipped('ZipArchive encryption support is required for this KMZ test.');
		}

		$bytes = $this->zipBytes(
			array('doc.kml' => $this->validKml(), 'secret.bin' => 'encrypted archive member'),
			static function (ZipArchive $zip): void {
				if (! $zip->setEncryptionName('secret.bin', ZipArchive::EM_AES_256, 'test-password')) {
					self::markTestSkipped('This ZipArchive build cannot create an AES-encrypted test entry.');
				}
			}
		);
		try {
			$this->invoke('kml_from_kmz', $bytes);
			self::fail('A KMZ containing an encrypted entry was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('expands beyond safe limits', $error->getMessage());
		}
	}

	public function test_kmz_temporary_file_is_a_private_regular_file(): void {
		$path = $this->invoke('secure_temp_file');
		try {
			self::assertFileExists($path);
			self::assertFalse(is_link($path));
			$mode = fileperms($path);
			self::assertIsInt($mode);
			self::assertSame(0600, $mode & 0777);
		} finally {
			if (file_exists($path) || is_link($path)) {
				unlink($path);
			}
		}
	}

	public function test_route_is_manager_only_session_checked_and_non_persisting(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Territory_Map_Source.php');

		self::assertStringContainsString("'/territories/map-source/parse'", $routes);
		self::assertStringContainsString("'clm_manage_territories'", $routes);
		self::assertStringContainsString('Territory_Map_Source::REST_BODY_MAX_BYTES', $routes);
		self::assertMatchesRegularExpression("#/territories/map-source/parse'.*?Territory_Map_Source::REST_BODY_MAX_BYTES.*?array\(\),\s*false#s", $routes);
		self::assertStringContainsString('Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES )', $source);
		self::assertStringNotContainsString("Security::require_cap( 'clm_manage_territories' )", $source);
		self::assertStringContainsString('Security::require_browser_session()', $source);
		self::assertStringContainsString('$cleanup_failed = file_exists( $temp ) || is_link( $temp )', $source);
		self::assertStringContainsString("'The KMZ temporary file could not be removed safely.'", $source);
		self::assertStringContainsString('getFromIndex( $kml_indexes[0], self::MAX_KML_BYTES + 1,', $source);
		self::assertStringNotContainsString('Installer::table', $source);
		self::assertStringNotContainsString('Db::', $source);
	}

	public function test_browser_limits_match_parser_and_saved_card_contracts(): void {
		$client = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$parser = new ReflectionClass(Territory_Map_Source::class);
		$cards = new ReflectionClass(CLM\OverseerSuite\Domain\Territory_Map_Cards::class);
		$maxFeatures = $parser->getReflectionConstant('MAX_FEATURES');
		$maxReferencePoints = $parser->getReflectionConstant('MAX_POINTS');
		$maxHighlights = $cards->getReflectionConstant('MAX_HIGHLIGHTS');
		$maxHighlightPoints = $cards->getReflectionConstant('MAX_HIGHLIGHT_POINTS');

		self::assertNotFalse($maxFeatures);
		self::assertNotFalse($maxReferencePoints);
		self::assertNotFalse($maxHighlights);
		self::assertNotFalse($maxHighlightPoints);
		self::assertStringContainsString('referenceFeatures: ' . $maxFeatures->getValue(), $client);
		self::assertStringContainsString('referencePoints: ' . $maxReferencePoints->getValue(), $client);
		self::assertStringContainsString('highlights: ' . $maxHighlights->getValue(), $client);
		self::assertStringContainsString('highlightPoints: ' . $maxHighlightPoints->getValue(), $client);
	}

	/**
	 * @param array<string,string>  $entries Entries to write.
	 * @param null|callable(ZipArchive):void $configure Optional archive configuration.
	 */
	private function zipBytes(array $entries, ?callable $configure = null): string {
		$path = tempnam(sys_get_temp_dir(), 'clm-map-source-test-');
		self::assertIsString($path);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		foreach ($entries as $name => $contents) {
			self::assertTrue($zip->addFromString($name, $contents));
		}
		if (null !== $configure) {
			$configure($zip);
		}
		self::assertTrue($zip->close());
		$bytes = file_get_contents($path);
		unlink($path);
		self::assertIsString($bytes);
		return $bytes;
	}

	private function validKml(string $documentContents = ''): string {
		return '<kml><Document>' . $documentContents
			. '<Placemark><Polygon><outerBoundaryIs><LinearRing><coordinates>1,1 2,1 1,2</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>'
			. '</Document></kml>';
	}

	private function assertDomainRejected(string $method, mixed ...$args): void {
		try {
			$this->invoke($method, ...$args);
			self::fail('Unsafe or malformed map source input was accepted.');
		} catch (Domain_Error) {
			self::assertTrue(true);
		}
	}

	private function invoke(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod(Territory_Map_Source::class, $method))->invoke(null, ...$args);
	}
}
