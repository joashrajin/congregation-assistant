<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Polygon_Geometry;
use PHPUnit\Framework\TestCase;

final class PolygonGeometryTest extends TestCase {
	public function test_accepts_simple_open_and_closed_polygons(): void {
		$triangle = array(
			array('lat' => -26.1, 'lng' => 28.1),
			array('lat' => -26.1, 'lng' => 28.2),
			array('lat' => -26.2, 'lng' => 28.2),
		);
		$closed = array_merge($triangle, array($triangle[0]));

		Polygon_Geometry::assert_simple_polygon($triangle, 'coordinates');
		Polygon_Geometry::assert_simple_polygon($closed, 'coordinates');

		$this->addToAssertionCount(2);
	}

	public function test_rejects_fewer_than_three_unique_points_after_ring_closure(): void {
		$points = array(
			array('lat' => -26.1, 'lng' => 28.1),
			array('lat' => -26.2, 'lng' => 28.2),
			array('lat' => -26.1, 'lng' => 28.1),
		);

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('boundary requires at least 3 unique points.');
		Polygon_Geometry::assert_simple_polygon($points, 'boundary');
	}

	public function test_rejects_duplicate_vertices_including_negative_zero(): void {
		$repeated = array(
			array('lat' => 0.0, 'lng' => 0.0),
			array('lat' => 0.0, 'lng' => 2.0),
			array('lat' => 1.0, 'lng' => 1.0),
			array('lat' => -0.0, 'lng' => 2.0),
			array('lat' => 2.0, 'lng' => 0.0),
		);

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('coordinates must not repeat polygon vertices.');
		Polygon_Geometry::assert_simple_polygon($repeated, 'coordinates');
	}

	public function test_rejects_zero_area_collinear_polygons(): void {
		$collinear = array(
			array('lat' => 0.0, 'lng' => 0.0),
			array('lat' => 1.0, 'lng' => 1.0),
			array('lat' => 2.0, 'lng' => 2.0),
		);

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('coordinates must enclose a non-zero area.');
		Polygon_Geometry::assert_simple_polygon($collinear, 'coordinates');
	}

	public function test_rejects_self_intersecting_edges(): void {
		$bowtie = array(
			array('lat' => 0.0, 'lng' => 0.0),
			array('lat' => 1.0, 'lng' => 1.0),
			array('lat' => 0.0, 'lng' => 1.0),
			array('lat' => 1.0, 'lng' => 0.0),
		);

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('coordinates must not self-intersect.');
		Polygon_Geometry::assert_simple_polygon($bowtie, 'coordinates');
	}

	public function test_rejects_collinear_vertex_touching_non_adjacent_edge(): void {
		// Vertex (1.0, 0.0) lies directly on the non-adjacent edge from (0.0, 0.0) to (2.0, 0.0).
		$touching = array(
			array('lat' => 0.0, 'lng' => 0.0),
			array('lat' => 2.0, 'lng' => 0.0),
			array('lat' => 2.0, 'lng' => 2.0),
			array('lat' => 1.0, 'lng' => 0.0),
			array('lat' => 0.0, 'lng' => 2.0),
		);

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('coordinates must not self-intersect.');
		Polygon_Geometry::assert_simple_polygon($touching, 'coordinates');
	}

	public function test_points_equal_compares_latitude_and_longitude(): void {
		self::assertTrue(
			Polygon_Geometry::points_equal(
				array('lat' => -26.1, 'lng' => 28.1),
				array('lat' => -26.1, 'lng' => 28.1)
			)
		);
		self::assertTrue(
			Polygon_Geometry::points_equal(
				array('lat' => -0.0, 'lng' => 0.0),
				array('lat' => 0.0, 'lng' => -0.0)
			)
		);
		self::assertFalse(
			Polygon_Geometry::points_equal(
				array('lat' => -26.1, 'lng' => 28.1),
				array('lat' => -26.2, 'lng' => 28.1)
			)
		);
		self::assertFalse(
			Polygon_Geometry::points_equal(
				array('lat' => -26.1, 'lng' => 28.1),
				array('lat' => -26.1, 'lng' => 28.2)
			)
		);
	}
}
