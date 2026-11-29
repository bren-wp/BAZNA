# BAZNA production acceptance — 2026-11-29

Baseline: a591049db6b5a087c1ead070d485fb2395c11333. Applicable regulations: [NN 132/2026-1583](https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1583.html) and [1584](https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1584.html), effective 17 November 2026.

## Fixed in this change
- Drupal's compatibility archive discovery advertised a CSV URL without a matching route. Add a read-only controller and route with the same outlet validation as PHP Core.
- PHP Web, Joomla, Drupal and Shopify fetched the statutory filename and file contents independently; a concurrent publish could mix generations. Render both from one published snapshot before emitting HTTP headers.
- Add contract regression checks and package routing assertions. These are not a live CMS installation or concurrency stress test.

## Remaining release-blocking acceptance
- WordPress/WooCommerce: live installs/upgrades, variants, classic and Blocks display, HPOS compatibility, scheduled publication, cache and original archive bytes.
- Joomla: real supported Joomla installation and ACL/CSRF, lifecycle, native shop integration and HTTP routes.
- Drupal: real Drupal 10/11 installs, anonymous access and routes, cache invalidation, roles and Drupal Commerce integration.
- Shopify: full OAuth install/uninstall, per-store credentials, real app-proxy/theme extension, webhooks, sync conflicts; no inference from compareAtPrice.
- PHP Core: transactional publication/recovery, frozen statutory export bytes and main-store configuration per generation, archive availability from replacement, retry/idempotency and concurrent change tests. A single-snapshot HTTP response is not a full transaction journal.
- Android: real live endpoints from every platform, stale/offline states, malformed feeds, lifecycle, accessibility, package migration and signed Play distribution. Preserve read-only role unless a separate authenticated editor is explicitly designed.
- Windows: preserve SQLite data and historical evidence, verify backup/restore and sync acknowledgement against real published data.
- Legal: category/reference-day/first-offer/discount method, documented exemptions, price/unit/retail and promotion distinction, UTF-8 CSV/XML field order, fixed URL, outlet identity, Zagreb 11:00 deadline, publicly available original archive for 15 days after replacement, automated retrieval. Verify against actual merchant records and live hosting.
- CI: real CMS install/upgrade acceptance and Android integration; all required checks on final HEAD; never disable a failing check to release.
- Distribution: build and checksum all platform packages, verify existing user migration, use correct WordPress.org slug, Android application ID and signing credentials. No legal certification or stable production release until evidence is collected.

Existing public routes, storage schemas and package identity are intentionally preserved. Real merchant historical data and production credentials are not available in this audit.

## Follow-up fixes in the same PR
- Android accepts Drupal discovery and displays the actual platform name, with same-origin HTTPS checks unchanged.
- Drupal and Shopify now expose their advertised public archive landing pages; PHP archive labels distinguish XML and CSV.
- WordPress pruning protects all active named outlet files even when their publication date is older than 31 days, so future replacement can retain the original. Added regression coverage for a 70-day-old active outlet and its replacement hold.
- Product README is user-facing; technical operations moved to separate documentation. Real reference screenshots are still required for visual acceptance.

## Dependency and desktop interoperability follow-up
- Remove repository Dependabot version-update configuration; security alert settings are separate GitHub repository controls.
- Update Compose BOM to 2026.11.01, Lifecycle to 2.11.1, Gradle CI to 9.9.3 and SQLite to the verified 8.0.34 servicing release. Keep existing application identities and .NET 8 target during migration testing.
- Windows discovers public v1 feeds from all five CMS platforms and accepts legacy CSV-only responses. Shared Core advertises existing XML routes for all outlets. Public read compatibility does not implement authenticated writes or bidirectional synchronization on non-WordPress platforms.
- Restore current release version in product README to satisfy existing brand check.

## Synchronization safety follow-up
- Compare-and-swap private draft writes under the shared PHP transaction lock protect Web and Joomla JSON editors, Drupal forms and Shopify remote import against stale full-catalog replacement.
- Shopify import keeps merchant-entered historic values, including unverified values, and local fields. Locally curated products are retained; missing remote variants cause a review-required failure rather than silent deletion. No automatic storefront price write is enabled.
- Existing trusted local `saveDraft` callers retain their compatibility signature; external paths pass the revision explicitly. New tests reject stale and missing revisions without losing unrelated entries.
- Authenticated Android/Windows write clients for all CMS adapters, WooCommerce per-product concurrency, reliable publication generations and real platform acceptance remain incomplete.

## Public synchronization generation detector
- PHP Core publishes a public revision from timestamp and publication sequence; WP exposes a public timestamp/outlet official sequence change detector.
- Android checks the discovery generation again after loading feeds and rejects a detected mixed generation; legacy API v1 without a token is still supported. Windows validates and carries the optional token.
- This detects changes but does not replace immutable generation-addressed files, atomic CMS publication or authenticated bidirectional sync. WordPress legacy publication without an official sequence may retain second-resolution limitations.

## Android dependency verification correction
- CI run 46292524269 failed in checkDebugAarMetadata: Compose 1.13.0 requires compile SDK 37.1 or higher; installed 37.0 was insufficient.
- Select released SDK 37.1 through AGP minorApiLevel DSL, install the matching SDK in both CI jobs, and extend source preflight to validate the minor SDK. minSdk 26 and targetSdk 36 remain unchanged. No AAR metadata checks are disabled.
- New CI must verify SDK availability, compile, tests, lint, packaging and actual emulator captures before release.

## Authenticated price-draft interoperability
- Shared PHP Core price-only GET/POST protocol is exposed by standalone Web, Joomla and Drupal on `/bazna/v1/sync/draft`, disabled until an installation-specific high-entropy token hash is configured. No HTTP, cookie authentication, arbitrary mutation, evidence injection or publication. Revision comparison and existing row update are inside the same transaction lock.
- Tests cover missing configuration, HTTPS, incorrect token, data minimization, update, conflict and unchanged published snapshot. Native client wiring and real CMS route/security acceptance remain required; Shopify storefront and WooCommerce write access are not enabled by this change.

## Windows private synchronization
- Existing Windows synchronization screen now explicitly selects WordPress application-password or Web/Joomla/Drupal bearer-token mode; no automatic credential forwarding or mode fallback.
- Shared PHP mode uses the collection/id/outlet identity and price-only patch. A change of site, mode or credentials invalidates the previously loaded draft. New parser/route tests cover backwards-compatible separation.
- Android private editor, WooCommerce/Drupal Commerce/Shopify native integrations, real CMS end-to-end testing and final release are still pending.

## Android private price draft
- Native Settings dialog implements explicit same-origin private price GET/POST for WordPress and Web/Joomla/Drupal, with transient credentials, bounded responses, no redirects and no automatic retry. On uncertain write result the draft is discarded and must be fetched again.
- No WooCommerce or Shopify write capability is advertised. Real CMS authentication, Compose screenshot acceptance, Android unit/compile/lint and device tests are required before release. WordPress private endpoint currently uses pretty REST permalinks.

## Publication recovery intent
- Shared PHP Core stages next snapshot and archive index, stores a separate checksum intent, and replays the operation under the catalog lock before subsequent writes. Prior snapshot is verified before replacement, corrupted staging fails closed, archive index precedes the public pointer.
- Offline tests simulate interruption and staging corruption. This is process-interruption recovery, not independently authenticated backup, physical power-loss durability or distributed rollback resistance; directory fsync and independent backup/restore acceptance remain open. Read-only traffic keeps the last committed pointer until recovery or a subsequent writer.

## Shopify tenant isolation hardening
- Separate legal configuration per shop; legacy environment configuration permitted only for a single authorized shop. CLI token must be explicitly bound to a shop in multi-store mode; no credential storage or automatic OAuth is added.
- Per-tenant lifecycle lock shared by CLI, proxy and revoke/erase prevents concurrent in-app recreation during erasure. Newly published tenant main-store metadata is frozen with the generation. Tests cover tenant identity/token mismatches and revoked lock acquisition. Live OAuth, external backup privacy and real Shopify acceptance remain open.

## Independent catalog backup and isolated restore
- Shared Core adds HMAC-SHA256 manifest, exact file checksums and site binding for draft/current/indexed archives; backup is serialized with catalog writes. Verification rejects foreign site, wrong key, unexpected files and tampered content. Restore copies to a new directory and checks copied bytes, never replacing an existing directory. CLI is restricted to operator use with separate key.
- Tests exercise round-trip recovery and integrity rejection. No automatic backup scheduling, encryption, offsite media validation, CMS database/configuration backup, Shopify privacy-aware backup, or physical power-loss acceptance is claimed. Partial directories must be inspected or cleaned by an operator.

## Encrypted catalog backup and scheduled invocation
- New backups default to schema 2 AES-256-GCM per file with HKDF-separated encryption key, fresh nonce, full tag and site/filename binding. Manifest HMAC covers ciphertext checksums and sizes. Legacy schema 1 remains readable. Restore verifies ciphertext again before decrypting into an isolated new directory.
- CLI daily command supports operator scheduling, verifies an existing dated copy and does not prune. Tests exercise ciphertext tampering and legacy recovery. No system scheduler has been installed, no offsite medium has been independently verified, and CMS database/configuration/credentials are not covered.

## CI dependency transport resilience
- Run 46295383655 failed at configuration with Maven Central HTTP 429 resolving kotlin-reflect 2.4.21. Android build and instrumentation build now share a bounded rate-limit retry script. Genuine build/test errors return immediately; no compiler/lint/test or artifact check is disabled and no alternate repository is introduced.

## Native Drupal Commerce draft import
- Native Form API route imports selected store's active published Commerce variations using access-checked entity queries; explicit EUR final retail-price confirmation, 500 row cap, no Commerce writes or publication. Merge uses store ID and variation UUID, preserves merchant historic evidence and manual data, and blocks missing previously imported rows. Offline projection tests and packaging assertions added.
- Historic attestation matching in shared Core now includes outlet rather than only row ID; ambiguous old identities revoke verification. Drupal form compares submitted revision with server-side form state and rejects partially blank rows.
- Live Drupal/Commerce installation, dynamic tax/promotion resolution, reverse synchronization, large catalog import and complete release remain unverified.

## Marketplace distribution and versioned release preparation
- Prepare next GitHub candidate 1.5.26, Android versionCode 29, Windows 0.10.12, shared PHP adapters 1.1.7. Existing slugs/application IDs/storage schema retained. WordPress stable tag tracks source package; official SVN deploy must reject draft or prerelease candidates. Joomla and Drupal package license notices included; Web package excludes offline test fixtures. Candidate release automation remains dependent on same-commit main CI and verified artifacts, not store approval.
- Regulatory references reviewed on 2026-11-29: NN 132/2026 nos. 1583 and 1584. See marketplace readiness register. Live store submission, credentials, signing, legal exceptions acceptance and full functionality remain open.

## HOK templates and non-destructive UI cleanup
- Compared user-provided HOK November 17, 2026 goods (11 columns) and services (4 columns) templates to the existing official projection. Keep machine-readable identifiers and order, no extra historical date in the official feed. Retain legacy Android/Windows API and stored evidence.
- Fix missing outlet type in shared PHP/Joomla POST allowlist; hide internal row ID and goods-only fields from service editor, restrict new service reference/method options, preserve omitted stored fields when editing a row. Normalize explicit negative promotion input in validated drafts; existing published snapshots are not migrated. Replace internal Drupal field names with Croatian labels. Regression tests exercise omitted controls, retained old service metadata and place classification.
- Full audits, live CMS acceptance, legal exception assessment, automated scheduling and release remain open.

## Obligation-specific exemption advisory engine
- Added same pure PHP 7.4-compatible evaluator to WordPress legal class and shared PHP Core. Separate assessment for 1583 display and 1584 publication; evidence and concrete item required, strict boolean criteria, no sector exemptions, no automatic omission or certification. Standard comparable elements block personalized/dynamic candidate. No-website and B2B scope distinguished. Tests compare PHP and WordPress result parity and negative cases. Shared on-request editor warns fixed comparable service prices are not automatically exempt.
- Advisory engine is not yet a persisted exemption register or connected to native UI workflows; existing publication remains unchanged. No exemption-driven automatic filtering, deletion, migration or legal certification. Full Commerce integrations, live acceptance and release are open.

## Persistent private legal exemption register
- Shared PHP Core adds per-collection/id/outlet and per-obligation assessment events bound to exact row revision, optimistic register head, serialized append, SHA256 chain verification and stale assessment detection. Limit 2,000 events, no deletion/automatic exclusion; local CLI only. Operator label is asserted by authorized OS caller, not a separately authenticated person. Register added to encrypted backup and legacy restore whitelist with round-trip tests. Chain detects corruption but is not an independent anti-rollback trust anchor.
- Tests cover private evidence, concurrent stale appends, changed price, separate obligations and corrupt record. No public API change, no automatic price-list filtering. WordPress persistent register, native UI and Shopify lifecycle integration remain open.

## Private exemption management and external checkpoint verification
- Web and Joomla authenticated admin UI now records separate advisory decisions with explicit unknown/yes/no facts, CSRF, optimistic revisions and escaped history. Existing Joomla core.admin authorization and Web session remain the boundary; shared Web account is not individual identity. No public catalog modification.
- Operator-exported external prefix checkpoint (site, sequence, head) detects rollback below trusted prefix and verifies valid extension. Independence depends on externally protected retention; no automated external service or enforcement at startup yet. Tests and 17 actual template/fixture pages configured for visual CI. Drupal, WordPress, Android/Windows management and native commerce acceptance remain open.

## Exemption UI accessibility, official publication and Woo source boundary
- Fixed failed visual CI on both exemption screens: reuse shared catalog-editor CSS scope (50px summary targets and responsive field grid), no test threshold change. Previous commit passed all other five workflows, including both Android jobs.
- Web, Joomla and Drupal explicit official publication buttons now require full official validation and skip unchanged publications. Incomplete drafts remain private; last published generation and archive remain untouched. Existing low-level legacy publication API is unchanged. Regression test added.
- Added separate authenticated read-only WooCommerce product/variation source endpoint with per-product/parent edit capability, raw prices/currency/tax/sale schedule revision, no-store response. No write route or claim of final consumer price or transactional native integration. WordPress persistent register, staged Woo apply/recovery, actual CMS acceptance and release remain open.

## Next release: WooCommerce durable price intent
- Released 1.5.26 and merged PR #249; all six prior workflows passed. New branch continues unfinished production gates.
- Authenticated Woo source API now supports a separate immutable, idempotent staged regular-price intent for simple products and variations in EUR without sale prices/schedules. Unique non-autoloaded option per product/intent ID, source revision check, original snapshot and actor/time; GET recovers a lost response and detects a changed source. Historical attestations, Woo prices, public catalog and previous release assets are untouched. Tests cover replay, conflict and authorization.
- Not a live price apply or transactional Woo rollback engine. Intent retention, native UI/client integration, authorization on actual Woo installations, independent authenticated backups of intents and atomic live-price writes remain open. No new release or version bump yet.

- Hardening: use SQL insert-only semantics rather than WordPress add_option upsert, invalidate caches, and checksum the entire intent. Corruption test covers changed proposed price. Checksums are not an independent anti-rollback anchor. Real database concurrency and WordPress Plugin Check acceptance still required.

## WordPress persistent legal review
- Adds authenticated HTTPS standalone WordPress legal-review GET/POST, separate row/obligation journals with SHA-256 chain, exact row revision, operator and time, bounded typed facts, insert-only first write and byte-exact SQL CAS append. Private no-store response, recent 20 events, 500-event limit per obligation/row; no catalog or feed write, no automatic exemption. Regression fixtures exercise stale appends, separate obligations and damaged evidence.
- Excludes Woo stores until native product identity/evidence integration; no native UI or independent automated witness, complete backup, or real DB concurrency acceptance yet. WooCommerce live apply remains gated: native price persistence and external writers cannot be treated as atomically coordinated without testing. PR #250 merged; target next release 1.5.27.

## Native WordPress regulatory management
- Adds standalone WordPress admin tab for legal reviews, paginated row selection, separate display/publication navigation, tri-state facts, documentary input and escaped recent history. Nonce-protected admin-post handler checks HTTPS and capability and calls existing revision-checked REST logic; post/redirect/get avoids ordinary browser resubmission. Fixture tests cover form conversion and malformed input. Woo mode deliberately does not show the tab yet. Real WordPress UI acceptance, automated independent witness, live Woo apply and release 1.5.27 remain open.

## WooCommerce regulatory integration
- Separate native Woo legal-review API and private register namespace; reuses standalone CAS engine while binding review to stored product/variation price, tax, promotion schedule and documentary metadata. Product and parent edit permissions required. URL route identity is authoritative for Woo source/intent/review to prevent body/query parameter shadowing. Native admin link from Woo product rows and legal-review tab use the same validated form; explicit source mode prevents applying a form after switching modes. Tests include source isolation, evidence change, unauthorized URL override and parent permissions.
- Advisory only; does not change Woo product prices or automatically omit an item. Real Woo installation, dynamic tax/pricing and outlet-specific reviews, automatic independent witness, live transaction apply and release 1.5.27 remain open.

## Signed independent regulatory prefix and release gate
- Standalone and Woo reviews expose private checkpoint identity and automatically verify an independently RSA/SHA-256 signed prefix on each read and append when both optional constants are configured. Site/source/id/obligation binding, invalid configured anchor blocks private review. External directory and files must not be writable by PHP and must be outside WordPress/document roots. No signing key stored in the application. Later events beyond trusted prefix remain unwitnessed; provision, monotonic retention and scheduling remain operator responsibilities. This is not a deployed automated witness service.
- Release now awaits matching desktop-core regression; core tests run unconditionally on main. Native Woo live atomic apply, real store acceptance, and release 1.5.27 remain open.

## BAZNA 1.5.27 candidate preparation
- Prepare 1.5.27 Android/WordPress, Android versionCode 30, Windows 0.10.13 and shared PHP adapters 1.1.8. Existing application identifiers, storage schemas and previous release assets unchanged. Release automation retains all 17 assets and candidate labeling, now requiring matching core regression. Final CI, signed AAB, live native Commerce acceptance and stable promotion not yet confirmed.

## Legal and production acceptance 1.5.27
- Rechecked enacted NN 132/2026 articles 3–7. WordPress publication scheduling now uses Europe/Zagreb rather than the site's arbitrary display timezone; an effective 10:30 cap leaves 30 minutes before the statutory 11:00 deadline. Existing stored time is retained. Tests cover invalid/late inputs and winter/summer offsets. This reduces scheduling risk but does not guarantee execution by deadline: actual cron availability, publication failures and merchant changes still require monitoring.
- README replaces promotional mockup with verified artifact gallery (run 46319263025, artifact 15333427004, 17 fixture screens × 13 viewports), adds private reviews, clarifies authorized editing. Actual images are in expiring GitHub Actions artifact, not permanently embedded in repository. Real live-install captures, original RGB parity and store review still open.
- Previous candidate d8e20a7 had successful WordPress, source audit, shared PHP and core regression; Android/Windows pending when inspected. New commit requires CI again. Preserve 24 gates. No claim of stable release or legal certification.
