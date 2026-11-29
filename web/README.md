# BAZNA Web — samostalni PHP sustav

**Autor:** Brendigo · https://brendigo.com/  
**Status:** prva funkcionalna inačica; nije objavljena niti testirana na stvarnom produkcijskom hostingu.

BAZNA Web 1.1.6 pruža administratorsku prijavu i **grafičko uređivanje proizvoda, usluga i poslovnica**, pojedinačno spremanje i uklanjanje s provjerom konkurentnih izmjena, javne HTML/CSV/XML cjenike i nepromjenjivu arhivu. Devet administratorskih kartica koristi stvarne obrasce; JSON je zadržan samo za napredni uvoz/izvoz. Android čita isti **BAZNA public v1** oblik kao kod WordPressa.

## Instalacija (Apache / PHP 8.1+)

1. Raspakirajte \`BAZNA-Web-1.1.6.zip\` tako da imate \`src/\` i \`public/\`.
2. Postavite virtualni host DocumentRoot na **samo** \`/your-path/bazna-web/public\` (nikada na korijen paketa). Potrebni su PHP \`openssl\`, \`curl\`, \`dom\`, \`json\` i \`mbstring\` po potrebi.
3. Postavite server-side environment variables (nginx fastcgi_param / PHP-FPM environment / Apache SetEnv, ne klijentski JavaScript):

   \`BAZNA_PRIVATE_DIR=/srv/bazna-private/your-site\` — izvan webroota; mora biti zapisiva.

   \`BAZNA_PUBLIC_URL=https://www.primjer.hr\` — kanonska HTTPS adresa javne web-stranice; nikada ne čitati nekontrolirani \`Host\` header.

   \`BAZNA_ADMIN_PASSWORD_HASH=<password_hash(PASSWORD_DEFAULT) output>\` — lozinka nikad u Git.


4. Generirajte vrijednosti na poslužitelju:
   \`php -r 'echo password_hash(readline("Password: "), PASSWORD_DEFAULT), PHP_EOL;'\`
5. Omogućite Apache rewrite ili ekvivalentno usmjerite \`/bazna/*\` na \`web/public/index.php\`. Poslužitelj mora odbijati HTTP ili preusmjeravati na HTTPS **prije PHP-a**.
6. Otvorite \`https://www.primjer.hr/bazna/admin\`, unesite katalog. Objavite eksplicitno preko kartice **Javni cjenici**.

## Zajednički Android API

\`GET /bazna/v1/cjenici\` — discovery, pravni profil, poslovnice, RSS-like status objave.

\`GET /bazna/v1/cjenici/proizvodi/csv\` i \`/usluge/csv\` — stvarno objavljeni javni CSV.

\`GET /bazna/v1/cjenici/proizvodi/xml\` i \`/usluge/xml\` — javni XML.


\`GET /bazna/cjenik\`, \`GET /bazna/arhiva\` — javni responzivni HTML.

Android prihvaća **samo isti HTTPS host**, ne treba administratorsku prijavu ni licencni ključ. REST identitet, datum objave i privatni administrativni podaci ostaju odvojeni. Stari naziv stupca \`sidrena_cijena\` ostaje isključivo tehnička kompatibilnost sa starim Androidom i WP CSV-om; posjetitelji vide **Bazna cijena**.

## Sigurnost i zakonska točnost

Povijesna bazna cijena zahtijeva \`historical_verified: true\` i stvarni datum. Nikad se ne izvodi iz današnje redovne ili Shopify usporedne cijene. Pravilnici NN 132/2026 (1583 i 1584) primjenjuju se od 17. 11. 2026. Isticanje bazne cijene i objava digitalnog cjenika zasebne su obveze; pravni profil ne certificira trgovca.

Objave su eksplicitne, stare objave ostaju u arhivi bez automatskog brisanja. Zajedničko zaključavanje između procesa sprečava gubitak arhivskih verzija pri istodobnim objavama; obrazac odbija zastarjelu izmjenu retka pomoću SHA-256 identiteta prethodnog zapisa; lozinke/ključevi nisu u javnom API-ju. CSRF, sigurne sesije, ograničenja veličine i domene su u kodu. Prije produkcije provesti instalacijske, penetracijske, pravne i backup/restore testove.

## Brzi test

\`php web/tests/test.php\` iz korijena repozitorija. Pokrenite i \`php web/tests/test_editor.php\`. Testovi koriste lokalnu privremenu mapu i nemaju mrežne pozive. Chrome CI snima 14 Web/Joomla prikaza na 13 veličina (182 snimke), a to nije dokaz podudaranja piksela s izvornim dizajnom.

## Usluge s cijenom na upit (v1.1.6)

Nova javna REST v1 ruta `/bazna/v1/usluge-na-upit` vraća samo
objavljene `id`, `name`, `criteria` i `outlet`, bez iznosa i
bez administratorskih identiteta. Izmjene u nacrtu nisu javne dok
se katalog ne objavi. Zahtjevi su odvojeni od brojčanih CSV/XML
cjenika. Na javnoj HTML stranici prikazuju se naziv, kriteriji
i oznaka „Cijena na upit”. Shopify koristi isključivo potpisani
app-proxy: zahtjev upućen izvan valjanog proxy potpisa nije podržan.

## Javna funkcionalna podudarnost — Web PHP 1.1.6

Prikaz sada uključuje stvarno objavljene proizvode i usluge u
responzivnoj tablici sa SKU-om, trenutnom cijenom, baznom cijenom,
referentnim datumom, mjernom jedinicom i dostupnošću. Usluge
**„Cijena na upit”** pojavljuju se odvojeno s kriterijima,
bez izmišljenog broja. HTML se generira iz istog javnog snapshota
kao REST i CSV, ne iz nacrta; korisnički sadržaj se HTML-escapea.

REST `/bazna/v1/usluge-na-upit` opcionalno podržava `outlet`
i `q` za filtriranje po poslovnici i višerječnim kriterijima.
API ostaje samo za čitanje i ne sadrži administratorske podatke.
Na samostalnom Web PHP-u dodatno su dostupni pretraga i odabir poslovnice u javnom HTML-u.

## Bez aktivacije

Svi lokalni alati za uvoz, uređivanje i javnu objavu rade bez BAZNA licencnog ključa ili servisa. Potrebna je samo postojeća administratorska lozinka, CSRF i privatna mapa podataka. 


## NN 132/2026 — službeni izvozi

Osim kompatibilnih javnih v1 CSV/XML izvora, BAZNA objavljuje odvojene službene rute `/bazna/v1/sluzbeni/proizvodi/csv` i `/bazna/v1/sluzbeni/usluge/xml` (obje vrste i formata). Za službeni izvoz postavite stvarni `BAZNA_TRADER_OIB` ili `BAZNA_TRADER_MB`. Bez potvrđene povijesne cijene izvoz ne prikazuje lažnu usklađenost. Rok objave nakon izmjene je 11:00 na datum promjene; treba postaviti pouzdan scheduler na poslužitelju.


## Automatizacija objave — shared hosting

BAZNA PHP podržava **dva sigurna načina automatizacije**, bez potrebe za bazom podataka i bez ovisnosti o posjetiteljima web-stranice.

**Na administratorsko spremanje:** postavite okolišnu varijablu `BAZNA_AUTO_PUBLISH_VERIFIED=1`. Kada administrator spremi novu stavku ili katalog, BAZNA pokušava objaviti samo **potpune i potvrđene** cijene, s konfiguriranim valjanim OIB-om/MB-om i podacima prodajnog mjesta. Nepotpuni podaci ostaju u privatnom nacrtu, uz poruku o razlogu blokade. Opcija je isključena dok se izričito ne konfigurira.

**Raspored neovisan o prometu:** cron zadatak za PHP CLI, primjer (prilagodite vlastitim putanjama):

```cron
* * * * /usr/bin/php /absolute/path/to/bazna-web/bin/publish.php >> /private/logs/bazna-publish.log 2>&1
```

CLI koristi `BAZNA_PRIVATE_DIR`, `BAZNA_PUBLIC_URL` i točno jednu od `BAZNA_TRADER_OIB`/`BAZNA_TRADER_MB`. Za trgovine s više poslovnica obvezno upišite stvarne vrste, adrese i oznake prodajnih mjesta; za webshop koji nije zajednički svim prodajnim mjestima postavite `BAZNA_MAIN_STORE_TYPE`, `BAZNA_MAIN_STORE_ADDRESS` i `BAZNA_MAIN_STORE_CODE`. Testirajte izvršavanje kao hosting korisnik, vrijeme u `Europe/Zagreb` i vanjski HTTP dohvat prije 11:00 na dan izmjene.

Ponovni poziv bez novih podataka neće promijeniti arhivu niti broj pohrane. Ako je postojeći cjenik nepotpun, automatizacija javlja grešku i ne mijenja zadnji objavljeni snapshot. Nije dopušteno tumačiti ovu zaštitu kao pravnu ovjeru sadržaja. **Običan WP-Cron ili pokretanje samo pri posjetama ne jamče zakonski rok.** Prije automatskog objavljivanja provjerite pravilnu kategorizaciju proizvoda i uvjete iznimaka.

## Privatna sinkronizacija cijena

Opcionalni GET/POST `/bazna/v1/sync/draft` koristi zasebni nasumični 256-bitni Bearer token (64 mala heksadecimalna znaka). Na poslužitelju se postavlja isključivo njegov SHA-256 sažetak u `BAZNA_SYNC_TOKEN_SHA256`; Joomla koristi `BAZNA_JOOMLA_SYNC_TOKEN_SHA256`, Drupal `BAZNA_DRUPAL_SYNC_TOKEN_SHA256`. Bez konfiguracije pristup je onemogućen. HTTPS je obvezan. GET vraća privatne identifikatore, nazive, SKU i trenutne cijene, ali ne povijesne dokaze. POST `update_price` zahtijeva `expected_revision`, `collection`, `id`, `outlet`, `maloprodajna_cijena` i `operation`. Ne stvara, ne briše, ne potvrđuje povijest i ne objavljuje. Za konflikte 409 preuzmite novi nacrt. Klijent mora čuvati token izvan javnih podataka i ne zapisivati ga u dnevnike. Ugradnja klijentskih sučelja još predstoji.

## Neovisna sigurnosna kopija kataloga

CLI `web/bin/backup.php` podržava `create MAPA`, `verify MAPA` i `restore KOPIJA NOVA_MAPA`. Postavite postojeće `BAZNA_PRIVATE_DIR`, `BAZNA_PUBLIC_URL` te zasebni slučajni 256-bitni ključ kao 64 heksadecimalna znaka u `BAZNA_BACKUP_KEY_HEX` iz sigurnog spremišta. Čuvajte ključ odvojeno od kopije. Odredišna roditeljska mapa mora postojati, biti privatna i po mogućnosti na neovisnom mediju. Manifest HMAC-SHA-256 autentificira popis i sadržaj nacrta, objave i indeksiranih arhiva. Oporavak se provodi samo u novu mapu, bez automatske zamjene aktivne pohrane. Nove kopije koriste AES-256-GCM za svaku datoteku, uz zaseban izvedeni ključ, slučajnu jednokratnu vrijednost i provjeru autentičnosti. Manifest ostaje čitljiv i autentificiran; stare kopije formata 1 i dalje se mogu verificirati i vratiti. Nije potpuna kopija CMS baze, korisničkih računa, konfiguracije ili Shopify instalacije; nije automatski offsite backup. Ne koristite CLI izravno nad Shopify tenantom, jer zahtijeva zasebne lifecycle i privacy kontrole.

Dnevno kopiranje: operater može u postojeći cron/systemd raspored dodati `php web/bin/backup.php daily /privatni-medij/kopije`. Isti UTC datum ponovno verificira postojeću kopiju; ne prepisuje je i ne briše starije kopije. Ključ postavite u zaštićeno okruženje procesa, ne u javnu naredbu ili repozitorij. Svaka instalacija mora imati zasebnu roditeljsku mapu. Raspored nije automatski instaliran.

## Privatna evidencija zakonskih iznimaka

Lokalni ovlašteni operater može koristiti `php web/bin/exemptions.php status products ID '' display` (ili `services`, `on_request`; `publication` za zasebnu obvezu). Rezultat sadrži reviziju retka i glavu registra. Za `record` s istim argumentima proslijedite privatni JSON preko standardnog ulaza s `row_revision`, `register_head` i `facts` (osnova `reason`, dokumentirani `evidence` i odgovarajuće logičke činjenice). Oznaka operatera dolazi iz `BAZNA_REVIEW_OPERATOR`; lokalne OS ovlasti moraju ograničiti pristup. Ne unosite osobne podatke u dokaz. Registar `legal-exemptions.json` čuva prethodne procjene i ulazi u neovisnu sigurnosnu kopiju. Uređivanje stavke zahtijeva novu procjenu. Nema automatskog izuzeća ni javne objave dokaza. Granica je 2.000 zapisa, bez automatskog brisanja. Kontrolni lanac nije neovisna zaštita od namjerne izmjene cijelog registra; nemojte koristiti CLI izravno nad Shopify tenantom bez lifecycle kontrole. Nativna sučelja i WordPress trajni registar još nisu dostupni.

Kartica **Zakonske iznimke** omogućuje ovlaštenom Web/Joomla administratoru odabir postojeće stavke, odvojenu procjenu oba pravilnika, unos konkretnih činjenica i pregled posljednjih 20 odluka za stavku. Nepoznate činjenice ostaju neutvrđene. Nijedna procjena automatski ne uklanja cijenu iz objave. Web koristi postojeći zajednički administratorski račun; Joomla bilježi ID korisnika. Za neovisnu kontrolu operator može izvesti `php web/bin/exemptions.php checkpoint` na pouzdani odvojeni medij i kasnije proslijediti taj JSON na standardni ulaz naredbe `verify-checkpoint`. Provjera prihvaća valjane kasnije dopune, odbija vraćanje prije spremljene kontrolne vrijednosti. Nije automatski trust-anchor servis; operator mora zaštititi vanjsku kopiju od prepisivanja i provoditi provjeru.
