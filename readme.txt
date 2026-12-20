=== Bytaria Licensing Manager ===
Contributors: bytaria
Tags: licensing, license manager, software licensing, activations, developer tools
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Manage software licenses on your own WordPress site. Issue keys, control activations, renew licenses and integrate your software with a guided SDK.

== Description ==

**Your licensing infrastructure. Your data. Your control.**

Sell your own software without building an entire licensing server from scratch. Bytaria Licensing Manager turns your WordPress site into an independent software licensing authority. No WooCommerce installation, third-party licensing account or payment to use the included features is required.

= What can you do with Bytaria Licensing Manager? =

* Register multiple software products and issue individual license keys.
* Offer lifetime or timed licenses with an activation allowance; view used and allowed slots.
* Suspend, reactivate or permanently revoke licenses from your own dashboard.
* Renew timed licenses by calendar months, a year or a custom number of days. Early renewal preserves unused licensed time.
* Record invoice or other unique renewal references for easier reconciliation and duplicate-operation prevention.
* Search and filter products, licenses, activations, renewals and audit records, including licenses approaching expiry.
* Recover eligible current keys with their original operation references and a configured encrypted recovery vault.
* Create authenticated full backups, restore into an empty installation and export site data.
* Choose a light, dark or system-matched administration theme.

= Get your software connected =

The built-in Integration Wizard generates a configured PHP licensing SDK, a source bundle and step-by-step instructions. Choose your product and validation interval, download the integration, add it to your project, then protect your licensed features using the supplied examples. Issue a seven-day test license and verify the registered activation from the wizard.

* WordPress: generated activation settings, automatic validation scheduling, expiry notices and examples for shortcode, REST, AJAX and background task protection.
* General PHP: reusable entitlement core with your own transport, persistent storage, user interface and scheduling adapters.
* REST API: documented activation, validation and deactivation requests for developers implementing their own clients.

Integration requires editing the source of software you control. The wizard does not automatically modify, install or execute your software, and registered activation is not proof of correct feature enforcement. Test all protected execution paths before distribution. Installation identities are HTTP(S) URLs; native device licensing and payment automation are not included.

= Automatic license synchronization =

The generated WordPress client checks the licensing server automatically when validation is due during normal protected use or scheduled execution. The software publisher selects an interval from one minute (testing) to 24 hours (recommended for most products). License changes take effect after the next successful check; WordPress cron depends on site activity unless a server cron is configured. Initial activation and manual synchronization remain available.

The SDK provides bounded offline grace of up to 48 hours after the last successful verification, capped by the known expiry. It includes local clock safeguards, not tamper-proof DRM. Code and storage under the end user's control can be modified. WordPress client notices help administrators renew before expiry; 30-day notices depend on the previously observed remaining term, with 7- and 1-day notices for shorter terms. No automatic renewal email is sent.

= Self-hosted and fully functional =

All functionality included in this plugin is available without a license, subscription or time limit. License checks apply to independently distributed software integrated by its publisher, not to this licensing manager. WordPress.org-hosted plugins must not use licensing checks to lock their included functionality. All distributed source is editable; no compilation is required. The server is GPL-2.0-or-later. The reusable SDK, integration templates, specified documentation and copyable integration examples are available under MIT; see LICENSING.txt. This does not change independent obligations of the integrating software.

== Installation ==

1. Install and activate Bytaria Licensing Manager on an HTTPS-enabled WordPress site.
2. Open Licensing Manager in the WordPress administration menu.
3. Under Data and privacy, configure the dedicated recovery secret as instructed before issuing keys. Keep a secure separate backup of that secret.
4. Register your software in Products. Open Integration Wizard and follow the instructions to connect your software.
5. Test activation, validation, suspension, reactivation, revocation and renewal in staging before distribution.

Requires 64-bit PHP, stock mysqli wpdb with a single writer, InnoDB, advisory locks, OpenSSL and database schema permissions. The generated SDK requires HTTPS and path-based REST routing; its WordPress adapter requires OpenSSL and configuration-held encryption secrets. On multisite, licensing data is site-local. Review docs/operations-guide.txt and client-contract.txt before deploying a production authority.

== Frequently Asked Questions ==

= Do I need WooCommerce or a third-party account? =

No. This plugin provides its own license authority. Payments, invoices and manual renewals can be managed independently. Payment gateway automation is not included.

= Does the wizard automatically protect my software? =

No. It generates a configured integration and examples. The developer must add entitlement checks to every protected execution path, preserve existing security checks and test enforcement. General PHP integration requires appropriate platform adapters.

= Can I manage lifetime and subscription-style licenses? =

Yes. Choose an expiry for timed licenses or leave it empty for lifetime licenses. Manual renewal supports 1, 3, 6 or 12 calendar months or a custom 1–3,650 days. Use a unique reference per renewal.

= Do customers have to validate manually? =

No for correctly integrated WordPress software. Scheduled and usage-triggered checks synchronize automatically. General PHP applications must implement their own scheduling and enforcement. Revocation is not an instantaneous push notification.

= Where is my data stored? =

The authority stores products, credential hashes, installation identifiers, renewals and audit data in local custom database tables. Current recoverable keys are encrypted with a dedicated recovery secret. The WordPress SDK encrypts local credentials and cached state using AES-256-GCM and configuration-held secrets. General PHP integrations must provide secure storage. Protect backups and retain encryption keys separately. The plugin has no automatic telemetry or outbound licensing service. Support and product links are voluntary navigation; generated clients communicate with the configured licensing authority over HTTPS.

= Can I back up or move my licensing server? =

Yes. A full .blmf backup contains licensing data and the encrypted vault, authenticated using the original recovery secret. The entire backup is not encrypted. Store backups and the separately configured secret securely. Restore only to an empty destination with the matching original secret, following the operations guide. Reconcile changes after the snapshot. The ordinary JSON data export is not a restore file.

= What happens if I deactivate or uninstall? =

Deactivation preserves data. Uninstall preserves data by default; permanent deletion is an explicit setting. Back up the database and recovery secret before removing or moving the plugin. Stopping the authority interrupts client validation.

= Where can I find developer documentation? =

See the Integration Wizard, generated START-HERE.txt, integration-sdk/README.md, client-contract.txt and docs/operations-guide.txt included in the plugin. These cover deployment, API fields, recovery, backups, privacy, rate limiting, and operational safeguards. All PHP, JavaScript and CSS are distributed as editable source.

== Changelog ==

= 1.0.1 =
* Separate authentication secrets, require a dedicated SDK key, sanitize admin inputs, clarify activation counts and improve integration guidance.

= 1.0.0 =
* Initial public release: self-hosted licensing, integration wizard, SDK 0.1.6, activation and renewal management, backup and recovery.
* Update documentation and WordPress metadata.

= 0.9.7 =
* Complete remaining PHP documentation and formatting corrections; no licensing behavior changes.

= 0.9.6 =
* Coding standards and developer documentation maintenance; clarify recovery secret retention and safe SDK updates. Preserve licensing protocol, schema and credential formats.

= 0.9.5 =
* Separate licensing scope for the reusable SDK and integration output; add explicit MIT notices to generated bundles. Licensing-only revision; no API or database changes.

= 0.9.4 =
* Encrypt WordPress client state at rest; migrate existing credentials under lock. Align integration and security documentation.

= 0.9.3 =
* Document the static-analysis exception for the prepared directory row query; no SQL execution changes.

= 0.9.2 =
* Validate complete directory query placeholder counts before execution; preserve bound values, search and pagination.

= 0.9.1 =
* Correct diagnostic translation placeholders and directory query argument handling; align tested WordPress version and supporting documentation.

= 0.9.0 =
* Release candidate: public plugin identity, readable customer documentation, SDK portability and WordPress adapter protection, administrative query and upload validation refinements.
* Includes the integration wizard, automatic validation, flexible renewals, reminders, backup and recovery workflows developed in the preceding previews.
