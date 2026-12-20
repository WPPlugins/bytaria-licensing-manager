<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * WordPress transport and storage adapters.
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2026 Indrek Rääk
 *
 * @package Bytaria_Licensing_SDK
 */

namespace Bytaria\LicensingSDK\V017;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Client::class, false ) ) {
	require_once __DIR__ . '/Client.php';
}

/** Site-bound encrypted WordPress storage adapter. */
final class WordPressStorage implements Storage {
	/**
	 * Stable site-local state option name.
	 *
	 * @var string
	 */
	private $option;
	/**
	 * Database advisory lock identifier.
	 *
	 * @var string
	 */
	private $lock;
	/**
	 * Bound options table name.
	 *
	 * @var string
	 */
	private $table;
	/**
	 * Whether the storage adapter holds the advisory lock.
	 *
	 * @var bool
	 */
	private $held = false;

	/**
	 * Use a unique, stable option name belonging to the embedding plugin.
	 *
	 * @param string $option Stable option name belonging to the embedding plugin.
	 * @throws \InvalidArgumentException If the operation cannot complete safely.
	 */
	public function __construct( string $option ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-z][a-z0-9_]{5,100}$/D', $option ) ) {
			throw new \InvalidArgumentException( 'invalid_storage_name' );
		}
		$this->option = $option;
		$this->table  = $wpdb->options;
		$this->lock   = 'bytsdk_' . substr( hash( 'sha256', DB_NAME . ':' . $this->table . ':' . $option ), 0, 56 );
	}

	/**
	 * Run a storage operation under the site-specific database advisory lock.
	 *
	 * @param callable $callback Callback to execute.
	 * @throws \RuntimeException If the storage context changes or the advisory lock cannot be acquired.
	 */
	public function locked( callable $callback ) {
		global $wpdb;
		if ( $this->held || $this->table !== $wpdb->options ) {
			throw new \RuntimeException( 'storage_context_changed' );
		}
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session lock, never cache.
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $this->lock ) ) ) {
				throw new \RuntimeException( 'storage_lock_unavailable' );
			}
			$this->held = true;
			return $callback();
		} finally {
			if ( $this->held ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release session lock.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock ) );
				$this->held = false;
			}
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Verify that the current database session still owns the storage lock.
	 *
	 * @throws \RuntimeException If the current session no longer owns the storage lock.
	 */
	private function assert_lock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the same database session still owns the lock.
		if ( ! $this->held || $this->table !== $wpdb->options || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $this->lock ) ) ) {
			throw new \RuntimeException( 'storage_lock_lost' );
		}
	}

	/**
	 * Key material must be independently configured outside the database.
	 *
	 * @throws \RuntimeException If the operation cannot complete safely.
	 * @return string Result of the operation.
	 */
	private function encryption_key(): string {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_decrypt' ) || ! function_exists( 'openssl_get_cipher_methods' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			throw new \RuntimeException( 'storage_crypto_unavailable' );
		}
		if ( ! defined( 'BYTARIA_LICENSE_STORAGE_KEY' ) ) {
			throw new \RuntimeException( 'storage_key_unavailable' );
		}
		$secret = constant( 'BYTARIA_LICENSE_STORAGE_KEY' );
		if ( ! is_string( $secret ) || ! preg_match( '/^[a-fA-F0-9]{64}$/D', $secret ) || 1 === count( array_unique( str_split( strtolower( $secret ), 2 ) ) ) ) {
			throw new \RuntimeException( 'storage_key_invalid' );
		}
		$material = hex2bin( $secret );
		return hash_hkdf( 'sha256', $material, 32, 'Bytaria licensing storage v1:' . $this->table . ':' . $this->option );
	}

	/**
	 * Bind the stored encryption envelope to the options table and option name.
	 *
	 * @return string Result of the operation.
	 */
	private function aad(): string {
		return 'bytsdk-state-v1:' . $this->table . ':' . $this->option;
	}

	/**
	 * Encrypt the local state as an authenticated JSON envelope.
	 *
	 * @param array $state Local licensing state.
	 * @throws \RuntimeException If encoding or encryption fails.
	 * @return string Result of the operation.
	 */
	private function encode( array $state ): string {
		$json = wp_json_encode( $state );
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'storage_encode_failed' );
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $json, 'aes-256-gcm', $this->encryption_key(), OPENSSL_RAW_DATA, $iv, $tag, $this->aad(), 16 );
		if ( ! is_string( $cipher ) || 16 !== strlen( $tag ) ) {
			throw new \RuntimeException( 'storage_encrypt_failed' );
		}
		$encoded = wp_json_encode(
			array(
				'bytsdk_encrypted' => 1,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
				'iv'               => base64_encode( $iv ),
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
				'tag'              => base64_encode( $tag ),
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
				'ciphertext'       => base64_encode( $cipher ),
			)
		);
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'storage_encode_failed' );
		}
		return $encoded;
	}

	/**
	 * Authenticate and decrypt a stored state envelope.
	 *
	 * @param array $envelope Authenticated encrypted state envelope.
	 * @throws \RuntimeException If the encrypted state envelope is malformed or cannot be decrypted.
	 * @return array Result of the operation.
	 */
	private function decode( array $envelope ): array {
		if ( 1 !== ( $envelope['bytsdk_encrypted'] ?? null ) || 4 !== count( $envelope ) ) {
			throw new \RuntimeException( 'storage_envelope_invalid' );
		}
		$parts = array();
		foreach ( array( 'iv', 'tag', 'ciphertext' ) as $field ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Encode or decode binary authenticated-encryption fields for storage; no executable code is encoded.
			$parts[ $field ] = is_string( $envelope[ $field ] ?? null ) ? base64_decode( $envelope[ $field ], true ) : false;
			if ( false === $parts[ $field ] ) {
				throw new \RuntimeException( 'storage_envelope_invalid' );
			}
		}
		if ( 12 !== strlen( $parts['iv'] ) || 16 !== strlen( $parts['tag'] ) || '' === $parts['ciphertext'] ) {
			throw new \RuntimeException( 'storage_envelope_invalid' );
		}
		$json  = openssl_decrypt( $parts['ciphertext'], 'aes-256-gcm', $this->encryption_key(), OPENSSL_RAW_DATA, $parts['iv'], $parts['tag'], $this->aad() );
		$state = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $state ) ) {
			throw new \RuntimeException( 'storage_decrypt_failed' );
		}
		return $state;
	}

	/**
	 * Read the local state and migrate eligible legacy storage under the lock.
	 *
	 * @throws \RuntimeException If the storage lock, read, decryption or migration fails.
	 * @return array Result of the operation.
	 */
	public function read(): array {
		global $wpdb;
		$this->assert_lock();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Credential state must be fresh under the lock.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->table, $this->option ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'storage_read_failed' );
		}
		$this->assert_lock();
		if ( null === $raw ) {
			$this->encryption_key();
			return array();
		}
		$state = json_decode( $raw, true );
		if ( ! is_array( $state ) ) {
			throw new \RuntimeException( 'storage_corrupt' );
		}
		if ( array_key_exists( 'bytsdk_encrypted', $state ) ) {
			return $this->decode( $state );
		}
		// Migrate the original V010–V015 state in place under the same lock.
		// Reject malformed or partially encrypted records instead of treating them as empty.
		if ( $state && ( ! is_array( $state['binding'] ?? null ) || ! is_string( $state['phase'] ?? null ) || ! is_string( $state['key'] ?? null ) || ! preg_match( '/^[A-F0-9]{32}$/D', $state['key'] ) || ! is_string( $state['token'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $state['token'] ) ) ) {
			throw new \RuntimeException( 'storage_legacy_invalid' );
		}
		// Do not promote unauthenticated legacy cached grants to trusted encrypted grants.
		// Preserve the original activation token and require a fresh authority decision.
		if ( 'active' === ( $state['phase'] ?? '' ) ) {
			unset( $state['verified'] );
			$state['regular_until'] = 0;
			if ( 'authority_unavailable' !== ( $state['code'] ?? '' ) ) {
				$state['next'] = 0;
				$state['code'] = 'storage_migrated';
			}
		}
		$this->write( $state );
		return $state;
	}

	/**
	 * Persist encrypted licensing state without exposing plaintext credentials.
	 *
	 * @param array $state Local licensing state.
	 * @throws \RuntimeException If encryption, the locked database write or lock verification fails.
	 */
	public function write( array $state ): void {
		global $wpdb;
		$this->assert_lock();
		$json = $this->encode( $state );
		// Lock condition is inside the write so a reconnect cannot perform an unlocked mutation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic, non-autoloaded private state under database lock.
		$result = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT %s, %s, %s FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value = %s, autoload = %s', $this->table, $this->option, $json, 'no', $this->lock, $json, 'no' ) );
		if ( false === $result ) {
			throw new \RuntimeException( 'storage_write_failed' );
		}
		$this->assert_lock();
		wp_cache_delete( $this->option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Closely coupled module types retain their existing shared loader.
/** HTTPS transport adapter using the WordPress HTTP API. */
final class WordPressTransport {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Send a credential-bearing JSON POST to the configured HTTPS authority.
	 *
	 * @param string $url    URL to validate or request.
	 * @param array  $fields Request fields to send as JSON.
	 * @return array Result of the operation.
	 */
	public function __invoke( string $url, array $fields ): array {
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 16385,
				'headers'             => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'                => wp_json_encode( $fields ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'      => 0,
				'body'        => '',
				'retry_after' => 0,
			);
		}
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		$delay = 0;
		if ( is_string( $retry ) && ctype_digit( $retry ) ) {
			$delay = min( 86400, (int) $retry );
		} elseif ( is_string( $retry ) && preg_match( '/^[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D', $retry ) ) {
			$date  = strtotime( $retry );
			$delay = false === $date ? 0 : min( 86400, max( 0, $date - time() ) );
		}
		return array(
			'status'      => (int) wp_remote_retrieve_response_code( $response ),
			'body'        => wp_remote_retrieve_body( $response ),
			'retry_after' => $delay,
		);
	}
}
