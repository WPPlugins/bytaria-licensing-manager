# Bytaria Licensing SDK 0.1.7

MIT (see LICENSE.txt in this SDK directory). Preserve the copyright and permission notice when redistributing copies or substantial portions. BLM 1.0.1 includes SDK 0.1.7; the REST API and encrypted envelope format remain unchanged, but the SDK namespace is now V017. Your own software is not relicensed by this SDK. Intended minimum PHP 7.4 (64-bit), WordPress adapter requires WordPress 6.2+, stock single-writer MySQL/MariaDB wpdb with named locks. The preceding BLM 0.9.7 build passed automated PHP 7.4 through 8.5 CLI regression checks using simulated WordPress boundaries and was smoke-tested on a live WordPress installation. These checks do not certify every deployment or customer integration. Test your own integration and staging environment before distribution. This library is for software developers; it is not a standalone WordPress plugin.

## WordPress integration

Copy this directory into your plugin as `sdk/`. Load `sdk/bootstrap-wordpress.php`. Each independently embedded SDK release uses its own versioned namespace; use the loader to avoid duplicate declarations. Choose a unique stable storage option per product, not per request, site URL or server URL. The identity binding prevents credentials from being sent to a different authority after configuration changes. Site identities should use a stable, BLM-compatible ASCII HTTP(S) URL. Use an HTTPS REST root ending in `/blmf/v1`, for example `https://licenses.example.com/wp-json/blmf/v1`. Query-string REST routing is not supported in this release. Private/internal HTTP destinations are not supported by the WordPress safe HTTP adapter.

```php
require_once __DIR__ . '/sdk/bootstrap-wordpress.php';
$client = new \Bytaria\LicensingSDK\V017\Client(
    new \Bytaria\LicensingSDK\V017\WordPressStorage( 'exampleplugin_license_state' ),
    new \Bytaria\LicensingSDK\V017\WordPressTransport(),
    'https://licenses.example.com/wp-json/blmf/v1',
    'example-product',
    home_url( '/' )
);
```

Call `$client->activate($key)` only from an authenticated, authorized, nonce-protected activation handler. Keys are 32 hexadecimal characters; SDK generates and durably persists a 64-hex activation token before the first request. Same-key retries reuse this token. Never print or log either credential. `check()` validates when due and returns an array with `entitled`, `state`, `code`, `expires_at` (Unix UTC seconds or null), and `next_check` (Unix seconds). Call `check()` at each protected execution boundary, not just in the admin menu. Add scheduled checks for idle sites. Generated WordPress integrations poll locally every one to five minutes, depending on the publisher interval, and contact the authority only when due. WordPress Cron depends on site activity unless a server cron is configured. `status()` is a local snapshot, not an authoritative remote check; do not use it as the sole gate. Do not copy SDK state when cloning or migrating sites without reconciling the old activation.

```php
if ( ! $client->check()['entitled'] ) {
    // Return a safe, translated licensing notice or access error.
    return;
}
// Execute protected functionality here.
```

`validate_now()` requests immediate remote validation using existing activation credentials, without prompting for the key. It is intended for authorized, nonce-protected manual actions only. It bypasses the normal successful-check interval, not transport backoff or Retry-After, and has a 15-second manual cooldown. It never creates an activation, changes authority, clears credentials, or unlocks a revoked license. A returned `validation_cooldown` or `validation_backoff` means no new remote decision was obtained. The V017 namespace permits coexistence with V010 through V016 for different products. Option and lock names are unchanged; V017 encrypts legacy state on first read. Do not run older adapters on the same option after migration.

Check every frontend, REST, AJAX, scheduled job and other entry point. Keep settings, diagnostics and data export accessible. Exclude licensed output from full-page/CDN caches, including caches that respond before PHP runs. Browser-side display changes are not a security boundary. Do not delete customer data or configurations upon denial. Do not treat this SDK as DRM against a person able to edit source, database state or system clock.

`deactivate()` disables local entitlement while release is pending; a confirmed release clears state. If response is lost, retry the same operation. `invalid_activation` requires reconciliation. Only after an administrator has confirmed the old slot is released or otherwise reconciled, call `forget_after_reconciliation(true)`. This is a local reset, not a remote release. A changed endpoint or site identity requires restoring the original configuration for release, or authorized administrator reconciliation before resetting credentials. Do not store credentials in URLs. A product-specific activation form and translated messages must be provided by the embedding application. See the Integration Wizard and generated guide for examples.

## Access policy

Generated integrations choose a publisher-controlled interval (60–86400 seconds, constructor eighth argument). The normal v1 server hint remains the legacy default for direct SDK callers who omit that argument; explicit publisher settings replace that hint. Earlier jitter spreads successful checks (up to 10%, never below 60 seconds except when known expiry is sooner). A shorter configuration takes effect on existing credentials without resetting state or bypassing transport backoff. WordPress cron polls locally every 1–5 minutes, depending on configuration; actual remote calls occur only when due. Real scheduling/traffic and connectivity determine actual delay. Default offline grace is 48 hours from last verified success, not from first failure, and never beyond known expiry. Choose a shorter grace or zero with the constructor's sixth argument. A first-time unverified client has no grace. Recognized authoritative revocation, suspension, expiry or credential rejection disables access immediately on receipt. Revocation is latched for the stored credentials; other recoverable denials may be retried. Temporary outages use backoff with jitter and bounded Retry-After. An unrecognized 4xx or redirect fails closed; malformed success bodies and server/transport outages cannot grant or extend entitlement. No guarantee of instantaneous remote revocation while offline. No callback to Bytaria is built in.

## Storage and security assumptions

The WordPress adapter encrypts the entire client state, including the license key, activation token and cached entitlement, in a non-autoloaded option using AES-256-GCM with a fresh random 12-byte nonce and a 16-byte authentication tag. HKDF-SHA256 derives an option/table-specific encryption key from configuration outside the database. OpenSSL with AES-256-GCM is required. A dedicated installation secret is required: set BYTARIA_LICENSE_STORAGE_KEY to 64 random hex characters generated securely (for example `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`) **before first use**. Do not copy example or test keys. This secret is separate from the BLM server recovery secret.

Upgrade the adapter and SDK together, retaining the prefix, option, table and installation identity. On first read, valid legacy plaintext state is migrated under the original lock; an active legacy grant must be freshly verified before access is enabled. No new activation token or slot is required. If the authority is unavailable during migration, access remains restricted until a successful check. The upgrade does not scrub old backups or database logs. Do not downgrade to an older SDK on the same option. The encryption key source and option/table must remain unchanged after first encrypted use. Back up the configuration secret separately; the adapter is independent of WordPress authentication secrets. Earlier pre-release credentials encrypted without the dedicated key cannot be decrypted by this release. Reconcile the activation and explicitly clear the unreadable local state before activating with the new independent key. If the original key is unavailable, reconcile the activation on the authority, then explicitly clear the local credentials with the confirmed reconciliation action before reactivation. Never silently fall back to plaintext or reset an unreadable record. Changing database table prefixes also requires prior release/reconciliation. Encryption failures and unavailable locks fail closed.

Encryption protects against a database-only disclosure, and authentication detects changes to an encrypted envelope. It is not a trusted execution environment: a host administrator can read configuration secrets, modify code, restore old encrypted snapshots or replace data. Legacy migration is not a permanent anti-tamper boundary. Keep database and file backups separate and protected; never expose or log credentials. General PHP applications must implement their own secure encrypted Storage and key management. No remote calls are made from the server merely by bundling the SDK.

## General PHP integration

The platform-independent `src/Client.php` exposes a `Storage` interface and accepts a transport callable `(string $url, array $fields): array`. Implement a durable, exclusive lock shared by every process accessing that product's state; `read()` and `write()` must throw on failure. Persist each write atomically before returning. Transport must use HTTPS with TLS peer/hostname verification, no redirects, no credential logging, bounded timeout and response size, JSON request body, integer status (0 for transport failure), string response body, and integer `retry_after` in seconds. A generic standalone transport and storage implementation, non-WordPress identity mapping and public SDK certification are not included yet.

## Development

Run the separate SDK regression archive against this exact SDK. See the BLM `client-contract.txt` for protocol details. Complete live integration and compatibility verification before production deployment. Keep synthetic fixtures separate from real license data.

SDK 0.1.2: includes manual validation from 0.1.1 and reports `already_deactivated` for empty local state without contacting the authority. Mismatched or uncertain credentials still require reconciliation. Existing 0.1.0/0.1.1 stored state is preserved; use the new V012 namespace.

## SDK 0.1.3 expiry reminders

`expiry_reminder()` reads the local state only; it never contacts the authority. The storage adapter can perform a one-time migration on read. Levels: `none`, `info`, `warning`, `urgent`, `expired`. A verified observed remaining term longer than 32 days (to avoid immediately warning on calendar-month terms) gets an informational reminder at 30 days; all dated licenses receive 7-day and 1-day reminders. Short terms therefore do not display a month-long notice from activation. The v1 protocol does not reveal the original purchased term, so a first activation or upgrade inside the last 30 days may receive only the 7/1-day notices. Lifetime, unactivated, suspended and revoked states do not show expiry reminders. Renewal updates the notice after fresh verification; local time and the last confirmed expiry determine reminders, not live server data. The generated WordPress adapter displays an administrator notice and optional vendor renewal link via the product-prefixed `*_blm_renewal_url` filter (HTTPS only; no credentials). General PHP applications can render these levels in their own UI. No automatic email is sent. Upgrade the entire SDK and generated adapter together, retaining the existing prefix, option, hooks and product/authority binding. This historical reminder release did not change credential storage; V017 now encrypts WordPress state.

Local clock protection: remote checks and active protected execution (at most one extra
checkpoint write per minute) record a clock high-water mark. A backwards clock
below that mark fails closed until corrected. Cached next-check and ordinary grant
deadlines are capped by the publisher interval. This is not a tamper-proof clock:
full source/database control, snapshots or a frozen local clock can bypass local
checks. Future native clients should use a monotonic timer while running and
check on startup/resume, with backoff; the PHP SDK does not implement native
application startup hooks.
