<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Bytaria licensing SDK, version 0.1.7.
 * SPDX-License-Identifier: MIT
 * Copyright (c) 2026 Indrek Rääk
 *
 * Platform-independent entitlement state machine. No network or storage globals.
 *
 * @package Bytaria_Licensing_SDK
 */

namespace Bytaria\LicensingSDK\V017;

interface Storage {
	/**
	 * Execute under an exclusive lock; throw if lock or persistence fails.
	 *
	 * @param callable $callback Callback to execute.
	 */
	public function locked( callable $callback );
	/**
	 * Read the current local licensing state while holding the storage lock.
	 *
	 * @return array Result of the operation.
	 */
	public function read(): array;
	/**
	 * Persist the supplied local licensing state while holding the storage lock.
	 *
	 * @param array $state Local licensing state.
	 */
	public function write( array $state ): void;
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Closely coupled module types retain their existing shared loader.
/** Platform-independent licensing client and entitlement state machine. */
final class Client {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Exclusive state storage adapter.
	 *
	 * @var Storage
	 */
	private $storage;
	/**
	 * HTTP request adapter.
	 *
	 * @var callable
	 */
	private $transport;
	/**
	 * Clock returning UTC epoch seconds.
	 *
	 * @var callable
	 */
	private $clock;
	/**
	 * Configured authority endpoint.
	 *
	 * @var string
	 */
	private $root;
	/**
	 * Registered product slug.
	 *
	 * @var string
	 */
	private $product;
	/**
	 * Installation identity URL.
	 *
	 * @var string
	 */
	private $site;
	/**
	 * Bounded offline grace in seconds.
	 *
	 * @var int
	 */
	private $grace;
	/**
	 * Publisher validation interval in seconds.
	 *
	 * @var int|null
	 */
	private $interval;

	/**
	 * Transport returns ['status'=>int, 'body'=>string, 'retry_after'=>int].
	 *
	 * @param Storage       $storage   Exclusive state storage adapter.
	 * @param callable      $transport Transport returning status, body and retry guidance.
	 * @param string        $root      Licensing authority URL.
	 * @param string        $product   Registered product slug.
	 * @param string        $site      Installation URL.
	 * @param int           $grace     Maximum offline grace in seconds.
	 * @param callable|null $clock     Optional clock returning epoch seconds.
	 * @param int|null      $interval  Optional validation interval in seconds.
	 * @throws \InvalidArgumentException If the operation cannot complete safely.
	 */
	public function __construct( Storage $storage, callable $transport, string $root, string $product, string $site, int $grace = 172800, ?callable $clock = null, ?int $interval = null ) {
		$p = self::url_parts( $root );
		if ( ! is_array( $p ) || 'https' !== ( $p['scheme'] ?? '' ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) || ! preg_match( '~\/blmf/v1/?$~D', $root ) || preg_match( '~[\x00-\x20\x7f\\\\]~', $root ) ) {
			throw new \InvalidArgumentException( 'invalid_authority' );
		}
		if ( ! preg_match( '/^[a-z0-9_-]{1,100}$/D', $product ) || strlen( $site ) > 255 || ! preg_match( '~^https?://[^/?#]+(?:/[^?#]*)?$~D', $site ) || preg_match( '~[\x00-\x20\x7f-\xff\\\\]~', $site ) ) {
			throw new \InvalidArgumentException( 'invalid_identity' );
		}
		$sp = self::url_parts( $site );
		if ( ! is_array( $sp ) || empty( $sp['host'] ) || isset( $sp['user'] ) || isset( $sp['pass'] ) ) {
			throw new \InvalidArgumentException( 'invalid_identity' );
		}
		$this->storage   = $storage;
		$this->transport = $transport;
		$this->clock     = $clock ?? static function () {
			return time();
		};
		$this->root      = rtrim( $root, '/' );
		$this->product   = $product;
		$this->site      = $site;
		$this->grace     = max( 0, min( 172800, $grace ) );
		if ( null !== $interval && ( $interval < 60 || $interval > 86400 ) ) {
			throw new \InvalidArgumentException( 'invalid_validation_interval' );
		}
		$this->interval = $interval;
	}

	/**
	 * Use the WordPress compatibility wrapper when available; the core also runs without WordPress.
	 *
	 * @param string $url URL to validate or request.
	 */
	private static function url_parts( string $url ) {
		if ( function_exists( 'wp_parse_url' ) ) {
			return \wp_parse_url( $url );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone PHP SDK has no WordPress dependency.
		return parse_url( $url );
	}

	/**
	 * Read the current time from the configured clock.
	 *
	 * @return int Result of the operation.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * Return the authority, product and installation identity binding.
	 *
	 * @return array Result of the operation.
	 */
	private function binding(): array {
		return array(
			'root'    => $this->root,
			'product' => $this->product,
			'site'    => $this->site,
		);
	}

	/**
	 * Check whether stored state belongs to this client binding.
	 *
	 * @param array $s Stored local licensing state.
	 * @return bool Result of the operation.
	 */
	private function matches( array $s ): bool {
		return ( $s['binding'] ?? null ) === $this->binding();
	}

	/**
	 * Determine whether the locally verified state permits licensed execution.
	 *
	 * @param array $s   Stored local licensing state.
	 * @param int   $now Current time or supplied reference time.
	 * @return bool Result of the operation.
	 */
	private function entitled( array $s, int $now ): bool {
		return $this->matches( $s ) && 'active' === ( $s['phase'] ?? '' ) && empty( $s['inflight'] ) &&
			is_string( $s['key'] ?? null ) && preg_match( '/^[A-F0-9]{32}$/D', $s['key'] ) &&
			is_string( $s['token'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $s['token'] ) &&
			array_key_exists( 'expiry', $s ) && ( null === $s['expiry'] || is_int( $s['expiry'] ) ) &&
			is_int( $s['verified'] ?? null ) && $now >= $s['verified'] && $now >= $this->clock_floor( $s ) &&
			$now < max( min( $s['regular_until'] ?? 0, $s['verified'] + ( $this->interval ?? 3600 ) ), $s['verified'] + $this->grace ) &&
			( null === ( $s['expiry'] ?? null ) || $now < $s['expiry'] );
	}

	/**
	 * Local high-water mark detects ordinary clock rollback, not hostile state restoration.
	 *
	 * @param array $s Stored local licensing state.
	 * @return int Result of the operation.
	 */
	private function clock_floor( array $s ): int {
		return max( (int) ( $s['observed'] ?? 0 ), (int) ( $s['clock_checkpoint'] ?? 0 ) );
	}

	/**
	 * Calculate the effective next validation time.
	 *
	 * @param array $s Stored local licensing state.
	 * @return int Result of the operation.
	 */
	private function next_check( array $s ): int {
		$next = (int) ( $s['next'] ?? 0 );
		if ( 'verified' === ( $s['code'] ?? '' ) && is_int( $s['verified'] ?? null ) ) {
			return min( $next, $s['verified'] + ( $this->interval ?? 3600 ), is_int( $s['expiry'] ?? null ) ? $s['expiry'] : PHP_INT_MAX );
		}
		if ( 'denied' === ( $s['phase'] ?? '' ) && in_array( $s['code'] ?? '', array( 'license_inactive', 'license_expired', 'activation_limit' ), true ) && is_int( $s['observed'] ?? null ) ) {
			return min( $next, $s['observed'] + ( $this->interval ?? 300 ) );
		}
		return $next;
	}

	/**
	 * Build a public state result without exposing stored credentials.
	 *
	 * @param array       $s    Stored local licensing state.
	 * @param string|null $code Stable machine-readable result code.
	 * @return array Result of the operation.
	 */
	private function result( array $s, ?string $code = null ): array {
		return array(
			'entitled'   => $this->entitled( $s, $this->now() ),
			'state'      => $s['phase'] ?? 'empty',
			'code'       => $code ?? ( $s['code'] ?? 'not_activated' ),
			'expires_at' => $s['expiry'] ?? null,
			'next_check' => $this->next_check( $s ),
		);
	}

	/**
	 * Never return stored credentials to callers. Storage failures fail closed.
	 *
	 * @param callable $callback Callback to execute.
	 * @return array Result of the operation.
	 */
	private function run( callable $callback ): array {
		try {
			return $this->storage->locked( $callback );
		} catch ( \Throwable $e ) {
			return array(
				'entitled'   => false,
				'state'      => 'unavailable',
				'code'       => 'storage_or_lock_unavailable',
				'expires_at' => null,
				'next_check' => 0,
			);
		}
	}

	/**
	 * Activate a key or retry a pending activation safely.
	 *
	 * @param string $key Key or field identifier for the operation.
	 * @return array Result of the operation.
	 */
	public function activate( string $key ): array {
		$key = strtoupper( trim( $key ) );
		if ( ! preg_match( '/^[A-F0-9]{32}$/D', $key ) ) {
			return $this->result( array(), 'invalid_key_format' );
		}
		return $this->run(
			function () use ( $key ) {
				$s = $this->storage->read();
				if ( $s && ( ! $this->matches( $s ) || ! hash_equals( $s['key'] ?? '', $key ) ) ) {
						return array_merge( $this->result( $s, 'reconciliation_required' ), array( 'entitled' => false ) );
				}
				if ( ! $s ) {
					$s = array(
						'binding'  => $this->binding(),
						'key'      => $key,
						'token'    => bin2hex( random_bytes( 32 ) ),
						'phase'    => 'pending',
						'next'     => 0,
						'attempts' => 0,
					);
					$this->storage->write( $s ); // Persist retry secret before sending it.
				}
				if ( in_array( $s['phase'], array( 'revoked', 'releasing', 'reconcile' ), true ) ) {
					return $this->result( $s );
				}
				if ( $this->now() < ( $s['next'] ?? 0 ) && empty( $s['inflight'] ) ) {
					return $this->result( $s );
				}
				return $this->exchange( $s, empty( $s['activated'] ) ? 'activate' : 'validate' );
			}
		);
	}

	/** Call at every protected entry point. Network I/O only when due. */
	public function check(): array {
		return $this->run(
			function () {
				$s = $this->storage->read();
				if ( ! $s || ! $this->matches( $s ) || in_array( $s['phase'] ?? '', array( 'revoked', 'releasing', 'reconcile' ), true ) ) {
						return $this->result( $s, $s && ! $this->matches( $s ) ? 'identity_changed' : null );
				}
				$now = $this->now();
				if ( $now < $this->clock_floor( $s ) || $now < ( $s['verified'] ?? 0 ) ) {
					return $this->result( $s, 'clock_rollback' );
				}
				if ( empty( $s['inflight'] ) && $now < $this->next_check( $s ) ) {
					// Limit extra writes to one per minute of use, under the existing lock.
					if ( 'active' === ( $s['phase'] ?? '' ) && $now - $this->clock_floor( $s ) >= 60 ) {
						$s['clock_checkpoint'] = $now;
						$this->storage->write( $s );
					}
					return $this->result( $s );
				}
				return $this->exchange( $s, empty( $s['activated'] ) ? 'activate' : 'validate' );
			}
		);
	}

	/** Authorized manual validation of existing activation; never creates a new activation. */
	public function validate_now(): array {
		return $this->run(
			function () {
				$s = $this->storage->read();
				if ( ! $s ) {
						return $this->result( $s, 'not_activated' );
				}
				if ( ! $this->matches( $s ) ) {
					return $this->result( $s, 'identity_changed' );
				}
				if ( in_array( $s['phase'] ?? '', array( 'revoked', 'releasing', 'reconcile' ), true ) ) {
					return $this->result( $s );
				}
				if ( empty( $s['activated'] ) ) {
					return $this->result( $s, 'activation_required' );
				}
				$now = $this->now();
				if ( $now < $this->clock_floor( $s ) || $now < ( $s['verified'] ?? 0 ) || $now < ( $s['manual_checked_at'] ?? 0 ) ) {
					return $this->result( $s, 'clock_rollback' );
				}
				// Do not override transport backoff or the authority's Retry-After.
				if ( 'authority_unavailable' === ( $s['code'] ?? '' ) && $now < ( $s['next'] ?? 0 ) ) {
					return $this->result( $s, 'validation_backoff' );
				}
				if ( isset( $s['manual_checked_at'] ) && $now - $s['manual_checked_at'] < 15 ) {
					return $this->result( $s, 'validation_cooldown' );
				}
				// Persist the manual timestamp in the same locked write as the in-flight marker.
				$s['manual_checked_at'] = $now;
				return $this->exchange( $s, 'validate' );
			}
		);
	}

	/**
	 * Return the local licensing snapshot without a remote request.
	 *
	 * @return array Result of the operation.
	 */
	public function status(): array {
		return $this->run(
			function () {
				return $this->result( $this->storage->read() );
			}
		);
	}

	/** Read the local expiry only. No network request; storage may migrate legacy state. */
	public function expiry_reminder(): array {
		$result = $this->run(
			function () {
				$s      = $this->storage->read();
				$now    = $this->now();
				$expiry = $s['expiry'] ?? null;
				if ( ! $this->matches( $s ) || empty( $s['activated'] ) || ! is_int( $expiry ) || $now < $this->clock_floor( $s ) || ! empty( $s['inflight'] ) ) {
						return array( 'level' => 'none' );
				}
				$phase = $s['phase'] ?? '';
				if ( 'active' !== $phase && ! ( 'denied' === $phase && 'license_expired' === ( $s['code'] ?? '' ) ) ) {
					return array( 'level' => 'none' );
				}
				$remaining = $expiry - $now;
				if ( $remaining <= 0 || 'denied' === $phase ) {
					return array(
						'level'      => 'expired',
						'days'       => 0,
						'expires_at' => $expiry,
					);
				}
				$days = (int) ceil( $remaining / 86400 );
				// No original term is returned by v1. Use the observed remaining window.
				$window = $s['reminder_window_at'] ?? ( $s['verified'] ?? $now );
				$level  = $days <= 1 ? 'urgent' : ( $days <= 7 ? 'warning' : ( $days <= 30 && is_int( $window ) && $expiry - $window > 32 * 86400 ? 'info' : 'none' ) );
				return array(
					'level'      => $level,
					'days'       => $days,
					'expires_at' => $expiry,
				);
			}
		);
		return isset( $result['level'] ) ? $result : array( 'level' => 'none' );
	}

	/**
	 * Release the current activation or retry a pending release.
	 *
	 * @return array Result of the operation.
	 */
	public function deactivate(): array {
		return $this->run(
			function () {
				$s = $this->storage->read();
				if ( ! $s ) {
						return $this->result( array(), 'already_deactivated' );
				}
				if ( ! $this->matches( $s ) ) {
					return $this->result( $s, 'reconciliation_required' );
				}
				if ( 'releasing' === $s['phase'] && $this->now() < ( $s['next'] ?? 0 ) && empty( $s['inflight'] ) ) {
					return $this->result( $s );
				}
				$s['phase'] = 'releasing';
				return $this->exchange( $s, 'deactivate' );
			}
		);
	}

	/**
	 * Only after operator confirms release or reconciliation outside this client.
	 *
	 * @param bool $confirmed Whether the old activation was reconciled.
	 * @return array Result of the operation.
	 */
	public function forget_after_reconciliation( bool $confirmed ): array {
		return $this->run(
			function () use ( $confirmed ) {
				if ( ! $confirmed ) {
						return $this->result( $this->storage->read(), 'confirmation_required' );
				}
				$this->storage->write( array() );
				return $this->result( array(), 'credentials_cleared' );
			}
		);
	}

	/**
	 * Send the requested operation and apply the authenticated authority response.
	 *
	 * @param array  $s         Stored local licensing state.
	 * @param string $operation Requested operation identifier.
	 * @return array Result of the operation.
	 */
	private function exchange( array $s, string $operation ): array {
		$now = $this->now();
		if ( $now < $this->clock_floor( $s ) ) {
			return $this->result( $s, 'clock_rollback' );
		}
		$s['observed'] = $now;
		$s['inflight'] = true;
		$this->storage->write( $s ); // Interrupted checks do not silently restore access.
		try {
			$r = call_user_func(
				$this->transport,
				$this->root . '/' . $operation,
				array(
					'license_key'      => $s['key'],
					'product'          => $this->product,
					'site_url'         => $this->site,
					'activation_token' => $s['token'],
				)
			);
		} catch ( \Throwable $e ) {
			$r = array();
		}
		$r             = is_array( $r ) ? $r : array();
		$http          = $r['status'] ?? 0;
		$raw           = $r['body'] ?? '';
		$body          = is_string( $raw ) && strlen( $raw ) <= 16384 ? json_decode( $raw, true ) : null;
		$body          = is_array( $body ) ? $body : array();
		$now           = $this->now();
		$s['inflight'] = false;
		if ( $now < $s['observed'] ) {
			$s['phase'] = 'blocked';
			$s['code']  = 'clock_rollback';
			$this->storage->write( $s );
			return $this->result( $s );
		}
		$s['observed'] = $now;
		if ( 200 === $http && true === ( $body['success'] ?? false ) ) {
			if ( 'deactivate' === $operation && true === ( $body['deactivated'] ?? false ) ) {
				$this->storage->write( array() );
				return $this->result( array(), 'deactivated' );
			}
			if ( 'deactivate' !== $operation && ( $body['product'] ?? null ) === $this->product &&
				( 'validate' === $operation ? true === ( $body['valid'] ?? false ) : ( is_string( $body['activation_token'] ?? null ) && hash_equals( $s['token'], $body['activation_token'] ) ) ) &&
				is_int( $body['check_after_seconds'] ?? null ) && $body['check_after_seconds'] >= 1 && array_key_exists( 'expires_at', $body ) ) {
				$expiry = self::parse_expiry( $body['expires_at'] );
				if ( false !== $expiry ) {
					$s['activated'] = true;
					$s['phase']     = 'active';
					$s['code']      = 'verified';
					// Reset the observed term only when a new expiry is confirmed.
					if ( ! array_key_exists( 'expiry', $s ) || $s['expiry'] !== $expiry || ! isset( $s['reminder_window_at'] ) ) {
						$s['reminder_window_at'] = array_key_exists( 'expiry', $s ) && $s['expiry'] === $expiry ? ( $s['verified'] ?? $now ) : $now;
					}
					$s['verified'] = $now;
					$s['expiry']   = $expiry;
					// v1's one-hour hint is the legacy default. Explicit publisher policy replaces it;
					// expiry, authoritative denials and Retry-After remain independent.
					$interval  = $this->interval ?? min( 3600, $body['check_after_seconds'] );
					$jitter    = null === $this->interval ? min( 300, intdiv( $interval, 10 ) ) : min( $interval - 60, intdiv( $interval, 10 ) );
					$s['next'] = $now + $interval - random_int( 0, $jitter );
					if ( null !== $expiry ) {
						$s['next'] = min( $s['next'], max( $now + 1, $expiry ) );
					}
					$s['regular_until'] = $s['next'];
					$s['attempts']      = 0;
					$this->storage->write( $s );
					return $this->result( $s );
				}
			}
		}
		$code      = is_string( $body['code'] ?? null ) ? $body['code'] : '';
		$denials   = array( 'license_revoked', 'license_inactive', 'license_expired', 'invalid_license', 'invalid_activation', 'invalid_token', 'https_required' );
		$conflicts = array( 'already_activated', 'activation_limit' );
		if ( ( 403 === $http && in_array( $code, $denials, true ) ) || ( 409 === $http && in_array( $code, $conflicts, true ) ) || ( 400 === $http && in_array( $code, array( 'invalid_request', 'rest_invalid_json' ), true ) ) ) {
			$s['phase'] = 'deactivate' === $operation ? 'reconcile' : ( 'license_revoked' === $code ? 'revoked' : ( in_array( $code, array( 'license_inactive', 'license_expired', 'activation_limit' ), true ) ? 'denied' : 'reconcile' ) );
			$s['code']  = $code;
			$s['next']  = $now + ( $this->interval ?? 300 );
			unset( $s['verified'] );
		} else {
			// Only transport/transient responses may preserve a previous verified grant.
			$transient = 0 === $http || 200 === $http || 429 === $http || ( is_int( $http ) && $http >= 500 && $http <= 599 );
			if ( ! $transient ) {
				$s['phase'] = 'reconcile';
				unset( $s['verified'] );
			}
			$s['code']     = $transient ? 'authority_unavailable' : 'unexpected_response';
			$s['attempts'] = min( 7, (int) ( $s['attempts'] ?? 0 ) + 1 );
			$delay         = min( 3600, 30 * ( 2 ** $s['attempts'] ) + random_int( 0, 15 ) );
			$retry         = $r['retry_after'] ?? 0;
			$s['next']     = $now + max( $delay, is_int( $retry ) ? min( 86400, max( 0, $retry ) ) : 0 );
		}
		$this->storage->write( $s );
		return $this->result( $s );
	}

	/**
	 * Server emits UTC SQL datetime or null. Reject loose date parsing.
	 *
	 * @param mixed $value Value to validate or render.
	 */
	private static function parse_expiry( $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date->getTimestamp() : false;
	}
}
