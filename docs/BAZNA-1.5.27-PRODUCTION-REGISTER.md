# BAZNA 1.5.27 — Production acceptance register

This register defines mandatory acceptance evidence, not a completion claim. All 24 phases remain in scope. A successful source scan or fixture test is insufficient to close live platform acceptance.

| Phase | Required evidence | Current gate |
|---|---|---|
| 01 Repository & architecture | Complete component inventory, migration and data ownership map | Partial |
| 02 Croatian legal engine | Current primary-law review and dated rule tests | Open |
| 03 Historical evidence | Verified original prices, source and date, no inferred historical values | Partial |
| 04 Exceptions & classification | Verified statutory exemptions and negative tests | Partial: advisory register, no automatic omission |
| 05 Price and discount history | Retention and historical event integrity across upgrades | Partial |
| 06 WordPress | Real installation, upgrade, REST permissions and publication | Partial |
| 07 WooCommerce | Transactional staged edits, variants, tax, history and explicit activation | Open |
| 08 Joomla | Native installation and authenticated end-to-end testing | Partial |
| 09 Drupal & Commerce | Native entity integration, prices, permissions, upgrade | Open |
| 10 Shopify | OAuth, tenant token lifecycle, revocation and real merchant acceptance | Open |
| 11 PHP Web | Live install, private editor, publication and recovery | Partial |
| 12 Android | Native authenticated sync, signing, install and upgrade, real screenshots | Partial |
| 13 Windows | Native authenticated sync, installer/portable, existing workspace upgrade | Partial |
| 14 Cross-platform API | Versioned schema, authenticated conflicts, consistency and interoperability | Partial |
| 15 Automatic legal publication | Zagreb deadlines, invalid evidence rejection and real scheduler | Partial: legal clock and effective 10:30 slot; live scheduling unverified |
| 16 Public archive | Immutable names/content, retention and old URL availability | Partial |
| 17 Backup and restore | Encrypted independent media, full application state and restore drill | Partial |
| 18 Crash recovery | Fault injection, physical durability and no data loss across versions | Partial |
| 19 Full security audit | Threat model, authorization, dependency findings and remediation | Open |
| 20 Dead code & semantic clones | Reviewed findings across all runtimes, no unsafe automatic deletions | Open |
| 21 Performance | Large-catalog load, bounded resource use, concurrency | Open |
| 22 UI/UX & accessibility | Original brand, Croatian proofreading, real RGB comparisons and accessibility | Open |
| 23 Installation & upgrade | Existing data preserved, verified APK/AAB, Setup/Portable and all CMS ZIPs | Open |
| 24 Stable production release | Exact release SHA, all required CI green, artifacts/checksums and verified release | Open |

Permanent conditions: no Dependabot version update configuration; no invented capabilities or developer-facing placeholders in product UI; Croatian localization; marketing README with real application captures; no mandatory BAZNA licensing or activation; preserve all customer data; no release promotion with unresolved critical acceptance failures. Android signed update requires the existing authorized signing identity. No declaration of legal compliance without primary-law review and evidence. 


## Evidence available for 1.5.27
- CI run 46319263025 produced real browser fixture captures of 17 Web/Joomla screens at 13 viewport widths. Artifact 15333427004. These do not establish native Joomla installation acceptance, actual merchant data, or pixel parity.
- Existing release 1.5.26 has 17 files. Candidate 1.5.27 requires matching same-commit checks and packages. Store acceptance is separate; unsigned AAB, Shopify custom-store adapter, and unverified CMS native integrations must not be advertised as approved.
- Primary law: NN 132/2026 nos. 1583 and 1584. Article 7 of 1583 also requires base prices in print and TV advertising when retail prices are shown; the app's public-price outputs do not certify external advertisements. Article 6(4) of 1584 permits shared-location naming only when all locations use identical lists. Legal review and real merchant evidence remain mandatory.

## Follow-up acceptance
- Restored the exact bold version token required by the source audit, without relaxing the check.
- Strict PHP publication with separate outlets now freezes main-place type/address/code, and treats changes to those values as a new generation. Regression checks cover unchanged generations and immutable previous filenames/payloads. Previously published legacy snapshots without frozen metadata retain their previous fallback; no retroactive archive rewrite. Actual live upgrades and native marketplace acceptance remain open.

## Archive integrity follow-up
- New PHP archive index entries retain the SHA-256 of the original snapshot. Shared validation checks identity, timestamp, file presence and checksum before archive download/listing or independent backup. Damaged archives remain on disk and in the index for recovery; their links are not advertised as valid. Existing snapshots without checksums retain a timestamp/identity check without retroactive migration. Tests cover damage, backup rejection, recovery and preservation of the live generation. Public archive labels use Croatian goods/services and main-catalog terminology. This is snapshot integrity, not a byte-for-byte export preservation guarantee across future serializer versions or an independent anti-rollback anchor. Native merchant acceptance and full cross-version upgrade tests remain open.

## Frozen statutory export payloads and shared publication boundary
- New strict PHP publications store the exact UTF-8 CSV/XML bodies and filename, with SHA-256 integrity per artifact, in the same journaled snapshot. Current/archived HTTP downloads use stored bytes; malformed/missing bundle members fail closed, never silently re-render. Existing legacy snapshots and unchanged schedules are not rewritten. Encrypted backup/restore covers the embedded exports; regression cases include both formats and corruption. The existing 8 MiB total snapshot limit now includes both official formats and can reduce practical catalog capacity; oversized new publications fail without replacing the existing publication. Separate streaming artifact storage is required for larger catalogs. No independent anti-rollback guarantee.
- Shopify CLI publication now uses the same strict, idempotent official boundary as Web/Joomla/Drupal, so incomplete identity or documentary evidence blocks publication. Shared administrator labels use Croatian 'Glavni katalog'. Existing machine-readable keys and catalog data unchanged. This does not constitute live platform acceptance or completion of all 24 phases.

## Final cleanup following 1.5.27
- WordPress uninstall retains merchant configuration, manually entered products/services, outlets, publication metadata/history, migration state, regulatory evidence and generated archive files; removes only explicitly listed runtime cursors, locks, transient caches and scheduled jobs. No recursive file removal. Separate explicitly authorized erasure remains outside uninstall. Regression test exercises actual uninstall script with recorded deletes. Live reinstall and multisite acceptance remain required.
- Removed unreachable historical-price SQL UPDATE/INSERT, date stamping/cache invalidation helpers, and impossible PHP snapshot-write branches. Public legacy method signatures and blocked write responses retained for safe upgrades and third-party compatibility. No evidence is invented or removed.
- Android settings removes fixed noninteractive theme/language rows, uses Croatian 'Glavni katalog' and removes English attribution wording; existing working controls retained. Unit expectation updated. Visual acceptance requires real emulator run; fixed dark theme and Croatian language remain unchanged.
- Released 1.5.27 is unchanged. Windows installer is still English; full installer localization, complete platform audit, marketplace acceptance and live cross-version upgrades remain open. No claim of full legal acceptance.

## Optional marketplace publication and Croatian installer
- Per maintainer instruction, WordPress.org SVN deployment is manual-only, never triggered by GitHub release. Standard release ZIP and WordPress Plugin Check remain mandatory; no SVN credentials needed for standard CI/release. Optional future manual deployment retains the existing security checks. Marketplace publication itself is no longer an acceptance gate for WordPress.
- Vendored upstream Croatian Inno Setup translation (6.5.0+) with attribution and license. Setup selects Croatian; installation identifiers, paths and shortcut identities remain unchanged. Actual Windows compile and UI review pending.
