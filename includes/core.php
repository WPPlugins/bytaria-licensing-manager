<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Schema, transactions and public licensing endpoints.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Database statement failure with the original server error code. */
final class BLMF_Database_Error extends RuntimeException {}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Closely coupled module types retain their existing shared loader.
/**
 * Borrow the WordPress connection for one transaction without allowing wpdb
 * to replay a statement on a newly connected, autocommitting session.
 */
final class BLMF_Transaction_DB extends wpdb {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Borrow the existing database connection without establishing a new session.
	 *
	 * @param wpdb $source Original WordPress database connection.
	 */
	public function __construct( $source ) {
		$this->dbh         = $source->dbh;
		$this->ready       = true;
		$this->charset     = $source->charset;
		$this->collate     = $source->collate;
		$this->field_types = $source->field_types;
		$this->suppress_errors();
	}

	/**
	 * Refuse automatic reconnection during a transaction.
	 *
	 * @param bool $allow_bail Whether WordPress may terminate on reconnect failure.
	 */
	public function check_connection( $allow_bail = true ) {
		return false;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Closely coupled module types retain their existing shared loader.
/** Site schema, transaction management and licensing authority endpoints. */
final class BLMF_Core {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	const SCHEMA = '4';

	/**
	 * Connection wrapper for the current transaction.
	 *
	 * @var BLMF_Transaction_DB|null
	 */
	private static $transaction_db;

	/**
	 * Resolve a licensing table name using the current site prefix.
	 *
	 * @param string $name Name or identifier.
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'blmf_' . $name;
	}

	/**
	 * Return the fixed schema definitions for the licensing tables.
	 */
	public static function schemas() {
		return array(
			'products'    => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n slug varchar(100) NOT NULL,\n name varchar(190) NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY slug (slug)",
			'licenses'    => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n product_id bigint unsigned NOT NULL,\n key_hash char(64) NOT NULL,\n key_hint char(8) NOT NULL,\n status varchar(20) NOT NULL,\n max_activations int unsigned NOT NULL,\n expires_at datetime DEFAULT NULL,\n created_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY key_hash (key_hash),\n KEY product_id (product_id)",
			'activations' => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n license_id bigint unsigned NOT NULL,\n site_url varchar(255) NOT NULL,\n site_hash char(64) NOT NULL,\n token_hash char(64) NOT NULL,\n created_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY license_site (license_id,site_hash)",
			'renewals'    => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n license_id bigint unsigned NOT NULL,\n reference varchar(190) NOT NULL,\n previous_expiry datetime NOT NULL,\n new_expiry datetime NOT NULL,\n created_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY reference (reference),\n KEY license_id (license_id)",
			'rate'        => "bucket int unsigned NOT NULL,\n window_id bigint unsigned NOT NULL,\n hits int unsigned NOT NULL,\n PRIMARY KEY  (bucket)",
			'operations'  => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n reference char(32) NOT NULL,\n intent_hash char(64) NOT NULL,\n license_id bigint unsigned NOT NULL,\n created_at datetime NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY reference (reference),\n KEY license_id (license_id)",
			'recovery'    => "id bigint unsigned NOT NULL,\n reference char(32) NOT NULL,\n payload varchar(190) NOT NULL,\n PRIMARY KEY  (id)",
			'audit'       => "id bigint unsigned NOT NULL AUTO_INCREMENT,\n license_id bigint unsigned NOT NULL,\n event varchar(40) NOT NULL,\n detail varchar(255) NOT NULL,\n created_at datetime NOT NULL,\n PRIMARY KEY  (id),\n KEY license_id (license_id),\n KEY created_at (created_at)",
		);
	}

	/**
	 * Run a callback in each selected site's context and restore the original context.
	 *
	 * @param bool|string $network  Current site, current network or all-sites selection.
	 * @param callable    $callback Callback to execute.
	 */
	public static function each_site( $network, $callback ) {
		if ( ! is_multisite() || ! $network ) {
			$callback();
			return;
		}

		$offset = 0;
		do {
			$args = array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			);
			if ( 'all' !== $network ) {
				$args['network_id'] = get_current_network_id();
			}
			$sites = get_sites( $args );
			foreach ( $sites as $site ) {
				switch_to_blog( (int) $site );
				try {
					$callback();
				} finally {
					restore_current_blog();
				}
			}
			$batch_count = count( $sites );
			$offset     += $batch_count;
		} while ( 100 === $batch_count );
	}

	/**
	 * Install the current site schema and schedule network provisioning when requested.
	 *
	 * @param bool|string $network Current site, current network or all-sites selection.
	 */
	public static function activate( $network ) {
		if ( ! self::install( true ) && ! get_option( 'blmf_cleanup_pending' ) ) {
			wp_die( esc_html__( 'Licensing database installation failed. Check database permissions and InnoDB support.', 'bytaria-licensing-manager' ), '', array( 'response' => 500 ) );
		}
		if ( is_multisite() && $network ) {
			$network_id = get_current_network_id();
			switch_to_blog( get_main_site_id( $network_id ) );
			try {
				update_option( 'blmf_provision_cursor', 0, false );
				self::schedule_provision();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Schedule the next network provisioning batch if none is pending.
	 *
	 * @param int $delay Delay in seconds.
	 */
	private static function schedule_provision( $delay = 5 ) {
		if ( ! wp_next_scheduled( 'blmf_network_provision' ) ) {
			wp_schedule_single_event( time() + $delay, 'blmf_network_provision' );
		}
	}

	/**
	 * Provision a bounded batch of sites and persist progress.
	 */
	public static function provision_network() {
		global $wpdb;
		if ( ! is_multisite() || (int) get_main_site_id() !== get_current_blog_id() ) {
			return;
		}
		$cursor = (int) get_option( 'blmf_provision_cursor', 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Network provisioning scans live multisite records using a keyset cursor; cached results could miss newly created sites.
		$site_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT blog_id FROM %i WHERE site_id = %d AND blog_id > %d AND deleted = 0 ORDER BY blog_id LIMIT 10',
				$wpdb->blogs,
				get_current_network_id(),
				$cursor
			)
		);
		if ( $wpdb->last_error ) {
			self::schedule_provision( 300 );
			return;
		}
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				$installed = self::install();
			} finally {
				restore_current_blog();
			}
			if ( ! $installed ) {
				update_option( 'blmf_provision_failed_site', (int) $site_id, false );
				self::schedule_provision( 300 );
				return;
			}
			update_option( 'blmf_provision_cursor', (int) $site_id, false );
		}
		delete_option( 'blmf_provision_failed_site' );
		if ( count( $site_ids ) === 10 ) {
			self::schedule_provision();
		}
	}

	/**
	 * Schedule daily audit retention for the current site.
	 */
	private static function schedule_retention() {
		if ( ! wp_next_scheduled( 'blmf_prune_audit' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'blmf_prune_audit' );
		}
	}

	/**
	 * Check the database driver and integer width required by the authority.
	 */
	public static function supported() {
		global $wpdb;
		return 'wpdb' === get_class( $wpdb ) && $wpdb->dbh instanceof mysqli && PHP_INT_SIZE >= 8;
	}

	/**
	 * Check the current schema readiness state without running migrations.
	 */
	public static function ready() {
		return self::supported() && self::SCHEMA === get_option( 'blmf_schema' )
			&& 'ready' === get_option( 'blmf_schema_state' ) && ! get_option( 'blmf_cleanup_pending' );
	}

	/**
	 * Install or verify the site schema under a dedicated advisory lock.
	 *
	 * @param bool $verify Whether to verify an already installed schema.
	 */
	public static function install( $verify = false ) {
		global $wpdb;
		$installed = (string) get_option( 'blmf_schema' );
		if ( ! self::supported() || get_option( 'blmf_cleanup_pending' ) || version_compare( $installed, self::SCHEMA, '>' ) ) {
			return false;
		}
		if ( ! $verify && self::ready() && false !== self::rate_secret() ) {
			return true;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$previous = $wpdb->suppress_errors();
		$lock     = 'blmf:' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 48 );
		$lock_db  = null;
		$acquired = false;
		try {
			// The advisory lock survives a reconnection by dbDelta on the main session.
			$lock_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$lock_db->suppress_errors();
			$acquired = 1 === (int) $lock_db->get_var( $lock_db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
			if ( ! $acquired ) {
				return false;
			}
			// Provision the site-local limiter secret under the existing schema advisory lock.
			if ( ! self::initialize_rate_secret() ) {
				return false;
			}
			update_option( 'blmf_schema_state', 'migrating', false );
			if ( 'migrating' !== get_option( 'blmf_schema_state' ) ) {
				return false;
			}
			foreach ( self::schemas() as $name => $schema ) {
				$table = self::table( $name );
				// dbDelta requires an assembled CREATE TABLE definition. Names and definitions are internal.
				dbDelta(
					"CREATE TABLE $table (
$schema
) ENGINE=InnoDB $charset;"
				);
			}
			if ( ! self::engines( true ) ) {
				return false;
			}
			foreach ( self::schemas() as $name => $schema ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Installer verifies actual column definitions before applying schema changes; cached metadata could mask a mismatch.
				$fields = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', self::table( $name ) ), OBJECT_K );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Installer verifies actual indexes and uniqueness constraints; cached metadata could mask a mismatch.
				$indices = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', self::table( $name ) ) );
				foreach ( $indices as $index ) {
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
					if ( 0 === (int) $index->Non_unique && null !== $index->Sub_part ) {
						return false;
					}
				}
				foreach ( explode(
					'
',
					$schema
				) as $definition ) {
					if ( preg_match( '/^ *(PRIMARY KEY|UNIQUE KEY (\w+)|KEY (\w+)) +\(([^)]+)\)/', $definition, $match ) ) {
						$key     = $match[2] ? $match[2] : ( $match[3] ? $match[3] : 'PRIMARY' );
						$columns = array();
						foreach ( $indices as $index ) {
							// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
							if ( $index->Key_name === $key && null === $index->Sub_part && ( 0 === strpos( $match[1], 'KEY ' ) || 0 === (int) $index->Non_unique ) ) {
								// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
								$columns[ (int) $index->Seq_in_index ] = $index->Column_name;
							}
						}
						ksort( $columns );
						if ( implode( ',', $columns ) !== $match[4] ) {
							return false;
						}
					} elseif ( preg_match( '/^ *(\w+) (\w+(?:\(\d+\))?(?: unsigned)?) (NOT NULL|DEFAULT NULL)/', $definition, $match ) ) {
						$field = $fields[ $match[1] ] ?? null;
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
						$type = $field ? preg_replace( '/^(bigint|int)\(\d+\)/i', '$1', strtolower( $field->Type ) ) : '';
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
						if ( $type !== $match[2] || ! $field || ( 'NOT NULL' === $match[3] ? 'NO' : 'YES' ) !== $field->Null ) {
							return false;
						}
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
						if ( 'DEFAULT NULL' === $match[3] && ! in_array( $field->Default, array( null, 'NULL' ), true ) ) {
							return false;
						}
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW metadata property names are case-sensitive external identifiers.
						if ( false !== strpos( $definition, 'AUTO_INCREMENT' ) && 'auto_increment' !== $field->Extra ) {
							return false;
						}
					}
				}
			}
			$owns_lock = (int) $lock_db->get_var( $lock_db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) );
			if ( 1 !== $owns_lock ) {
				return false;
			}
			update_option( 'blmf_schema', self::SCHEMA, false );
			if ( self::SCHEMA !== get_option( 'blmf_schema' ) ) {
				return false;
			}
			update_option( 'blmf_schema_state', 'ready', false );
			self::schedule_retention();
			return self::ready();
		} catch ( Throwable $error ) {
			return false;
		} finally {
			try {
				if ( $acquired && 1 === (int) $lock_db->get_var( $lock_db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) {
					if ( 'migrating' === get_option( 'blmf_schema_state' ) ) {
						update_option( 'blmf_schema_state', 'failed', false );
					}
					$lock_db->get_var( $lock_db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			} finally {
				if ( $lock_db ) {
					remove_filter( 'query', array( $lock_db, 'remove_placeholder_escape' ), 0 );
					$lock_db->close();
				}
				$wpdb->suppress_errors( $previous );
			}
		}
	}

	/**
	 * Verify that every licensing table uses InnoDB.
	 *
	 * @param bool $refresh Whether to bypass the request-local engine check.
	 */
	public static function engines( $refresh = false ) {
		global $wpdb;
		static $verified = array();
		$prefix          = $wpdb->prefix;
		if ( $refresh || ! array_key_exists( $prefix, $verified ) ) {
			$names = array_map( array( __CLASS__, 'table' ), array_keys( self::schemas() ) );
			// These eight table names are generated by our fixed schema registry, not request input.
			// Pass each placeholder value explicitly for clearer static analysis.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Installation checks the actual storage engine; persistent caching could mask engine incompatibility.
			$rows                = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s, %s, %s, %s)',
					$names[0],
					$names[1],
					$names[2],
					$names[3],
					$names[4],
					$names[5],
					$names[6],
					$names[7]
				)
			);
			$verified[ $prefix ] = count( $names ) === count( $rows ) && array( 'innodb' ) === array_values( array_unique( array_map( 'strtolower', $rows ) ) );
		}
		return $verified[ $prefix ];
	}

	/**
	 * Return the current UTC database timestamp.
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Append an event using the current transaction connection when present.
	 *
	 * @param int    $id     Record identifier.
	 * @param string $event  Audit event identifier.
	 * @param string $detail Non-secret audit detail.
	 */
	public static function audit( $id, $event, $detail = '' ) {
		global $wpdb;
		$db = self::$transaction_db ?? $wpdb;
		return self::checked(
			$db->insert(
				self::table( 'audit' ),
				array(
					'license_id' => $id,
					'event'      => $event,
					'detail'     => $detail,
					'created_at' => self::now(),
				),
				array( '%d', '%s', '%s', '%s' )
			)
		);
	}

	/**
	 * Return a database result or throw a classified database exception.
	 *
	 * @param mixed $result Operation result.
	 * @throws BLMF_Database_Error If the database operation failed.
	 */
	public static function checked( $result ) {
		global $wpdb;
		$db = self::$transaction_db ?? $wpdb;
		if ( false === $result || $db->last_error ) {
			// SQLSTATE/error-code classification is required to distinguish deadlocks, connection loss, and duplicate records.
			// WordPress wpdb exposes last_error as text but does not expose the numerical server error code.
			// Read it from the *same* borrowed mysqli connection; never open or reconnect another connection here.
			$connection = $db->dbh;
			// MySQLi exposes the server error number as a read-only property on this same connection.
			// Casting is intentional: the second exception argument is an integer code, not HTML output.
			$error_code = $connection instanceof mysqli ? (int) $connection->errno : 0;
			throw new BLMF_Database_Error( 'Database operation failed.', (int) $error_code );
		}
		return $result;
	}

	/**
	 * Run an operation atomically with rollback and commit-uncertainty handling.
	 *
	 * @param callable $callback Callback to execute.
	 * @param bool     $snapshot Whether to request a consistent read snapshot.
	 */
	public static function transaction( $callback, $snapshot = false ) {
		global $wpdb;
		if ( self::$transaction_db ) {
			return self::error( 'database_error', 500 );
		}
		$prior      = $wpdb->suppress_errors();
		$db         = null;
		$started    = false;
		$committing = false;
		try {
			if ( ! self::engines() || ! self::supported() ) {
				return self::error( 'database_error', 500 );
			}
			$db                   = new BLMF_Transaction_DB( $wpdb );
			self::$transaction_db = $db;
			if ( $snapshot ) {
				self::checked( $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) );
			}
			self::checked( $db->query( $snapshot ? 'START TRANSACTION WITH CONSISTENT SNAPSHOT' : 'START TRANSACTION' ) );
			$started = true;
			$result  = $callback( $db );
			if ( ! is_wp_error( $result ) && false !== $result ) {
				$committing = true;
				self::checked( $db->query( 'COMMIT' ) );
				$started = false;
			}
			return $result;
		} catch ( Throwable $error ) {
			return $committing ? self::error( 'commit_unknown', 503 ) : self::database_error( $error );
		} finally {
			self::$transaction_db = null;
			try {
				if ( $started ) {
					try {
						$rolled_back = false !== $db->query( 'ROLLBACK' );
					} catch ( Throwable $rollback_error ) {
						$rolled_back = false;
					}
					if ( ! $rolled_back ) {
						// Closing the connection also discards uncommitted work.
						$wpdb->close();
					}
				}
			} finally {
				if ( $db ) {
					remove_filter( 'query', array( $db, 'remove_placeholder_escape' ), 0 );
				}
				$wpdb->suppress_errors( $prior );
			}
		}
	}

	/**
	 * Map a database exception to a stable API error.
	 *
	 * @param Throwable $error Caught exception.
	 */
	private static function database_error( $error ) {
		if ( $error instanceof BLMF_Database_Error || $error instanceof mysqli_sql_exception ) {
			if ( in_array( $error->getCode(), array( 1205, 1213, 3572 ), true ) ) {
				return self::error( 'database_busy', 503 );
			}
			if ( in_array( $error->getCode(), array( 2006, 2013, 2055 ), true ) ) {
				return self::error( 'database_unavailable', 503 );
			}
			if ( 1062 === $error->getCode() ) {
				return self::error( 'duplicate_record', 409 );
			}
		}
		return self::error( 'database_error', 500 );
	}

	/**
	 * Read and lock a license row in the active transaction.
	 *
	 * @param int $id Record identifier.
	 */
	public static function lock( $id ) {
		global $wpdb;
		$db = self::$transaction_db ?? $wpdb;
		return self::checked( $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', self::table( 'licenses' ), $id ) ) );
	}

	/**
	 * Build a stable licensing error with an HTTP status.
	 *
	 * @param string $code   Stable machine-readable result code.
	 * @param int    $status HTTP status.
	 */
	public static function error( $code, $status = 400 ) {
		return new WP_Error( $code, __( 'Licensing request rejected.', 'bytaria-licensing-manager' ), array( 'status' => $status ) );
	}

	/**
	 * Register the three credential-authenticated licensing endpoints.
	 */
	public static function routes() {
		foreach ( array( 'activate', 'validate', 'deactivate' ) as $operation ) {
			register_rest_route(
				'blmf/v1',
				'/' . $operation,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => '__return_true',
					'callback'            => static function ( $request ) use ( $operation ) {
						return self::request( $request, $operation );
					},
				)
			);
		}
	}

	/**
	 * Prevent caching and add retry guidance to licensing REST responses.
	 *
	 * @param WP_REST_Response $response REST response.
	 * @param WP_REST_Server   $server   REST server instance.
	 * @param WP_REST_Request  $request  REST request.
	 */
	public static function no_cache( $response, $server, $request ) {
		if ( 0 === stripos( $request->get_route(), '/blmf/v1/' ) ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0', true );
			$response->header( 'Referrer-Policy', 'no-referrer', true );
			if ( 429 === $response->get_status() || 503 === $response->get_status() ) {
				$response->header( 'Retry-After', 60 );
			}
		}
		return $response;
	}

	/**
	 * Validate and canonicalize an installation URL without fetching it.
	 *
	 * @param string $url Installation URL to normalize.
	 */
	public static function normalize_site( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 255 || ! preg_match( '~\Ahttps?://([^/?#]+)(/[^?#]*)?\z~i', $url, $match ) ||
			preg_match( '~[\x00-\x20\x7f-\xff\x5c]~', $url ) ) {
			return null;
		}
		$authority = $match[1];
		if ( ! preg_match( '/\A(\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?\z/i', $authority, $host_parts ) ) {
			return null;
		}
		$host = strtolower( $host_parts[1] );
		if ( '[' === $host[0] ) {
			$ip = substr( $host, 1, -1 );
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			$host = '[' . inet_ntop( inet_pton( $ip ) ) . ']';
		} else {
			$host = preg_replace( '/\.$/', '', $host );
			if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ||
				( preg_match( '/(?:^|\.)(?:[0-9]+|0x[a-f0-9]+)$/i', $host ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) ) {
				return null;
			}
		}
		$scheme = strtolower( substr( $url, 0, strpos( $url, ':' ) ) );
		$port   = isset( $host_parts[2] ) ? (int) $host_parts[2] : ( 'https' === $scheme ? 443 : 80 );
		if ( $port < 1 || $port > 65535 ) {
			return null;
		}
		$path = $match[2] ?? '';
		if ( ! preg_match( "#\A(?:[a-z0-9/._~!$&'()*+,;=:@-]|%[a-f0-9]{2})*\z#i", $path ) || preg_match( '/%(?:0[0-9a-f]|1[0-9a-f]|2f|5c|7f)/i', $path ) ) {
			return null;
		}
		$path = preg_replace_callback(
			'/%([a-f0-9]{2})/i',
			static function ( $matches ) {
				$character = chr( hexdec( $matches[1] ) );
				return preg_match( '/[a-z0-9._~-]/i', $character ) ? $character : strtoupper( $matches[0] );
			},
			$path
		);
		if ( false !== strpos( $path, '//' ) || preg_match( '~(?:^|/)\.{1,2}(?:/|$)~', $path ) ) {
			return null;
		}
		$default_port = ( 'https' === $scheme ? 443 : 80 ) === $port;
		return $scheme . '://' . $host . ( $default_port ? '' : ':' . $port ) . rtrim( $path, '/' );
	}

	/** Read the independent site-local rate-limiting key, never an auth secret. */
	private static function rate_secret() {
		$value = get_option( 'blmf_rate_secret', false );
		return is_string( $value ) && preg_match( '/^[a-f0-9]{64}$/D', $value ) ? hex2bin( $value ) : false;
	}

	/** Provision only under the schema lock; do not overwrite malformed existing data. */
	private static function initialize_rate_secret() {
		if ( false === get_option( 'blmf_rate_secret', false ) ) {
			add_option( 'blmf_rate_secret', bin2hex( random_bytes( 32 ) ), '', false );
		}
		return false !== self::rate_secret();
	}

	/**
	 * Apply the current site's bounded request rate policy.
	 *
	 * @param string $operation Requested operation identifier.
	 */
	private static function rate_allowed( $operation ) {
		global $wpdb;
		// Fixed shards bound storage and avoid storing raw addresses, credentials or untrusted forwarded IPs.
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : false;
		$secret = self::rate_secret();
		if ( false === $secret ) {
			return self::error( 'limiter_unavailable', 503 );
		}
		$bucket     = hexdec( substr( hash_hmac( 'sha256', $ip ? inet_pton( $ip ) : '', $secret ), 0, 3 ) );
		$validation = 'validate' === $operation;
		$limit      = $validation ? 600 : 120;
		$bucket    += $validation ? 4096 : 0;
		$table      = self::table( 'rate' );
		$window     = intdiv( time(), 60 );
		$db         = new BLMF_Transaction_DB( $wpdb );
		try {
			$result = $db->query(
				$db->prepare(
					'INSERT INTO %i (bucket, window_id, hits) VALUES (%d, %d, LAST_INSERT_ID(1))
				ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(IF(window_id < %d, 1, LEAST(hits + 1, %d))), window_id = GREATEST(window_id, %d)',
					$table,
					$bucket,
					$window,
					$window,
					$limit + 1,
					$window
				)
			);
			$hits   = false !== $result ? (int) $db->get_var( 'SELECT LAST_INSERT_ID()' ) : 0;
			if ( $hits < 1 || $db->last_error ) {
				return self::error( 'limiter_unavailable', 503 );
			}
			return $hits <= $limit;
		} catch ( Throwable $error ) {
			return self::error( 'limiter_unavailable', 503 );
		} finally {
			remove_filter( 'query', array( $db, 'remove_placeholder_escape' ), 0 );
		}
	}

	/**
	 * Validate the HTTPS and request-body requirements of a REST call.
	 *
	 * @param mixed           $result  Operation result.
	 * @param WP_REST_Server  $server  REST server instance.
	 * @param WP_REST_Request $request REST request.
	 */
	public static function guard_transport( $result, $server, $request ) {
		if ( null !== $result || 'POST' !== $request->get_method() || ! preg_match( '~^/blmf/v1/(activate|validate|deactivate)/?$~iD', $request->get_route() ) ) {
			return $result;
		}
		if ( ! is_ssl() ) {
			return self::error( 'https_required', 403 );
		}
		if ( strlen( $request->get_body() ) > 4096 || ! $request->is_json_content_type() ) {
			return self::error( 'invalid_request' );
		}
		$query = $request->get_query_params();
		if ( isset( $query['_method'] ) || '' !== (string) $request->get_header( 'X-HTTP-Method-Override' ) ) {
			return self::error( 'invalid_request' );
		}
		foreach ( array( 'license_key', 'activation_token', 'product', 'site_url' ) as $field ) {
			if ( array_key_exists( $field, $query ) ) {
				return self::error( 'invalid_request' );
			}
		}
		return $result;
	}

	/**
	 * Validate and dispatch a licensing REST request.
	 *
	 * @param WP_REST_Request $request   REST request.
	 * @param string          $operation Requested operation identifier.
	 */
	public static function request( $request, $operation ) {
		global $wpdb;
		$guard = self::guard_transport( null, null, $request );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$prior = $wpdb->suppress_errors();
		try {
			if ( ! self::ready() ) {
				return self::error( 'schema_unavailable', 503 );
			}
			if ( 'validate' !== $operation || ! defined( 'BLMF_PROTECTED_ORIGIN' ) || true !== BLMF_PROTECTED_ORIGIN ) {
				$allowed = self::rate_allowed( $operation );
				if ( is_wp_error( $allowed ) ) {
					return $allowed;
				}
				if ( ! $allowed ) {
					return self::error( 'rate_limited', 429 );
				}
			}
			$data = $request->get_json_params();
			return self::process( is_array( $data ) ? $data : array(), $operation );
		} catch ( Throwable $error ) {
			return self::database_error( $error );
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Evaluate the requested licensing operation and update activation state as needed.
	 *
	 * @param array  $data      Pagination result data.
	 * @param string $operation Requested operation identifier.
	 */
	private static function process( $data, $operation ) {
		global $wpdb;
		$key     = $data['license_key'] ?? null;
		$product = $data['product'] ?? null;
		$url     = self::normalize_site( $data['site_url'] ?? null );
		$token   = $data['activation_token'] ?? null;
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{32}$/iD', $key ) ||
			! is_string( $product ) || ! preg_match( '/^[a-z0-9_-]{1,100}$/D', $product ) || null === $url ) {
			return self::error( 'invalid_request' );
		}
		if ( ( 'activate' !== $operation || ( null !== $token && '' !== $token ) ) && ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/iD', $token ) ) ) {
			return self::error( 'invalid_token', 403 );
		}
		$hash        = hash( 'sha256', strtoupper( $key ) );
		$site        = hash( 'sha256', $url );
		$token_hash  = is_string( $token ) ? hash( 'sha256', strtolower( $token ) ) : '';
		$licenses    = self::table( 'licenses' );
		$products    = self::table( 'products' );
		$activations = self::table( 'activations' );
		if ( 'validate' === $operation ) {
			$row = self::checked(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- License validation must read current status and activation records; no stale cache is permitted.
				$wpdb->get_row(
					$wpdb->prepare(
						'SELECT l.status, l.expires_at, a.token_hash FROM %i l JOIN %i p ON p.id = l.product_id LEFT JOIN %i a ON a.license_id = l.id AND a.site_hash = %s WHERE l.key_hash = %s AND p.slug = %s',
						$licenses,
						$products,
						$activations,
						$site,
						$hash,
						$product
					)
				)
			);
			if ( ! $row ) {
				return self::error( 'invalid_license', 403 );
			}
			if ( ! $row->token_hash || ! hash_equals( $row->token_hash, $token_hash ) ) {
				return self::error( 'invalid_activation', 403 );
			}
			return self::eligibility( $row ) ?? rest_ensure_response( self::success( $product, $row ) + array( 'valid' => true ) );
		}
		$id = self::checked(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- License lookup must use authoritative key and product values; caching could retain revoked credentials.
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT l.id FROM %i l JOIN %i p ON p.id = l.product_id WHERE l.key_hash = %s AND p.slug = %s',
					$licenses,
					$products,
					$hash,
					$product
				)
			)
		);
		if ( ! $id ) {
			return self::error( 'invalid_license', 403 );
		}

		return self::transaction(
			static function ( $wpdb ) use ( $operation, $id, $hash, $site, $activations, $url, $token_hash, $product, $token ) {
				$license = self::lock( $id );
				if ( ! $license || ! hash_equals( $license->key_hash, $hash ) ) {
					return self::error( 'invalid_license', 403 );
				}
				$record = self::checked(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation is read within a transaction; a cache cannot preserve row-lock semantics.
					$wpdb->get_row(
						$wpdb->prepare(
							'SELECT id, token_hash FROM %i WHERE license_id = %d AND site_hash = %s',
							$activations,
							$id,
							$site
						)
					)
				);
				if ( 'deactivate' === $operation ) {
					if ( ! $record || ! hash_equals( $record->token_hash, $token_hash ) ) {
						return self::error( 'invalid_activation', 403 );
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Deactivation deletes a row immediately; caching a mutation is not applicable.
					self::checked( $wpdb->delete( $activations, array( 'id' => $record->id ), array( '%d' ) ) );
					self::audit( $id, 'deactivated' );
					return rest_ensure_response(
						array(
							'success'     => true,
							'deactivated' => true,
						)
					);
				}
				$error = self::eligibility( $license );
				if ( $error ) {
					return $error;
				}
				if ( $record ) {
					if ( $token && hash_equals( $record->token_hash, $token_hash ) ) {
						return rest_ensure_response(
							self::success( $product, $license ) + array(
								'activation_token' => strtolower( $token ),
								'replayed'         => true,
							)
						);
					}
					return self::error( 'already_activated', 409 );
				}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation-limit count executes inside the license transaction and must reflect concurrent changes.
				$count = self::checked( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE license_id = %d', $activations, $id ) ) );
				if ( (int) $count >= (int) $license->max_activations ) {
					return self::error( 'activation_limit', 409 );
				}
				$token = $token ? strtolower( $token ) : bin2hex( random_bytes( 32 ) );
				self::checked(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Activation insert enforces the unique constraint; caching a database write is not applicable.
					$wpdb->insert(
						$activations,
						array(
							'license_id' => $id,
							'site_url'   => $url,
							'site_hash'  => $site,
							'token_hash' => hash( 'sha256', $token ),
							'created_at' => self::now(),
						),
						array( '%d', '%s', '%s', '%s', '%s' )
					)
				);
				self::audit( $id, 'activated' );
				return rest_ensure_response( self::success( $product, $license ) + array( 'activation_token' => $token ) );
			}
		);
	}

	/**
	 * Determine whether a license is currently eligible for use.
	 *
	 * @param object $license License database record.
	 */
	private static function eligibility( $license ) {
		if ( 'active' !== $license->status ) {
			return self::error( 'revoked' === $license->status ? 'license_revoked' : 'license_inactive', 403 );
		}
		if ( $license->expires_at && $license->expires_at <= self::now() ) {
			return self::error( 'license_expired', 403 );
		}
		return null;
	}

	/**
	 * Build a successful licensing response with expiry and check guidance.
	 *
	 * @param mixed  $product Product identifier or slug as required by the operation.
	 * @param object $license License database record.
	 */
	private static function success( $product, $license ) {
		$interval = HOUR_IN_SECONDS;
		if ( $license->expires_at ) {
			$interval = max( 1, min( $interval, strtotime( $license->expires_at . ' UTC' ) - time() ) );
		}
		return array(
			'success'             => true,
			'product'             => $product,
			'expires_at'          => $license->expires_at,
			'check_after_seconds' => $interval,
		);
	}
}
