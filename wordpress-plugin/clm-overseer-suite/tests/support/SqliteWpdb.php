<?php
/**
 * A wpdb that runs the plugin's own SQL on an in-memory SQLite database made
 * from the plugin's own table definitions, for tests in which the queries
 * matter: joins, unique keys and ranges are the database's, not a double's.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Installer;

/**
 * What SQLite has no word for is taken out: row locks (one connection needs
 * none), BINARY (its text compares byte by byte), the order STRAIGHT_JOIN asks for
 * and the order of a bounded delete. Its word for <=> is IS, and for ON DUPLICATE
 * KEY UPDATE it is ON CONFLICT DO UPDATE. It changes one table
 * at a time, so an update or a delete with a join changes the rows that the same
 * join finds. FIND_IN_SET and UTC_TIMESTAMP are functions of this class.
 *
 * Two things SQLite would forgive are not: a date that does not exist, such as
 * '2030-02-31', with which MySQL finds no row at all, and an empty value, which the
 * real get_var() and get_col() answer as null.
 */
final class SqliteWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $options    = 'wp_options';
	public string $last_error = '';
	public int $insert_id     = 0;
	public int $rows_affected = 0;
	/** @var list<string> Every statement, in order. */
	public array $statements = array();
	/** A table whose writes fail, by its ending. */
	public string $failWritesTo = '';
	/** The connection drops once, at the first statement this pattern finds. */
	public string $dropConnectionAt = '';
	/** How often wpdb tries to connect again; with 0 it ends the request instead. */
	public int $reconnect_retries = 5;
	/** A database drop-in of its own, which connects again whatever reconnect_retries says. */
	public bool $always_reconnects = false;
	/** The connection, where a test needs to see it replaced. */
	public ?object $dbh = null;
	/** What last_error says of a refused write. */
	public string $writeError = 'write refused';
	/** @var array<string,true> Names of the advisory locks held. */
	public array $locks = array();
	/** Called with every write before it runs: what somebody else does meanwhile. */
	public ?Closure $before_query = null;
	/** What SHOW TABLE STATUS says of every table. */
	public string $engine = 'InnoDB';
	/** Whether the plugin asked wpdb to keep its errors out of the log. */
	public bool $suppressed = false;
	private bool $dropped   = false;
	private bool $gone      = false;

	private SQLite3 $db;

	public function __construct() {
		$this->db = new SQLite3( ':memory:' );
		$this->db->enableExceptions( true );
		$this->db->createFunction( 'FIND_IN_SET', static fn ( ?string $value, ?string $list ): int => (int) array_search( (string) $value, array( '', ...explode( ',', (string) $list ) ), true ) );
		$this->db->createFunction( 'UTC_TIMESTAMP', static fn (): string => gmdate( 'Y-m-d H:i:s' ) );
		$before          = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = $this;
		try {
			$statements = ( new ReflectionMethod( Installer::class, 'schema_statements' ) )->invoke( null );
		} finally {
			$GLOBALS['wpdb'] = $before;
		}
		foreach ( $statements as $statement ) {
			$this->createTable( $statement );
		}
		$this->db->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT, user_email TEXT)' );
		$this->db->exec( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	}

	public function get_charset_collate(): string {
		return '';
	}

	public function esc_like( string $value ): string {
		return addcslashes( $value, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		return (string) preg_replace_callback(
			'/%[idsf]/',
			static function ( array $token ) use ( &$args ): string {
				if ( array() === $args ) {
					throw new LogicException( 'A placeholder has no value.' );
				}
				$value = array_shift( $args );
				return match ( $token[0] ) {
					'%i'    => (string) $value,
					'%d'    => (string) (int) $value,
					default => "'" . SQLite3::escapeString( (string) $value ) . "'",
				};
			},
			$query
		);
	}

	/** The server takes back the open transaction, and wpdb connects again and repeats only this statement. */
	private function maybe_drop_connection( string $sql ): void {
		if ( '' !== $this->dropConnectionAt && 1 === preg_match( $this->dropConnectionAt, $sql ) ) {
			$this->dropConnectionAt = '';
			$this->dropped          = true;
			$this->gone             = true;
			$this->db->exec( 'ROLLBACK' );
		}
		if ( ! $this->gone ) {
			return;
		}
		if ( 0 === $this->reconnect_retries && ! $this->always_reconnects ) {
			$this->dropped = false;
			// As wpdb::check_connection(): dead_db() and wp_die(), which ends the process.
			apply_filters( 'wp_die_handler', static fn (): never => exit( 1 ) )( 'Error establishing a database connection', 'Database Error', array() );
		}
		$this->gone = false;
		$this->dbh  = null === $this->dbh ? null : new stdClass();
	}

	public function query( string $sql ): int|bool {
		$sql = $this->translate( $sql );
		if ( null !== $this->before_query ) {
			( $this->before_query )( $sql );
		}
		$this->maybe_drop_connection( $sql );
		if ( $this->dropped && 1 === preg_match( '/^\s*(?:COMMIT|ROLLBACK)\b/i', $sql ) ) {
			$this->dropped = false;
			return 0;
		}
		if ( 1 === preg_match( '/^\s*(?:UPDATE|DELETE\s+FROM|INSERT\s+INTO)\s+(\S+)/i', $sql, $match ) && '' !== $this->failWritesTo && str_ends_with( $match[1], $this->failWritesTo ) ) {
			$this->last_error = $this->writeError;
			return false;
		}
		try {
			$this->db->exec( $sql );
			$this->rows_affected = $this->db->changes();
			$this->insert_id     = (int) $this->db->lastInsertRowID();
			return $this->rows_affected;
		} catch ( Exception $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function suppress_errors( bool $suppress = true ): bool {
		$before           = $this->suppressed;
		$this->suppressed = $suppress;
		return $before;
	}

	/** @return list<array<string,string|null>> */
	public function get_results( string $sql, string $output = 'OBJECT' ): array {
		unset( $output );
		if ( 1 === preg_match( "/^SHOW TABLE STATUS LIKE '(.+)'$/", $sql, $match ) ) {
			return array( array( 'Name' => str_replace( '\\', '', $match[1] ), 'Engine' => $this->engine ) );
		}
		$this->maybe_drop_connection( $sql );
		try {
			$result = $this->db->query( $this->translate( $sql ) );
			$rows   = array();
			while ( false !== ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) ) {
				$rows[] = array_map( static fn ( mixed $value ): ?string => null === $value ? null : (string) $value, $row );
			}
			return $rows;
		} catch ( Exception $error ) {
			$this->last_error = $error->getMessage();
			return array();
		}
	}

	/** @return array<string,string|null>|null */
	public function get_row( string $sql, string $output = 'OBJECT' ): ?array {
		return $this->get_results( $sql, $output )[0] ?? null;
	}

	/** @return list<string|null> */
	public function get_col( string $sql ): array {
		return array_map( static fn ( array $row ): ?string => self::single( $row ), $this->get_results( $sql ) );
	}

	/** Forget the last result, which this one never keeps. */
	public function flush(): void {
		$this->last_error = '';
	}

	public function get_var( string $sql ): ?string {
		if ( 1 === preg_match( "/\b(GET|RELEASE)_LOCK\('([^']+)'/", $sql, $match ) ) {
			if ( 'GET' === $match[1] ) {
				$this->locks[ $match[2] ] = true;
			} else {
				unset( $this->locks[ $match[2] ] );
			}
			return '1';
		}
		if ( 'SELECT DATABASE()' === $sql ) {
			return 'clm_test';
		}
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $sql, $match ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . str_replace( '\\', '', $match[1] ) . "'";
		}
		$row = $this->get_row( $sql );
		return null === $row ? null : self::single( $row );
	}

	/** @param array<string,string|null> $row */
	private static function single( array $row ): ?string {
		$value = array_values( $row )[0];
		return '' === $value ? null : $value;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		$written = $this->query( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( self::class, 'literal' ), $data ) ) . ')' );
		return false === $written ? false : (int) $written;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		unset( $format, $where_format );
		$set     = array_map( static fn ( string $column, mixed $value ): string => $column . ' = ' . self::literal( $value ), array_keys( $data ), $data );
		$written = $this->query( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . self::condition( $where ) );
		return false === $written ? false : (int) $written;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $where_format = null ): int|false {
		unset( $where_format );
		$written = $this->query( 'DELETE FROM ' . $table . ' WHERE ' . self::condition( $where ) );
		return false === $written ? false : (int) $written;
	}

	private function translate( string $sql ): string {
		$this->statements[] = $sql;
		preg_match_all( "/'(\\d{4})-(\\d\\d)-(\\d\\d)(?: [\\d:]{8})?'/", $sql, $dates, PREG_SET_ORDER );
		foreach ( $dates as [ $literal, $year, $month, $day ] ) {
			if ( ! checkdate( (int) $month, (int) $day, (int) $year ) ) {
				throw new LogicException( $literal . ' is no date.' );
			}
		}
		$sql                = (string) preg_replace( '/\s+FOR UPDATE\b/', '', $sql );
		$sql                = (string) preg_replace( '/\bBINARY (?=[\w\'])/', '', $sql );
		$sql                = str_replace( array( 'STRAIGHT_JOIN', '<=>' ), array( 'INNER JOIN', 'IS' ), $sql );
		$sql                = (string) preg_replace_callback( '/\bON DUPLICATE KEY UPDATE (.+)$/s', static fn ( array $update ): string => 'ON CONFLICT DO UPDATE SET ' . preg_replace( '/\bVALUES\((\w+)\)/', 'excluded.$1', $update[1] ), $sql );
		$sql                = (string) preg_replace( '/^\s*START TRANSACTION\s*$/', 'BEGIN', $sql );
		if ( 1 === preg_match( '/^\s*UPDATE (\S+) (\w+)(\s+INNER JOIN .+?)\s+SET (.+?)\s+WHERE (.+)$/s', $sql, $joined ) ) {
			[ , $table, $alias, $joins, $set, $where ] = $joined;
			$sql = "UPDATE {$table} SET " . str_replace( $alias . '.', '', $set ) . " WHERE rowid IN (SELECT {$alias}.rowid FROM {$table} {$alias}{$joins} WHERE {$where})";
		}
		$sql = (string) preg_replace( '/^\s*DELETE (\w+) FROM (\S+) (\1\s.*JOIN .+)$/s', 'DELETE FROM $2 WHERE rowid IN (SELECT $1.rowid FROM $2 $3)', $sql );
		if ( 1 === preg_match( '/^\s*DELETE\b/i', $sql ) ) {
			$sql = (string) preg_replace( '/\s+(?:ORDER BY [^()]*)?LIMIT \d+\s*$/', '', $sql );
		}
		return $sql;
	}

	private function createTable( string $statement ): void {
		if ( 1 !== preg_match( '/^CREATE TABLE (\S+) \((.*)\)[^)]*;$/s', trim( $statement ), $match ) ) {
			throw new LogicException( 'A table definition could not be read.' );
		}
		$columns = array();
		foreach ( explode( "\n", trim( $match[2] ) ) as $line ) {
			$line = rtrim( trim( $line ), ',' );
			if ( 1 === preg_match( '/^UNIQUE KEY \S+ (\(.*\))$/', $line, $key ) ) {
				$columns[] = 'UNIQUE ' . preg_replace( '/\(\d+\)/', '', $key[1] );
				continue;
			}
			if ( '' === $line || 1 === preg_match( '/^(?:FULLTEXT |SPATIAL )?KEY /', $line ) ) {
				continue;
			}
			if ( str_contains( $line, 'AUTO_INCREMENT' ) ) {
				$columns[] = strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
				$own_key   = true;
				continue;
			}
			if ( str_starts_with( $line, 'PRIMARY KEY' ) ) {
				if ( ! isset( $own_key ) ) {
					$columns[] = $line;
				}
				continue;
			}
			$line      = (string) preg_replace( '/ CHARACTER SET \S+| COLLATE \S+| unsigned| ON UPDATE \S+/', '', $line );
			$columns[] = $line;
		}
		$this->db->exec( 'CREATE TABLE ' . $match[1] . ' (' . implode( ', ', $columns ) . ')' );
	}

	/** @param array<string,mixed> $where */
	private static function condition( array $where ): string {
		return implode( ' AND ', array_map( static fn ( string $column, mixed $value ): string => null === $value ? $column . ' IS NULL' : $column . ' = ' . self::literal( $value ), array_keys( $where ), $where ) );
	}

	private static function literal( mixed $value ): string {
		return match ( true ) {
			null === $value                     => 'NULL',
			is_int( $value ), is_bool( $value ) => (string) (int) $value,
			default                             => "'" . SQLite3::escapeString( (string) $value ) . "'",
		};
	}
}
