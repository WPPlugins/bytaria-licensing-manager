<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Site-local licensing administration.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Site-local administration and authenticated licensing operations. */
final class BLMF_Admin {
	/**
	 * Register the site licensing administration menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Licensing Manager', 'bytaria-licensing-manager' ),
			__( 'Licensing Manager', 'bytaria-licensing-manager' ),
			'manage_options',
			'blmf',
			array( __CLASS__, 'page' ),
			'dashicons-admin-network',
			59
		);
	}

	/**
	 * POST values are captured only after the admin-post capability and nonce checks.
	 * Keep mutation input separate from read-only dashboard query parameters.
	 *
	 * @var array
	 */
	private static $verified_post = array();

	/**
	 * Validate an authenticated POST field without silently accepting malformed input.
	 *
	 * @param string $key Key or field identifier for the operation.
	 */
	private static function action_value( $key ) {
		$source = self::$verified_post;
		if ( ! isset( $source[ $key ] ) ) {
			return '';
		}
		if ( ! is_string( $source[ $key ] ) ) {
			return "\0";
		}
		$raw   = $source[ $key ];
		$clean = sanitize_text_field( $raw );
		if ( in_array( $key, array( 'name', 'reference' ), true ) || $raw === $clean ) {
			return $clean;
		}
		// Keep a rejected value distinct from a deliberately empty optional field.
		return "\0";
	}

	/**
	 * Read-only display inputs. This method never performs a state-changing action.
	 * GET-based views, pagination and search must remain usable without a nonce.
	 *
	 * @param string $key Key or field identifier for the operation.
	 */
	private static function query_value( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- GET values only select the authenticated admin display; no mutation occurs here.
		if ( ! isset( $_GET[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- This is a read-only query parameter; mutations are separately authenticated via POST.
		if ( ! is_string( $_GET[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Sanitized admin display filter; no state change.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * Parse a bounded nonnegative decimal integer without overflow.
	 *
	 * @param mixed $value Value to validate or render.
	 * @param int   $max   Inclusive upper bound.
	 */
	private static function integer( $value, $max = PHP_INT_MAX ) {
		if ( ! ctype_digit( $value ) ) {
			return 0;
		}
		$digits = ltrim( $value, '0' );
		$limit  = (string) $max;
		if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			return 0;
		}
		return (int) $digits;
	}

	/**
	 * Read the current user's validated appearance preference.
	 */
	private static function theme() {
		$value = get_user_option( 'blmf_appearance', get_current_user_id() );
		return in_array( $value, array( 'light', 'dark', 'system' ), true ) ? $value : 'system';
	}

	/**
	 * Redirect an administration operation to its result view and terminate the request.
	 *
	 * @param mixed $result Operation result.
	 */
	private static function redirect( $result ) {
		$args = array(
			'page'        => 'blmf',
			'blmf_result' => $result ? 'ok' : 'failed',
		);
		$view = self::action_value( 'blmf_return_view' );
		if ( isset( self::views()[ $view ] ) || in_array( $view, array( 'data', 'support', 'integration' ), true ) ) {
			$args['blmf_view'] = $view;
		}
		if ( is_wp_error( $result ) ) {
			$args['blmf_result'] = 'failed';
			$args['blmf_error']  = $result->get_error_code();
		}
		$url = 'integration' === $view ? add_query_arg( $args, BLMF_Integration::review_url( wp_slash( self::$verified_post ) ) ) : add_query_arg( $args, admin_url( 'admin.php' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render only BLM's successful standalone receipts with its active palette.
	 *
	 * @param string $html  Already escaped internal receipt markup.
	 * @param string $title Display title.
	 */
	public static function receipt( $html, $title ) {
		BLMF_Data::private_headers();
		add_filter(
			'wp_die_handler',
			static function () {
				return array( 'BLMF_Admin', 'receipt_handler' );
			}
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Callers assemble escaped receipt markup; the scoped handler renders it.
		wp_die( $html, $title, array( 'response' => 200 ) );
	}

	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the WordPress wp_die handler callback signature.
	/**
	 * The handler is registered only during a successful BLM receipt response.
	 *
	 * @param string $message Already escaped internal receipt markup.
	 * @param string $title   Display title.
	 * @param array  $args    Callback arguments required by the WordPress handler signature; unused.
	 */
	public static function receipt_handler( $message, $title, $args ) {
		// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		status_header( 200 );
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		wp_enqueue_style( 'blmf-receipt', plugins_url( 'assets/fusion.css', dirname( __DIR__ ) . '/bytaria-licensing-manager.php' ), array(), '1.0.1' );
		$wizard_receipt = 'issue' === self::action_value( 'operation' ) && 'integration' === self::action_value( 'blmf_return_view' );
		if ( $wizard_receipt ) {
			wp_enqueue_script( 'blmf-integration-resume', plugins_url( 'assets/integration-resume.js', dirname( __DIR__ ) . '/bytaria-licensing-manager.php' ), array(), '1.0.1', true );
		}
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head><meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?php echo esc_html( wp_strip_all_tags( $title ) ); ?></title><?php wp_print_styles( array( 'blmf-receipt' ) ); ?></head>
		<body class="blmf-receipt-body" data-theme="<?php echo esc_attr( self::theme() ); ?>"><main class="wrap blmf-fusion blmf-receipt" data-theme="<?php echo esc_attr( self::theme() ); ?>"><h1><?php echo esc_html( wp_strip_all_tags( $title ) ); ?></h1>
		<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Receipt HTML comes only from escaped internal builders. ?>
		<?php echo $message; ?>
		<?php
		if ( $wizard_receipt ) {
			wp_print_scripts( array( 'blmf-integration-resume' ) ); }
		?>
		</main></body></html>
		<?php
		exit;
	}

	/**
	 * Render an escaped receipt using the confirmed transaction result.
	 *
	 * @param array $credential Committed license ID, recovery reference and key.
	 */
	private static function secret( array $credential ) {
		$id    = $credential['license_id'];
		$back  = admin_url( 'admin.php?page=blmf' );
		$label = __( 'Return to dashboard', 'bytaria-licensing-manager' );
		$extra = '';
		switch ( self::action_value( 'operation' ) ) {
			case 'issue':
				$title = __( 'License issued', 'bytaria-licensing-manager' );
				break;
			case 'replace':
				$title = __( 'License key replaced', 'bytaria-licensing-manager' );
				break;
			default:
				$title = __( 'License key recovered', 'bytaria-licensing-manager' );
		}
		if ( 'issue' === self::action_value( 'operation' ) && 'integration' === self::action_value( 'blmf_return_view' ) ) {
			$back  = BLMF_Integration::review_url( wp_slash( self::$verified_post ), $id ) . '#blmf-integration-verify';
			$label = __( 'Continue to step 5: Verify the connection', 'bytaria-licensing-manager' );
			$extra = '<div class="blmf-integration-resume-source" hidden data-blmf-resume-key="' . esc_attr( 'blmf-wizard-resume-' . get_current_user_id() ) . '" data-blmf-admin-url="' . esc_url( admin_url( 'admin.php' ) ) . '" data-blmf-resume-url="' . esc_url( $back ) . '"></div><p>' . esc_html__( 'Product:', 'bytaria-licensing-manager' ) . ' <code>' . esc_html( self::action_value( 'blmf_integration_product' ) ) . '</code></p>';
		}
		self::receipt(
			'<p>' . esc_html__( 'Save these details together in a secure place. This is the committed recovery reference for the displayed key. It can recover the key only while it remains current and eligible for recovery.', 'bytaria-licensing-manager' ) . '</p>' .
			'<p><strong>' . esc_html__( 'License ID:', 'bytaria-licensing-manager' ) . '</strong> <code dir="ltr">' . esc_html( (string) $id ) . '</code></p>' .
			'<p><strong>' . esc_html__( 'License key:', 'bytaria-licensing-manager' ) . '</strong> <code dir="ltr">' . esc_html( $credential['key'] ) . '</code></p>' .
			'<p><strong>' . esc_html__( 'Committed recovery reference:', 'bytaria-licensing-manager' ) . '</strong> <code dir="ltr">' . esc_html( $credential['reference'] ) . '</code></p>' .
			$extra . '<p><a href="' . esc_url( $back ) . '">' . esc_html( $label ) . '</a></p>',
			$title
		);
	}

	/**
	 * Authenticate and dispatch site-local administration actions.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'bytaria-licensing-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'blmf_action' );
		// Capture only recognized scalar fields after both authorization gates.
		self::$verified_post = array();
		foreach ( array( 'operation', 'license_id', 'blmf_return_view', 'operation_ref', 'appearance', 'page_size', 'days', 'confirm', 'name', 'slug', 'product_id', 'max', 'expiry', 'hint', 'renewal_period', 'renewal_days', 'activation_id', 'status', 'reference', 'interval', 'restore_nonce', 'restore_confirm', 'restore_destination', 'blmf_integration_product', 'blmf_integration_platform', 'blmf_integration_prefix', 'blmf_integration_domain', 'blmf_integration_scope', 'blmf_integration_interval' ) as $field ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate scalar shape before unslashing and context-specific sanitization below.
			if ( ! is_string( $_POST[ $field ] ) ) {
				wp_die( esc_html__( 'Invalid request field.', 'bytaria-licensing-manager' ), '', array( 'response' => 400 ) );
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below; retain the raw value only to reject modified protocol fields.
			$raw   = wp_unslash( $_POST[ $field ] );
			$clean = 'restore_destination' === $field ? esc_url_raw( $raw, array( 'http', 'https' ) ) : sanitize_text_field( $raw );
			if ( ! in_array( $field, array( 'name', 'reference' ), true ) && $raw !== $clean ) {
				wp_die( esc_html__( 'Invalid request field.', 'bytaria-licensing-manager' ), '', array( 'response' => 400 ) );
			}
			self::$verified_post[ $field ] = $clean;
		}
		$operation = self::action_value( 'operation' );
		if ( in_array( $operation, array( 'issue', 'replace', 'backup', 'recover', 'recovery_initialize', 'recovery_generate', 'full_backup', 'backup_preview', 'backup_restore' ), true ) && ! is_ssl() ) {
			wp_die( esc_html__( 'HTTPS is required for this operation.', 'bytaria-licensing-manager' ), '', array( 'response' => 403 ) );
		}
		if ( 'verify_schema' === $operation ) {
			self::redirect( BLMF_Core::install( true ) );
		}
		if ( 'finish_cleanup' === $operation && ( ! is_multisite() || current_user_can( 'manage_network_plugins' ) ) ) {
			self::redirect( (bool) get_option( 'blmf_cleanup_pending' ) && BLMF_Data::remove_site_data() );
		}
		if ( ! BLMF_Core::install() ) {
			self::redirect( BLMF_Core::error( 'database_error', 500 ) );
		}
		if ( 'theme' === $operation ) {
			$value = self::action_value( 'appearance' );
			if ( ! in_array( $value, array( 'light', 'dark', 'system' ), true ) ) {
				self::redirect( false );
			}
			update_user_option( get_current_user_id(), 'blmf_appearance', $value );
			self::redirect( self::theme() === $value );
		}
		if ( 'page_size' === $operation ) {
			$value = self::action_value( 'page_size' );
			if ( ! in_array( $value, array( '25', '50', '100' ), true ) ) {
				self::redirect( false );
			}
			update_user_option( get_current_user_id(), 'blmf_page_size', $value );
			self::redirect( (string) get_user_option( 'blmf_page_size' ) === $value );
		}
		if ( 'retention' === $operation ) {
			$days = self::action_value( 'days' );
			if ( '0' !== $days && ! self::integer( $days, 36500 ) ) {
				self::redirect( false );
			}
			update_option( 'blmf_retention_days', (int) $days, false );
			self::redirect( (int) get_option( 'blmf_retention_days', 0 ) === (int) $days );
		}
		if ( 'uninstall' === $operation ) {
			if ( is_multisite() && ! current_user_can( 'manage_network_plugins' ) ) {
				self::redirect( false );
			}
			$confirmation = self::action_value( 'confirm' );
			if ( ! in_array( $confirmation, array( '', 'yes' ), true ) ) {
				self::redirect( false );
			}
			$preference = 'yes' === $confirmation ? 'yes' : 'no';
			update_option( 'blmf_delete_data', $preference, false );
			self::redirect( get_option( 'blmf_delete_data' ) === $preference );
		}
		if ( in_array( $operation, array( 'full_backup', 'backup_preview', 'backup_restore', 'backup_reminders', 'backup_snooze' ), true ) ) {
			self::redirect( BLMF_Backup_Admin::operation( $operation, self::$verified_post ) );
		}
		if ( 'backup' === $operation ) {
			BLMF_Data::backup();
			self::redirect( false );
		}
		if ( in_array( $operation, array( 'recovery_initialize', 'recovery_generate' ), true ) ) {
			self::recovery_action( $operation );
		}
		if ( 'issue' === $operation && 'integration' === self::action_value( 'blmf_return_view' ) && ! BLMF_Integration::valid_test_request( wp_slash( self::$verified_post ) ) ) {
			self::redirect( BLMF_Core::error( 'invalid_integration_test', 400 ) );
		}
		$credential_operation = in_array( $operation, array( 'issue', 'replace', 'recover' ), true );
		$result               = BLMF_Core::transaction(
			static function ( $wpdb ) use ( $operation, $credential_operation ) {
				$products = BLMF_Core::table( 'products' );
				$licenses = BLMF_Core::table( 'licenses' );
				if ( 'product' === $operation ) {
					$name = self::action_value( 'name' );
					$slug = strtolower( self::action_value( 'slug' ) );
					if ( '' === $name || strlen( $name ) > 190 || ! preg_match( '/^[a-z0-9_-]{1,100}$/D', $slug ) ) {
						return false;
					}
					return BLMF_Core::checked(
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Product creation writes to a dedicated licensing table; no WordPress posts API applies.
						$wpdb->insert(
							$products,
							array(
								'name' => $name,
								'slug' => $slug,
							),
							array( '%s', '%s' )
						)
					);
				}
				if ( $credential_operation ) {
					return self::credential_operation( $wpdb, $operation, $products, $licenses );
				}
				return self::manage( $wpdb, $operation, $licenses );
			}
		);
		if ( $credential_operation && is_array( $result ) ) {
			self::secret( $result );
		}
		self::redirect( $result );
	}

	/**
	 * Explicit recovery-vault configuration.
	 *
	 * @param string $operation Requested operation identifier.
	 */
	private static function recovery_action( $operation ) {
		$secret = BLMF_Recovery::secret();
		if ( 'recovery_generate' === $operation ) {
			$result = BLMF_Core::transaction(
				static function ( $db ) use ( $secret ) {
					$status = BLMF_Recovery::status( $db, $secret );
					return false === $secret && BLMF_Recovery::available() && ! $status['initialized'];
				}
			);
			if ( true !== $result ) {
				self::redirect( $result );
			}
			$key  = bin2hex( random_bytes( 32 ) );
			$line = is_multisite()
				? "define( 'BLMF_RECOVERY_KEYS', array( " . get_current_blog_id() . " => '" . $key . "' ) );"
				: "define( 'BLMF_RECOVERY_KEY', '" . $key . "' );";
			self::receipt(
				'<p>' . esc_html__( 'Keep a secure copy of this recovery secret and add the configuration below to wp-config.php before WordPress loads. The plugin does not store the secret. Do not replace an existing recovery secret. On multisite, add this site to the existing mapping without defining the constant a second time.', 'bytaria-licensing-manager' ) . '</p><p><code>' . esc_html( $line ) . '</code></p><p><a href="' . esc_url( admin_url( 'admin.php?page=blmf&blmf_view=data' ) ) . '">' . esc_html__( 'Return to Data and privacy', 'bytaria-licensing-manager' ) . '</a></p>',
				__( 'New recovery secret', 'bytaria-licensing-manager' )
			);
		}
		if ( 'recovery_initialize' === $operation ) {
			self::redirect(
				BLMF_Core::transaction(
					static function ( $db ) use ( $secret ) {
						return BLMF_Recovery::initialize( $db, $secret );
					}
				)
			);
		}
		self::redirect( false );
	}

	/**
	 * Resolve a retry-safe issuance or key replacement using the operation ledger.
	 *
	 * @param wpdb   $db        Database connection for the operation.
	 * @param string $operation Requested operation identifier.
	 * @param string $products  Site-local products table name.
	 * @param string $licenses  Site-local licenses table name.
	 */
	private static function credential_operation( $db, $operation, $products, $licenses ) {
		$reference = strtolower( self::action_value( 'operation_ref' ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $reference ) ) {
			return false;
		}
		$table  = BLMF_Core::table( 'operations' );
		$secret = BLMF_Recovery::secret();
		$marker = BLMF_Recovery::marker( $db );
		$state  = BLMF_Recovery::marker_state( $marker, $secret );
		// A configured vault with the wrong or missing secret must never accept mutations.
		if ( $marker && 'ready' !== $state ) {
			return BLMF_Core::error( $state, 409 );
		}
		$intent = hash(
			'sha256',
			wp_json_encode(
				array(
					$operation,
					self::action_value( 'license_id' ),
					self::action_value( 'product_id' ),
					self::action_value( 'max' ),
					self::action_value( 'expiry' ),
					self::action_value( 'hint' ),
					self::action_value( 'confirm' ),
				)
			)
		);
		if ( 'recover' !== $operation ) {
			// Reserve the reference before writing. Concurrent retries serialize on this unique key.
			BLMF_Core::checked(
				$db->query(
					$db->prepare(
						'INSERT INTO %i (reference, intent_hash, license_id, created_at) VALUES (%s, %s, 0, %s) ON DUPLICATE KEY UPDATE id = id',
						$table,
						$reference,
						$intent,
						BLMF_Core::now()
					)
				)
			);
		}
		$record = BLMF_Core::checked(
			$db->get_row(
				$db->prepare(
					'SELECT id, intent_hash, license_id FROM %i WHERE reference = %s FOR UPDATE',
					$table,
					$reference
				)
			)
		);
		if ( ! $record ) {
			return BLMF_Core::error( 'operation_not_found', 409 );
		}
		if ( 'recover' !== $operation && ! hash_equals( $record->intent_hash, $intent ) ) {
			return BLMF_Core::error( 'operation_conflict', 409 );
		}
		if ( $record->license_id ) {
			$license = BLMF_Core::lock( $record->license_id );
			$key     = BLMF_Recovery::recover( $db, $license, $reference, $secret, $marker );
			if ( ! is_string( $key ) ) {
				return $key;
			}
			return array(
				'license_id' => (int) $record->license_id,
				'reference'  => $reference,
				'key'        => $key,
			);
		}
		if ( 'recover' === $operation ) {
			return false;
		}
		if ( 'ready' !== $state ) {
			return BLMF_Core::error( 'recovery_secret_required', 409 );
		}
		$key = strtoupper( bin2hex( random_bytes( 16 ) ) );
		if ( 'issue' === $operation ) {
			$id = self::issue( $db, $products, $licenses, $key );
		} else {
			$id = self::manage( $db, $operation, $licenses, $key );
		}
		if ( ! $id ) {
			return false;
		}
		BLMF_Core::checked( $db->update( $table, array( 'license_id' => $id ), array( 'id' => $record->id ), array( '%d' ), array( '%d' ) ) );
		if ( false === BLMF_Recovery::save( $db, $id, $reference, $key, $secret ) ) {
			return BLMF_Core::error( 'recovery_crypto_error', 500 );
		}
		return array(
			'license_id' => (int) $id,
			'reference'  => $reference,
			'key'        => $key,
		);
	}

	/**
	 * Create a license and its audit record in the current transaction.
	 *
	 * @param wpdb   $wpdb     Database connection for the operation.
	 * @param string $products Site-local products table name.
	 * @param string $licenses Site-local licenses table name.
	 * @param string $key      Key or field identifier for the operation.
	 */
	private static function issue( $wpdb, $products, $licenses, $key ) {
		$product = self::integer( self::action_value( 'product_id' ) );
		$max     = self::integer( self::action_value( 'max' ), min( PHP_INT_MAX, 4294967295 ) );
		$date    = self::action_value( 'expiry' );
		$expiry  = null;
		if ( '' !== $date ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ) {
				return false;
			}
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date || $date < '1000-01-01' ) {
				return false;
			}
			$expiry = $date . ' 23:59:59';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Issuance checks that the product still exists; stale product existence is unacceptable.
		if ( ! $product || ! $max || ! BLMF_Core::checked( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $products, $product ) ) ) ) {
			return false;
		}
		BLMF_Core::checked(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- License issuance writes to the dedicated licensing table with explicit formats.
			$wpdb->insert(
				$licenses,
				array(
					'product_id'      => $product,
					'key_hash'        => hash( 'sha256', $key ),
					'key_hint'        => substr( $key, -8 ),
					'status'          => 'active',
					'max_activations' => $max,
					'expires_at'      => $expiry,
					'created_at'      => BLMF_Core::now(),
				),
				array( '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
			)
		);
		$id = $wpdb->insert_id;
		BLMF_Core::audit( $id, 'issued' );
		return $id;
	}

	/** Legacy requests without a period retain the annual default. */
	private static function renewal_duration() {
		$period = array_key_exists( 'renewal_period', self::$verified_post ) ? self::action_value( 'renewal_period' ) : '12';
		$days   = self::action_value( 'renewal_days' );
		if ( 'custom' === $period ) {
			$count = self::integer( $days, 3650 );
			return $count ? array( 'days', $count ) : false;
		}
		if ( '' !== $days || ! in_array( $period, array( '1', '3', '6', '12' ), true ) ) {
			return false;
		}
		return array( 'months', (int) $period );
	}

	/**
	 * Extend a valid UTC timestamp, clamping calendar months to their last day.
	 *
	 * @param string $previous Previous UTC expiry.
	 * @param string $now      Current UTC date-time.
	 * @param array  $duration Validated renewal duration.
	 */
	private static function renewal_expiry( $previous, $now, $duration ) {
		$utc = new DateTimeZone( 'UTC' );
		foreach ( array( $previous, $now ) as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) !== 19 || $value < '1000-01-01 00:00:00' ) {
				return false;
			}
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $utc );
			if ( ! $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $value ) {
				return false;
			}
		}
		$base = new DateTimeImmutable( max( $previous, $now ), $utc );
		if ( 'days' === $duration[0] ) {
			$next = $base->add( new DateInterval( 'P' . $duration[1] . 'D' ) );
		} else {
			$first  = $base->setDate( (int) $base->format( 'Y' ), (int) $base->format( 'n' ), 1 );
			$target = $first->add( new DateInterval( 'P' . $duration[1] . 'M' ) );
			$day    = min( (int) $base->format( 'j' ), (int) $target->format( 't' ) );
			$next   = $target->setDate( (int) $target->format( 'Y' ), (int) $target->format( 'n' ), $day );
		}
		$new = $next->format( 'Y-m-d H:i:s' );
		return 19 === strlen( $new ) && $new > $base->format( 'Y-m-d H:i:s' ) ? $new : false;
	}

	/**
	 * Apply a management action to the locked license record.
	 *
	 * @param wpdb   $wpdb      Database connection for the operation.
	 * @param string $operation Requested operation identifier.
	 * @param string $licenses  Site-local licenses table name.
	 * @param string $key       Key or field identifier for the operation.
	 */
	private static function manage( $wpdb, $operation, $licenses, $key = null ) {
		$id  = self::integer( self::action_value( 'license_id' ) );
		$row = $id ? BLMF_Core::lock( $id ) : null;
		if ( ! $row ) {
			return false;
		}
		$activations = BLMF_Core::table( 'activations' );
		$identity    = array( 'id' => $id );
		$confirmed   = 'yes' === self::action_value( 'confirm' );
		if ( 'release' === $operation ) {
			$activation = self::integer( self::action_value( 'activation_id' ) );
			$deleted    = BLMF_Core::checked(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing an activation is an immediate write, not a cacheable read.
				$wpdb->delete(
					$activations,
					array(
						'id'         => $activation,
						'license_id' => $id,
					),
					array( '%d', '%d' )
				)
			);
			return 1 === $deleted && BLMF_Core::audit( $id, 'released' );
		}
		if ( 'status' === $operation ) {
			$status = self::action_value( 'status' );
			if ( 'revoked' === $row->status || ! in_array( $status, array( 'active', 'suspended', 'revoked' ), true ) || ( 'revoked' === $status && ! $confirmed ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- License status is updated immediately to support revocation; caching a write is inapplicable.
			BLMF_Core::checked( $wpdb->update( $licenses, array( 'status' => $status ), $identity, array( '%s' ), array( '%d' ) ) );
			return BLMF_Core::audit( $id, 'status_' . $status );
		}
		if ( 'renew' === $operation ) {
			$reference = self::action_value( 'reference' );
			$duration  = self::renewal_duration();
			if ( ! $duration || strlen( $reference ) < 3 || strlen( $reference ) > 190 ) {
				return BLMF_Core::error( 'invalid_renewal', 400 );
			}
			$previous = BLMF_Core::checked(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Consult the renewal ledger while holding the license row lock.
				$wpdb->get_row(
					$wpdb->prepare(
						'SELECT license_id, previous_expiry, new_expiry, created_at FROM %i WHERE reference = %s',
						BLMF_Core::table( 'renewals' ),
						$reference
					)
				)
			);
			if ( $previous ) {
				if ( (int) $previous->license_id !== $id ) {
					return BLMF_Core::error( 'operation_conflict', 409 );
				}
				// Legacy callers retain the original replay behavior. Explicit durations must match the recorded extension.
				if ( array_key_exists( 'renewal_period', self::$verified_post ) && self::renewal_expiry( $previous->previous_expiry, $previous->created_at, $duration ) !== $previous->new_expiry ) {
					return BLMF_Core::error( 'operation_conflict', 409 );
				}
				return true;
			}
		}
		if ( 'active' !== $row->status ) {
			return false;
		}
		if ( 'replace' === $operation && $confirmed && hash_equals( $row->key_hint, self::action_value( 'hint' ) ) ) {
			BLMF_Core::checked(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key replacement updates stored credential material; caching the update is not applicable.
				$wpdb->update(
					$licenses,
					array(
						'key_hash' => hash( 'sha256', $key ),
						'key_hint' => substr( $key, -8 ),
					),
					$identity,
					array( '%s', '%s' ),
					array( '%d' )
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key replacement invalidates existing activations immediately; no cacheable read is involved.
			BLMF_Core::checked( $wpdb->delete( $activations, array( 'license_id' => $id ), array( '%d' ) ) );
			BLMF_Core::audit( $id, 'key_replaced' );
			return $id;
		}
		if ( 'renew' === $operation && $row->expires_at ) {
			$now = BLMF_Core::now();
			$new = self::renewal_expiry( $row->expires_at, $now, $duration );
			if ( false === $new ) {
				return BLMF_Core::error( 'invalid_renewal', 400 );
			}
			BLMF_Core::checked(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Renewal ledger insertion records idempotency in a dedicated transactional table.
				$wpdb->insert(
					BLMF_Core::table( 'renewals' ),
					array(
						'license_id'      => $id,
						'reference'       => $reference,
						'previous_expiry' => $row->expires_at,
						'new_expiry'      => $new,
						'created_at'      => $now,
					),
					array( '%d', '%s', '%s', '%s', '%s' )
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Renewal updates live expiry information; caching a write is not applicable.
			BLMF_Core::checked( $wpdb->update( $licenses, array( 'expires_at' => $new ), $identity, array( '%s' ), array( '%d' ) ) );
			return BLMF_Core::audit( $id, 'renewed', $reference );
		}
		return false;
	}

	/**
	 * Return the allowed management views and their fixed query definitions.
	 */
	public static function views() {
		return array(
			'products'    => array(
				__( 'Products', 'bytaria-licensing-manager' ),
				array(
					'id'   => __( 'ID', 'bytaria-licensing-manager' ),
					'name' => __( 'Name', 'bytaria-licensing-manager' ),
					'slug' => __( 'Slug', 'bytaria-licensing-manager' ),
				),
				array( 'name', 'slug' ),
				'id',
			),
			'licenses'    => array(
				__( 'Licenses', 'bytaria-licensing-manager' ),
				array(
					'id'              => __( 'ID', 'bytaria-licensing-manager' ),
					'product_id'      => __( 'Product ID', 'bytaria-licensing-manager' ),
					'key_hint'        => __( 'Key suffix', 'bytaria-licensing-manager' ),
					'status'          => __( 'Status', 'bytaria-licensing-manager' ),
					'expires_at'      => __( 'Expiry UTC', 'bytaria-licensing-manager' ),
					'max_activations' => __( 'Activations (used / allowed)', 'bytaria-licensing-manager' ),
				),
				array( 'key_hint', 'status' ),
				'status',
			),
			'activations' => array(
				__( 'Activations', 'bytaria-licensing-manager' ),
				array(
					'id'         => __( 'ID', 'bytaria-licensing-manager' ),
					'license_id' => __( 'License ID', 'bytaria-licensing-manager' ),
					'site_url'   => __( 'Installation URL', 'bytaria-licensing-manager' ),
					'created_at' => __( 'Registered UTC', 'bytaria-licensing-manager' ),
				),
				array( 'site_url' ),
				'license_id',
			),
			'renewals'    => array(
				__( 'Renewals', 'bytaria-licensing-manager' ),
				array(
					'id'              => __( 'ID', 'bytaria-licensing-manager' ),
					'license_id'      => __( 'License ID', 'bytaria-licensing-manager' ),
					'reference'       => __( 'Reference', 'bytaria-licensing-manager' ),
					'previous_expiry' => __( 'Previous expiry UTC', 'bytaria-licensing-manager' ),
					'new_expiry'      => __( 'New expiry UTC', 'bytaria-licensing-manager' ),
					'created_at'      => __( 'Created UTC', 'bytaria-licensing-manager' ),
				),
				array( 'reference' ),
				'license_id',
			),
			'audit'       => array(
				__( 'Audit', 'bytaria-licensing-manager' ),
				array(
					'id'         => __( 'ID', 'bytaria-licensing-manager' ),
					'license_id' => __( 'License ID', 'bytaria-licensing-manager' ),
					'event'      => __( 'Event', 'bytaria-licensing-manager' ),
					'detail'     => __( 'Detail', 'bytaria-licensing-manager' ),
					'created_at' => __( 'Created UTC', 'bytaria-licensing-manager' ),
				),
				array( 'event', 'detail' ),
				'license_id',
			),
		);
	}

	/**
	 * Read a bounded page of records with validated filters and stable ordering.
	 *
	 * @param string $view      Management view identifier.
	 * @param string $search    Search value.
	 * @param string $filter    Selected status filter.
	 * @param int    $page      Requested page number.
	 * @param int    $anchor    Stable pagination anchor.
	 * @param int    $page_size Maximum rows per page.
	 * @param string $search_by Allowed search field.
	 * @param mixed  $product   Product identifier or slug as required by the operation.
	 * @param int    $now       Current time or supplied reference time.
	 */
	public static function records( $view, $search, $filter, $page, $anchor = 0, $page_size = 25, $search_by = 'all', $product = 0, $now = null ) {
		global $wpdb;
		$views = self::views();
		if ( ! isset( $views[ $view ] ) ) {
			return null;
		}
		list( , $columns, $search_columns, $filter_column ) = $views[ $view ];
		$table = BLMF_Core::table( $view );

		// Only fixed SQL templates are composed. Bind every identifier and value once.
		$page_size     = in_array( $page_size, array( 25, 50, 100 ), true ) ? $page_size : 50;
		$now           = $now ?? BLMF_Core::now();
		$search_fields = self::search_fields( $view );
		$search_by     = isset( $search_fields[ $search_by ] ) ? $search_by : 'all';
		$conditions    = array( '1 = 1' );
		$args          = array();
		$add           = static function ( $sql, ...$values ) use ( &$conditions, &$args ) {
			$conditions[] = $sql;
			$args         = array_merge( $args, $values );
		};
		if ( 'licenses' === $view && $product > 0 ) {
			$add( 'product_id = %d', $product );
		}
		if ( '' !== $search ) {
			if ( 'all' === $search_by && preg_match( '/^#([0-9]+)$/D', $search, $id_match ) ) {
				$id = self::integer( $id_match[1] );
				if ( $id ) {
					$add( 'id = %d', $id );
				} else {
					$add( '1 = 0' );
				}
			} elseif ( in_array( $search_by, array( 'id', 'license_id' ), true ) ) {
				$id = self::integer( ltrim( $search, '#' ) );
				if ( $id ) {
					$add( '%i = %d', $search_by, $id );
				} else {
					$add( '1 = 0' );
				}
			} else {
				$matches    = array();
				$match_args = array();
				if ( 'all' === $search_by && self::integer( $search ) ) {
					$matches[]    = 'id = %d';
					$match_args[] = self::integer( $search );
					if ( isset( $search_fields['license_id'] ) ) {
						$matches[]    = 'license_id = %d';
						$match_args[] = self::integer( $search );
					}
				}
				$like = '%' . $wpdb->esc_like( $search ) . '%';
				foreach ( 'all' === $search_by ? $search_columns : array( $search_by ) as $column ) {
					if ( 'licenses' === $view && 'status' === $column ) {
						$matches[]    = "CASE WHEN status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s THEN 'expired' ELSE status END LIKE %s";
						$match_args[] = $now;
					} else {
						$matches[]    = '%i LIKE %s';
						$match_args[] = $column;
					}
					$match_args[] = $like;
				}
				$add( '(' . implode( ' OR ', $matches ) . ')', ...$match_args );
			}
		}
		if ( '' !== $filter ) {
			if ( 'status' === $filter_column && 'expired' === $filter ) {
				$add( "status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s", $now );
			} elseif ( 'status' === $filter_column && in_array( $filter, array( 'expiring_7', 'expiring_30' ), true ) ) {
				$days = 'expiring_7' === $filter ? 7 : 30;
				$end  = ( new DateTimeImmutable( $now, new DateTimeZone( 'UTC' ) ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d H:i:s' );
				$add( "status = 'active' AND expires_at IS NOT NULL AND expires_at > %s AND expires_at <= %s", $now, $end );
			} elseif ( 'status' === $filter_column && 'active' === $filter ) {
				$add( "status = 'active' AND (expires_at IS NULL OR expires_at > %s)", $now );
			} elseif ( 'status' === $filter_column ) {
				$add( '%i = %s', $filter_column, $filter );
			} else {
				$add( '%i = %d', $filter_column, self::integer( $filter ) );
			}
		}
		if ( $anchor > 0 ) {
			$add( 'id <= %d', $anchor );
		}
		$where_sql  = implode( ' AND ', $conditions );
		$fields     = array_keys( $columns );
		$projection = implode( ', ', array_fill( 0, count( $fields ), '%i' ) );
		$prior      = $wpdb->suppress_errors();
		try {
			$count_args  = array_merge( array( $table ), $args );
			$count_query = 'SELECT COUNT(*) FROM %i WHERE ' . $where_sql;
			// These templates use only simple placeholders and fixed SQL fragments.
			// Check the complete dynamic template, not just its literal portions.
			if ( preg_match_all( '/%[ids]/', $count_query ) !== count( $count_args ) ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only fixed predicates; identifiers and values are bound. Live license status cannot use a persistent cache.
			$count     = (int) BLMF_Core::checked( $wpdb->get_var( $wpdb->prepare( $count_query, $count_args ) ) );
			$pages     = max( 1, (int) ceil( $count / $page_size ) );
			$page      = max( 1, min( $page, $pages ) );
			$row_args  = array_merge( $fields, $count_args, array( $page_size, ( $page - 1 ) * $page_size ) );
			$row_query = 'SELECT ' . $projection . ' FROM %i WHERE ' . $where_sql . ' ORDER BY id DESC LIMIT %d OFFSET %d';
			if ( preg_match_all( '/%[ids]/', $row_query ) !== count( $row_args ) ) {
				return null;
			}
			// Projection consists only of %i placeholders for the allowlisted view columns.
			// Predicates are fixed fragments; table, columns, search/filter values and pagination are all bound.
			// The complete placeholder count was checked above. Live licensing records must not be cached.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- False positive: the dynamically built template is passed directly to prepare() with all arguments bound.
			$rows = BLMF_Core::checked( $wpdb->get_results( $wpdb->prepare( $row_query, $row_args ) ) );
			return array(
				'rows'  => $rows,
				'page'  => $page,
				'pages' => $pages,
				'count' => $count,
			);
		} catch ( Throwable $error ) {
			return null;
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Return the permitted search fields for a management view.
	 *
	 * @param string $view Management view identifier.
	 */
	private static function search_fields( $view ) {
		$fields       = array( 'all' => __( 'All searchable fields', 'bytaria-licensing-manager' ) );
		$definition   = self::views()[ $view ];
		$ids          = array(
			'products'    => __( 'Product ID', 'bytaria-licensing-manager' ),
			'licenses'    => __( 'License ID', 'bytaria-licensing-manager' ),
			'activations' => __( 'Activation ID', 'bytaria-licensing-manager' ),
			'renewals'    => __( 'Renewal ID', 'bytaria-licensing-manager' ),
			'audit'       => __( 'Audit record ID', 'bytaria-licensing-manager' ),
		);
		$fields['id'] = $ids[ $view ];
		if ( isset( $definition[1]['license_id'] ) ) {
			$fields['license_id'] = $definition[1]['license_id'];
		}
		foreach ( $definition[2] as $column ) {
			$fields[ $column ] = $definition[1][ $column ];
		}
		return $fields;
	}

	/**
	 * Count current registrations for only the visible page of licenses.
	 * The existing (license_id, site_hash) index supports this bounded query.
	 *
	 * @param array $rows Visible license records.
	 * @return array|null Counts by ID, or null when the counts are unavailable.
	 */
	private static function activation_counts( array $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return array();
		}
		$ids = array_map(
			static function ( $row ) {
				return (int) $row->id;
			},
			$rows
		);
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > 100 || min( $ids ) < 1 ) {
			return null;
		}
		$counts       = array_fill_keys( $ids, 0 );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$prior        = $wpdb->suppress_errors();
		try {
			$query = 'SELECT license_id, COUNT(*) AS used_slots FROM %i WHERE license_id IN (' . $placeholders . ') GROUP BY license_id';
			$args  = array_merge( array( BLMF_Core::table( 'activations' ) ), $ids );
			if ( preg_match_all( '/%[ids]/', $query ) !== count( $args ) ) {
				return null;
			}
			// The dynamic fragment contains only bounded fixed %d placeholders. Check the complete placeholder count and bind all arguments. Current counts cannot be cached.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared fixed SQL fragments, as in records().
			$results = BLMF_Core::checked( $wpdb->get_results( $wpdb->prepare( $query, $args ) ) );
			if ( ! is_array( $results ) ) {
				return null;
			}
			foreach ( $results as $result ) {
				$id = (int) $result->license_id;
				if ( ! isset( $counts[ $id ] ) ) {
					return null;
				}
				$counts[ $id ] = (int) $result->used_slots;
			}
			return $counts;
		} catch ( Throwable $error ) {
			return null;
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Link the actual registered-slot count to an exact license-ID search.
	 *
	 * @param object     $row    Visible license record.
	 * @param array|null $counts Counts for the visible page, or null on error.
	 */
	private static function activation_cell( $row, $counts ) {
		$id   = (int) $row->id;
		$url  = add_query_arg(
			array(
				'page'           => 'blmf',
				'blmf_view'      => 'activations',
				'blmf_search_by' => 'license_id',
				'blmf_search'    => $id,
			),
			admin_url( 'admin.php' )
		);
		$used = isset( $counts[ $id ] ) ? number_format_i18n( $counts[ $id ] ) : __( 'Unavailable', 'bytaria-licensing-manager' );
		/* translators: 1: used slots or unavailable, 2: allowed slots. */
		$text = sprintf( __( '%1$s / %2$s', 'bytaria-licensing-manager' ), $used, number_format_i18n( (int) $row->max_activations ) );
		/* translators: 1: activation count, 2: license ID. */
		$label = sprintf( __( '%1$s — view registered activations for license #%2$s', 'bytaria-licensing-manager' ), $text, $id );
		echo '<td><a class="blmf-activation-count" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( $text ) . '</a></td>';
	}

	/**
	 * Read current products for the administration selector.
	 */
	private static function product_options() {
		global $wpdb;
		$prior = $wpdb->suppress_errors();
		try {
			// Only product identifiers and public admin labels are needed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current custom-table product directory.
			$rows = BLMF_Core::checked( $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i ORDER BY name, id', BLMF_Core::table( 'products' ) ) ) );
		} finally {
			$wpdb->suppress_errors( $prior );
		}
		$options = array( '' => __( 'All products', 'bytaria-licensing-manager' ) );
		foreach ( $rows as $row ) {
			$options[ $row->id ] = $row->name . ' (#' . $row->id . ')';
		}
		return $options;
	}

	/**
	 * Read live aggregate counts for the selected management view.
	 *
	 * @param string $view    Management view identifier.
	 * @param mixed  $product Product identifier or slug as required by the operation.
	 * @param int    $now     Current time or supplied reference time.
	 */
	private static function statistics( $view, $product, $now ) {
		global $wpdb;
		$table = BLMF_Core::table( $view );
		if ( 'licenses' === $view ) {
			$sql = $wpdb->prepare( "SELECT COUNT(*) AS total, COUNT(CASE WHEN status = 'active' AND (expires_at IS NULL OR expires_at > %s) THEN 1 END) AS active, COUNT(CASE WHEN status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s THEN 1 END) AS expired, COUNT(CASE WHEN status = 'suspended' THEN 1 END) AS suspended, COUNT(CASE WHEN status = 'revoked' THEN 1 END) AS revoked FROM %i", $now, $now, $table );
			if ( $product > 0 ) {
				$sql .= $wpdb->prepare( ' WHERE product_id = %d', $product );
			}
		} elseif ( 'activations' === $view ) {
			$sql = $wpdb->prepare( 'SELECT COUNT(*) AS total, COUNT(DISTINCT license_id) AS activated FROM %i', $table );
		} else {
			$sql = $wpdb->prepare( 'SELECT COUNT(*) AS total FROM %i', $table );
		}
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared aggregate over live custom tables, with optional prepared product predicate.
			return BLMF_Core::checked( $wpdb->get_row( $sql, ARRAY_A ) );
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Render an escaped select field with its current selection.
	 *
	 * @param string $name    Name or identifier.
	 * @param string $label   Display label.
	 * @param array  $options Permitted option values and labels.
	 * @param mixed  $current Currently selected value.
	 */
	private static function select_field( $name, $label, $options, $current ) {
		echo '<label class="blmf-field"><span>' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '">';
		self::options( $options, $current );
		echo '</select></label>';
	}

	/**
	 * Format the visible range of a paginated result.
	 *
	 * @param array $data      Pagination result data.
	 * @param int   $page_size Maximum rows per page.
	 */
	private static function record_range( $data, $page_size ) {
		$start = $data['rows'] ? ( $data['page'] - 1 ) * $page_size + 1 : 0;
		$end   = $data['rows'] ? $start + count( $data['rows'] ) - 1 : 0;
		/* translators: 1: first record, 2: last record, 3: matching record count. */
		echo '<p class="blmf-range">' . esc_html( sprintf( __( 'Showing %1$s–%2$s of %3$s matching records', 'bytaria-licensing-manager' ), number_format_i18n( $start ), number_format_i18n( $end ), number_format_i18n( $data['count'] ) ) ) . '</p>';
	}

	/**
	 * Open a nonce-protected administration action form.
	 *
	 * @param string $operation Requested operation identifier.
	 * @param int    $id        Record identifier.
	 */
	private static function form( $operation, $id = 0 ) {
		echo '<form class="blmf-form blmf-form--' . esc_attr( $operation ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="blmf_action"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="license_id" value="' . esc_attr( $id ) . '">';
		echo '<input type="hidden" name="blmf_return_view" value="' . esc_attr( self::query_value( 'blmf_view' ) ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'blmf_action' ) ) . '">';
		wp_referer_field();
		if ( in_array( $operation, array( 'issue', 'replace' ), true ) ) {
			$reference = bin2hex( random_bytes( 16 ) );
			echo '<label class="blmf-field blmf-reference"><span>' . esc_html( 'replace' === $operation ? __( 'Pending recovery reference (save before replacing the key)', 'bytaria-licensing-manager' ) : __( 'Pending recovery reference (save before issuing the license)', 'bytaria-licensing-manager' ) ) . '</span><input name="operation_ref" dir="ltr" readonly value="' . esc_attr( $reference ) . '"></label> ';
		}
	}

	/**
	 * Render an escaped input field for an administration form.
	 *
	 * @param string $name     Name or identifier.
	 * @param string $label    Display label.
	 * @param string $type     Input field type.
	 * @param bool   $required Whether the input is required.
	 * @param mixed  $value    Value to validate or render.
	 */
	private static function field( $name, $label, $type = 'text', $required = true, $value = '' ) {
		echo '<label class="blmf-field"><span>' . esc_html( $label ) . '</span><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';
		if ( $required ) {
			echo ' required';
		}
		echo '></label> ';
	}

	/**
	 * Render the submit button and close the action form.
	 *
	 * @param string $label Display label.
	 */
	private static function button( $label ) {
		echo '<div class="blmf-form-action"><button type="submit" class="button">' . esc_html( $label ) . '</button></div></form>';
	}

	/**
	 * Return the translated license status labels.
	 */
	private static function statuses() {
		return array(
			'active'    => __( 'Active', 'bytaria-licensing-manager' ),
			'suspended' => __( 'Suspended', 'bytaria-licensing-manager' ),
			'revoked'   => __( 'Revoked', 'bytaria-licensing-manager' ),
		);
	}

	/**
	 * Render escaped select options and mark the current value.
	 *
	 * @param array $options Permitted option values and labels.
	 * @param mixed $current Currently selected value.
	 */
	private static function options( $options, $current ) {
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"';
			selected( $value, $current );
			echo '>' . esc_html( $label ) . '</option>';
		}
	}

	/**
	 * Render the authorized licensing dashboard and selected view.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$views = self::views();
		$view  = self::query_value( 'blmf_view' );
		if ( ! isset( $views[ $view ] ) && ! in_array( $view, array( 'data', 'support', 'integration' ), true ) ) {
			$view = 'products';
		}
		echo '<div class="wrap blmf-fusion" data-theme="' . esc_attr( self::theme() ) . '"><header class="blmf-header"><div class="blmf-brand"><h1>' . esc_html__( 'Licensing Manager', 'bytaria-licensing-manager' ) . '</h1><p class="blmf-subtitle">' . esc_html__( 'Manage software products, licenses and activations.', 'bytaria-licensing-manager' ) . '</p></div>';
		self::appearance();
		echo '</header>';
		if ( 'support' !== $view && ! BLMF_Core::install() ) {
			echo '<p role="alert">' . esc_html__( 'The licensing database is unavailable. Check database permissions, InnoDB support and schema migration status.', 'bytaria-licensing-manager' ) . '</p>';
			if ( get_option( 'blmf_cleanup_pending' ) && ( ! is_multisite() || current_user_can( 'manage_network_plugins' ) ) ) {
				self::form( 'finish_cleanup' );
				self::button( __( 'Complete previously authorized data deletion', 'bytaria-licensing-manager' ) );
			}
			echo '</div>';
			return;
		}
		$result = self::query_value( 'blmf_result' );
		if ( '' !== $result ) {
			$errors  = array(
				'operation_not_found'      => __( 'No completed operation matches this recovery reference.', 'bytaria-licensing-manager' ),
				'recovery_secret_required' => __( 'Configure key recovery under Data and privacy. An existing recovery vault requires its original secret.', 'bytaria-licensing-manager' ),
				'recovery_secret_mismatch' => __( 'The recovery secret does not match the vault, or the vault identity is missing. Restore the original secret and, if necessary, the complete database backup. Do not initialize a new vault.', 'bytaria-licensing-manager' ),
				'recovery_crypto_error'    => __( 'Key encryption failed. Credential changes were not saved.', 'bytaria-licensing-manager' ),
				'invalid_integration_test' => __( 'The test license configuration changed or expired. Review the selected product and current expiry. If you already submitted this request, recover using the saved reference before creating a new license.', 'bytaria-licensing-manager' ),
				'invalid_renewal'          => __( 'Choose a valid renewal period, enter custom days only for a custom duration, and provide a valid reference. The resulting expiry must be within the supported date range.', 'bytaria-licensing-manager' ),
				'operation_conflict'       => __( 'This reference is already used for a different operation or renewal. Use a new reference for a new operation.', 'bytaria-licensing-manager' ),
				'credential_unavailable'   => __( 'The key cannot be recovered with this reference. Check the license status and use the reference for its current key before considering replacement.', 'bytaria-licensing-manager' ),
				'commit_unknown'           => __( 'The result of the operation could not be confirmed. Recover the key or retry using the same reference.', 'bytaria-licensing-manager' ),
				'database_busy'            => __( 'The database is temporarily busy. Please retry the operation.', 'bytaria-licensing-manager' ),
				'database_error'           => __( 'The database operation could not be completed.', 'bytaria-licensing-manager' ),
				'backup_secret'            => __( 'Backup verification requires the original BLM recovery secret. Backup creation also requires a matching, initialized vault. For restoration, configure the original secret without initializing a new vault.', 'bytaria-licensing-manager' ),
				'backup_format'            => __( 'The file is not a supported full BLM backup or contains invalid records. Site data exports (JSON) cannot be restored.', 'bytaria-licensing-manager' ),
				'backup_integrity'         => __( 'The backup could not be verified. Check that the file is unmodified and that the original recovery secret is configured. If restoration was attempted, verify the destination before retrying.', 'bytaria-licensing-manager' ),
				'backup_not_empty'         => __( 'Restoration requires an empty licensing database without an initialized recovery vault. Existing data remains unchanged.', 'bytaria-licensing-manager' ),
				'backup_confirmation'      => __( 'The restoration confirmation does not match the verified file or destination. Verify and preview the backup again.', 'bytaria-licensing-manager' ),
				'backup_upload'            => __( 'The backup could not be uploaded. Check the selected file and the upload size limit.', 'bytaria-licensing-manager' ),
				'backup_limits'            => __( 'The backup could not be generated within the supported size, record or encoding limits. Create a consistent database backup instead.', 'bytaria-licensing-manager' ),
				'backup_engine'            => __( 'Restoration requires the WordPress options table and all licensing tables to use InnoDB.', 'bytaria-licensing-manager' ),
				'backup_commit_unknown'    => __( 'The restoration result could not be confirmed. Verify the destination data and recovery vault before retrying. Do not delete any data.', 'bytaria-licensing-manager' ),
				'backup_download'          => __( 'The backup download could not be started. Check the server configuration for unexpected output before retrying.', 'bytaria-licensing-manager' ),
				'duplicate_record'         => __( 'A record with that value already exists.', 'bytaria-licensing-manager' ),
			);
			$error   = self::query_value( 'blmf_error' );
			$message = 'ok' === $result ? __( 'Operation completed.', 'bytaria-licensing-manager' ) : ( $errors[ $error ] ?? __( 'The operation could not be completed.', 'bytaria-licensing-manager' ) );
			echo '<div class="blmf-state blmf-state--' . ( 'ok' === $result ? 'success' : 'error' ) . '" role="' . ( 'ok' === $result ? 'status' : 'alert' ) . '"><strong>' . esc_html( 'ok' === $result ? __( 'Success', 'bytaria-licensing-manager' ) : __( 'Action required', 'bytaria-licensing-manager' ) ) . '</strong><p>' . esc_html( $message ) . '</p></div>';
		}
		echo '<nav class="blmf-nav" aria-label="' . esc_attr__( 'Licensing dashboard', 'bytaria-licensing-manager' ) . '">';
		foreach ( $views + array(
			'integration' => array( __( 'Integration Wizard', 'bytaria-licensing-manager' ) ),
			'data'        => array( __( 'Data and privacy', 'bytaria-licensing-manager' ) ),
			'support'     => array( __( 'Report a bug', 'bytaria-licensing-manager' ) ),
		) as $name => $definition ) {
			echo '<a href="' . esc_url(
				add_query_arg(
					array(
						'page'      => 'blmf',
						'blmf_view' => $name,
					),
					admin_url( 'admin.php' )
				)
			) . '"';
			if ( $view === $name ) {
				echo ' aria-current="page"';
			}
			echo '>' . esc_html( $definition[0] ) . '</a>';
		}
		echo '</nav>';
		if ( 'support' !== $view ) {
			BLMF_Backup_Admin::reminder();
		}
		echo '<main class="blmf-section" aria-labelledby="blmf-view-title">';
		if ( 'data' === $view ) {
			self::data_page();
		} elseif ( 'support' === $view ) {
			self::support_page();
		} elseif ( 'integration' === $view ) {
			BLMF_Integration::page();
		} else {
			self::list_page( $view, $views[ $view ] );
		}
		if ( 'products' === $view ) {
			self::related_plugins();
		}
		echo '</main><footer class="blmf-endpoint"><span>' . esc_html__( 'Activation endpoint', 'bytaria-licensing-manager' ) . '</span><code dir="ltr">' . esc_html( rest_url( 'blmf/v1/activate' ) ) . '</code></footer></div>';
	}

	/** Static, optional links confined to this plugin's own workspace. */
	private static function related_plugins() {
		echo '<aside class="blmf-card blmf-related-plugins" aria-labelledby="blmf-related-title"><h3 id="blmf-related-title">' . esc_html__( 'Discover more from Bytaria', 'bytaria-licensing-manager' ) . '</h3>';
		echo '<p><a href="' . esc_url( 'https://wordpress.org/plugins/bytaria-dynamic-price-quote-calculator/' ) . '">' . esc_html__( 'Bytaria Dynamic Price & Quote Calculator', 'bytaria-licensing-manager' ) . '</a> — ' . esc_html__( 'Build interactive service pricing calculators and estimates.', 'bytaria-licensing-manager' ) . '</p>';
		echo '<p><a href="' . esc_url( 'https://wordpress.org/plugins/bytaria-simple-enquiry/' ) . '">' . esc_html__( 'Bytaria Simple Enquiry', 'bytaria-licensing-manager' ) . '</a> — ' . esc_html__( 'Collect customer enquiries with customizable forms.', 'bytaria-licensing-manager' ) . '</p></aside>';
	}

	/**
	 * Render a management list and its contextual controls.
	 *
	 * @param string $view       Management view identifier.
	 * @param array  $definition Fixed management view definition.
	 */
	private static function list_page( $view, $definition ) {
		list( $label, $columns, , $filter_column ) = $definition;
		$descriptions                              = array(
			'products'    => __( 'Register software products and manage their licensing identifiers.', 'bytaria-licensing-manager' ),
			'licenses'    => __( 'Issue licenses, recover current keys and manage server-side license status. The activation count shows registered slots, not whether the customer is currently using the software.', 'bytaria-licensing-manager' ),
			'activations' => __( 'Registered installations currently occupying activation slots. A registration is not proof of current entitlement or online activity. Release removes the registration; see Audit for activation and release events.', 'bytaria-licensing-manager' ),
			'renewals'    => __( 'Review license renewals and their reference identifiers.', 'bytaria-licensing-manager' ),
			'audit'       => __( 'Review licensing events and administrative changes. Activated and deactivated are client operations; released is an administrator release. Validation requests are not logged here.', 'bytaria-licensing-manager' ),
		);
		echo '<div class="blmf-section-heading"><div><p class="blmf-eyebrow">' . esc_html__( 'WORKSPACE', 'bytaria-licensing-manager' ) . '</p><h2 id="blmf-view-title">' . esc_html( $label ) . '</h2><p class="blmf-description">' . esc_html( $descriptions[ $view ] ) . '</p></div></div>';
		if ( 'products' === $view ) {
			echo '<div class="blmf-card blmf-create-card"><h3>' . esc_html__( 'New product', 'bytaria-licensing-manager' ) . '</h3><p class="blmf-card-help">' . esc_html__( 'Register a product before issuing licenses for it.', 'bytaria-licensing-manager' ) . '</p>';
			self::form( 'product' );
			self::field( 'name', __( 'Name', 'bytaria-licensing-manager' ) );
			self::field( 'slug', __( 'Product slug', 'bytaria-licensing-manager' ) );
			self::button( __( 'Create product', 'bytaria-licensing-manager' ) );
			echo '</div>';
		} elseif ( 'licenses' === $view ) {
			if ( false === BLMF_Recovery::secret() || ! BLMF_Recovery::available() ) {
				echo '<p role="status">' . esc_html__( 'Configure portable key recovery under Data and privacy before issuing or replacing license keys. Existing license validation remains available.', 'bytaria-licensing-manager' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=blmf&blmf_view=data' ) ) . '">' . esc_html__( 'Data and privacy', 'bytaria-licensing-manager' ) . '</a></p>';
			}
			echo '<div class="blmf-cards blmf-license-cards"><div class="blmf-card blmf-create-card"><h3>' . esc_html__( 'New license', 'bytaria-licensing-manager' ) . '</h3><p class="blmf-card-help">' . esc_html__( 'Enter the product ID, specify the activation allowance and set an optional expiry date.', 'bytaria-licensing-manager' ) . '</p>';
			echo '<p class="blmf-card-help">' . esc_html__( 'Issuance and replacement forms generate a new pending reference on each page load. Save it before submitting so you can recover or retry if the response is interrupted. After success, save the committed reference shown on the receipt.', 'bytaria-licensing-manager' ) . '</p>';
			self::form( 'issue' );
			self::field( 'product_id', __( 'Product ID', 'bytaria-licensing-manager' ), 'number' );
			self::field( 'max', __( 'Activation allowance', 'bytaria-licensing-manager' ), 'number' );
			self::field( 'expiry', __( 'Expiry date (UTC; leave blank for lifetime)', 'bytaria-licensing-manager' ), 'date', false );
			self::button( __( 'Issue license', 'bytaria-licensing-manager' ) );
			echo '</div><div class="blmf-card blmf-recovery-card"><h3>' . esc_html__( 'Key recovery', 'bytaria-licensing-manager' ) . '</h3>';
			self::form( 'recover' );
			echo '<p class="blmf-card-help">' . esc_html__( 'Enter the saved reference for the current key. If issuance or replacement was interrupted, use the pending reference saved before submitting.', 'bytaria-licensing-manager' ) . '</p>';
			self::field( 'operation_ref', __( 'Saved recovery reference', 'bytaria-licensing-manager' ) );
			self::button( __( 'Recover current key', 'bytaria-licensing-manager' ) );
			echo '</div></div>';
		}
		echo '<section class="blmf-records" aria-labelledby="blmf-records-title"><div class="blmf-records-heading"><div><p class="blmf-eyebrow">' . esc_html__( 'DIRECTORY', 'bytaria-licensing-manager' ) . '</p><h3 id="blmf-records-title">' . esc_html__( 'Records', 'bytaria-licensing-manager' ) . '</h3></div></div>';
		$search    = substr( self::query_value( 'blmf_search' ), 0, 190 );
		$filter    = self::query_value( 'blmf_filter' );
		$search_by = self::query_value( 'blmf_search_by' );
		$fields    = self::search_fields( $view );
		$search_by = isset( $fields[ $search_by ] ) ? $search_by : 'all';
		$product   = 'licenses' === $view ? self::integer( self::query_value( 'blmf_product' ) ) : 0;
		$sizes     = array(
			25  => '25',
			50  => '50',
			100 => '100',
		);
		$preferred = (int) get_user_option( 'blmf_page_size' );
		$preferred = isset( $sizes[ $preferred ] ) ? $preferred : 50;
		$page_size = self::integer( self::query_value( 'blmf_page_size' ) );
		$page_size = isset( $sizes[ $page_size ] ) ? $page_size : $preferred;
		$now       = BLMF_Core::now();
		$anchor    = self::integer( self::query_value( 'blmf_anchor' ) );
		$data      = self::records( $view, $search, $filter, self::integer( self::query_value( 'blmf_page' ) ), $anchor, $page_size, $search_by, $product, $now );
		if ( ! $anchor && 1 === ( $data['page'] ?? null ) && ! empty( $data['rows'] ) ) {
			$anchor = (int) $data['rows'][0]->id;
		}
		if ( null === $data ) {
			echo '<p role="alert">' . esc_html__( 'The records could not be loaded.', 'bytaria-licensing-manager' ) . '</p></section>';
			return;
		}
		$reset_url = add_query_arg(
			array(
				'page'           => 'blmf',
				'blmf_view'      => $view,
				'blmf_page_size' => $page_size,
			),
			admin_url( 'admin.php' )
		);
		echo '<div class="blmf-directory-tools"><form class="blmf-form blmf-search" method="get"><input type="hidden" name="page" value="blmf"><input type="hidden" name="blmf_view" value="' . esc_attr( $view ) . '">';
		self::select_field( 'blmf_search_by', __( 'Search by', 'bytaria-licensing-manager' ), $fields, $search_by );
		self::field( 'blmf_search', __( 'Search', 'bytaria-licensing-manager' ), 'search', false, $search );
		if ( 'status' === $filter_column ) {
			try {
				self::select_field( 'blmf_product', __( 'Product', 'bytaria-licensing-manager' ), self::product_options(), $product ? $product : '' );
			} catch ( Throwable $error ) {
				echo '<p role="alert">' . esc_html__( 'The products could not be loaded.', 'bytaria-licensing-manager' ) . '</p><input type="hidden" name="blmf_product" value="' . esc_attr( $product ) . '">';
			}
			self::select_field(
				'blmf_filter',
				__( 'Status', 'bytaria-licensing-manager' ),
				array( '' => __( 'All', 'bytaria-licensing-manager' ) ) + self::statuses() + array(
					'expired'     => __( 'Expired', 'bytaria-licensing-manager' ),
					'expiring_7'  => __( 'Expiring within 7 days', 'bytaria-licensing-manager' ),
					'expiring_30' => __( 'Expiring within 30 days', 'bytaria-licensing-manager' ),
				),
				$filter
			);
		} else {
			$filter_label = 'id' === $filter_column ? __( 'Product ID', 'bytaria-licensing-manager' ) : __( 'License ID', 'bytaria-licensing-manager' );
			self::field( 'blmf_filter', $filter_label, 'number', false, $filter );
		}
		self::select_field( 'blmf_page_size', __( 'Records per page', 'bytaria-licensing-manager' ), $sizes, $page_size );
		echo '<a class="button" href="' . esc_url( $reset_url ) . '">' . esc_html__( 'Reset filters', 'bytaria-licensing-manager' ) . '</a>';
		self::button( __( 'Apply filters', 'bytaria-licensing-manager' ) );
		try {
			$stats        = self::statistics( $view, $product, $now );
			$total_labels = array(
				'products'    => __( 'Total products', 'bytaria-licensing-manager' ),
				'licenses'    => __( 'Total licenses', 'bytaria-licensing-manager' ),
				'activations' => __( 'Total activations', 'bytaria-licensing-manager' ),
				'renewals'    => __( 'Total renewals', 'bytaria-licensing-manager' ),
				'audit'       => __( 'Total audit records', 'bytaria-licensing-manager' ),
			);
			$labels       = array(
				'total'     => $total_labels[ $view ],
				'active'    => __( 'Active (not expired)', 'bytaria-licensing-manager' ),
				'expired'   => __( 'Expired', 'bytaria-licensing-manager' ),
				'suspended' => __( 'Suspended', 'bytaria-licensing-manager' ),
				'revoked'   => __( 'Revoked', 'bytaria-licensing-manager' ),
				'activated' => __( 'Licenses with activation records', 'bytaria-licensing-manager' ),
			);
			echo '<div class="blmf-stats"><p>' . esc_html( $product ? __( 'Selected product totals', 'bytaria-licensing-manager' ) : __( 'All records (before search and filters)', 'bytaria-licensing-manager' ) ) . '</p><dl>';
			foreach ( $stats as $key => $count ) {
				echo '<div><dt>' . esc_html( $labels[ $key ] ) . '</dt><dd>' . esc_html( number_format_i18n( (int) $count ) ) . '</dd></div>';
			}
			echo '</dl></div>';
		} catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The statistics could not be loaded.', 'bytaria-licensing-manager' ) . '</p>';
		}
		echo '</div>';
		if ( '' !== $search || '' !== $filter || $product ) {
			echo '<p class="blmf-filter-notice" role="status">' . esc_html__( 'Filters applied.', 'bytaria-licensing-manager' ) . '</p>';
		}
		self::form( 'page_size' );
		self::select_field( 'page_size', __( 'Preferred page size', 'bytaria-licensing-manager' ), $sizes, $page_size );
		self::button( __( 'Save preference', 'bytaria-licensing-manager' ) );
		self::record_range( $data, $page_size );
		$activation_counts = 'licenses' === $view ? self::activation_counts( $data['rows'] ) : array();
		if ( null === $activation_counts ) {
			echo '<p role="alert">' . esc_html__( 'Activation counts could not be loaded. Open the corresponding activation records or retry.', 'bytaria-licensing-manager' ) . '</p>';
		}
		$manage = in_array( $view, array( 'licenses', 'activations' ), true );
		echo '<div class="blmf-table" tabindex="0" role="region" aria-labelledby="blmf-view-title"><table class="widefat striped"><thead><tr>';
		foreach ( $columns as $column => $heading ) {
			echo '<th scope="col" class="' . esc_attr( self::id_class( $column ) ) . '">' . esc_html( $heading ) . '</th>';
		}
		if ( $manage ) {
			echo '<th scope="col">' . esc_html__( 'Manage', 'bytaria-licensing-manager' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['rows'] as $row ) {
			echo '<tr>';
			foreach ( array_keys( $columns ) as $column ) {
				$value = $row->$column;
				if ( 'max_activations' === $column && 'licenses' === $view ) {
					self::activation_cell( $row, $activation_counts );
					continue;
				}
				if ( 'status' === $column ) {
					if ( 'active' === $value && $row->expires_at && $row->expires_at <= $now ) {
						$value = __( 'Expired', 'bytaria-licensing-manager' );
					} else {
						$value = self::statuses()[ $value ] ?? $value;
					}
				} elseif ( 'expires_at' === $column && null === $value ) {
					$value = __( 'Lifetime', 'bytaria-licensing-manager' );
				}
				echo '<td class="' . esc_attr( self::id_class( $column ) ) . '">' . esc_html( (string) $value ) . '</td>';
			}
			if ( $manage ) {
				self::row_actions( $view, $row );
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		if ( ! $data['rows'] ) {
			echo '<p>' . esc_html( 'activations' === $view ? __( 'No registered activations match your filters.', 'bytaria-licensing-manager' ) : __( 'No matching records.', 'bytaria-licensing-manager' ) ) . '</p>';
		}
		self::record_range( $data, $page_size );
		if ( $data['pages'] > 1 ) {
			$args = array(
				'page'           => 'blmf',
				'blmf_view'      => $view,
				'blmf_search'    => $search,
				'blmf_filter'    => $filter,
				'blmf_anchor'    => $anchor,
				'blmf_search_by' => $search_by,
				'blmf_product'   => $product,
				'blmf_page_size' => $page_size,
			);
			$base = add_query_arg( $args, admin_url( 'admin.php' ) ) . '&blmf_page=%#%';
			echo '<nav class="blmf-pagination" aria-label="' . esc_attr__( 'Record pages', 'bytaria-licensing-manager' ) . '">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => $base,
						'format'  => '',
						'current' => $data['page'],
						'total'   => $data['pages'],
						'type'    => 'list',
					)
				)
			);
			echo '</nav><form class="blmf-form blmf-page-jump" method="get">';
			foreach ( $args as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
			/* translators: %s: total pages. */
			echo '<label class="blmf-field"><span>' . esc_html( sprintf( __( 'Go to page (1–%s)', 'bytaria-licensing-manager' ), number_format_i18n( $data['pages'] ) ) ) . '</span><input type="number" name="blmf_page" min="1" max="' . esc_attr( $data['pages'] ) . '" value="' . esc_attr( $data['page'] ) . '" required></label>';
			self::button( __( 'Go', 'bytaria-licensing-manager' ) );
		}
		echo '</section>';
	}

	/**
	 * Return the CSS class used for identifier columns.
	 *
	 * @param string $column Column identifier.
	 */
	private static function id_class( $column ) {
		return in_array( $column, array( 'id', 'product_id', 'license_id' ), true ) ? 'blmf-id' : '';
	}

	/**
	 * Render the permitted controls for the selected record.
	 *
	 * @param string $view Management view identifier.
	 * @param mixed  $row  Record being validated or displayed.
	 */
	private static function row_actions( $view, $row ) {
		echo '<td>';
		if ( 'activations' === $view ) {
			self::form( 'release', $row->license_id );
			echo '<input type="hidden" name="activation_id" value="' . esc_attr( $row->id ) . '">';
			self::button( __( 'Release activation', 'bytaria-licensing-manager' ) );
		} elseif ( 'revoked' !== $row->status ) {
			echo '<details class="blmf-manage"><summary>' . esc_html__( 'Manage', 'bytaria-licensing-manager' ) . '</summary>';
			self::form( 'status', $row->id );
			echo '<label class="blmf-field"><span>' . esc_html__( 'Status', 'bytaria-licensing-manager' ) . '</span><select name="status">';
			self::options( self::statuses(), $row->status );
			echo '</select></label><label><input type="checkbox" name="confirm" value="yes">' . esc_html__( 'I confirm permanent revocation', 'bytaria-licensing-manager' ) . '</label>';
			self::button( __( 'Update status', 'bytaria-licensing-manager' ) );
			if ( 'active' === $row->status ) {
				if ( $row->expires_at ) {
					self::form( 'renew', $row->id );
					self::field( 'reference', __( 'Renewal reference', 'bytaria-licensing-manager' ) );
					echo '<label class="blmf-field"><span>' . esc_html__( 'Renewal period', 'bytaria-licensing-manager' ) . '</span><select name="renewal_period">';
					self::options(
						array(
							'1'      => __( '1 month', 'bytaria-licensing-manager' ),
							'3'      => __( '3 months', 'bytaria-licensing-manager' ),
							'6'      => __( '6 months', 'bytaria-licensing-manager' ),
							'12'     => __( '1 year', 'bytaria-licensing-manager' ),
							'custom' => __( 'Custom duration (days)', 'bytaria-licensing-manager' ),
						),
						'12'
					);
					echo '</select></label><label class="blmf-field"><span>' . esc_html__( 'Custom days (1–3,650; leave empty for presets)', 'bytaria-licensing-manager' ) . '</span><input type="number" name="renewal_days" min="1" max="3650" step="1"></label>';
					echo '<p class="description">' . esc_html__( 'The extension starts at the later of current expiry or current UTC time. Use a new reference for each new renewal; reuse a reference only to retry the same renewal.', 'bytaria-licensing-manager' ) . '</p>';
					self::button( __( 'Renew license', 'bytaria-licensing-manager' ) );
				}
				// The key suffix is intentionally displayed in this administrator-only table.
				self::form( 'replace', $row->id );
				echo '<input type="hidden" name="hint" value="' . esc_attr( $row->key_hint ) . '"><label><input type="checkbox" name="confirm" value="yes" required>' . esc_html__( 'Invalidate the previous key and all activation tokens', 'bytaria-licensing-manager' ) . '</label>';
				self::button( __( 'Replace key', 'bytaria-licensing-manager' ) );
			}
			echo '</details>';
		}
		echo '</td>';
	}

	/**
	 * Render the per-user appearance controls.
	 */
	private static function appearance() {
		self::form( 'theme' );
		echo '<label class="blmf-field"><span>' . esc_html__( 'Appearance', 'bytaria-licensing-manager' ) . '</span><select name="appearance">';
		self::options(
			array(
				'system' => __( 'System', 'bytaria-licensing-manager' ),
				'light'  => __( 'Light', 'bytaria-licensing-manager' ),
				'dark'   => __( 'Dark', 'bytaria-licensing-manager' ),
			),
			self::theme()
		);
		echo '</select></label> ';
		self::button( __( 'Apply', 'bytaria-licensing-manager' ) );
	}

	/**
	 * A user-controlled support route. No data is collected, stored, or sent by this page.
	 * An administrator may copy the limited environment summary into a bug report.
	 */
	private static function support_page() {
		$version     = '1.0.1';
		$environment = sprintf(
			/* translators: 1: plugin version, 2: WordPress version, 3: PHP version, 4: site mode. */
			__(
				'Bytaria Licensing Manager: %1$s
WordPress: %2$s
PHP: %3$s
Multisite: %4$s',
				'bytaria-licensing-manager'
			),
			$version,
			get_bloginfo( 'version' ),
			PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			is_multisite() ? __( 'Yes', 'bytaria-licensing-manager' ) : __( 'No', 'bytaria-licensing-manager' )
		);
		echo '<div class="blmf-section-heading"><div><p class="blmf-eyebrow">' . esc_html__( 'SUPPORT', 'bytaria-licensing-manager' ) . '</p><h2 id="blmf-view-title">' . esc_html__( 'Report a bug', 'bytaria-licensing-manager' ) . '</h2><p class="blmf-description">' . esc_html__( 'Provide details to help reproduce an issue. Reports are sent only by you.', 'bytaria-licensing-manager' ) . '</p></div></div>';
		echo '<div class="blmf-card blmf-support-card"><h3>' . esc_html__( 'Prepare a bug report', 'bytaria-licensing-manager' ) . '</h3>';
		echo '<p>' . esc_html__( 'Include the steps to reproduce the issue, the expected and actual results, and any available error code or approximate time.', 'bytaria-licensing-manager' ) . '</p>';
		echo '<p><a href="' . esc_url( 'https://wordpress.org/support/plugin/bytaria-licensing-manager/' ) . '">' . esc_html__( 'Open the WordPress.org support forum (after publication)', 'bytaria-licensing-manager' ) . '</a></p>';
		echo '<label class="blmf-support-label" for="blmf-support-environment">' . esc_html__( 'Environment details (optional; copy as needed)', 'bytaria-licensing-manager' ) . '</label>';
		echo '<textarea id="blmf-support-environment" class="blmf-support-textarea" readonly rows="4" spellcheck="false">' . esc_textarea( $environment ) . '</textarea>';
		echo '<p class="blmf-support-note">' . esc_html__( 'Review the report before sending. Do not include license keys, activation tokens, recovery secrets, passwords, database backups, full debug logs or customer information. The environment summary excludes site addresses.', 'bytaria-licensing-manager' ) . '</p>';
		echo '<p>' . esc_html__( 'Copy only the details you wish to share. Nothing is sent by this plugin. The support forum is public.', 'bytaria-licensing-manager' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Render recovery vault status and authorized configuration controls.
	 */
	private static function recovery_panel() {
		echo '<div class="blmf-card"><h3>' . esc_html__( 'Portable key recovery', 'bytaria-licensing-manager' ) . '</h3>';
		echo '<p>' . esc_html__( 'The recovery vault encrypts eligible current license keys using a dedicated secret configured in wp-config.php. Keep a full backup and a separate secure copy of the original secret. The site data export (JSON) excludes both the vault and the secret.', 'bytaria-licensing-manager' ) . '</p>';
		$secret = BLMF_Recovery::secret();
		$status = BLMF_Core::transaction(
			static function ( $db ) use ( $secret ) {
				return BLMF_Recovery::status( $db, $secret );
			}
		);
		if ( ! is_array( $status ) ) {
			echo '<p role="alert">' . esc_html__( 'The recovery vault status could not be determined.', 'bytaria-licensing-manager' ) . '</p></div>';
			return;
		}
		if ( ! BLMF_Recovery::available() ) {
			echo '<p role="alert">' . esc_html__( 'Portable key recovery requires the PHP OpenSSL extension with AES-256-GCM support.', 'bytaria-licensing-manager' ) . '</p>';
		} elseif ( 'ready' === $status['state'] ) {
			echo '<div class="blmf-state blmf-state--success" role="status"><strong>' . esc_html__( 'Recovery vault ready', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'The recovery vault is initialized and the configured secret matches.', 'bytaria-licensing-manager' ) . '</p></div>';
			echo '<dl class="blmf-recovery-metrics"><div><dt>' . esc_html__( 'Non-revoked licenses without portable recovery', 'bytaria-licensing-manager' ) . '</dt><dd>' . esc_html( number_format_i18n( $status['missing'] ) ) . '</dd></div></dl>';
			if ( $status['missing'] ) {
				echo '<p role="alert">' . esc_html__( 'Some licenses have no encrypted recovery record. Their existing credentials are unchanged, but their keys cannot be reconstructed. If a key has been lost, reconcile its activations before explicitly replacing it.', 'bytaria-licensing-manager' ) . '</p>';
			} else {
				echo '<p role="status">' . esc_html__( 'All non-revoked licenses have portable recovery records. Create a full backup and keep the original recovery secret separately.', 'bytaria-licensing-manager' ) . '</p>';
			}
		} elseif ( $status['initialized'] ) {
			echo '<div class="blmf-state blmf-state--error" role="alert"><strong>' . esc_html__( 'Recovery secret missing or incorrect', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'Restore the original dedicated recovery secret to resume license issuance, key replacement and key recovery. Existing license validation remains available.', 'bytaria-licensing-manager' ) . '</p></div>';
		} elseif ( 'uninitialized' === $status['state'] ) {
			echo '<div class="blmf-state blmf-state--warning" role="status"><strong>' . esc_html__( 'Recovery vault not initialized', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'A recovery secret is configured. Initialize the vault only for a new installation or a previously uninitialized vault. To restore an existing vault, use its full backup instead.', 'bytaria-licensing-manager' ) . '</p></div>';
			self::form( 'recovery_initialize' );
			self::button( __( 'Initialize recovery vault', 'bytaria-licensing-manager' ) );
		} else {
			echo '<div class="blmf-state blmf-state--warning" role="alert"><strong>' . esc_html__( 'Recovery secret required', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'Configure a dedicated 256-bit recovery secret before issuing or replacing license keys. If restoring an existing vault, configure its original secret instead of generating a new one.', 'bytaria-licensing-manager' ) . '</p></div>';
			if ( is_multisite() ) {
				/* translators: %d: WordPress site ID. */
				echo '<p>' . esc_html( sprintf( __( 'Multisite: add the secret for site ID %d to the BLMF_RECOVERY_KEYS array in wp-config.php. If the array already exists, add an entry; do not define it twice or replace another site\'s secret.', 'bytaria-licensing-manager' ), get_current_blog_id() ) ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Single site: configure BLMF_RECOVERY_KEY in wp-config.php before WordPress loads.', 'bytaria-licensing-manager' ) . '</p>';
			}
			self::form( 'recovery_generate' );
			self::button( __( 'Generate a new recovery secret', 'bytaria-licensing-manager' ) );
		}
		echo '</div>';
	}

	/**
	 * Render site-local backup, retention and recovery settings.
	 */
	private static function data_page() {
		echo '<div class="blmf-section-heading"><div><p class="blmf-eyebrow">' . esc_html__( 'PREFERENCES', 'bytaria-licensing-manager' ) . '</p><h2 id="blmf-view-title">' . esc_html__( 'Data and privacy', 'bytaria-licensing-manager' ) . '</h2><p class="blmf-description">' . esc_html__( 'Manage backups, key recovery, audit retention and uninstall preferences.', 'bytaria-licensing-manager' ) . '</p></div></div>';
		BLMF_Backup_Admin::panel();
		echo '<div class="blmf-cards"><div class="blmf-card"><h3>' . esc_html__( 'Audit retention', 'bytaria-licensing-manager' ) . '</h3>';
		self::form( 'retention' );
		self::field( 'days', __( 'Audit retention (days; 0 retains all entries)', 'bytaria-licensing-manager' ), 'number', true, (string) get_option( 'blmf_retention_days', 0 ) );
		self::button( __( 'Save retention preference', 'bytaria-licensing-manager' ) );
		$status = get_option( 'blmf_retention_status', array() );
		if ( ! empty( $status['time'] ) ) {
			/* translators: 1: UTC timestamp, 2: cleanup state code, 3: number of deleted audit rows. */
			echo '<p>' . esc_html( sprintf( __( 'Last audit cleanup: %1$s UTC (%2$s). Records removed: %3$d.', 'bytaria-licensing-manager' ), $status['time'], $status['status'], $status['deleted'] ) ) . '</p>';
		}
		echo '</div><div class="blmf-card"><h3>' . esc_html__( 'Site data export and schema', 'bytaria-licensing-manager' ) . '</h3>';
		echo '<p>' . esc_html__( 'The site data export (JSON) contains site URLs, references and credential hashes, but excludes the encrypted recovery vault. Store the export securely. For restoration, use a full backup instead.', 'bytaria-licensing-manager' ) . '</p>';
		self::form( 'backup' );
		self::button( __( 'Download site data (JSON)', 'bytaria-licensing-manager' ) );
		self::form( 'verify_schema' );
		self::button( __( 'Verify licensing schema', 'bytaria-licensing-manager' ) );
		echo '</div></div>';
		self::recovery_panel();
		if ( ! is_multisite() || current_user_can( 'manage_network_plugins' ) ) {
			echo '<div class="blmf-card blmf-removal"><h3>' . esc_html__( 'Uninstall preference', 'bytaria-licensing-manager' ) . '</h3>';
			echo '<div class="blmf-state blmf-state--warning"><strong>' . esc_html__( 'Permanent data deletion', 'bytaria-licensing-manager' ) . '</strong><p>' . esc_html__( 'Before enabling this preference, create a full backup and store it securely outside the hosting environment. Keep the recovery secret separately. Uninstalling with this preference enabled permanently removes all licensing tables, including the recovery vault.', 'bytaria-licensing-manager' ) . '</p></div>';
			self::form( 'uninstall' );
			echo '<label><input type="checkbox" name="confirm" value="yes"';
			checked( 'yes', get_option( 'blmf_delete_data' ) );
			echo '>' . esc_html__( 'Permanently delete this site’s licensing data when the plugin is uninstalled', 'bytaria-licensing-manager' ) . '</label> ';
			self::button( __( 'Save uninstall preference', 'bytaria-licensing-manager' ) );
			echo '</div>';
		}
	}
}
