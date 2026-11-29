# BAZNA 1.5.26 — Production acceptance register

This register defines mandatory acceptance evidence, not a completion claim. All 24 phases remain in scope. A successful source scan or fixture test is insufficient to close live platform acceptance.

| Phase | Required evidence | Current gate |
|---|---|---|
| 01 Repository & architecture | Complete component inventory, migration and data ownership map | Partial |
| 02 Croatian legal engine | Current primary-law review and dated rule tests | Open |
| 03 Historical evidence | Verified original prices, source and date, no inferred historical values | Partial |
| 04 Exceptions & classification | Verified statutory exemptions and negative tests | Open |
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
| 15 Automatic legal publication | Zagreb deadlines, invalid evidence rejection and real scheduler | Partial |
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
