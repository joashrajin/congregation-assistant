<?php
/**
 * Bounded Meeting Workbook text parser.
 *
 * The parser mirrors the existing TypeScript parser's normalized output. EPUB
 * text is extracted by Schedule_Importer with ZipArchive and DOMDocument before
 * this class receives it. This class never persists an uploaded source file.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule;

defined( 'ABSPATH' ) || exit;

/** Parse bounded Meeting Workbook text into normalized schedule records. */
final class Workbook_Parser {
	/**
	 * Request-local stored rating overrides.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $stored_ratings_cache = null;

	private const MONTHS = array(
		'JANUARY',
		'FEBRUARY',
		'MARCH',
		'APRIL',
		'MAY',
		'JUNE',
		'JULY',
		'AUGUST',
		'SEPTEMBER',
		'OCTOBER',
		'NOVEMBER',
		'DECEMBER',
	);

	private const DEFAULT_RATINGS = array(
		'chairman'           => 4,
		'prayer'             => 3,
		'openingComments'    => 3,
		'concludingComments' => 3,
		'chairmanTalk'       => 3,
		'talk'               => 4,
		'gems'               => 3,
		'bibleReading'       => 2,
		'conversation'       => 1,
		'followUp'           => 2,
		'whatWouldYouSay'    => 1,
		'makingDisciples'    => 2,
		'explainingBeliefs'  => 2,
		'discussion'         => 4,
		'cbs'                => 5,
		'localNeeds'         => 4,
		'song'               => 1,
	);

	private const CANONICAL_TITLES = array(
		'gems'               => 'Spiritual Gems',
		'bibleReading'       => 'Bible Reading',
		'conversation'       => 'Starting a Conversation',
		'followUp'           => 'Following Up',
		'whatWouldYouSay'    => 'What Would You Say?',
		'makingDisciples'    => 'Making Disciples',
		'explainingBeliefs'  => 'Explaining Your Beliefs',
		'cbs'                => 'Congregation Bible Study',
		'localNeeds'         => 'Local Needs',
		'openingComments'    => 'Opening Comments',
		'concludingComments' => 'Concluding Comments',
		'chairmanTalk'       => 'Talk by chairman',
	);

	/**
	 * Parse extracted workbook text.
	 *
	 * A week's `startYear` is the year its heading states, such as 2026 for
	 * "DECEMBER 28, 2026–JANUARY 3, 2027", or null when the heading has no year.
	 * A week that repeats a part number, because the next week's heading was not
	 * recognized, is refused with an error that names the week.
	 *
	 * @param string $text Extracted plain text.
	 *
	 * @return list<array{weekDate:string,startYear:int|null,bibleReading:string,parts:list<array<string,mixed>>}> Parsed weeks.
	 * @throws \InvalidArgumentException When the extracted text exceeds parser bounds.
	 * @throws Domain_Error When a week repeats a part number.
	 */
	public static function parse_text( string $text ): array {
		if ( '' === trim( $text ) || strlen( $text ) > 20 * MB_IN_BYTES ) {
			throw new \InvalidArgumentException( 'Workbook text is empty or too large.' );
		}
		$text        = preg_replace( '/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text ) ?? $text;
		$split_lines = preg_split( '/\R/u', $text );
		$lines       = is_array( $split_lines ) ? $split_lines : array();
		$lines       = array_values(
			array_filter(
				array_map( static fn( string $line ): string => trim( preg_replace( '/\s+/u', ' ', $line ) ?? '' ), $lines ),
				static fn( string $line ): bool => '' !== $line
			)
		);
		if ( count( $lines ) > 100000 ) {
			throw new \InvalidArgumentException( 'Workbook contains too many text lines.' );
		}

		$headers = self::find_week_headers( $lines );
		if ( array() === $headers ) {
			return array();
		}
		if ( count( $headers ) > 24 ) {
			throw new \InvalidArgumentException( 'Workbook contains an unexpected number of weeks.' );
		}

		$weeks = array();
		foreach ( $headers as $position => $header ) {
			$start         = $header['index'];
			$end           = isset( $headers[ $position + 1 ] ) ? $headers[ $position + 1 ]['index'] : count( $lines );
			$block         = array_slice( $lines, $start, max( 0, $end - $start ) );
			$repeated_part = null;
			$weeks[]       = self::parse_week( $header['label'], $header['startYear'], $block, $repeated_part );
			if ( null !== $repeated_part ) {
				// The next week's heading was not recognized and its parts ran
				// into this week. Refuse the workbook rather than import two
				// weeks as one, and say which week it was.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is built from allowlisted month names and digits, and the exception is serialized as JSON.
				throw new Domain_Error( sprintf( 'Nothing was imported. The %1$s week repeats part %2$d, so the heading of the week after it was not recognized.', $header['label'], $repeated_part ), 400, 'workbook_week_unrecognized' );
			}
		}
		return $weeks;
	}

	/**
	 * Locate and de-duplicate week headings in extracted workbook text.
	 *
	 * A week that crosses into a new year carries years in its heading, for
	 * example "DECEMBER 28, 2026–JANUARY 3, 2027". The label leaves the years
	 * out, as Schedule_Importer resolves dates from the year entered for the
	 * workbook; the stated start year is returned so the importer can check it.
	 *
	 * @param array<int,string> $lines Normalized workbook lines.
	 *
	 * @return list<array{index:int,label:string,startYear:int|null}> Week heading positions.
	 */
	private static function find_week_headers( array $lines ): array {
		$months      = implode( '|', self::MONTHS );
		$regex       = '/^(' . $months . ')\s*(\d{1,2})(?:,\s*(\d{4}))?[\s\-\x{2013}\x{2014}]+(?:(' . $months . '))?\s*(\d{1,2})(?:,\s*(\d{4}))?$/iu';
		$month_index = array_flip( self::MONTHS );
		$grouped     = array();
		foreach ( $lines as $index => $line ) {
			if ( 1 !== preg_match( $regex, $line, $match ) ) {
				continue;
			}
			$start_month = strtoupper( $match[1] );
			$start_day   = (int) $match[2];
			$start_year  = '' !== $match[3] ? (int) $match[3] : null;
			$end_month   = '' !== $match[4] ? strtoupper( $match[4] ) : '';
			$end_day     = (int) $match[5];
			$end_year    = '' !== ( $match[6] ?? '' ) ? (int) $match[6] : null;
			if ( $start_day < 1 || $start_day > 31 || $end_day < 1 || $end_day > 31 ) {
				continue;
			}
			$wrap = 'DECEMBER' === $start_month && 'JANUARY' === $end_month;
			if ( '' !== $end_month && $end_month !== $start_month ) {
				$start_i = (int) $month_index[ $start_month ];
				$end_i   = (int) $month_index[ $end_month ];
				if ( ! $wrap && ( $end_i < $start_i || $end_i - $start_i > 1 ) ) {
					continue;
				}
			}
			// A range ends in its start year, or in the next one when it runs
			// from December into January. Other year pairs are not week headings.
			if ( null !== $start_year && null !== $end_year && $end_year !== $start_year + ( $wrap ? 1 : 0 ) ) {
				continue;
			}
			if ( null === $start_year && null !== $end_year ) {
				$start_year = $end_year - ( $wrap ? 1 : 0 );
			}
			$label               = '' !== $end_month
				? sprintf( '%s %d–%s %d', $start_month, $start_day, $end_month, $end_day )
				: sprintf( '%s %d-%d', $start_month, $start_day, $end_day );
			$grouped[ $label ][] = array(
				'index'     => (int) $index,
				'label'     => $label,
				'startYear' => $start_year,
			);
		}

		$out = array();
		foreach ( $grouped as $candidates ) {
			usort(
				$candidates,
				static fn( array $a, array $b ): int => self::distance_to_treasures( $lines, $a['index'] ) <=> self::distance_to_treasures( $lines, $b['index'] )
			);
			$chosen = $candidates[0];
			// The contents list and the week itself may differ in whether they
			// state the year; keep a stated year from either.
			foreach ( $candidates as $candidate ) {
				if ( null === $chosen['startYear'] && null !== $candidate['startYear'] ) {
					$chosen['startYear'] = $candidate['startYear'];
				}
			}
			$out[] = $chosen;
		}
		usort( $out, static fn( array $a, array $b ): int => $a['index'] <=> $b['index'] );
		return $out;
	}

	/**
	 * Measure a heading's proximity to the Treasures section marker.
	 *
	 * @param array<int,string> $lines Normalized workbook lines.
	 * @param int               $index Candidate heading index.
	 *
	 * @return int Smallest line distance, or PHP_INT_MAX when absent.
	 */
	private static function distance_to_treasures( array $lines, int $index ): int {
		$best = PHP_INT_MAX;
		$from = max( 0, $index - 80 );
		$to   = min( count( $lines ) - 1, $index + 80 );
		for ( $i = $from; $i <= $to; ++$i ) {
			if ( $i !== $index && self::is_treasures( $lines[ $i ] ) ) {
				$best = min( $best, abs( $i - $index ) );
			}
		}
		return $best;
	}

	/**
	 * Parse a single meeting week block.
	 *
	 * @param string            $label         Week heading label.
	 * @param int|null          $start_year    Year stated in the heading, if any.
	 * @param array<int,string> $block         Normalized week lines.
	 * @param int|null          $repeated_part Set to the first part number the week repeats, if any.
	 *
	 * @return array{weekDate:string,startYear:int|null,bibleReading:string,parts:list<array<string,mixed>>} Parsed week.
	 * @throws \InvalidArgumentException When the week block is invalid.
	 */
	private static function parse_week( string $label, ?int $start_year, array $block, ?int &$repeated_part = null ): array {
		$bible_reading = '';
		foreach ( array_slice( $block, 1, 7 ) as $line ) {
			if ( 1 === preg_match( '/^([0-9]?\s*[A-Z]+(?:\s+[A-Z]+)?)\s*(\d{1,3})[\s\-\x{2013}\x{2014}]+(\d{1,3})$/u', $line ) ) {
				$bible_reading = self::humanize( $line );
				break;
			}
			if (
				strlen( $line ) < 40
				&& 1 === preg_match( '/\A[A-Z0-9\s\-\x{2013}\x{2014}]+\z/u', $line )
				&& 1 === preg_match( '/\d/', $line )
				&& 1 !== preg_match( '/\b(?:' . implode( '|', self::MONTHS ) . ')\b/i', $line )
			) {
				$bible_reading = self::humanize( $line );
				break;
			}
		}

		$apply  = -1;
		$living = -1;
		foreach ( $block as $i => $line ) {
			$compact = preg_replace( '/\s+/u', '', $line ) ?? $line;
			if ( $apply < 0 && 1 === preg_match( '/^APPLYYOURSELF(?:TO.*)?$/i', $compact ) ) {
				$apply = (int) $i;
			}
			if ( $living < 0 && 1 === preg_match( '/^LIVING(?:ASCHRISTIANS)?$/i', $compact ) ) {
				$living = (int) $i;
			}
		}

		$parts       = array(
			self::part( 'treasures', 0, 'Chairman', null, 'chairman' ),
		);
		$song_prayer = '/Song\s*(\d+)\s*and\s*Prayer/i';
		foreach ( $block as $line ) {
			if ( 1 === preg_match( $song_prayer, $line, $match ) ) {
				$parts[] = self::part( 'treasures', 0, 'Song ' . (int) $match[1] . ' and Prayer', null, 'song', false, (int) $match[1] );
				$parts[] = self::part( 'treasures', 0, 'Opening Prayer', null, 'prayer' );
				break;
			}
		}
		$parts[] = self::part( 'treasures', 0, 'Opening Comments', 1, 'openingComments' );

		$section_counts = array(
			'treasures' => 0,
			'ministry'  => 0,
			'living'    => 0,
		);
		$seen_numbers   = array();
		foreach ( $block as $i => $line ) {
			$match       = array();
			$number      = null;
			$raw_title   = '';
			$duration    = null;
			$description = '';
			if ( 1 === preg_match( '/^(\d+)\.\s*(.+?)\s*\((\d+)\s*min\.?\)/iu', $line, $match ) ) {
				$number      = (int) $match[1];
				$raw_title   = trim( $match[2] );
				$duration    = (int) $match[3];
				$description = $line;
			} elseif (
				1 === preg_match( '/^(\d+)\.\s*(.+)$/u', $line, $match )
				&& isset( $block[ $i + 1 ] )
				&& 1 === preg_match( '/^\((\d+)\s*min\.?\)/iu', $block[ $i + 1 ], $duration_match )
			) {
				$number      = (int) $match[1];
				$raw_title   = trim( $match[2] );
				$duration    = (int) $duration_match[1];
				$description = $line . ' ' . $block[ $i + 1 ];
			}
			if ( null === $number || null === $duration ) {
				continue;
			}
			if ( $number < 1 || $number > 12 ) {
				continue;
			}
			if ( isset( $seen_numbers[ $number ] ) && null === $repeated_part ) {
				$repeated_part = $number;
			}
			$seen_numbers[ $number ] = true;

			$section = $living >= 0 && $i >= $living ? 'living' : ( $apply >= 0 && $i >= $apply ? 'ministry' : 'treasures' );
			// The header match already stops before the duration. Preserve
			// punctuation in unique weekly headings; recurring part types are
			// normalized through CANONICAL_TITLES after classification.
			$title = self::humanize( $raw_title );
			$kind  = self::classify( $title, $section, $section_counts[ $section ] );
			// "Making Disciples (2 min.) Talk by chairman." is no student part.
			if ( 'ministry' === $section && 1 === preg_match( '/\)\s*Talk by (?:the )?chairman\b/iu', $description ) ) {
				$kind = array(
					'partType'          => 'chairmanTalk',
					'requiresAssistant' => false,
				);
			}
			++$section_counts[ $section ];
			$requires_assistant = $kind['requiresAssistant'];
			if ( 'explainingBeliefs' === $kind['partType'] ) {
				if ( false !== stripos( $description, 'demonstration' ) ) {
					$requires_assistant = true;
				} elseif ( 1 === preg_match( '/\btalk\b/i', $description ) ) {
					$requires_assistant = false;
				}
			}
			$title = self::CANONICAL_TITLES[ $kind['partType'] ] ?? $title;
			$part  = self::part( $section, $number, $title, $duration, $kind['partType'], $requires_assistant );
			if ( Schedule::is_student_classroom_part( $part ) ) {
				$part['studyPoint'] = self::study_point( $description );
			}
			$parts[] = $part;
		}

		if ( $living >= 0 ) {
			foreach ( array_slice( $block, $living ) as $line ) {
				if ( 1 === preg_match( '/^Song\s*(\d+)$/i', $line, $match ) ) {
					$parts[] = self::part( 'living', 90, 'Song ' . (int) $match[1], null, 'song', false, (int) $match[1] );
					break;
				}
			}
		}
		if ( array_filter( $block, static fn( string $line ): bool => 1 === preg_match( '/concluding\s*comments/i', $line ) ) ) {
			$parts[] = self::part( 'living', 99, 'Concluding Comments', 3, 'concludingComments' );
		}
		$closing_song = null;
		for ( $i = count( $block ) - 1; $i >= 0; --$i ) {
			if ( 1 === preg_match( $song_prayer, $block[ $i ], $match ) ) {
				$closing_song = (int) $match[1];
				break;
			}
		}
		if ( null !== $closing_song ) {
			$parts[] = self::part( 'living', 100, 'Song ' . $closing_song . ' and Prayer', null, 'song', false, $closing_song );
			$parts[] = self::part( 'living', 101, 'Closing Prayer', null, 'prayer' );
		}

		self::ensure_structural_parts( $parts );
		if ( count( $parts ) > 64 ) {
			throw new \InvalidArgumentException( 'A workbook week contains too many meeting parts.' );
		}
		self::normalize_part_order( $parts );
		return array(
			'weekDate'     => $label,
			'startYear'    => $start_year,
			'bibleReading' => $bible_reading,
			'parts'        => array_values( $parts ),
		);
	}

	/**
	 * Sort parsed parts into their canonical schedule order and assign bounded,
	 * sequential part numbers.
	 *
	 * @param array<int,array<string,mixed>> $parts Parsed parts, updated in place.
	 */
	private static function normalize_part_order( array &$parts ): void {
		$section_order = array(
			'treasures' => 0,
			'ministry'  => 1,
			'living'    => 2,
		);
		usort(
			$parts,
			static function ( array $first, array $second ) use ( $section_order ): int {
				$section = ( $section_order[ $first['section'] ] ?? PHP_INT_MAX )
					<=> ( $section_order[ $second['section'] ] ?? PHP_INT_MAX );
				return 0 !== $section
					? $section
					: (int) $first['partNumber'] <=> (int) $second['partNumber'];
			}
		);
		foreach ( $parts as $index => &$part ) {
			$part['partNumber'] = $index + 1;
		}
		unset( $part );
	}

	/**
	 * Add placeholders for required workbook structure that was not extracted.
	 *
	 * @param array<int,array<string,mixed>> $parts Parsed parts, updated in place.
	 */
	private static function ensure_structural_parts( array &$parts ): void {
		$has       = static fn( string $type, ?string $section = null ): bool => (bool) array_filter(
			$parts,
			static fn( array $part ): bool => $type === $part['partType'] && ( null === $section || $section === $part['section'] )
		);
		$fallbacks = array(
			array( ! $has( 'talk', 'treasures' ), self::part( 'treasures', 50, "Treasures from God's Word", 10, 'talk', false, null, true ) ),
			array( ! $has( 'gems' ), self::part( 'treasures', 51, 'Spiritual Gems', 10, 'gems', false, null, true ) ),
			array( ! $has( 'bibleReading' ), self::part( 'treasures', 52, 'Bible Reading', 4, 'bibleReading', false, null, true ) ),
			array( ! $has( 'cbs' ), self::part( 'living', 53, 'Congregation Bible Study', 30, 'cbs', false, null, true ) ),
		);
		foreach ( $fallbacks as [ $needed, $part ] ) {
			if ( $needed ) {
				$parts[] = $part;
			}
		}
	}

	/**
	 * Classify a parsed meeting-part title.
	 *
	 * @param string $title         Normalized part title.
	 * @param string $section       Meeting section identifier.
	 * @param int    $section_index Zero-based part index within the section.
	 *
	 * @return array{partType:string,requiresAssistant:bool} Classification result.
	 */
	private static function classify( string $title, string $section, int $section_index ): array {
		$compact = strtolower( preg_replace( '/\s+/u', '', $title ) ?? $title );
		if ( 'ministry' === $section && in_array( $compact, array( 'whatwouldyousay?', 'whatwouldyousay' ), true ) ) {
			return array(
				'partType'          => 'whatWouldYouSay',
				'requiresAssistant' => false,
			);
		}
		$map = array(
			'spiritualgems'          => array( 'gems', false ),
			'biblereading'           => array( 'bibleReading', false ),
			'startingaconversation'  => array( 'conversation', true ),
			'conversationstopic'     => array( 'conversation', true ),
			'followingup'            => array( 'followUp', true ),
			'makingdisciples'        => array( 'makingDisciples', true ),
			'explainingyourbeliefs'  => array( 'explainingBeliefs', true ),
			'explainingbeliefs'      => array( 'explainingBeliefs', true ),
			'congregationbiblestudy' => array( 'cbs', false ),
			'localneeds'             => array( 'localNeeds', false ),
		);
		foreach ( $map as $needle => [ $type, $assistant ] ) {
			if ( str_contains( $compact, $needle ) ) {
				return array(
					'partType'          => $type,
					'requiresAssistant' => $assistant,
				);
			}
		}
		if ( 'treasures' === $section && 0 === $section_index ) {
			return array(
				'partType'          => 'talk',
				'requiresAssistant' => false,
			);
		}
		return array(
			'partType'          => 'living' === $section ? 'discussion' : 'talk',
			'requiresAssistant' => false,
		);
	}

	/**
	 * Read the study point of a student part, as the workbook prints it.
	 *
	 * The workbook ends the line of a student part with the point the student
	 * works on, in brackets: "(th study 10)" from one brochure, "(lmd lesson 1
	 * point 3)" from another. Only such a reference at the very end counts: a
	 * reference inside the text belongs to the topic, not to the student.
	 *
	 * @param string $description Heading and timing line of the part.
	 *
	 * @return string|null Reference without the brackets, or null when there is none.
	 */
	private static function study_point( string $description ): ?string {
		$reference = '[a-z]{1,12}\s+(?:study|lesson|appendix)\s+(?:\d{1,3}|[a-z])(?:\s+points?\s+\d{1,3}(?:\s*[,\-\x{2013}]\s*\d{1,3})*)?';
		if ( 1 !== preg_match( '/\(\s*(' . $reference . ')\s*\)\s*\.?\s*\z/iu', $description, $match ) ) {
			return null;
		}
		return preg_replace( '/\s+/u', ' ', $match[1] ) ?? $match[1];
	}

	/**
	 * Build a normalized meeting-part record.
	 *
	 * @param string   $section     Meeting section identifier.
	 * @param int      $number      Part ordering number.
	 * @param string   $title       Display title.
	 * @param int|null $duration    Duration in minutes.
	 * @param string   $type        Part type identifier.
	 * @param bool     $assistant   Whether an assistant is required.
	 * @param int|null $song        Song number, when applicable.
	 * @param bool     $placeholder Whether the part is a structural placeholder.
	 *
	 * @return array<string,mixed> Normalized part record.
	 */
	private static function part( string $section, int $number, string $title, ?int $duration, string $type, bool $assistant = false, ?int $song = null, bool $placeholder = false ): array {
		return array(
			'section'           => $section,
			'partNumber'        => $number,
			'title'             => $title,
			'duration'          => $duration,
			'partType'          => $type,
			'requiresAssistant' => $assistant,
			'minRating'         => self::rating( $type ),
			'songNumber'        => $song,
			'isPlaceholder'     => $placeholder,
			'studyPoint'        => null,
		);
	}

	/**
	 * Return the configured minimum rating for a part type.
	 *
	 * @param string $type Part type identifier.
	 *
	 * @return int Rating from one through five.
	 */
	private static function rating( string $type ): int {
		$defaults = self::DEFAULT_RATINGS;
		$stored   = self::stored_ratings();
		if ( isset( $stored[ $type ] ) && is_numeric( $stored[ $type ] ) ) {
			return max( 1, min( 5, (int) $stored[ $type ] ) );
		}
		return $defaults[ $type ] ?? 1;
	}

	/**
	 * Load stored part-type rating overrides when the settings table exists.
	 *
	 * @return array<string,mixed> Decoded setting map.
	 */
	private static function stored_ratings(): array {
		if ( is_array( self::$stored_ratings_cache ) ) {
			return self::$stored_ratings_cache;
		}
		self::$stored_ratings_cache = array();
		global $wpdb;
		$table  = Installer::table( 'settings' );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $exists !== $table ) {
			return self::$stored_ratings_cache;
		}
		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s', $table, 'partTypeMinRatings' )
		);
		if ( ! is_string( $value ) ) {
			return self::$stored_ratings_cache;
		}
		try {
			$decoded                    = json_decode( $value, true, 16, JSON_THROW_ON_ERROR );
			self::$stored_ratings_cache = is_array( $decoded ) ? $decoded : array();
			return self::$stored_ratings_cache;
		} catch ( \Throwable $error ) {
			return self::$stored_ratings_cache;
		}
	}

	/**
	 * Determine whether a line is a Treasures section marker.
	 *
	 * @param string $line Normalized workbook line.
	 *
	 * @return bool Whether the marker matches.
	 */
	private static function is_treasures( string $line ): bool {
		$compact = preg_replace( '/\s+/u', '', $line ) ?? $line;
		return 1 === preg_match( '/^TREASURES(?:FROMGOD.*)?$/i', $compact );
	}

	/**
	 * Restore readable spaces in text collapsed during extraction.
	 *
	 * @param string $text Extracted text fragment.
	 *
	 * @return string Human-readable text.
	 */
	private static function humanize( string $text ): string {
		$text = preg_replace( '/([\p{Ll}])([\p{Lu}])/u', '$1 $2', $text ) ?? $text;
		$text = preg_replace( '/([\p{Lu}]+)([\p{Lu}][\p{Ll}])/u', '$1 $2', $text ) ?? $text;
		$text = preg_replace( '/([\p{L}])(\d)/u', '$1 $2', $text ) ?? $text;
		$text = preg_replace( '/(\d)([\p{L}])/u', '$1 $2', $text ) ?? $text;
		return trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );
	}
}
