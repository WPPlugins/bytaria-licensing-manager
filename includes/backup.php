<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Portable, authenticated full backups. No uploaded SQL is ever executed.
 * Restore is restricted to empty licensing tables and uses one InnoDB transaction.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated portable licensing backup and restore implementation. */
final class BLMF_Backup {
	const FORMAT    = 'blmf-full-v1';
	const MAX_BYTES = 33554432;
	const MAX_ROWS  = 250000;
	const MAX_LINE  = 16384;

	/** Stable table and column contract, independent of the database prefix. */
	public static function columns() {
		return array(
			'products'    => array(
				'id'   => 'id',
				'slug' => 'slug',
				'name' => 'text190',
			),
			'licenses'    => array(
				'id'              => 'id',
				'product_id'      => 'id',
				'key_hash'        => 'hash',
				'key_hint'        => 'hint',
				'status'          => 'status',
				'max_activations' => 'uint_positive',
				'expires_at'      => 'nullable_date',
				'created_at'      => 'date',
			),
			'activations' => array(
				'id'         => 'id',
				'license_id' => 'id',
				'site_url'   => 'site',
				'site_hash'  => 'hash',
				'token_hash' => 'hash',
				'created_at' => 'date',
			),
			'renewals'    => array(
				'id'              => 'id',
				'license_id'      => 'id',
				'reference'       => 'text190',
				'previous_expiry' => 'date',
				'new_expiry'      => 'date',
				'created_at'      => 'date',
			),
			'audit'       => array(
				'id'         => 'id',
				'license_id' => 'id',
				'event'      => 'text40',
				'detail'     => 'text255',
				'created_at' => 'date',
			),
			'operations'  => array(
				'id'          => 'id',
				'reference'   => 'reference',
				'intent_hash' => 'hash',
				'license_id'  => 'id',
				'created_at'  => 'date',
			),
			'recovery'    => array(
				'id'        => 'zero_id',
				'reference' => 'reference',
				'payload'   => 'payload',
			),
			'rate'        => array(
				'bucket'    => 'bucket',
				'window_id' => 'zero_id',
				'hits'      => 'uint',
			),
		);
	}

	/**
	 * Return a structured backup error without exposing record contents.
	 *
	 * @param string $code Stable machine-readable result code.
	 */
	private static function fail( $code ) {
		return BLMF_Core::error( $code, 409 );
	}

	/**
	 * Check that a record has exactly the expected keys.
	 *
	 * @param mixed $value Value to validate or render.
	 * @param array $keys  Expected field names.
	 */
	private static function exact( $value, $keys ) {
		return is_array( $value ) && count( $value ) === count( $keys ) && ! array_diff( $keys, array_keys( $value ) );
	}

	/**
	 * Validate a bounded integer field without accepting malformed values.
	 *
	 * @param mixed $value Value to validate or render.
	 * @param int   $min   Inclusive lower bound.
	 * @param int   $max   Inclusive upper bound.
	 */
	private static function number( $value, $min, $max ) {
		if ( ! is_int( $value ) && ! is_string( $value ) ) {
			return false;
		}
		$value = (string) $value;
		if ( ! preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) || strlen( $value ) > strlen( (string) $max ) || ( strlen( $value ) === strlen( (string) $max ) && strcmp( $value, (string) $max ) > 0 ) ) {
			return false;
		}
		return (int) $value >= $min;
	}

	/**
	 * Validate a canonical UTC date-time field.
	 *
	 * @param mixed $value Value to validate or render.
	 */
	private static function date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value ) || $value < '1000-01-01 00:00:00' ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d H:i:s' ) === $value;
	}

	/**
	 * Validate a bounded UTF-8 text field.
	 *
	 * @param mixed $value Value to validate or render.
	 * @param int   $max   Inclusive upper bound.
	 */
	private static function text( $value, $max ) {
		return is_string( $value ) && strlen( $value ) <= 4 * $max && 1 === preg_match( '/^[^\x00]{0,' . $max . '}$/usD', $value );
	}

	/**
	 * Validate every imported field without coercion or truncation.
	 *
	 * @param string $table Licensing table identifier.
	 * @param mixed  $row   Record being validated or displayed.
	 */
	public static function valid_row( $table, $row ) {
		$columns = self::columns()[ $table ] ?? null;
		if ( ! $columns || ! self::exact( $row, array_keys( $columns ) ) ) {
			return false;
		}
		foreach ( $columns as $field => $type ) {
			$value = $row[ $field ];
			switch ( $type ) {
				case 'id':
				case 'zero_id':
					$ok = self::number( $value, 'id' === $type ? 1 : 0, PHP_INT_MAX - 1 );
					break;
				case 'uint':
				case 'uint_positive':
					$ok = self::number( $value, 'uint_positive' === $type ? 1 : 0, 4294967295 );
					break;
				case 'bucket':
					$ok = self::number( $value, 0, 8191 );
					break;
				case 'date':
				case 'nullable_date':
					$ok = ( 'nullable_date' === $type && null === $value ) || self::date( $value );
					break;
				case 'hash':
				case 'reference':
				case 'hint':
				case 'slug':
					$patterns = array(
						'hash'      => '/^[a-f0-9]{64}$/D',
						'reference' => '/^[a-f0-9]{32}$/D',
						'hint'      => '/^[A-F0-9]{8}$/D',
						'slug'      => '/^[a-z0-9_-]{1,100}$/D',
					);
					$ok       = is_string( $value ) && 1 === preg_match( $patterns[ $type ], $value );
					break;
				case 'status':
					$ok = in_array( $value, array( 'active', 'suspended', 'revoked' ), true );
					break;
				case 'site':
					$ok = is_string( $value ) && strlen( $value ) <= 255 && '' !== $value && self::text( $value, 255 );
					break;
				case 'payload':
					$ok = is_string( $value ) && ( 0 === (int) $row['id'] ? 1 === preg_match( '/^v1:[a-f0-9]{64}:[0-9]{1,19}$/D', $value ) : 1 === preg_match( '~^v1:[A-Za-z0-9+/]{80}$~D', $value ) );
					break;
				default:
					$ok = self::text( $value, (int) substr( $type, 4 ) );
			}
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Initialize the keyed authentication context for the backup format.
	 *
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	private static function auth( $secret ) {
		// Domain separation: the backup authentication key is not the vault encryption key.
		return hash_init( 'sha256', HASH_HMAC, hash_hmac( 'sha256', 'blmf:full-backup:v1', $secret, true ) );
	}

	/**
	 * Encode a canonical backup record with its line delimiter.
	 *
	 * @param array $record Record to encode.
	 * @throws RuntimeException If the backup record cannot be encoded within the size limit.
	 */
	private static function line( $record ) {
		$encoded = wp_json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $encoded ) || strlen( $encoded ) >= self::MAX_LINE ) {
			throw new RuntimeException( 'Backup record cannot be encoded.' );
		}
		return $encoded . "\n";
	}

	/**
	 * Write a complete record to the bounded backup stream.
	 *
	 * @param SplTempFileObject $stream Managed backup stream.
	 * @param string            $line   Encoded record line.
	 * @param int               $bytes  Running byte count.
	 * @throws RuntimeException If the backup size limit is exceeded or writing fails.
	 */
	private static function write( $stream, $line, &$bytes ) {
		$bytes += strlen( $line );
		if ( $bytes > self::MAX_BYTES ) {
			throw new RuntimeException( 'Backup size limit exceeded.' );
		}
		$offset = 0;
		$length = strlen( $line );
		while ( $offset < $length ) {
			$written = $stream->fwrite( substr( $line, $offset ) );
			if ( ! is_int( $written ) || $written <= 0 ) {
				throw new RuntimeException( 'Backup stream write failed.' );
			}
			$offset += $written;
		}
	}

	/**
	 * Build before sending any HTTP bytes. The temporary stream is not web-accessible.
	 *
	 * @param wpdb              $db      Database connection for the operation.
	 * @param SplTempFileObject $stream  Managed backup stream.
	 * @param string|false      $secret  Configured binary recovery secret or false if unavailable.
	 * @param string            $site    Installation URL.
	 * @param string            $created Snapshot creation time in UTC.
	 */
	public static function build( $db, $stream, $secret, $site, $created ) {
		if ( false === $secret || ! BLMF_Recovery::available() ) {
			return self::fail( 'backup_secret' );
		}
		// Read directly from the same consistent snapshot, without taking a vault write lock.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot metadata must match snapshot rows.
		$marker = BLMF_Core::checked( $db->get_row( $db->prepare( 'SELECT id, reference, payload FROM %i WHERE id = 0', BLMF_Core::table( 'recovery' ) ) ) );
		if ( 'ready' !== BLMF_Recovery::marker_state( $marker, $secret ) ) {
			return self::fail( 'backup_secret' );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Capture site retention policy from the same transaction, not the object cache.
		$retention = BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'blmf_retention_days' ) ) );
		if ( ! self::integrity( $db, $secret ) ) {
			return self::fail( 'backup_integrity' );
		}
		$missing = self::missing( $db );
		$header  = array(
			'format'           => self::FORMAT,
			'schema'           => BLMF_Core::SCHEMA,
			'product'          => 'blmf',
			'source'           => $site,
			'created_utc'      => $created,
			'retention_days'   => (int) $retention,
			'missing_recovery' => $missing,
		);
		$hmac    = self::auth( $secret );
		$bytes   = 0;
		$line    = self::line( $header );
		self::write( $stream, $line, $bytes );
		hash_update( $hmac, $line );
		$counts = self::scan(
			$db,
			static function ( $name, $row ) use ( $stream, $hmac, &$bytes ) {
				$line = self::line(
					array(
						'table' => $name,
						'row'   => $row,
					)
				);
				self::write( $stream, $line, $bytes );
				hash_update( $hmac, $line );
			}
		);
		if ( false === $counts ) {
			return self::fail( 'backup_limits' );
		}
		// Authenticate the counts as well as the header and every row.
		$footer = array( 'counts' => $counts );
		hash_update( $hmac, self::line( $footer ) );
		$footer['hmac'] = hash_final( $hmac );
		self::write( $stream, self::line( $footer ), $bytes );
		return true;
	}

	/**
	 * Fixed column order and decimal strings make read-back hashes portable.
	 *
	 * @param string $name Name or identifier.
	 * @param mixed  $row  Record being validated or displayed.
	 */
	private static function canonical_row( $name, $row ) {
		$canonical = array();
		foreach ( self::columns()[ $name ] as $field => $type ) {
			$canonical[ $field ] = null === $row[ $field ] ? null : (string) $row[ $field ];
		}
		return $canonical;
	}

	/**
	 * Traverse licensing records in bounded primary-key batches.
	 *
	 * @param wpdb     $db      Database connection for the operation.
	 * @param callable $consume Callback receiving a validated record.
	 */
	private static function scan( $db, $consume ) {
		$counts = array();
		$total  = 0;
		foreach ( self::columns() as $name => $columns ) {
			$primary         = key( $columns );
			$after           = -1;
			$counts[ $name ] = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read bounded batches from the current transaction.
				$rows = BLMF_Core::checked( $db->get_results( $db->prepare( 'SELECT * FROM %i WHERE %i > %d ORDER BY %i LIMIT 250', BLMF_Core::table( $name ), $primary, $after, $primary ), ARRAY_A ) );
				foreach ( $rows as $row ) {
					if ( ! self::valid_row( $name, $row ) || ++$total > self::MAX_ROWS ) {
						return false;
					}
					$consume( $name, self::canonical_row( $name, $row ) );
					$after = (int) $row[ $primary ];
					++$counts[ $name ];
				}
				$batch_count = count( $rows );
			} while ( 250 === $batch_count );
		}
		return $counts;
	}

	/**
	 * Read one bounded record from a backup stream.
	 *
	 * @param SplTempFileObject $stream Managed backup stream.
	 * @param int               $bytes  Running byte count.
	 */
	private static function read_line( $stream, &$bytes ) {
		try {
			$line = $stream->fgets();
		} catch ( RuntimeException $error ) {
			return false;
		}
		$bytes += strlen( $line );
		if ( '' === $line || strlen( $line ) > self::MAX_LINE || $bytes > self::MAX_BYTES || "\n" !== substr( $line, -1 ) ) {
			return false;
		}
		return $line;
	}

	/**
	 * Verify the entire file. A callback may insert rows only inside a rollback-capable transaction.
	 *
	 * @param SplTempFileObject $stream Managed backup stream.
	 * @param string|false      $secret Configured binary recovery secret or false if unavailable.
	 * @param callable|null     $insert Optional callback consuming validated records.
	 */
	public static function inspect( $stream, $secret, $insert = null ) {
		if ( false === $secret || ! BLMF_Recovery::available() ) {
			return self::fail( 'backup_secret' );
		}
		$stream->rewind();
		$stream->setMaxLineLen( self::MAX_LINE + 1 );
		$bytes  = 0;
		$line   = self::read_line( $stream, $bytes );
		$header = $line ? json_decode( $line, true, 8 ) : null;
		if ( ! self::exact( $header, array( 'format', 'schema', 'product', 'source', 'created_utc', 'retention_days', 'missing_recovery' ) ) || self::FORMAT !== $header['format'] || BLMF_Core::SCHEMA !== $header['schema'] || 'blmf' !== $header['product'] || ! self::text( $header['source'], 2048 ) || ! self::date( $header['created_utc'] ) || ! self::number( $header['retention_days'], 0, 36500 ) || ! self::number( $header['missing_recovery'], 0, self::MAX_ROWS ) ) {
			return self::fail( 'backup_format' );
		}
		$hmac = self::auth( $secret );
		hash_update( $hmac, $line );
		$digest  = hash_init( 'sha256' );
		$content = hash_init( 'sha256' );
		hash_update( $digest, $line );
		$counts = array_fill_keys( array_keys( self::columns() ), 0 );
		$last   = array_fill_keys( array_keys( $counts ), -1 );
		$index  = -1;
		$names  = array_keys( $counts );
		$total  = 0;
		$marker = false;
		while ( ! $stream->eof() ) {
			$line = self::read_line( $stream, $bytes );
			if ( false === $line ) {
				break;
			}
			hash_update( $digest, $line );
			$record = json_decode( $line, true, 8 );
			if ( self::exact( $record, array( 'counts', 'hmac' ) ) ) {
				if ( ! $marker || $counts !== $record['counts'] || ! is_string( $record['hmac'] ) ) {
					return self::fail( 'backup_integrity' );
				}
				hash_update( $hmac, self::line( array( 'counts' => $counts ) ) );
				if ( ! hash_equals( hash_final( $hmac ), $record['hmac'] ) || $stream->ftell() !== $stream->fstat()['size'] ) {
					return self::fail( 'backup_integrity' );
				}
				return array(
					'header'  => $header,
					'counts'  => $counts,
					'digest'  => hash_final( $digest ),
					'content' => hash_final( $content ),
				);
			}
			if ( ! self::exact( $record, array( 'table', 'row' ) ) || ! is_string( $record['table'] ) || ! isset( $counts[ $record['table'] ] ) || ! self::valid_row( $record['table'], $record['row'] ) || ++$total > self::MAX_ROWS ) {
				return self::fail( 'backup_format' );
			}
			$name    = $record['table'];
			$row     = $record['row'];
			$current = array_search( $name, $names, true );
			$primary = 'rate' === $name ? 'bucket' : 'id';
			$id      = (int) $row[ $primary ];
			if ( $current < $index || $id <= $last[ $name ] ) {
				return self::fail( 'backup_format' );
			}
			$index         = $current;
			$last[ $name ] = $id;
			++$counts[ $name ];
			if ( 'recovery' === $name && 0 === $id ) {
				if ( str_repeat( '0', 32 ) !== $row['reference'] || 'ready' !== BLMF_Recovery::marker_state( (object) $row, $secret ) ) {
					return self::fail( 'backup_secret' );
				}
				$marker = true;
			}
			hash_update( $hmac, $line );
			$row = self::canonical_row( $name, $row );
			hash_update(
				$content,
				self::line(
					array(
						'table' => $name,
						'row'   => $row,
					)
				)
			);
			if ( $insert ) {
				$insert( $name, $row );
			}
		}
		return self::fail( 'backup_integrity' );
	}

	/**
	 * Lock the empty key ranges under REPEATABLE READ before any insertion.
	 *
	 * @param wpdb $db   Database connection for the operation.
	 * @param bool $lock Whether to lock destination rows.
	 */
	public static function empty_destination( $db, $lock = false ) {
		foreach ( self::columns() as $name => $columns ) {
			$primary = key( $columns );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current locking reads protect the empty restore target against concurrent insertions.
			$id = BLMF_Core::checked( $db->get_var( $db->prepare( $lock ? 'SELECT %i FROM %i WHERE %i >= 0 ORDER BY %i LIMIT 1 FOR UPDATE' : 'SELECT %i FROM %i WHERE %i >= 0 ORDER BY %i LIMIT 1', $primary, BLMF_Core::table( $name ), $primary, $primary ) ) );
			if ( 'rate' !== $name && null !== $id ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check imported relationships and authenticate ciphertext against current license hashes.
	 *
	 * @param wpdb         $db     Database connection for the operation.
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	public static function integrity( $db, $secret ) {
		foreach ( array(
			'licenses'    => array( 'products', 'product_id' ),
			'activations' => array( 'licenses', 'license_id' ),
			'renewals'    => array( 'licenses', 'license_id' ),
			'audit'       => array( 'licenses', 'license_id' ),
			'operations'  => array( 'licenses', 'license_id' ),
			'recovery'    => array( 'licenses', 'id' ),
		) as $child => $parent ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify relationships in the uncommitted restore transaction.
			$bad = BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT c.id FROM %i c LEFT JOIN %i p ON c.%i = p.id WHERE c.id > 0 AND p.id IS NULL LIMIT 1', BLMF_Core::table( $child ), BLMF_Core::table( $parent[0] ), $parent[1] ) ) );
			if ( null !== $bad ) {
				return false;
			}
		}
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check each vault row and its corresponding operation without exposing plaintext.
			$rows = BLMF_Core::checked( $db->get_results( $db->prepare( 'SELECT r.id, r.reference, r.payload, l.key_hash, l.key_hint, o.license_id AS operation_license FROM %i r JOIN %i l ON l.id = r.id LEFT JOIN %i o ON o.reference = r.reference WHERE r.id > %d ORDER BY r.id LIMIT 250', BLMF_Core::table( 'recovery' ), BLMF_Core::table( 'licenses' ), BLMF_Core::table( 'operations' ), $after ) ) );
			foreach ( $rows as $row ) {
				$key = BLMF_Recovery::decrypt( $row->payload, $row->id, $row->reference, $secret );
				if ( false === $key || (int) $row->operation_license !== (int) $row->id || ! hash_equals( $row->key_hash, hash( 'sha256', $key ) ) || ! hash_equals( $row->key_hint, substr( $key, -8 ) ) ) {
					return false;
				}
				$after = (int) $row->id;
			}
			$batch_count = count( $rows );
		} while ( 250 === $batch_count );
		return true;
	}

	/**
	 * Count non-revoked licenses without portable recovery records.
	 *
	 * @param wpdb $db Database connection for the operation.
	 */
	private static function missing( $db ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot and restore must report the same missing recovery count.
		return (int) BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i l LEFT JOIN %i r ON l.id = r.id WHERE l.status <> %s AND r.id IS NULL', BLMF_Core::table( 'licenses' ), BLMF_Core::table( 'recovery' ), 'revoked' ) ) );
	}

	/**
	 * Restore an authenticated snapshot into empty licensing tables in the current transaction.
	 *
	 * @param wpdb              $db     Database connection for the operation.
	 * @param SplTempFileObject $stream Managed backup stream.
	 * @param string|false      $secret Configured binary recovery secret or false if unavailable.
	 * @param string            $digest Verified backup digest.
	 */
	public static function restore( $db, $stream, $secret, $digest ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The retention option must share the rollback boundary.
		$engine = BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->options ) ) );
		if ( ! is_string( $engine ) || 'innodb' !== strtolower( $engine ) ) {
			return self::fail( 'backup_engine' );
		}
		if ( ! self::empty_destination( $db, true ) ) {
			return self::fail( 'backup_not_empty' );
		}
		// Rate counters are ephemeral and can exist even on an otherwise empty installation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only rate counters are replaced; the delete rolls back on failure.
		BLMF_Core::checked( $db->query( $db->prepare( 'DELETE FROM %i', BLMF_Core::table( 'rate' ) ) ) );
		$pending = array();
		$current = '';
		$result  = self::inspect(
			$stream,
			$secret,
			static function ( $name, $row ) use ( $db, &$pending, &$current ) {
				if ( $pending && ( $name !== $current || count( $pending ) >= 100 ) ) {
					self::insert_batch( $db, $current, $pending );
					$pending = array();
				}
				$current   = $name;
				$pending[] = $row;
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $pending ) {
			self::insert_batch( $db, $current, $pending );
		}
		if ( ! hash_equals( $digest, $result['digest'] ) || ! self::integrity( $db, $secret ) || self::missing( $db ) !== (int) $result['header']['missing_recovery'] ) {
			return self::fail( 'backup_integrity' );
		}
		// Re-read every restored field before commit, detecting database coercion and silent truncation.
		$content = hash_init( 'sha256' );
		$counts  = self::scan(
			$db,
			static function ( $name, $row ) use ( $content ) {
				hash_update(
					$content,
					self::line(
						array(
							'table' => $name,
							'row'   => $row,
						)
					)
				);
			}
		);
		if ( $counts !== $result['counts'] || ! hash_equals( $result['content'], hash_final( $content ) ) ) {
			return self::fail( 'backup_integrity' );
		}
		// Restore only the portable retention policy, not destructive or destination-local preferences.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Update this one option in the same transaction as the restored rows; invalidate its caches after commit.
		BLMF_Core::checked( $db->query( $db->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', $wpdb->options, 'blmf_retention_days', (string) $result['header']['retention_days'], 'no' ) ) );
		return true;
	}

	/**
	 * Bounded multi-row INSERT; table/column identifiers come from the schema allowlist.
	 *
	 * @param wpdb   $db   Database connection for the operation.
	 * @param string $name Name or identifier.
	 * @param array  $rows Batch of validated records.
	 * @throws RuntimeException If the operation cannot complete safely.
	 */
	private static function insert_batch( $db, $name, $rows ) {
		$columns = array_keys( self::columns()[ $name ] );
		$args    = array_merge( array( BLMF_Core::table( $name ) ), $columns );
		$groups  = array();
		foreach ( $rows as $row ) {
			$placeholders = array();
			foreach ( $columns as $field ) {
				if ( null === $row[ $field ] ) {
					$placeholders[] = 'NULL';
				} else {
					$placeholders[] = '%s';
					$args[]         = $row[ $field ];
				}
			}
			$groups[] = '(' . implode( ', ', $placeholders ) . ')';
		}
		// SQL structure is composed only of fixed placeholders and NULL literals. All data is bound.
		$sql = 'INSERT INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . implode( ', ', $groups );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed schema and generated placeholders only; prepared with bound values.
		if ( count( $rows ) !== BLMF_Core::checked( $db->query( $db->prepare( $sql, $args ) ) ) ) {
			throw new RuntimeException( 'Backup batch insert failed.' );
		}
	}

	/** Native upload stays in PHP's request-scoped temporary directory. Never store it in Media Library. */
	public static function upload() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authorized POST; validate each used metadata field below. PHP temporary paths must not be rewritten by text sanitizers.
		$file = $_FILES['blmf_backup_file'] ?? null;
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) || ! is_int( $file['size'] ?? null ) || $file['size'] < 1 || $file['size'] > self::MAX_BYTES ) {
			return self::fail( 'backup_upload' );
		}
		try {
			$stream = new SplFileObject( $file['tmp_name'], 'rb' );
			$stat   = $stream->fstat();
			if ( ! is_array( $stat ) || $stat['size'] !== $file['size'] || $stat['size'] > self::MAX_BYTES ) {
				return self::fail( 'backup_upload' );
			}
			return $stream;
		} catch ( Throwable $error ) {
			return self::fail( 'backup_upload' );
		}
	}

	/**
	 * Build and send a full backup to the authorized administrator.
	 */
	public static function download() {
		try {
			$stream = new SplTempFileObject( 2 * 1024 * 1024 );
			$secret = BLMF_Recovery::secret();
			$site   = home_url();
			$result = BLMF_Core::transaction(
				static function ( $db ) use ( $stream, $secret, $site ) {
					return self::build( $db, $stream, $secret, $site, BLMF_Core::now() );
				},
				true
			);
			if ( true !== $result ) {
				return $result;
			}
			$stream->rewind();
			$verified = self::inspect( $stream, $secret );
			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
			$stream->rewind();
		} catch ( Throwable $error ) {
			return self::fail( 'backup_limits' );
		}
		if ( headers_sent() ) {
			return self::fail( 'backup_download' );
		}
		$generated = time();
		update_option( 'blmf_backup_last', $generated, false );
		delete_option( 'blmf_backup_snooze' );
		BLMF_Data::private_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="BLM-' . gmdate( 'Y-m-d-His', $generated ) . 'Z.blmf"' );
		$stream->fpassthru();
		exit;
	}

	/**
	 * Return the validated backup reminder interval in days.
	 */
	public static function reminder_days() {
		$value = (int) get_option( 'blmf_backup_interval', 7 );
		return in_array( $value, array( 0, 1, 7, 14, 30 ), true ) ? $value : 7;
	}

	/**
	 * Determine whether a backup reminder is due.
	 *
	 * @param int $now    Current time or supplied reference time.
	 * @param int $last   Last snapshot epoch time.
	 * @param int $days   Reminder interval in days.
	 * @param int $snooze Reminder snooze expiry time.
	 */
	public static function reminder_due( $now, $last, $days, $snooze ) {
		return $days > 0 && $now >= $snooze && ( ! $last || $now - $last >= $days * DAY_IN_SECONDS );
	}
}
