# BAZNA za Drupal 10.3 / 11

Početni nativni Drupal modul. Koristi isti **BAZNA PHP Core** kao Joomla,
Web i Shopify za validaciju povijesnih cijena, javne v1 API podatke, HTML
cjenike i propisani redoslijed službenih CSV/XML polja iz NN 132/2026.

## Instalacija

Kopirajte direktorij modula `bazna/` iz ZIP-a u `web/modules/custom/`
(ili u `modules/custom/` ovisno o Drupal instalaciji). Uključite modul u
`Extend` i posjetite `/admin/config/services/bazna`.

Potrebno je zasebno postaviti okolišne varijable:

- `BAZNA_DRUPAL_PRIVATE_DIR` — apsolutna putanja privatne mape izvan
  document root direktorija, s odgovarajućim pravima pristupa.
- `BAZNA_DRUPAL_PUBLIC_URL` — javni HTTPS URL stranice (bez zadnje kose crte).
- `BAZNA_TRADER_OIB` (pravna osoba) **ili** `BAZNA_TRADER_MB` (fizička osoba),
  a ne oba, za službene izvoze.

Javne rute: `/bazna/v1/cjenici`, `/bazna/v1/cjenici/proizvodi/csv`,
`/bazna/v1/sluzbeni/proizvodi/csv`, `/bazna/v1/sluzbeni/usluge/xml`,
`/bazna/v1/arhiva`, `/bazna/v1/usluge-na-upit` i `/bazna/cjenik`.
Sve javne rute čitaju **samo objavljeni** snapshot bez privilegija pisanja.

## Sigurnosni i funkcionalni status

- Javne rute su GET i zahtijevaju samo pravo `access content`.
- Administratorski obrazac zahtijeva Drupal pravo `administer site configuration`
  i Drupal Form API token, dok se podatkovne vrijednosti provjeravaju kroz Core.
- Izvoz pravnog profila nije certifikat trgovca niti zamjena za dokumentiranu
  povijesnu cijenu; stari API stupci ostaju radi Android kompatibilnosti.
- **Ograničenje:** instalacija i administrativni UI nisu testirani na stvarnom
  Drupalu; puna vizualna i funkcionalna podudarnost s WordPressom nije potvrđena.
  Uvoz iz Commercea u privatni nacrt postoji; povratno pisanje cijena i puna
  verifikacija na stvarnoj instalaciji nisu dovršeni. Modul nije objavljen u službenom Drupal katalogu.

Izvorni propisi:
https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1583.html
https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1584.html


## Automatska objava Drupal kataloga

Kada PHP okruženje sadrži `BAZNA_AUTO_PUBLISH_VERIFIED=1`, spremanje nativnog Drupal Form API obrasca pokušava odmah objaviti provjerene promjene u zajedničkoj PHP jezgri. Ako nedostaje bazna cijena ili naziv/adresa/oznaka poslovnice, korisnik dobiva upozorenje i nacrt ne postaje nova javna verzija. Ista privatna mapa može se nadzirati kroz `web/bin/publish.php` pozivajući ga putem cron rasporeda, uz odgovarajuće `BAZNA_PRIVATE_DIR` i `BAZNA_PUBLIC_URL`; modul i dalje zahtijeva autorizaciju i CSRF kontrolu. To nije zamjena za stvarnu instalacijsku provjeru na Drupal 10/11.

## Uvoz iz Drupal Commercea

Ako su Commerce Product i Commerce Store aktivni, administrator može otvoriti `/admin/config/services/bazna/commerce-import`, odabrati trgovinu i potvrditi da pohranjene cijene odgovaraju stvarnim maloprodajnim cijenama u EUR s porezima i popustima. Nativni upit čita aktivne varijacije objavljenih proizvoda, ograničeno na 500 varijacija po trgovini. Uvoz čuva postojeće ručne stavke i povijesnu evidenciju. Nestala prethodno uvezena varijacija zaustavlja uvoz i zahtijeva pregled. Cijene u Commerceu i javni cjenik ne mijenjaju se. Dinamički price resolver, porezni obračun i više poslovnica zahtijevaju dodatnu verifikaciju; ovo nije potpuna dvosmjerna sinkronizacija.
