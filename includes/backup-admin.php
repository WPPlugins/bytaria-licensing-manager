<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Capability- and nonce-gated native backup administration.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated backup administration and reminder presentation. */
final class BLMF_Backup_Admin {
	/**
	 * Bind the restore confirmation nonce to the current site and backup digest.
	 *
	 * @param string $digest Verified backup digest.
	 */
	private static function nonce_action( $digest ) {
		return 'blmf_restore_' . get_current_blog_id() . '_' . hash( 'sha256', home_url() ) . '_' . $digest;
	}

	/**
	 * The parent admin handler has checked capability, POST nonce and HTTPS.
	 *
	 * @param string $operation Requested operation identifier.
	 * @param array  $post      Authenticated POST values.
	 */
	public static function operation( $operation, $post ) {
		if ( 'full_backup' === $operation ) {
			return BLMF_Backup::download();
		}
		if ( 'backup_reminders' === $operation ) {
			$value = $post['interval'] ?? null;
			if ( ! in_array( $value, array( '0', '1', '7', '14', '30' ), true ) ) {
				return false;
			}
			update_option( 'blmf_backup_interval', (int) $value, false );
			delete_option( 'blmf_backup_snooze' );
			return BLMF_Backup::reminder_days() === (int) $value;
		}
		if ( 'backup_snooze' === $operation ) {
			$until = time() + DAY_IN_SECONDS;
			update_option( 'blmf_backup_snooze', $until, false );
			return (int) get_option( 'blmf_backup_snooze', 0 ) === $until;
		}
		try {
			$stream = BLMF_Backup::upload();
			if ( is_wp_error( $stream ) ) {
				return $stream;
			}
			$secret  = BLMF_Recovery::secret();
			$preview = BLMF_Backup::inspect( $stream, $secret );
			if ( is_wp_error( $preview ) ) {
				return $preview;
			}
			if ( 'backup_preview' === $operation ) {
				$empty = BLMF_Core::transaction(
					static function ( $db ) {
						return BLMF_Backup::empty_destination( $db );
					},
					true
				);
				if ( true !== $empty ) {
					return is_wp_error( $empty ) ? $empty : BLMF_Core::error( 'backup_not_empty', 409 );
				}
				self::preview( $preview );
			}
			$nonce = is_string( $post['restore_nonce'] ?? null ) ? sanitize_text_field( $post['restore_nonce'] ) : '';
			if ( 'backup_restore' !== $operation || '' === $nonce || ( $post['restore_nonce'] ?? null ) !== $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $preview['digest'] ) ) || 'yes' !== ( $post['restore_confirm'] ?? null ) || home_url() !== ( $post['restore_destination'] ?? null ) ) {
				return BLMF_Core::error( 'backup_confirmation', 409 );
			}
			$result = BLMF_Core::transaction(
				static function ( $db ) use ( $stream, $secret, $preview ) {
					return BLMF_Backup::restore( $db, $stream, $secret, $preview['digest'] );
				},
				true
			);
			// Direct transactional option write: evict every affected WordPress options cache, including on an uncertain commit.
			wp_cache_delete( 'blmf_retention_days', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			if ( is_wp_error( $result ) && 'commit_unknown' === $result->get_error_code() ) {
				return BLMF_Core::error( 'backup_commit_unknown', 503 );
			}
			if ( true === $result ) {
				// Record the verified snapshot date, not the restoration date.
				self::record_restored_snapshot( $preview['header']['created_utc'] );
			}
			return $result;
		} catch ( Throwable $error ) {
			return BLMF_Core::error( 'backup_integrity', 409 );
		}
	}

	/**
	 * Reminder metadata is advisory and must not change the result of a committed restore.
	 *
	 * @param string $created_utc Snapshot creation time in UTC.
	 */
	public static function record_restored_snapshot( $created_utc ) {
		try {
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $created_utc, new DateTimeZone( 'UTC' ) );
			if ( $date && $date->format( 'Y-m-d H:i:s' ) === $created_utc ) {
				update_option( 'blmf_backup_restored', max( 0, $date->getTimestamp() ), false );
				delete_option( 'blmf_backup_snooze' );
			}
		} catch ( Throwable $error ) {
			// The restore already committed. A metadata failure must not report it as failed.
			return;
		}
	}

	/**
	 * Only a genuine snapshot, not an ordinary JSON export, counts toward reminder freshness.
	 *
	 * @param int $now Current time or supplied reference time.
	 */
	public static function latest_snapshot( $now ) {
		$generated = (int) get_option( 'blmf_backup_last', 0 );
		$restored  = (int) get_option( 'blmf_backup_restored', 0 );
		// A future timestamp may reflect source clock skew; do not suppress a reminder on that basis.
		return max( 0, $generated <= $now ? $generated : 0, $restored <= $now ? $restored : 0 );
	}

	/**
	 * An initialized vault identity and ephemeral rate counters alone do not require a backup.
	 *
	 * @param wpdb $db Database connection for the operation.
	 */
	public static function has_backup_data( $db ) {
		foreach ( array( 'products', 'licenses', 'activations', 'renewals', 'audit', 'operations', 'recovery' ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed existence check, not a population scan or persistent cache.
			$id = BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE id > 0 ORDER BY id LIMIT 1', BLMF_Core::table( $name ) ) ) );
			if ( null !== $id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render verified backup metadata and confirmation controls.
	 *
	 * @param array $preview Verified backup metadata.
	 */
	private static function preview( $preview ) {
		BLMF_Data::private_headers();
		$header = $preview['header'];
		$html   = '<h2>' . esc_html__( 'Verified backup preview', 'bytaria-licensing-manager' ) . '</h2>';
		$html  .= '<p><strong>' . esc_html__( 'Source:', 'bytaria-licensing-manager' ) . '</strong> ' . esc_html( $header['source'] ) . '<br><strong>' . esc_html__( 'Destination:', 'bytaria-licensing-manager' ) . '</strong> ' . esc_html( home_url() ) . '<br><strong>' . esc_html__( 'Created (UTC):', 'bytaria-licensing-manager' ) . '</strong> ' . esc_html( $header['created_utc'] ) . '</p><table style="width:100%;text-align:left"><tbody>';
		foreach ( $preview['counts'] as $name => $count ) {
			$html .= '<tr><th scope="row">' . esc_html( $name ) . '</th><td>' . esc_html( number_format_i18n( $count ) ) . '</td></tr>';
		}
		$html .= '</tbody></table><p>' . esc_html__( 'Backup integrity and the recovery secret have been verified. Record relationships and encrypted keys will be checked during restoration. The recovery table count includes the vault identity record.', 'bytaria-licensing-manager' ) . '</p>';
		if ( $header['missing_recovery'] ) {
			/* translators: %s: number of licenses lacking portable recovery. */
			$html .= '<p role="alert"><strong>' . esc_html( sprintf( __( 'Warning: %s non-revoked licenses have no portable recovery record. The backup preserves their data, but key recovery may still require the original installation.', 'bytaria-licensing-manager' ), number_format_i18n( $header['missing_recovery'] ) ) ) . '</strong></p>';
		}
		$html .= '<p><strong>' . esc_html__( 'Restore only into an empty installation. Pause licensing requests, scheduled jobs and other administrative changes. Restoring an older backup may reverse later license changes, including revocations and renewals. Reconcile these changes before resuming access.', 'bytaria-licensing-manager' ) . '</strong></p>';
		$html .= '<p>' . esc_html__( 'Select the same backup file again. The preview does not retain an uploaded copy. The confirmation applies only to the verified file.', 'bytaria-licensing-manager' ) . '</p>';
		$html .= '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="blmf_action"><input type="hidden" name="operation" value="backup_restore"><input type="hidden" name="blmf_return_view" value="data"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'blmf_action' ) ) . '"><input type="hidden" name="restore_nonce" value="' . esc_attr( wp_create_nonce( self::nonce_action( $preview['digest'] ) ) ) . '"><p><label>' . esc_html__( 'Select the verified backup file', 'bytaria-licensing-manager' ) . ' <input required type="file" name="blmf_backup_file" accept=".blmf"></label></p><p><label>' . esc_html__( 'Enter the destination URL exactly as shown above', 'bytaria-licensing-manager' ) . '<br><input required name="restore_destination" type="text" style="width:100%" autocomplete="off"></label></p><p><label><input required type="checkbox" name="restore_confirm" value="yes"> ' . esc_html__( 'I confirm that this is the intended empty destination and that its configuration has been backed up separately.', 'bytaria-licensing-manager' ) . '</label></p><p><button class="button button-primary" type="submit">' . esc_html__( 'Restore verified backup', 'bytaria-licensing-manager' ) . '</button></p></form><p><a href="' . esc_url( admin_url( 'admin.php?page=blmf&blmf_view=data' ) ) . '">' . esc_html__( 'Cancel and return', 'bytaria-licensing-manager' ) . '</a></p>';
		// All dynamic values are escaped when constructing this private, capability-checked response.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped HTML form and text assembled above; The scoped receipt handler renders the form.
		BLMF_Admin::receipt( $html, __( 'Restore BLM backup', 'bytaria-licensing-manager' ) );
	}

	/**
	 * Open the authenticated backup action form.
	 *
	 * @param string $operation Requested operation identifier.
	 * @param bool   $upload    Whether the form accepts a backup file.
	 */
	private static function form( $operation, $upload = false ) {
		echo '<form class="blmf-form blmf-form--' . esc_attr( $operation ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $upload ? ' enctype="multipart/form-data"' : '' ) . '><input type="hidden" name="action" value="blmf_action"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="blmf_return_view" value="data">';
		wp_nonce_field( 'blmf_action' );
	}

	/**
	 * Render a backup reminder when licensing data needs a fresh snapshot.
	 */
	public static function reminder() {
		$now = time();
		if ( ! BLMF_Backup::reminder_due( $now, self::latest_snapshot( $now ), BLMF_Backup::reminder_days(), (int) get_option( 'blmf_backup_snooze', 0 ) ) ) {
			return;
		}
		$has_data = BLMF_Core::transaction( array( __CLASS__, 'has_backup_data' ), true );
		if ( false === $has_data ) {
			return;
		}
		// If a read failed, retain the reminder rather than assume the database is empty.
		echo '<div class="blmf-state blmf-state--warning" id="blmf-backup-reminder" role="status"><strong>' . esc_html__( 'Backup recommended', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'No recent full backup is recorded. Create a backup and store it securely outside the hosting environment, with the recovery secret kept separately.', 'bytaria-licensing-manager' ) . '</p><p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=blmf&blmf_view=data#blmf-full-backup' ) ) . '">' . esc_html__( 'Open backup settings', 'bytaria-licensing-manager' ) . '</a></p>';
		self::form( 'backup_snooze' );
		echo '<button type="submit" class="button">' . esc_html__( 'Remind me tomorrow', 'bytaria-licensing-manager' ) . '</button></form></div>';
	}

	/**
	 * Render backup creation, restoration and reminder controls.
	 */
	public static function panel() {
		echo '<div class="blmf-cards"><div class="blmf-card" id="blmf-full-backup"><h3>' . esc_html__( 'Full backup', 'bytaria-licensing-manager' ) . '</h3><p>' . esc_html__( 'A full backup contains all eight licensing tables, including the encrypted recovery vault, and the audit retention policy. The backup is authenticated to detect tampering, but its contents are not fully encrypted. Keep the original recovery secret separately.', 'bytaria-licensing-manager' ) . '</p>';
		$last     = (int) get_option( 'blmf_backup_last', 0 );
		$restored = (int) get_option( 'blmf_backup_restored', 0 );
		echo '<p class="blmf-backup-last"><strong>' . esc_html__( 'Last full backup generated on this site:', 'bytaria-licensing-manager' ) . ' <span id="blmf-backup-last-value">' . esc_html( $last ? gmdate( 'Y-m-d H:i:s', $last ) . ' UTC' : __( 'Not yet created', 'bytaria-licensing-manager' ) ) . '</span></strong></p>';
		if ( $restored > 0 ) {
			/* translators: %s: creation date and time of the restored snapshot, in UTC. */
			echo '<p>' . esc_html( sprintf( __( 'Restored backup created: %s UTC', 'bytaria-licensing-manager' ), gmdate( 'Y-m-d H:i:s', $restored ) ) ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Store your downloaded backup securely outside the hosting environment. Full backups require an initialized recovery vault and its matching recovery secret. If the secret is unavailable, use a consistent database backup instead.', 'bytaria-licensing-manager' ) . '</p>';
		echo '<div class="blmf-state blmf-state--warning" role="note"><strong>' . esc_html__( 'Keep the original recovery secret', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'This backup does not contain the recovery secret. Restoration requires the exact secret configured when this backup was created. Keep a separate secure copy; without it, this full backup cannot be restored.', 'bytaria-licensing-manager' ) . '</p></div>';
		self::form( 'full_backup' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Create full backup', 'bytaria-licensing-manager' ) . '</button></form>';
		echo '<div class="blmf-backup-feedback" id="blmf-backup-feedback" role="status" aria-live="polite" aria-atomic="true">';
		echo '<div class="blmf-state" data-blmf-feedback="working" hidden>';
		echo '<strong>' . esc_html__( 'Preparing full backup', 'bytaria-licensing-manager' ) . '</strong>';
		echo '<p>' . esc_html__( 'Keep this page open while the backup is generated.', 'bytaria-licensing-manager' ) . '</p></div>';
		echo '<div class="blmf-state blmf-state--success" data-blmf-feedback="success" hidden>';
		echo '<strong>' . esc_html__( 'Backup successfully generated', 'bytaria-licensing-manager' ) . '</strong>';
		echo '<p>' . esc_html__( 'Save the downloaded file securely outside the hosting environment and keep a separate copy of the recovery secret.', 'bytaria-licensing-manager' ) . '</p></div>';
		echo '<div class="blmf-state blmf-state--error" data-blmf-feedback="error" hidden>';
		echo '<strong>' . esc_html__( 'Backup download could not be completed', 'bytaria-licensing-manager' ) . '</strong>';
		echo '<p>' . esc_html__( 'Check your connection and sign-in status, then try again. A new backup may have been generated even if the transfer did not complete.', 'bytaria-licensing-manager' ) . '</p></div></div>';

		self::form( 'backup_reminders' );
		echo '<label class="blmf-field"><span>' . esc_html__( 'Backup reminders', 'bytaria-licensing-manager' ) . '</span><select name="interval">';
		foreach ( array(
			0  => __( 'Disabled', 'bytaria-licensing-manager' ),
			1  => __( 'Every day', 'bytaria-licensing-manager' ),
			7  => __( 'Every 7 days', 'bytaria-licensing-manager' ),
			14 => __( 'Every 14 days', 'bytaria-licensing-manager' ),
			30 => __( 'Every 30 days', 'bytaria-licensing-manager' ),
		) as $days => $label ) {
			echo '<option value="' . esc_attr( $days ) . '"' . selected( $days, BLMF_Backup::reminder_days(), false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label><button type="submit" class="button">' . esc_html__( 'Save reminder preference', 'bytaria-licensing-manager' ) . '</button></form></div><div class="blmf-card"><h3>' . esc_html__( 'Restore from full backup', 'bytaria-licensing-manager' ) . '</h3><p>' . esc_html__( 'Before restoring, configure the exact original BLM recovery secret from the source installation in wp-config.php. On multisite, use the destination site ID in the existing secret mapping. Do not generate a replacement secret or initialize a new vault on the empty destination. Verify the backup and review the preview before confirming restoration. Existing licensing data cannot be overwritten; temporary rate-limit counters may be replaced.', 'bytaria-licensing-manager' ) . '</p><p><strong>' . esc_html__( 'Current destination:', 'bytaria-licensing-manager' ) . '</strong> ' . esc_html( home_url() ) . '</p>';
		/* translators: %s: maximum upload size in a human-readable format. */
		echo '<p>' . esc_html( sprintf( __( 'Maximum supported upload on this site: %s. Select a full backup (.blmf). Site data exports (JSON) are not restorable backups.', 'bytaria-licensing-manager' ), size_format( min( BLMF_Backup::MAX_BYTES, wp_max_upload_size() ) ) ) ) . '</p>';
		self::form( 'backup_preview', true );
		echo '<label class="blmf-field"><span>' . esc_html__( 'Full backup file', 'bytaria-licensing-manager' ) . '</span><input type="file" name="blmf_backup_file" accept=".blmf" required></label><button type="submit" class="button">' . esc_html__( 'Verify and preview backup', 'bytaria-licensing-manager' ) . '</button></form></div></div>';
	}
}
