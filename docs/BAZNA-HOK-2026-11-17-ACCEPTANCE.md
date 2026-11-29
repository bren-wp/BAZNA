# HOK — acceptance references for BAZNA

User-supplied HOK guidance dated 17 November 2026 and the two Excel templates were reviewed on 29 November 2026. Primary law: NN 132/2026, 1583 and 1584.

| HOK template | Ordered machine-readable fields |
|---|---|
| Goods | naziv; sku; marka; neto_kolicina; jedinica_mjere; maloprodajna_cijena; poseban_oblik_prodaje; cijena_jedinice_mjere; barkod; ean_barkod; bazna_cijena |
| Services | naziv; maloprodajna_cijena; poseban_oblik_prodaje; bazna_cijena |

HOK specifies DA/NE for the special-sale flag. Existing official machine-readable API uses lowercase da/ne; preserve the released field names and archived payloads. Validate explicit negative input before future publication; a later format change must be versioned and archive-safe. No extra historical date, internal evidence, images or availability fields in the official export. Keep the legacy v1 projection separately for installed clients.

Distinct applicability checks for price display and online publication: no mandatory website creation, B2C scope, concrete exemptions (regulated prices, specified consumer-group/payment discounts, objectively non-comparable personalized/dynamic prices, vending machines, intermediary channels) assessed separately. Standard fixed elements of otherwise customized services are not automatically exempt. Do not invent historical values. Keep reference date and proof privately.

Stable public URL; CSV UTF-8 semicolon or XML; separate goods/services and outlet-specific files if prices differ; mandatory identity, place classification/address/code or lawful shared-place designation, type, internal sequence and Europe/Zagreb timestamp. Publish changes by 11:00 on the change day; preserve replaced file at least 15 days. No obligatory daily republishing of identical data; permit automated retrieval.

HOK templates are guidance, not a substitute for the primary regulations. Full legal exemptions, native platform acceptance, and release validation remain required.
