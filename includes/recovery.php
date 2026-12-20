<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Portable, encrypted administrative credential recovery.
 *
 * The encryption key is configured outside the licensing database. Only the
 * current credential for a license is retained in the vault. The original
 * operation ledger remains the authority for replay and intent checking.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Authenticated storage of current license keys. */
final class BLMF_Recovery {
	/** Return the configured 256-bit key, never a generated fallback. */
	public static function secret() {
		$value = '';
		if ( is_multisite() ) {
			if ( defined( 'BLMF_RECOVERY_KEYS' ) && is_array( BLMF_RECOVERY_KEYS ) ) {
				$value = BLMF_RECOVERY_KEYS[ get_current_blog_id() ] ?? '';
			}
		} elseif ( defined( 'BLMF_RECOVERY_KEY' ) ) {
			$value = BLMF_RECOVERY_KEY;
		}
		return self::decode_secret( $value );
	}

	/**
	 * Decode a configured 256-bit hexadecimal recovery secret.
	 *
	 * @param mixed $value Value to validate or render.
	 */
	public static function decode_secret( $value ) {
		return is_string( $value ) && preg_match( '/^[a-fA-F0-9]{64}$/D', $value )
			&& ! preg_match( '/^([a-fA-F0-9])\1{63}$/D', strtolower( $value ) )
			? hex2bin( $value ) : false;
	}

	/**
	 * Check whether the required authenticated encryption primitives are available.
	 */
	public static function available() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' )
			&& function_exists( 'openssl_get_cipher_methods' )
			&& in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	/**
	 * Derive the recovery vault identity fingerprint from its secret.
	 *
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	public static function fingerprint( $secret ) {
		return hash_hmac( 'sha256', 'blmf:recovery-vault:v1', $secret );
	}

	/**
	 * Bind encrypted recovery data to the license and operation reference.
	 *
	 * @param int    $id        Record identifier.
	 * @param string $reference Operation reference.
	 */
	private static function aad( $id, $reference ) {
		return 'blmf:credential:v1:' . $id . ':' . $reference;
	}

	/**
	 * Encrypt a current license key using authenticated encryption.
	 *
	 * @param string       $key       Key or field identifier for the operation.
	 * @param int          $id        Record identifier.
	 * @param string       $reference Operation reference.
	 * @param string|false $secret    Configured binary recovery secret or false if unavailable.
	 */
	public static function encrypt( $key, $id, $reference, $secret ) {
		if ( ! self::available() || ! is_string( $secret ) || 32 !== strlen( $secret )
			|| ! preg_match( '/^[A-F0-9]{32}$/D', $key ) ) {
			return false;
		}
		$nonce  = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $key, 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, $nonce, $tag, self::aad( $id, $reference ), 16 );
		return is_string( $cipher ) && 32 === strlen( $cipher ) && 16 === strlen( $tag )
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
			? 'v1:' . base64_encode( $nonce . $tag . $cipher ) : false;
	}

	/**
	 * Authenticate and decrypt a stored recovery payload.
	 *
	 * @param string       $payload   Authenticated encrypted recovery payload.
	 * @param int          $id        Record identifier.
	 * @param string       $reference Operation reference.
	 * @param string|false $secret    Configured binary recovery secret or false if unavailable.
	 */
	public static function decrypt( $payload, $id, $reference, $secret ) {
		if ( ! self::available() || ! is_string( $secret ) || 32 !== strlen( $secret )
			|| ! is_string( $payload ) || 0 !== strpos( $payload, 'v1:' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
		$raw = base64_decode( substr( $payload, 3 ), true );
		if ( false === $raw || 60 !== strlen( $raw ) ) {
			return false;
		}
		$key = openssl_decrypt(
			substr( $raw, 28 ),
			'aes-256-gcm',
			$secret,
			OPENSSL_RAW_DATA,
			substr( $raw, 0, 12 ),
			substr( $raw, 12, 16 ),
			self::aad( $id, $reference )
		);
		return is_string( $key ) && preg_match( '/^[A-F0-9]{32}$/D', $key ) ? $key : false;
	}

	/**
	 * The marker is part of the portable database and serializes vault writes.
	 *
	 * @param wpdb $db Database connection for the operation.
	 */
	public static function marker( $db ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and lock the current vault identity inside the credential transaction.
		return BLMF_Core::checked(
			$db->get_row(
				$db->prepare(
					'SELECT id, reference, payload FROM %i WHERE id = 0 FOR UPDATE',
					BLMF_Core::table( 'recovery' )
				)
			)
		);
	}

	/**
	 * Classify the vault marker against the configured recovery secret.
	 *
	 * @param object|null  $marker Recovery vault identity record.
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	public static function marker_state( $marker, $secret ) {
		if ( ! $marker ) {
			return 'uninitialized';
		}
		if ( ! self::available() || false === $secret ) {
			return 'recovery_secret_required';
		}
		if ( ! preg_match( '/^v1:([a-f0-9]{64}):([0-9]{1,20})$/D', $marker->payload, $parts )
			|| ! hash_equals( $parts[1], self::fingerprint( $secret ) ) ) {
			return 'recovery_secret_mismatch';
		}
		return 'ready';
	}

	/**
	 * Explicit initialization only; never replace an existing identity.
	 *
	 * @param wpdb         $db     Database connection for the operation.
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	public static function initialize( $db, $secret ) {
		if ( false === $secret || ! self::available() ) {
			return BLMF_Core::error( 'recovery_secret_required', 409 );
		}
		$marker = self::marker( $db );
		if ( $marker ) {
			$state = self::marker_state( $marker, $secret );
			return 'ready' === $state ? true : BLMF_Core::error( $state, 409 );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Refuse to initialize an incomplete vault that contains orphaned ciphertext.
		$existing = BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT id FROM %i LIMIT 1', BLMF_Core::table( 'recovery' ) ) ) );
		if ( null !== $existing ) {
			return BLMF_Core::error( 'recovery_secret_mismatch', 409 );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Persist the explicit vault identity; no secret is stored in the database.
		return BLMF_Core::checked(
			$db->insert(
				BLMF_Core::table( 'recovery' ),
				array(
					'id'        => 0,
					'reference' => str_repeat( '0', 32 ),
					'payload'   => 'v1:' . self::fingerprint( $secret ) . ':0',
				),
				array( '%d', '%s', '%s' )
			)
		);
	}

	/**
	 * Read the current encrypted recovery record for a license.
	 *
	 * @param wpdb $db Database connection for the operation.
	 * @param int  $id Record identifier.
	 */
	public static function record( $db, $id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current encrypted recovery material is read within the credential transaction.
		return BLMF_Core::checked(
			$db->get_row(
				$db->prepare(
					'SELECT reference, payload FROM %i WHERE id = %d FOR UPDATE',
					BLMF_Core::table( 'recovery' ),
					$id
				)
			)
		);
	}

	/**
	 * Persist the current encrypted credential inside the active transaction.
	 *
	 * @param wpdb         $db        Database connection for the operation.
	 * @param int          $id        Record identifier.
	 * @param string       $reference Operation reference.
	 * @param string       $key       Key or field identifier for the operation.
	 * @param string|false $secret    Configured binary recovery secret or false if unavailable.
	 */
	public static function save( $db, $id, $reference, $key, $secret ) {
		$payload = self::encrypt( $key, $id, $reference, $secret );
		if ( false === $payload ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Upsert the current ciphertext in the same transaction as the license and operation ledger.
		return BLMF_Core::checked(
			$db->query(
				$db->prepare(
					'INSERT INTO %i (id, reference, payload) VALUES (%d, %s, %s) ON DUPLICATE KEY UPDATE reference = VALUES(reference), payload = VALUES(payload)',
					BLMF_Core::table( 'recovery' ),
					$id,
					$reference,
					$payload
				)
			)
		);
	}

	/**
	 * Recover a committed operation, checking the live license hash and status.
	 *
	 * @param wpdb         $db          Database connection for the operation.
	 * @param object       $license     License database record.
	 * @param string       $reference   Operation reference.
	 * @param string|false $secret      Configured binary recovery secret or false if unavailable.
	 * @param object|null  $marker      Recovery vault identity record.
	 */
	public static function recover( $db, $license, $reference, $secret, $marker ) {
		if ( ! $license || 'revoked' === $license->status ) {
			return BLMF_Core::error( 'credential_unavailable', 409 );
		}
		$stored = self::record( $db, $license->id );
		$state  = self::marker_state( $marker, $secret );
		if ( $marker && 'ready' !== $state ) {
			return BLMF_Core::error( $state, 409 );
		}
		if ( ! $stored ) {
			return BLMF_Core::error( 'credential_unavailable', 409 );
		}
		if ( 'ready' !== $state ) {
			return BLMF_Core::error( 'uninitialized' === $state ? 'recovery_secret_mismatch' : $state, 409 );
		}
		$key = hash_equals( $stored->reference, $reference ) ? self::decrypt( $stored->payload, $license->id, $reference, $secret ) : false;
		if ( false === $key || ! hash_equals( $license->key_hash, hash( 'sha256', $key ) ) ) {
			return BLMF_Core::error( 'credential_unavailable', 409 );
		}
		return $key;
	}

	/**
	 * Report vault readiness and missing recovery records without exposing credentials.
	 *
	 * @param wpdb         $db     Database connection for the operation.
	 * @param string|false $secret Configured binary recovery secret or false if unavailable.
	 */
	public static function status( $db, $secret ) {
		$marker = self::marker( $db );
		$state  = self::marker_state( $marker, $secret );
		if ( ! $marker && ( ! self::available() || false === $secret ) ) {
			$state = 'recovery_secret_required';
		}
		$partial = false;
		if ( ! $marker ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Detect an incomplete restored vault without generating a replacement identity.
			$partial = null !== BLMF_Core::checked( $db->get_var( $db->prepare( 'SELECT id FROM %i LIMIT 1', BLMF_Core::table( 'recovery' ) ) ) );
			if ( $partial ) {
				$state = 'recovery_secret_mismatch';
			}
		}
		$result = array(
			'state'       => $state,
			'initialized' => (bool) $marker || $partial,
		);
		if ( 'ready' !== $state ) {
			return $result;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count currently non-revoked license rows without portable recovery material, including legacy rows without an operation.
		$result['missing'] = (int) BLMF_Core::checked(
			$db->get_var(
				$db->prepare(
					'SELECT COUNT(*) FROM %i l LEFT JOIN %i r ON r.id = l.id WHERE l.status <> %s AND r.id IS NULL',
					BLMF_Core::table( 'licenses' ),
					BLMF_Core::table( 'recovery' ),
					'revoked'
				)
			)
		);
		return $result;
	}
}
