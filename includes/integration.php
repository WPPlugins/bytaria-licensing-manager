<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established module path used by loaders and integration bundles.
/**
 * Integration wizard. Generates source bundles from fixed local templates.
 * Test issuance uses the existing authorized issuance workflow; verification is read-only.
 *
 * @package Bytaria_Licensing_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Guided source bundle configuration, generation and verification. */
final class BLMF_Integration {
	/**
	 * Validate configuration without normalizing invalid values into valid ones.
	 *
	 * @param array  $values Submitted integration configuration.
	 * @param string $root   Licensing authority URL.
	 */
	public static function configuration( array $values, $root ) {
		foreach ( array( 'product', 'platform', 'prefix', 'domain', 'scope' ) as $field ) {
			if ( ! isset( $values[ $field ] ) || ! is_string( $values[ $field ] ) ) {
				return false;
			}
		}
		$minutes = array_key_exists( 'interval', $values ) ? $values['interval'] : '1440';
		if ( ! is_string( $minutes ) || ! in_array( $minutes, array( '1', '5', '15', '30', '60', '180', '360', '720', '1440' ), true ) ) {
			return false;
		}
		if ( ! preg_match( '/^[a-z0-9_-]{1,100}$/D', $values['product'] ) ||
			! preg_match( '/^[a-z][a-z0-9_]{3,30}$/D', $values['prefix'] ) ||
			preg_match( '/^(?:wp_|blmf|bytsdk|wpdb)/D', $values['prefix'] ) ||
			! in_array( $values['platform'], array( 'wordpress', 'php' ), true ) ||
			! in_array( $values['scope'], array( 'all', 'selected' ), true ) ||
			( 'wordpress' === $values['platform'] && ( strlen( $values['domain'] ) > 100 || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $values['domain'] ) ) ) || // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract.
			( 'php' === $values['platform'] && '' !== $values['domain'] && ( strlen( $values['domain'] ) > 100 || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $values['domain'] ) ) ) ) {
			return false;
		}
		if ( ! is_string( $root ) || strlen( $root ) > 512 || preg_match( '~[\x00-\x20\x7f\\\\]~', $root ) || ! filter_var( $root, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$parts = wp_parse_url( $root );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ! preg_match( '~/blmf/v1/?$~D', $parts['path'] ?? '' ) ) {
			return false;
		}
		return array(
			'product'  => $values['product'],
			'platform' => $values['platform'],
			'prefix'   => $values['prefix'],
			'domain'   => $values['domain'],
			'scope'    => $values['scope'],
			'interval' => $minutes,
			'root'     => rtrim( $root, '/' ),
		);
	}

	/**
	 * Exact product existence check; never query license or recovery data.
	 *
	 * @param string $slug Registered product slug.
	 */
	private static function product_exists( $slug ) {
		global $wpdb;
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current registered product slug from its custom table.
			$actual = $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE slug = %s LIMIT 1', BLMF_Core::table( 'products' ), $slug ) );
			return ! $wpdb->last_error && $slug === $actual;
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Resolve the exact registered product, never a partial match.
	 *
	 * @param string $slug Registered product slug.
	 */
	private static function product_id( $slug ) {
		global $wpdb;
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current product identity for test issuance.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, slug FROM %i WHERE slug = %s LIMIT 1', BLMF_Core::table( 'products' ), $slug ) );
			return ! $wpdb->last_error && $row && $slug === $row->slug ? (int) $row->id : 0;
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Build a return URL from non-secret, validated wizard fields only.
	 *
	 * @param array $source Source data for the operation.
	 * @param int   $id     Record identifier.
	 */
	public static function review_url( array $source, $id = 0 ) {
		$config = self::configuration( self::fields( $source ), self::root() );
		return self::configured_review_url( $config, $id );
	}

	/**
	 * Build navigation from the already validated configuration, never the request directly.
	 *
	 * @param array $config Validated integration configuration.
	 * @param int   $id     Record identifier.
	 */
	private static function configured_review_url( $config, $id = 0 ) {
		$args = array(
			'page'      => 'blmf',
			'blmf_view' => 'integration',
		);
		if ( $config ) {
			$args['blmf_integration_review'] = '1';
			foreach ( array( 'product', 'platform', 'prefix', 'domain', 'scope', 'interval' ) as $field ) {
				$args[ 'blmf_integration_' . $field ] = $config[ $field ];
			}
			if ( $id > 0 ) {
				$args['blmf_integration_license'] = (string) $id;
			}
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * A wizard-issued test license must match the reviewed product and displayed policy.
	 *
	 * @param array $source Source data for the operation.
	 */
	public static function valid_test_request( array $source ) {
		$config = self::configuration( self::fields( $source ), self::root() );
		if ( ! $config ) {
			return false;
		}
		$product_id = self::product_id( $config['product'] );
		// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Comparison uses runtime expressions; preserve evaluation order and types.
		return $product_id > 0 && (string) $product_id === ( $source['product_id'] ?? null ) &&
			'1' === ( $source['max'] ?? null ) && gmdate( 'Y-m-d', time() + 7 * 86400 ) === ( $source['expiry'] ?? null );
	}

	/**
	 * Show current activation evidence. Validation is intentionally not logged.
	 *
	 * @param string $product Registered product slug.
	 * @param string $id      Decimal license identifier.
	 */
	public static function evidence( $product, $id ) {
		global $wpdb;
		if ( ! is_string( $product ) || ! preg_match( '/^[a-z0-9_-]{1,100}$/D', $product ) || ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) ) {
			return array( 'state' => 'invalid' );
		}
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current license and activation evidence, never credentials.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT l.status, l.expires_at, p.slug FROM %i l JOIN %i p ON p.id = l.product_id WHERE l.id = %d AND p.slug = %s LIMIT 1', BLMF_Core::table( 'licenses' ), BLMF_Core::table( 'products' ), (int) $id, $product ) );
			if ( $wpdb->last_error ) {
				return array( 'state' => 'unavailable' );
			}
			if ( ! $row || $product !== $row->slug ) {
				return array( 'state' => 'not_found' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bound display to 20 installations and return only non-credential fields.
			$sites = $wpdb->get_results( $wpdb->prepare( 'SELECT site_url, created_at FROM %i WHERE license_id = %d ORDER BY id DESC LIMIT 20', BLMF_Core::table( 'activations' ), (int) $id ) );
			if ( $wpdb->last_error || ! is_array( $sites ) ) {
				return array( 'state' => 'unavailable' );
			}
			$state = 'active' !== $row->status ? 'restricted' : ( $row->expires_at && $row->expires_at <= gmdate( 'Y-m-d H:i:s' ) ? 'expired' : ( $sites ? 'registered' : 'pending' ) );
			return array(
				'state' => $state,
				'sites' => $sites,
			);
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Reuse the normal issue operation, with a disposable dated license and one slot.
	 *
	 * @param array $config Validated integration configuration.
	 */
	private static function test_form( array $config ) {
		$id = self::product_id( $config['product'] );
		if ( ! $id ) {
			return;
		}
		$reference = bin2hex( random_bytes( 16 ) );
		$expiry    = gmdate( 'Y-m-d', time() + 7 * 86400 );
		?>
		<p><strong><?php esc_html_e( 'Selected product:', 'bytaria-licensing-manager' ); ?></strong> <code><?php echo esc_html( $config['product'] ); ?></code></p>
		<p><?php esc_html_e( 'Use an existing disposable license for this product and skip to step 5, or create one below. This is a regular license with one activation slot, expiring at the end of the displayed UTC date. Revoke it after testing; never distribute its key.', 'bytaria-licensing-manager' ); ?></p>
		<form method="post" class="blmf-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blmf_action">
			<input type="hidden" name="operation" value="issue">
			<input type="hidden" name="blmf_return_view" value="integration">
			<input type="hidden" name="product_id" value="<?php echo esc_attr( $id ); ?>">
			<input type="hidden" name="max" value="1">
			<input type="hidden" name="expiry" value="<?php echo esc_attr( $expiry ); ?>">
			<?php wp_nonce_field( 'blmf_action' ); ?>
			<?php foreach ( array( 'product', 'platform', 'prefix', 'domain', 'scope', 'interval' ) as $field ) : ?>
				<input type="hidden" name="<?php echo esc_attr( 'blmf_integration_' . $field ); ?>" value="<?php echo esc_attr( $config[ $field ] ); ?>">
			<?php endforeach; ?>
			<label class="blmf-field"><span><?php esc_html_e( 'Pending recovery reference (save securely before issuing)', 'bytaria-licensing-manager' ); ?></span><input readonly name="operation_ref" dir="ltr" value="<?php echo esc_attr( $reference ); ?>"></label>
			<p><?php esc_html_e( 'Save the pending reference before issuing, in case the receipt is interrupted. Reloading the form creates a new unused reference. After success, save the license ID, key and committed recovery reference from the receipt together.', 'bytaria-licensing-manager' ); ?></p>
			<p><?php esc_html_e( 'Expiry (UTC):', 'bytaria-licensing-manager' ); ?> <code><?php echo esc_html( $expiry ); ?></code></p>

			<div class="blmf-form-action"><button class="button button-primary" type="submit"><?php esc_html_e( 'Issue test license', 'bytaria-licensing-manager' ); ?></button></div>
		</form>
		<?php
	}

	/**
	 * Render the wizard's read-only connection evidence.
	 *
	 * @param array $config Validated integration configuration.
	 * @param int   $id     Record identifier.
	 */
	private static function verification( array $config, $id ) {
		?>
		<form method="get" class="blmf-form" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#blmf-integration-verify' ); ?>">
			<input type="hidden" name="page" value="blmf"><input type="hidden" name="blmf_view" value="integration"><input type="hidden" name="blmf_integration_review" value="1">
			<?php // A different GET URL on each submission forces a new server request even when the license and fragment are unchanged. This value is not a nonce or credential and is not read by the server. ?>
			<input type="hidden" name="blmf_integration_check" value="<?php echo esc_attr( bin2hex( random_bytes( 8 ) ) ); ?>">
			<?php foreach ( array( 'product', 'platform', 'prefix', 'domain', 'scope', 'interval' ) as $field ) : ?>
				<input type="hidden" name="<?php echo esc_attr( 'blmf_integration_' . $field ); ?>" value="<?php echo esc_attr( $config[ $field ] ); ?>">
			<?php endforeach; ?>
			<label class="blmf-field"><span><?php esc_html_e( 'License ID (from the issuance receipt or Licenses)', 'bytaria-licensing-manager' ); ?></span><input name="blmf_integration_license" inputmode="numeric" pattern="[1-9][0-9]{0,17}" maxlength="18" required value="<?php echo esc_attr( $id ); ?>"></label>
			<div class="blmf-form-action"><button class="button" type="submit"><?php esc_html_e( 'Check registered activation', 'bytaria-licensing-manager' ); ?></button></div>
		</form>
		<?php
		if ( '' === $id ) {
			return;
		}
		$result   = self::evidence( $config['product'], $id );
		$messages = array(
			'invalid'     => __( 'Enter a valid numeric license ID from Licenses.', 'bytaria-licensing-manager' ),
			'not_found'   => __( 'No matching license for this product. In Licenses, check the numeric license record ID and its associated product; do not enter a product ID.', 'bytaria-licensing-manager' ),
			'unavailable' => __( 'Database verification unavailable. Retry when the server is ready.', 'bytaria-licensing-manager' ),
			'pending'     => __( 'No activation registered. Activate the license on the test installation first. If activation failed, check the client result, product slug, server URL, HTTPS connectivity and key.', 'bytaria-licensing-manager' ),
			'restricted'  => __( 'The license is not active. Review its status in Licenses.', 'bytaria-licensing-manager' ),
			'expired'     => __( 'The license has expired. Renew it or issue a new test license.', 'bytaria-licensing-manager' ),
			'registered'  => __( 'Activation registered for this active license. Confirm that the installation URL below matches your test installation. This is not proof of fresh validation or correct feature enforcement. Test the client separately.', 'bytaria-licensing-manager' ),
		);
		echo '<div class="blmf-state blmf-state--' . ( 'registered' === $result['state'] ? 'success' : 'error' ) . '" role="status"><strong>' . esc_html__( 'Connection check', 'bytaria-licensing-manager' ) . ' — ' . esc_html( $config['product'] ) . ' / #' . esc_html( $id ) . '</strong><p>' . esc_html( $messages[ $result['state'] ] ) . '</p></div>';
		echo '<p>' . esc_html__( 'Snapshot checked (UTC):', 'bytaria-licensing-manager' ) . ' <code dir="ltr">' . esc_html( gmdate( 'Y-m-d H:i:s' ) ) . '</code></p>';
		foreach ( $result['sites'] ?? array() as $site ) {
			echo '<p><code dir="ltr">' . esc_html( $site->site_url ) . '</code> — ' . esc_html( $site->created_at ) . ' UTC</p>';
		}
	}

	/** Bounded suggestions; any existing exact slug can still be entered. */
	private static function product_suggestions() {
		global $wpdb;
		$prior = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only a bounded set of current product labels.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT slug, name FROM %i ORDER BY id DESC LIMIT 100', BLMF_Core::table( 'products' ) ) );
			return ! $wpdb->last_error && is_array( $rows ) ? $rows : array();
		} finally {
			$wpdb->suppress_errors( $prior );
		}
	}

	/**
	 * Input is non-secret; review is read-only, download is protected separately.
	 *
	 * @param array $source Source data for the operation.
	 */
	private static function fields( array $source ) {
		$out = array();
		foreach ( array( 'product', 'platform', 'prefix', 'domain', 'scope', 'interval' ) as $name ) {
			$key   = 'blmf_integration_' . $name;
			$value = array_key_exists( $key, $source ) ? $source[ $key ] : ( 'interval' === $name ? '1440' : '' );
			if ( ! is_string( $value ) || strlen( $value ) > 100 ) {
				$out[ $name ] = "\0";
				continue;
			}
			$raw          = wp_unslash( $value );
			$clean        = sanitize_text_field( $raw );
			$out[ $name ] = $raw === $clean ? $clean : "\0";
		}
		return $out;
	}

	/**
	 * Return the current site's licensing REST authority URL.
	 */
	private static function root() {
		return rest_url( 'blmf/v1' );
	}

	/**
	 * Bind the download authorization to the exact reviewed configuration and current REST root.
	 *
	 * @param array $config Validated integration configuration.
	 */
	private static function nonce_action( array $config ) {
		return 'blmf_integration_export_' . hash( 'sha256', wp_json_encode( $config ) );
	}

	/** Render the configuration and review stages inside the existing workspace. */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only configuration preview; export has separate nonce/capability gates.
		$values = self::fields( $_GET );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only preview switch.
		$review = isset( $_GET['blmf_integration_review'] ) && '1' === $_GET['blmf_integration_review'];
		$root   = self::root();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only evidence lookup; no mutation.
		$raw_id = isset( $_GET['blmf_integration_license'] ) && is_string( $_GET['blmf_integration_license'] ) ? sanitize_text_field( wp_unslash( $_GET['blmf_integration_license'] ) ) : '';
		$id     = strlen( $raw_id ) <= 18 ? $raw_id : '';
		if ( ! $review ) {
			$values['platform'] = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract.
			$values['scope']    = 'selected';
		}
		$config = $review ? self::configuration( $values, $root ) : false;
		$valid  = $config && self::product_exists( $config['product'] );
		foreach ( $values as $name => $value ) {
			if ( "\0" === $value ) {
				$values[ $name ] = '';
			}
		}
		?>
		<div class="blmf-section-heading"><div><h2 id="blmf-view-title"><?php esc_html_e( 'Integration Wizard', 'bytaria-licensing-manager' ); ?></h2>
		<p class="blmf-description"><?php esc_html_e( 'Connect a separately distributed WordPress plugin or PHP web application to this licensing server. Download ready-to-integrate source, then add it to your own project.', 'bytaria-licensing-manager' ); ?></p></div></div>
		<p><strong><?php esc_html_e( 'Before you begin', 'bytaria-licensing-manager' ); ?></strong> — <?php esc_html_e( 'Back up your source and use a separate test installation with disposable licenses. The wizard does not upload, change or run your software.', 'bytaria-licensing-manager' ); ?></p>
		<p><?php esc_html_e( 'Licensing server URL (included in the generated adapter):', 'bytaria-licensing-manager' ); ?> <code dir="ltr"><?php echo esc_html( $root ); ?></code></p>
		<?php
		if ( ! is_ssl() || ! self::configuration(
			array(
				'product'  => 'example',
				'platform' => 'wordpress',
				'prefix'   => 'example',
				'domain'   => 'example',
				'scope'    => 'selected',
			),
			$root
		) ) :
			?>
			<p role="alert"><?php esc_html_e( 'An HTTPS licensing server with path-based REST routing is required. The current SDK does not support query-string REST routing. Check HTTPS and WordPress permalinks before generating a package.', 'bytaria-licensing-manager' ); ?></p>
				<?php return; ?>
		<?php endif; ?>
		<div class="blmf-integration-wizard" data-blmf-resume-key="<?php echo esc_attr( 'blmf-wizard-resume-' . get_current_user_id() ); ?>" data-blmf-admin-url="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" data-blmf-resume-url="<?php echo $valid ? esc_url( self::configured_review_url( $config, preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) ? (int) $id : 0 ) . ( '' !== $id ? '#blmf-integration-verify' : '#blmf-integration-review-title' ) ) : ''; ?>">
		<?php if ( ! $review ) : ?>
		<p class="blmf-integration-resume" hidden><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=blmf&blmf_view=integration' ) ); ?>"><?php esc_html_e( 'Resume last reviewed integration in this tab', 'bytaria-licensing-manager' ); ?></a></p>
		<?php endif; ?>
		<?php if ( $valid && '' !== $id ) : ?>
		<p><a class="button button-primary" href="#blmf-integration-verify"><?php esc_html_e( 'Continue to connection verification', 'bytaria-licensing-manager' ); ?></a></p>
		<?php endif; ?>
		<section class="blmf-integration-step" aria-labelledby="blmf-integration-config">
		<h3 id="blmf-integration-config"><?php esc_html_e( '1. Choose a product and integration type', 'bytaria-licensing-manager' ); ?></h3>
		<p><?php esc_html_e( 'Register your software in Products, then select or enter its exact product slug here.', 'bytaria-licensing-manager' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=blmf&blmf_view=products' ) ); ?>"><?php esc_html_e( 'Open Products', 'bytaria-licensing-manager' ); ?></a></p>
		<form method="get" class="blmf-form blmf-integration-config" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#blmf-integration-review-title' ); ?>">
			<input type="hidden" name="page" value="blmf">
			<input type="hidden" name="blmf_view" value="integration">
			<input type="hidden" name="blmf_integration_review" value="1">
			<label class="blmf-field"><span><?php esc_html_e( 'Product slug', 'bytaria-licensing-manager' ); ?></span><input name="blmf_integration_product" list="blmf-integration-products" required maxlength="100" pattern="[a-z0-9_\-]+" dir="ltr" value="<?php echo esc_attr( $values['product'] ); ?>" placeholder="my-product"><small><?php esc_html_e( 'Copy the slug from Products (for example my-product), not the name, numeric ID or license key.', 'bytaria-licensing-manager' ); ?></small></label>
			<datalist id="blmf-integration-products">
				<?php foreach ( self::product_suggestions() as $row ) : ?>
					<option value="<?php echo esc_attr( $row->slug ); ?>" label="<?php echo esc_attr( $row->name ); ?>"></option>
				<?php endforeach; ?>
			</datalist>
			<label class="blmf-field"><span><?php esc_html_e( 'Platform', 'bytaria-licensing-manager' ); ?></span><select name="blmf_integration_platform">
				<option value="wordpress" <?php selected( $values['platform'], 'wordpress' ); /* phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract. */ ?>><?php esc_html_e( 'WordPress plugin (license screen included)', 'bytaria-licensing-manager' ); ?></option>
				<option value="php" <?php selected( $values['platform'], 'php' ); ?>><?php esc_html_e( 'PHP web application (core SDK only)', 'bytaria-licensing-manager' ); ?></option>
			</select><small><?php esc_html_e( 'Choose WordPress for a license screen and scheduled validation. PHP web applications need their own HTTPS transport, storage, license screen and scheduler. Native desktop and mobile clients are not included.', 'bytaria-licensing-manager' ); ?></small></label>
			<label class="blmf-field"><span><?php esc_html_e( 'Unique stable PHP prefix (4–31 characters)', 'bytaria-licensing-manager' ); ?></span><input name="blmf_integration_prefix" required maxlength="31" pattern="[a-z][a-z0-9_]{3,30}" dir="ltr" value="<?php echo esc_attr( $values['prefix'] ); ?>" placeholder="myvendor_product"><small><?php esc_html_e( 'Invent a unique prefix such as myvendor_product to identify your integration code and stored credentials. Use 4–31 lowercase letters, digits or underscores, starting with a letter. Do not start with wp_, blmf, bytsdk or wpdb. Keep this prefix unchanged in updates.', 'bytaria-licensing-manager' ); ?></small></label>
			<label class="blmf-field"><span><?php esc_html_e( 'Your plugin text domain (WordPress only)', 'bytaria-licensing-manager' ); ?></span><input name="blmf_integration_domain" maxlength="100" dir="ltr" value="<?php echo esc_attr( $values['domain'] ); ?>" placeholder="my-product"><small><?php esc_html_e( 'Required for WordPress: copy Text Domain from your main plugin file (for example my-product). If absent, check the plugin slug and existing translation calls. Leave empty for general PHP if unused.', 'bytaria-licensing-manager' ); ?></small></label>
			<label class="blmf-field"><span><?php esc_html_e( 'Enforcement scope', 'bytaria-licensing-manager' ); ?></span><select name="blmf_integration_scope">
				<option value="selected" <?php selected( $values['scope'], 'selected' ); ?>><?php esc_html_e( 'Selected licensed features', 'bytaria-licensing-manager' ); ?></option>
				<option value="all" <?php selected( $values['scope'], 'all' ); ?>><?php esc_html_e( 'All commercial functionality', 'bytaria-licensing-manager' ); ?></option>
			</select><small><?php esc_html_e( 'Choose the functionality you intend to protect. You must add the entitlement checks yourself. Keep license settings, unrelated features and customer data accessible.', 'bytaria-licensing-manager' ); ?></small></label>
			<label class="blmf-field"><span><?php esc_html_e( 'Automatic validation interval', 'bytaria-licensing-manager' ); ?></span><select name="blmf_integration_interval">
				<option value="1" <?php selected( $values['interval'], '1' ); ?>><?php esc_html_e( '1 minute — testing only', 'bytaria-licensing-manager' ); ?></option>
				<option value="5" <?php selected( $values['interval'], '5' ); ?>><?php esc_html_e( '5 minutes — testing', 'bytaria-licensing-manager' ); ?></option>
				<option value="15" <?php selected( $values['interval'], '15' ); ?>><?php esc_html_e( '15 minutes', 'bytaria-licensing-manager' ); ?></option>
				<option value="30" <?php selected( $values['interval'], '30' ); ?>><?php esc_html_e( '30 minutes', 'bytaria-licensing-manager' ); ?></option>
				<option value="60" <?php selected( $values['interval'], '60' ); ?>><?php esc_html_e( '1 hour', 'bytaria-licensing-manager' ); ?></option>
				<option value="180" <?php selected( $values['interval'], '180' ); ?>><?php esc_html_e( '3 hours', 'bytaria-licensing-manager' ); ?></option>
				<option value="360" <?php selected( $values['interval'], '360' ); ?>><?php esc_html_e( '6 hours', 'bytaria-licensing-manager' ); ?></option>
				<option value="720" <?php selected( $values['interval'], '720' ); ?>><?php esc_html_e( '12 hours', 'bytaria-licensing-manager' ); ?></option>
				<option value="1440" <?php selected( $values['interval'], '1440' ); ?>><?php esc_html_e( '24 hours — recommended', 'bytaria-licensing-manager' ); ?></option>
			</select><small><?php esc_html_e( 'Choose one minute for controlled tests and a longer interval for distribution (24 hours is recommended for most products). Short intervals increase server load. License changes synchronize at the next successful check; known expiry is enforced locally. Actual timing depends on traffic, scheduling and connectivity. Changing the interval requires distributing an updated bundle.', 'bytaria-licensing-manager' ); ?></small></label>
			<div class="blmf-form-action"><button class="button button-primary" type="submit"><?php esc_html_e( 'Review integration', 'bytaria-licensing-manager' ); ?></button></div>
		</form>
		<details><summary><?php esc_html_e( 'Where do I find the text domain?', 'bytaria-licensing-manager' ); ?></summary><pre dir="ltr"><code>/*
 * Plugin Name: My Product
 * Text Domain: my-product
 */</code></pre><p><?php esc_html_e( 'In this example, enter my-product. The BLM product slug, PHP prefix and plugin text domain need not match.', 'bytaria-licensing-manager' ); ?></p></details>
		<p><?php esc_html_e( 'Do not use this integration to lock functionality included in a WordPress.org directory plugin. Keep the separately distributed licensed product independent.', 'bytaria-licensing-manager' ); ?></p>
		<?php if ( $review && ! $valid ) : ?>
			<p role="alert"><?php esc_html_e( 'The integration could not be reviewed. Check that the product slug exists, the prefix follows the rules, and the WordPress text domain is filled in correctly.', 'bytaria-licensing-manager' ); ?></p>
		<?php endif; ?>
		</section>
		<?php if ( $valid ) : ?>
			<section class="blmf-integration-step" aria-labelledby="blmf-integration-review-title">
			<h3 id="blmf-integration-review-title"><?php esc_html_e( '2. Review and download', 'bytaria-licensing-manager' ); ?></h3>
			<p><?php esc_html_e( 'Product:', 'bytaria-licensing-manager' ); ?> <code><?php echo esc_html( $config['product'] ); ?></code> · <?php esc_html_e( 'SDK:', 'bytaria-licensing-manager' ); ?> <code>0.1.7</code></p>
			<p><?php esc_html_e( 'Automatic validation interval (minutes):', 'bytaria-licensing-manager' ); ?> <code><?php echo esc_html( $config['interval'] ); ?></code></p>
			<p><?php esc_html_e( 'PHP prefix:', 'bytaria-licensing-manager' ); ?> <code><?php echo esc_html( $config['prefix'] ); ?></code> · <?php esc_html_e( 'Scope:', 'bytaria-licensing-manager' ); ?> <?php echo 'all' === $config['scope'] ? esc_html__( 'All commercial functionality', 'bytaria-licensing-manager' ) : esc_html__( 'Selected licensed features', 'bytaria-licensing-manager' ); ?></p>
			<p><?php esc_html_e( 'The integration bundle and copyable examples are MIT-licensed. Keep the copyright and permission notice from the downloaded LICENSE.txt with redistributed copies or substantial portions.', 'bytaria-licensing-manager' ); ?></p>
			<p><?php esc_html_e( 'Download the ZIP below. It contains the configured adapter, SDK, START-HERE.txt and protocol documentation, but no license key, activation token, recovery secret or customer data.', 'bytaria-licensing-manager' ); ?></p>
			<?php if ( 'wordpress' === $config['platform'] ) : /* phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract. */ ?>
				<p><?php esc_html_e( 'After downloading, follow step 3 to place the integration folder in your plugin. Copy these two setup lines into its main PHP file after the direct-access guard:', 'bytaria-licensing-manager' ); ?></p>
				<div class="blmf-integration-code"><pre dir="ltr"><code id="blmf-integration-loader"><?php echo esc_html( "require_once __DIR__ . '/" . $config['prefix'] . "-blm-integration/license.php';\n" . $config['prefix'] . '_blm_register( __FILE__ );' ); ?></code></pre>
				<button type="button" class="button blmf-integration-copy" data-blmf-copy="blmf-integration-loader" hidden><?php esc_html_e( 'Copy setup code', 'bytaria-licensing-manager' ); ?></button></div>
				<p><?php esc_html_e( 'The adapter adds a license screen and scheduled validation. It does not protect your functions automatically: add the entitlement check to every protected entry point.', 'bytaria-licensing-manager' ); ?></p>
				<p><?php esc_html_e( 'Example: place this guard inside a licensed shortcode callback, before performing the calculation or other licensed work.', 'bytaria-licensing-manager' ); ?></p>
				<div class="blmf-integration-code"><pre dir="ltr"><code id="blmf-integration-guard"><?php echo esc_html( 'if ( ! ' . $config['prefix'] . "_blm_allowed() ) {\n    return esc_html__( 'License required', '" . $config['domain'] . "' );\n}" ); ?></code></pre>
				<button type="button" class="button blmf-integration-copy" data-blmf-copy="blmf-integration-guard" hidden><?php esc_html_e( 'Copy example guard', 'bytaria-licensing-manager' ); ?></button></div>
				<details>
				<summary><?php esc_html_e( 'More protection examples: REST, AJAX and background tasks', 'bytaria-licensing-manager' ); ?></summary>
				<p><?php esc_html_e( 'Use only the example that matches the return type and execution path you are protecting. Insert it inside the relevant callback, before licensed work, never at the top level of the plugin. Preserve existing authentication, nonce and capability checks.', 'bytaria-licensing-manager' ); ?></p>
				<?php
				$gate     = 'if ( ! ' . $config['prefix'] . '_blm_allowed() ) {';
				$examples = array(
					'rest' => array(
						__( 'REST API: inside the route callback, after existing permission checks. Returns a WP_Error with HTTP 403.', 'bytaria-licensing-manager' ),
						$gate . "\n\treturn new WP_Error(\n\t\t'license_required',\n\t\t__( 'License required', '" . $config['domain'] . "' ),\n\t\tarray( 'status' => 403 )\n\t);\n}",
					),
					'ajax' => array(
						__( 'AJAX: inside the handler, after its existing nonce and capability checks. Sends a JSON error with HTTP 403.', 'bytaria-licensing-manager' ),
						$gate . "\n\twp_send_json_error( array( 'code' => 'license_required' ), 403 );\n}",
					),
					'cron' => array(
						__( 'Background task: inside a scheduled job that returns no value, before licensed work. Do not skip maintenance or cleanup needed by the customer.', 'bytaria-licensing-manager' ),
						$gate . "\n\treturn;\n}",
					),
				);
				foreach ( $examples as $type => $example ) :
					$code_id = 'blmf-integration-' . $type;
					?>
					<p><?php echo esc_html( $example[0] ); ?></p>
					<div class="blmf-integration-code"><pre dir="ltr"><code id="<?php echo esc_attr( $code_id ); ?>"><?php echo esc_html( $example[1] ); ?></code></pre>
					<button type="button" class="button blmf-integration-copy" data-blmf-copy="<?php echo esc_attr( $code_id ); ?>" hidden><?php esc_html_e( 'Copy protection code', 'bytaria-licensing-manager' ); ?></button></div>
				<?php endforeach; ?>
				<p><?php esc_html_e( 'For namespaced code, prefix the generated entitlement function with a backslash to call it in the global namespace. Adapt the example to your code; do not paste it outside a function.', 'bytaria-licensing-manager' ); ?></p>
				</details>
				<p class="blmf-integration-copy-status" role="status" aria-live="polite" data-blmf-copied-label="<?php echo esc_attr( __( 'Copied!', 'bytaria-licensing-manager' ) ); ?>" data-blmf-copied="<?php echo esc_attr( __( 'Code copied.', 'bytaria-licensing-manager' ) ); ?>" data-blmf-copy-failed="<?php echo esc_attr( __( 'Copy failed. Select and copy the code manually.', 'bytaria-licensing-manager' ) ); ?>"></p>
			<?php else : ?>
				<p><?php esc_html_e( 'The PHP bundle includes a configured client factory. Follow START-HERE.txt to implement persistent, locked storage, secure HTTPS transport, a canonical HTTP(S) installation URL, a license screen and scheduled validation.', 'bytaria-licensing-manager' ); ?></p>
			<?php endif; ?>
			<form method="post" class="blmf-form blmf-integration-download" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="blmf_integration_export">
				<?php wp_nonce_field( self::nonce_action( $config ) ); ?>
				<?php foreach ( $values as $name => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( 'blmf_integration_' . $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
				<?php endforeach; ?>
				<p><label><input type="checkbox" name="blmf_integration_confirm" value="1" required> <?php esc_html_e( 'I understand this is a source bundle, not an installable plugin or automatic enforcement solution.', 'bytaria-licensing-manager' ); ?></label></p>

			<div class="blmf-form-action"><button class="button button-primary" type="submit"><?php esc_html_e( 'Download integration ZIP', 'bytaria-licensing-manager' ); ?></button></div>
			</form>
			</section>
			<section class="blmf-integration-step" aria-labelledby="blmf-integration-install">
			<h3 id="blmf-integration-install"><?php esc_html_e( '3. Integrate your software', 'bytaria-licensing-manager' ); ?></h3>
			<p><?php esc_html_e( 'Work on a copy of your project. Extract the integration ZIP, keep its generated folder intact and read START-HERE.txt before editing.', 'bytaria-licensing-manager' ); ?></p>
			<?php if ( 'wordpress' === $config['platform'] ) : /* phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract. */ ?>
			<pre dir="ltr"><?php echo esc_html( "your-plugin/\n  main-plugin.php\n  " . $config['prefix'] . "-blm-integration/\n    license.php\n    sdk/\n    START-HERE.txt" ); ?></pre>
			<p><?php esc_html_e( 'Place the entire generated folder next to your main plugin PHP file, as shown above. The integration ZIP is not a standalone WordPress plugin.', 'bytaria-licensing-manager' ); ?></p>
			<details><summary><?php esc_html_e( 'Before and after: where to insert the setup and shortcode code', 'bytaria-licensing-manager' ); ?></summary>
			<p><?php esc_html_e( 'Before: locate the existing direct-access guard. Do not add a second PHP opening tag.', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}" ); ?></code></pre>
			<p><?php esc_html_e( 'After: insert both setup lines directly after the closing brace of the guard, at file level.', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nrequire_once __DIR__ . '/" . $config['prefix'] . "-blm-integration/license.php';\n" . $config['prefix'] . '_blm_register( __FILE__ );' ); ?></code></pre>
			<p><?php esc_html_e( 'Before: example shortcode callback. Your own function and shortcode names will differ.', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( "add_shortcode( 'example', static function () {\n\treturn esc_html( (string) example_calculate() );\n} );" ); ?></code></pre>
			<p><?php esc_html_e( 'After: add the check inside the callback, before calling the licensed function. Do not replace your existing function or shortcode with this illustration.', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( "add_shortcode( 'example', static function () {\n\tif ( ! " . $config['prefix'] . "_blm_allowed() ) {\n\t\treturn esc_html__( 'License required', '" . $config['domain'] . "' );\n\t}\n\treturn esc_html( (string) example_calculate() );\n} );" ); ?></code></pre>
			</details>
			<p><?php esc_html_e( 'Repackage your modified plugin: ZIP the original plugin folder containing its main PHP file and the integration folder. Do not ZIP its outer extraction folder. Install and activate that ZIP on a disposable WordPress site via Plugins > Add New > Upload Plugin.', 'bytaria-licensing-manager' ); ?></p>
			<h4><?php esc_html_e( 'Configure the client installation before activation', 'bytaria-licensing-manager' ); ?></h4>
			<p><?php esc_html_e( 'On the test site, define a dedicated client storage key in wp-config.php before WordPress loads. Generate a random 64-character hexadecimal string with PHP:', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( 'php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"' ); ?></code></pre>
			<p><?php esc_html_e( 'Replace the placeholder below with the generated value. If BYTARIA_LICENSE_STORAGE_KEY is already configured on this site, preserve it and do not define it again. Keep the key backed up separately; do not distribute it or use the licensing server recovery secret.', 'bytaria-licensing-manager' ); ?></p>
			<pre dir="ltr"><code><?php echo esc_html( "define( 'BYTARIA_LICENSE_STORAGE_KEY', 'YOUR_GENERATED_HEX_KEY' );" ); ?></code></pre>
			<p><?php esc_html_e( 'On that WordPress test site, open Tools and select:', 'bytaria-licensing-manager' ); ?> <strong><?php echo esc_html( sprintf( /* translators: %s: product slug. */ __( 'License: %s', 'bytaria-licensing-manager' ), $config['product'] ) ); ?></strong>. <?php esc_html_e( 'Check the product and server shown. Before entering a license, verify that licensed functionality is restricted and unrelated functionality still works.', 'bytaria-licensing-manager' ); ?></p>
			<p><?php esc_html_e( 'Initialize the integration once in the main plugin file. For modular or namespaced code, call the global entitlement function at each protected entry point. Preserve nonce, capability and REST permission checks. Do not rely on hiding UI elements or on cached protected output. Keep license management and data export available.', 'bytaria-licensing-manager' ); ?></p>
			<?php else : ?>
			<p><?php esc_html_e( 'Configure the client factory using the PHP guide. Install your integrated application on a disposable HTTPS test installation and implement secure credential storage, activation, validation, release and entitlement checks. Test protected functionality without a license before continuing.', 'bytaria-licensing-manager' ); ?></p>
			<?php endif; ?>
			</section>
			<section class="blmf-integration-step" aria-labelledby="blmf-integration-test">
			<h3 id="blmf-integration-test"><?php esc_html_e( '4. Prepare a test license', 'bytaria-licensing-manager' ); ?></h3>
			<p><?php esc_html_e( 'Before issuing a license, configure the recovery vault on this licensing server under Data and privacy.', 'bytaria-licensing-manager' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=blmf&blmf_view=data' ) ); ?>"><?php esc_html_e( 'Open Data and privacy', 'bytaria-licensing-manager' ); ?></a></p>
			<?php self::test_form( $config ); ?>
			</section>
			<section class="blmf-integration-step" aria-labelledby="blmf-integration-verify">
			<h3 id="blmf-integration-verify"><?php esc_html_e( '5. Verify the connection', 'bytaria-licensing-manager' ); ?></h3>
			<p><?php esc_html_e( 'On the test installation, enter the license key in your software and activate it. Return here, enter the numeric license ID from the receipt or Licenses (not the product ID, key or recovery reference), and click Check registered activation to request a fresh server lookup. The result is a snapshot, not an automatic live feed.', 'bytaria-licensing-manager' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=blmf&blmf_view=licenses' ) ); ?>"><?php esc_html_e( 'Open Licenses', 'bytaria-licensing-manager' ); ?></a></p>
			<?php if ( 'wordpress' === $config['platform'] ) : /* phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract. */ ?>
			<p><?php esc_html_e( 'For the generated WordPress adapter, use Activate / retry on the license screen, then Validate now. To transfer or release a license, use Deactivate / retry on that screen. Deactivating the WordPress plugin itself does not release the registered slot.', 'bytaria-licensing-manager' ); ?></p>
			<?php endif; ?>
			<?php self::verification( $config, $id ); ?>
			<p><?php esc_html_e( 'Run a fresh client validation and test a protected feature. If validation fails, check the result code: invalid_license (product or key), invalid_activation (installation or saved credentials), activation_limit (registered slots), license_inactive, license_revoked or license_expired (server status). For connection failures, check HTTPS, permalinks, firewall and server availability. Respect cooldown and retry limits.', 'bytaria-licensing-manager' ); ?></p>
			</section>
			<section class="blmf-integration-step" aria-labelledby="blmf-integration-checklist">
			<h3 id="blmf-integration-checklist"><?php esc_html_e( '6. Developer enforcement checklist', 'bytaria-licensing-manager' ); ?></h3>
			<p><?php esc_html_e( 'Mark each item after testing. These are your confirmations, not automated certification. Selections are kept in this browser tab when supported. Clear them before testing a new integration.', 'bytaria-licensing-manager' ); ?></p>
			<ul class="blmf-integration-checklist" data-blmf-checklist-key="<?php echo esc_attr( hash( 'sha256', wp_json_encode( $config ) ) ); ?>">
			<?php
			foreach ( array(
				__( 'Original source backed up; integration applied to a copy.', 'bytaria-licensing-manager' ),
				__( 'Unlicensed protected functionality is restricted; unrelated functionality and data remain accessible.', 'bytaria-licensing-manager' ),
				__( 'Activation and fresh validation succeed for the expected installation.', 'bytaria-licensing-manager' ),
				__( 'Suspension restricts licensed work; restoring Active status and validating again restores it.', 'bytaria-licensing-manager' ),
				__( 'Renewal and expiry are enforced; network outages respect grace and retry limits.', 'bytaria-licensing-manager' ),
				__( 'All relevant frontend, REST, AJAX and background paths are tested.', 'bytaria-licensing-manager' ),
				__( 'Explicit license deactivation releases its slot; revocation blocks licensed work; test key retired.', 'bytaria-licensing-manager' ),
			) as $item ) :
				?>
				<li><label><input type="checkbox"> <?php echo esc_html( $item ); ?></label></li>
			<?php endforeach; ?>
			</ul>
			<button type="button" class="button blmf-integration-checklist-reset" hidden><?php esc_html_e( 'Clear checklist', 'bytaria-licensing-manager' ); ?></button>
			<p class="blmf-integration-checklist-status" role="status" data-blmf-complete="<?php echo esc_attr( __( 'All developer confirmations marked. Review your results before distribution.', 'bytaria-licensing-manager' ) ); ?>"></p>
			</section>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The fixed allowlist prevents exports of arbitrary files and credentials.
	 *
	 * @param array $config Validated integration configuration.
	 * @throws InvalidArgumentException If the reviewed configuration is invalid.
	 */
	public static function bundle( array $config ) {
		$checked = self::configuration( $config, $config['root'] ?? null );
		if ( ! $checked || $checked !== $config ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$base     = dirname( __DIR__ );
		$folder   = $config['prefix'] . '-blm-integration/';
		$platform = $config['platform'];
		$files    = array(
			'LICENSE.txt'         => 'integration-sdk/LICENSE.txt',
			'sdk/LICENSE.txt'     => 'integration-sdk/LICENSE.txt',
			'sdk/README.md'       => 'integration-sdk/README.md',
			'sdk/src/Client.php'  => 'integration-sdk/src/Client.php',
			'client-contract.txt' => 'client-contract.txt',
		);
		if ( 'wordpress' === $platform ) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase platform identifier is part of the integration configuration contract.
			$files['sdk/bootstrap-wordpress.php'] = 'integration-sdk/bootstrap-wordpress.php';
			$files['sdk/src/WordPress.php']       = 'integration-sdk/src/WordPress.php';
		}
		$result = array();
		foreach ( $files as $target => $source ) {
			$result[ $folder . $target ] = self::read_source( $base . '/' . $source );
		}
		$replacements                         = array(
			'@@PREFIX@@'        => $config['prefix'],
			'@@DOMAIN@@'        => $config['domain'],
			'@@PRODUCT@@'       => self::php_string( $config['product'] ),
			'@@ROOT@@'          => self::php_string( $config['root'] ),
			'@@INTERVAL@@'      => (string) ( (int) $config['interval'] * 60 ),
			'@@MINUTES@@'       => $config['interval'],
			'@@CRON@@'          => (string) min( 300, (int) $config['interval'] * 60 ),
			'@@PRODUCT_LABEL@@' => $config['product'],
			'@@SCOPE@@'         => 'all' === $config['scope'] ? 'All commercial functionality (keep license management and data export accessible).' : 'Selected licensed features (leave unrelated features accessible).',
		);
		$result[ $folder . 'license.php' ]    = strtr( self::read_source( $base . '/integration-templates/' . $platform . '.php.txt' ), $replacements );
		$result[ $folder . 'START-HERE.txt' ] = strtr( self::read_source( $base . '/integration-templates/' . $platform . '-guide.txt' ), $replacements );
		return $result;
	}

	/**
	 * Encode validated configuration as a single-quoted PHP literal, not executable input.
	 *
	 * @param mixed $value Value to validate or render.
	 */
	private static function php_string( $value ) {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value ) . "'";
	}

	/**
	 * Read a bundled SDK or template source file.
	 *
	 * @param string $path Path to bundled source.
	 * @throws RuntimeException If the packaged source is unavailable or exceeds its size limit.
	 */
	private static function read_source( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fixed packaged local source, no user-controlled filesystem paths or network reads.
		$contents = file_get_contents( $path, false, null, 0, 65537 );
		if ( ! is_string( $contents ) || '' === $contents || strlen( $contents ) > 65536 ) {
			throw new RuntimeException( 'integration_source_unavailable' );
		}
		return $contents;
	}

	/**
	 * Bounded uncompressed ZIP, in memory. No temporary file or ZIP PHP extension required.
	 *
	 * @param array $files Map of archive entry names to file contents.
	 * @throws InvalidArgumentException If an archive entry is invalid.
	 * @throws RuntimeException If the archive exceeds the size limit.
	 */
	public static function archive( array $files ) {
		if ( ! $files || count( $files ) > 12 ) {
			throw new InvalidArgumentException( 'invalid_archive' );
		}
		$data    = '';
		$central = '';
		foreach ( $files as $name => $contents ) {
			if ( ! is_string( $name ) || ! preg_match( '~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_.-]+)+$~D', $name ) || preg_match( '~(?:^|/)\.{1,2}(?:/|$)~', $name ) || ! is_string( $contents ) || strlen( $contents ) > 65536 || strlen( $name ) > 200 ) {
				throw new InvalidArgumentException( 'invalid_archive_entry' );
			}
			$size     = strlen( $contents );
			$length   = strlen( $name );
			$crc      = crc32( $contents );
			$offset   = strlen( $data );
			$data    .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 33, $crc, $size, $size, $length, 0 ) . $name . $contents;
			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 33, $crc, $size, $size, $length, 0, 0, 0, 0, 0, $offset ) . $name;
			if ( strlen( $data ) + strlen( $central ) > 262144 ) {
				throw new RuntimeException( 'integration_archive_too_large' );
			}
		}
		$count = count( $files );
		return $data . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $data ), 0 );
	}

	/**
	 * Generate and send the configured integration bundle after authorization.
	 */
	public static function download() {
		if ( ! current_user_can( 'manage_options' ) || ! is_ssl() ) {
			wp_die( esc_html__( 'Administrator access over HTTPS is required.', 'bytaria-licensing-manager' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Non-secret configuration is needed to reconstruct the configuration-bound nonce; no writes or DB reads here.
		$values = self::fields( $_POST );
		$config = self::configuration( $values, self::root() );
		if ( ! $config ) {
			wp_die( esc_html__( 'The integration configuration is no longer valid. Return to the wizard and review it again.', 'bytaria-licensing-manager' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( self::nonce_action( $config ) );
		$confirmed = isset( $_POST['blmf_integration_confirm'] ) && is_string( $_POST['blmf_integration_confirm'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['blmf_integration_confirm'] ) );
		if ( ! $confirmed || ! BLMF_Core::ready() || ! self::product_exists( $config['product'] ) ) {
			wp_die( esc_html__( 'The integration configuration is no longer valid. Return to the wizard and review it again.', 'bytaria-licensing-manager' ), '', array( 'response' => 400 ) );
		}
		try {
			$zip = self::archive( self::bundle( $config ) );
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The integration package could not be generated. Verify the plugin installation and retry.', 'bytaria-licensing-manager' ), '', array( 'response' => 500 ) );
		}
		if ( headers_sent() ) {
			wp_die( esc_html__( 'The download could not start because output was already sent.', 'bytaria-licensing-manager' ) );
		}
		BLMF_Data::private_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $config['prefix'] . '-blm-integration.zip"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary ZIP generated exclusively from validated configuration and packaged source.
		echo $zip;
		exit;
	}
}
