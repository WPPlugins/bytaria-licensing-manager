<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Privacy, exports and data lifecycle.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Site data export, privacy, retention and cleanup. */
final class BLMF_Data {
	/**
	 * Send privacy-preserving headers for sensitive administration responses.
	 */
	public static function private_headers() {
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0', true );
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Content-Type-Options: nosniff', true );
	}

	/**
	 * Register the suggested licensing privacy policy text.
	 */
	public static function privacy() {
		wp_add_privacy_policy_content(
			__( 'Bytaria Licensing Manager', 'bytaria-licensing-manager' ),
			wp_kses_post( wpautop( __( 'This site processes license credentials and software installation URLs to issue and verify activations. Credential hashes, license status, activation records, renewal references and audit events are stored on this site. Recoverable current license keys are encrypted in a dedicated local vault with a separately configured secret. Revoked keys cannot be recovered through the plugin. Renewal references should be opaque and should exclude personal or payment information. Short-lived request counts use keyed buckets derived from the immediate connection address. Automatic audit retention is configurable. Administrators can download the licensing records, and site backups may also contain them. Licensing records are managed by license ID rather than email address. Contact the site operator to identify licensing records associated with your request.', 'bytaria-licensing-manager' ) ) )
		);
	}

	/**
	 * Apply the configured audit retention policy in bounded batches.
	 */
	public static function prune() {
		global $wpdb;
		$days = (int) get_option( 'blmf_retention_days', 0 );
		if ( $days <= 0 || ! BLMF_Core::ready() ) {
			return;
		}
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$start    = microtime( true );
		$total    = 0;
		$status   = 'complete';
		$previous = $wpdb->suppress_errors();
		try {
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention deletes bounded batches from a custom audit table; caching a write is not applicable.
				$deleted = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE created_at < %s ORDER BY created_at, id LIMIT 1000',
						BLMF_Core::table( 'audit' ),
						$cutoff
					)
				);
				if ( false === $deleted ) {
					$status = 'database_error';
					break;
				}
				$total += $deleted;
			} while ( 1000 === $deleted && $total < 5000 && microtime( true ) - $start < 2 );
			if ( 1000 === $deleted ) {
				$status = wp_next_scheduled( 'blmf_continue_prune' ) || wp_schedule_single_event( time() + 60, 'blmf_continue_prune' )
					? 'continuing' : 'schedule_error';
			}
		} catch ( Throwable $error ) {
			$status = 'database_error';
		} finally {
			$wpdb->suppress_errors( $previous );
			update_option(
				'blmf_retention_status',
				array(
					'status'  => $status,
					'time'    => BLMF_Core::now(),
					'deleted' => $total,
				),
				false
			);
		}
	}

	/**
	 * Stream the ordinary site data export from a consistent database snapshot.
	 */
	public static function backup() {
		// A managed seekable temporary stream allows a consistent database snapshot
		// to be assembled before any response is sent. It automatically releases
		// its contents when the object goes out of scope, without writing to a
		// persistent or web-accessible WordPress directory. PHP can spill large
		// streams into its configured private operating-system temporary area.
		try {
			$stream = new SplTempFileObject( 2 * 1024 * 1024 );
		} catch ( Throwable $error ) {
			return;
		}

		$site_url = home_url();
		$result   = BLMF_Core::transaction(
			static function ( $wpdb ) use ( $stream, $site_url ) {
				$write = static function ( $chunk ) use ( $stream ) {
					if ( ! is_string( $chunk ) ) {
						throw new RuntimeException( 'Backup encoding failed.' );
					}
					$length = strlen( $chunk );
					$offset = 0;
					while ( $offset < $length ) {
						$written = $stream->fwrite( substr( $chunk, $offset ) );
						if ( ! is_int( $written ) || $written <= 0 ) {
							throw new RuntimeException( 'Backup write failed.' );
						}
						$offset += $written;
					}
				};
					$write( '{"schema":' . wp_json_encode( BLMF_Core::SCHEMA ) . ',"site":' . wp_json_encode( $site_url ) . ',"tables":{' );
					$separator = '';
				foreach ( array( 'products', 'licenses', 'activations', 'renewals', 'audit', 'operations' ) as $name ) {
					$write( $separator . wp_json_encode( $name ) . ':[' );
					$separator = ',';
					$after     = 0;
					do {
						$rows = BLMF_Core::checked(
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads from a consistent transaction snapshot; cached rows could violate snapshot consistency.
							$wpdb->get_results(
								$wpdb->prepare(
									'SELECT * FROM %i WHERE id > %d ORDER BY id LIMIT 250',
									BLMF_Core::table( $name ),
									$after
								),
								ARRAY_A
							)
						);
						foreach ( $rows as $row ) {
							$encoded = wp_json_encode( $row );
							if ( false === $encoded ) {
								return false;
							}
							$write( ( $after ? ',' : '' ) . $encoded );
							$after = $row['id'];
						}
						$batch_count = count( $rows );
					} while ( 250 === $batch_count );
					$write( ']' );
				}
					$write( '}}' );
					return true;
			},
			true
		);
		if ( true !== $result ) {
			return;
		}
		try {
			$stream->rewind();
		} catch ( Throwable $error ) {
			return;
		}
		self::private_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="blmf-site-data-' . gmdate( 'Y-m-d' ) . '.json"' );
		$stream->fpassthru();
		exit;
	}

	/**
	 * Apply the current site's explicit data deletion preference.
	 */
	public static function remove_site_data() {
		global $wpdb;
		wp_clear_scheduled_hook( 'blmf_prune_audit' );
		wp_clear_scheduled_hook( 'blmf_continue_prune' );
		if ( 'yes' !== get_option( 'blmf_delete_data' ) && ! get_option( 'blmf_cleanup_pending' ) ) {
			return true;
		}
		if ( ! BLMF_Core::supported() ) {
			return false;
		}
		update_option( 'blmf_cleanup_pending', 'yes', false );
		if ( 'yes' !== get_option( 'blmf_cleanup_pending' ) ) {
			return false;
		}
		foreach ( array_reverse( array_keys( BLMF_Core::schemas() ) ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Opt-in uninstall removes only this plugin's tables; schema deletion is necessary for data erasure.
			if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', BLMF_Core::table( $name ) ) ) ) {
				return false;
			}
		}
		delete_metadata( 'user', 0, $wpdb->prefix . 'blmf_appearance', '', true );
		delete_metadata( 'user', 0, $wpdb->prefix . 'blmf_page_size', '', true );
		foreach ( array( 'blmf_schema', 'blmf_schema_state', 'blmf_delete_data', 'blmf_retention_days', 'blmf_retention_status', 'blmf_backup_last', 'blmf_backup_restored', 'blmf_backup_interval', 'blmf_backup_snooze', 'blmf_rate_secret', 'blmf_cleanup_pending' ) as $option ) {
			delete_option( $option );
		}
		return ! get_option( 'blmf_cleanup_pending' );
	}

	/**
	 * Add the deleted site's licensing tables to the WordPress cleanup list.
	 *
	 * @param array $tables  Existing table names scheduled for deletion.
	 * @param int   $site_id WordPress ID of the site being deleted.
	 */
	public static function dropped_tables( $tables, $site_id ) {
		global $wpdb;
		foreach ( array_keys( BLMF_Core::schemas() ) as $name ) {
			$tables[] = $wpdb->get_blog_prefix( $site_id ) . 'blmf_' . $name;
		}
		return $tables;
	}
}
