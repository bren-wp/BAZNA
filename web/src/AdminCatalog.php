<?php
/**
 * BAZNA shared accessible catalog editor for PHP and Joomla.
 * One rendering implementation, one UI field mapping, one Core validation
 * path: products, services and outlets no longer require raw JSON editing.
 */
declare(strict_types=1);
namespace Brendigo\Bazna;

use InvalidArgumentException;

final class AdminCatalog
{
    private const TABS = ['proizvodi' => 'products', 'usluge' => 'services', 'poslovnice' => 'outlets', 'na-upit' => 'on_request'];

    public static function collection(string $tab): string
    {
        return self::TABS[$tab] ?? throw new InvalidArgumentException('Nepoznata BAZNA kartica.');
    }

    public static function fromPost(array $post): array
    {
        $row = $post['row'] ?? [];
        if (!is_array($row)) throw new InvalidArgumentException('Neispravan redak.');
        $clean = [];
        $names = array_merge(Core::FIELDS, ['outlet', 'historical_verified', 'code', 'name', 'address', 'type', 'kriteriji']);
        foreach ($names as $field) {
            if (!array_key_exists($field, $row)) continue;
            $value = $row[$field];
            if (!is_string($value)) throw new InvalidArgumentException('Neispravan oblik polja: ' . $field);
            if ($field === 'historical_verified') {
                $clean[$field] = $value === '1';
            } else {
                $clean[$field] = trim($value);
            }
        }
        return $clean;
    }

    public static function indexFromPost(array $post): int
    {
        $raw = $post['index'] ?? '-1';
        if (!is_string($raw) || !preg_match('/^-?(?:0|[1-9]\d{0,5})$/D', $raw)) {
            throw new InvalidArgumentException('Neispravan indeks za uređivanje.');
        }
        return (int) $raw;
    }

    private static function input(string $field, string $label, array $values,
        string $type = 'text', bool $required = false, bool $readonly = false): string
    {
        $value = Core::esc((string) ($values[$field] ?? ''));
        $label = Core::esc($label);
        $name = Core::esc($field);
        $inputMode = in_array($field, ['maloprodajna_cijena','sidrena_cijena','cijena_jedinice_mjere'], true)
            ? ' inputmode="decimal"' : '';
        return '<label class="bazna-field">' . $label .
            '<input type="' . Core::esc($type) . '" name="row[' . $name . ']" value="' . $value .
            '" maxlength="800"' . ($required ? ' required' : '') .
            ($readonly ? ' readonly' : '') . $inputMode . '></label>';
    }

    private static function select(string $name, string $label, array $values, array $options): string
    {
        $selected = (string) ($values[$name] ?? '');
        $html = '<label class="bazna-field">' . Core::esc($label) .
            '<select name="row[' . Core::esc($name) . ']">';
        foreach ($options as $value => $option) {
            $html .= '<option value="' . Core::esc((string) $value) . '"' .
                ($selected === (string) $value ? ' selected' : '') . '>' .
                Core::esc($option) . '</option>';
        }
        return $html . '</select></label>';
    }

    private static function fields(string $collection, array $row, array $outlets, bool $editing): string
    {
        if ($collection === 'outlets') {
            return '<div class="bazna-fields-grid">' .
                self::input('code', 'Oznaka poslovnice', $row, 'text', true, $editing) .
                self::input('name', 'Naziv poslovnice', $row, 'text', true) .
                self::input('address', 'Adresa poslovnice', $row) .
                self::input('type', 'Vrsta prodajnog mjesta (službeni cjenik)', $row) .
                '</div>';
        }
        if ($collection === 'on_request') {
            $html = '<div class="bazna-fields-grid">' .
                '<input type="hidden" name="row[id]" value="' . Core::esc((string) ($row['id'] ?? '')) . '">' .
                self::input('naziv', 'Naziv usluge na upit', $row, 'text', true) .
                self::input('kriteriji', 'Kriteriji određivanja cijene', $row, 'text', true);
            $selected = (string) ($row['outlet'] ?? '');
            $html .= '<label class="bazna-field">Poslovnica<select name="row[outlet]">';
            $html .= '<option value="">Glavni katalog</option>';
            foreach ($outlets as $outlet) {
                $code = (string) ($outlet['code'] ?? '');
                $html .= '<option value="' . Core::esc($code) . '"' .
                    ($code === $selected ? ' selected' : '') . '>' .
                    Core::esc((string) ($outlet['name'] ?? $code)) . '</option>';
            }
            return $html . '</select></label></div>';
        }
        $html = '<div class="bazna-fields-grid">' .
            '<input type="hidden" name="row[id]" value="' . Core::esc((string) ($row['id'] ?? '')) . '">' .
            self::input('naziv', 'Naziv ' . ($collection === 'products' ? 'proizvoda' : 'usluge'), $row, 'text', true) .
            self::input('maloprodajna_cijena', 'Aktualna cijena (€)', $row, 'text', true) .
            self::input('sidrena_cijena', 'Bazna cijena (€)', $row) .
            self::input('sidrena_datum', 'Datum bazne cijene', $row, 'date') .
            self::input('historical_source', 'Interna oznaka povijesnog dokaza (bez osobnih podataka)', $row) .
            self::select('reference_scope', 'Referentna skupina', $row, [
                '' => 'Odaberite nakon provjere',
            ] + ($collection === 'products' ? [
                'legacy_fmcg' => 'Hrana, piće, kozmetika, sredstva za čišćenje, toaletne potrepštine i proizvodi za kućanstvo — 2. 5. 2025.',
                'general_goods_services' => 'Ostala roba — 10. 9. 2026.',
            ] : ['general_goods_services' => 'Usluge — 10. 9. 2026.'])) .
            self::select('historical_method', 'Metoda povijesne bazne cijene', $row, [
                '' => 'Odaberite na temelju evidencije',
                'reference_day' => 'Cijena na referentni dan',
                'first_offer' => 'Cijena prve ponude',
            ] + ($collection === 'products' ? [
                'discount_lowest_30d' => 'Prva skupina robe: najniža 30 dana prije početka popusta',
                'discount_previous_retail' => 'Ostala roba: prethodna maloprodajna cijena',
            ] : ['discount_previous_retail' => 'Prethodna maloprodajna cijena'])) .
            self::input('naziv_posebnog_oblika', 'Poseban oblik prodaje (prazno ako se ne primjenjuje)', $row);
        if ($collection === 'products') {
            $html .= self::input('sku', 'Šifra robe', $row) .
            self::input('marka', 'Marka / pružatelj', $row) .
            self::input('barkod', 'Barkod', $row) .
            self::input('ean_barkod', 'EAN-8 ili EAN-13', $row) .
            self::input('neto_kolicina', 'Neto količina (ako je primjenjivo)', $row) .
            self::input('jedinica_mjere', 'Jedinica mjere', $row) .
            self::input('cijena_jedinice_mjere', 'Cijena po jedinici mjere (€)', $row) .
            self::input('dostupnost', 'Dostupnost', $row) .
            self::input('slika_url', 'HTTPS adresa slike', $row, 'url');
        }
        $html .= '<label class="bazna-field">Poslovnica<select name="row[outlet]">';
        $selected = (string) ($row['outlet'] ?? '');
        $html .= '<option value="">Glavni katalog</option>';
        foreach ($outlets as $outlet) {
            $code = (string) ($outlet['code'] ?? '');
            $html .= '<option value="' . Core::esc($code) . '"' . ($code === $selected ? ' selected' : '') .
                '>' . Core::esc((string) ($outlet['name'] ?? $code)) . '</option>';
        }
        $html .= '</select></label></div>';
        $html .= '<label class="bazna-check"><input type="hidden" name="row[historical_verified]" value="0">' .
            '<input type="checkbox" name="row[historical_verified]" value="1"' .
            (!empty($row['historical_verified']) ? ' checked' : '') .
            '> Potvrđujem da sam provjerio izvor, referentnu skupinu i primijenjeno zakonsko pravilo. Potvrda ne ovjerava podatke trgovca.</label>';
        return $html;
    }


    private const EXEMPTION_REASONS = [
        'none' => 'Nema iznimke',
        'regulated_price' => 'Cijena uređena posebnim propisom ili pravnim aktom',
        'group_or_payment_discount' => 'Popust za skupinu potrošača ili način plaćanja',
        'personalized_price' => 'Individualno personalizirana cijena',
        'dynamic_price' => 'Dinamički formirana neusporediva cijena',
        'vending_machine' => 'Cijena na automatu',
        'intermediary_channel' => 'Posrednički kanal',
        'business_only' => 'Isključivo poslovni kupci',
        'no_website' => 'Trgovac nema mrežnu stranicu',
    ];
    private const EXEMPTION_FACTS = [
        'consumer_offer' => 'Ponuda je namijenjena potrošačima',
        'merchant_website' => 'Trgovac ima mrežnu stranicu',
        'price_determined_by_legal_act' => 'Poseban pravni akt određuje konkretnu cijenu',
        'restricted_consumer_group_or_payment' => 'Popust je ograničen na skupinu ili način plaćanja',
        'exclusive_individual_offer' => 'Ponuda je isključivo individualna',
        'consumer_specific_needs' => 'Cijena ovisi o posebnim potrebama potrošača',
        'not_objectively_comparable' => 'Cijena nije objektivno usporediva',
        'standard_comparable_price_element' => 'Postoje standardni usporedivi elementi cijene',
        'dynamic_formation' => 'Cijena se dinamički formira',
        'no_objectively_comparable_elements' => 'Nema objektivno usporedivih elemenata',
        'cannot_link_elements_to_reference_date' => 'Elemente nije moguće povezati s referentnim datumom',
        'price_displayed_on_machine' => 'Cijena je istaknuta na automatu',
        'intermediary_channel_only' => 'Radi se isključivo o posredničkom kanalu',
        'selling_or_advertising_merchant_products' => 'Posrednik prodaje ili oglašava proizvode trgovca',
    ];
    private const EXEMPTION_STATUS = [
        'required' => 'Obveza se primjenjuje',
        'review_required' => 'Potrebna procjena',
        'stale_review_required' => 'Stavka je izmijenjena — potrebna nova procjena',
        'exemption_candidate' => 'Moguća iznimka — potrebna pravna potvrda',
        'scope_candidate' => 'Moguće izuzeće iz područja primjene — potrebna potvrda',
    ];

    /** Only the authenticated CMS entrypoint may call this handler. */
    public static function recordExemption(Core $core, array $post, string $operator): array
    {
        foreach (['collection', 'id', 'outlet', 'obligation', 'row_revision', 'register_head', 'reason', 'evidence', 'legal_act'] as $name) {
            if (!is_string($post[$name] ?? null)) throw new InvalidArgumentException('Neispravan obrazac procjene.');
        }
        if (!isset(self::EXEMPTION_REASONS[$post['reason']])) throw new InvalidArgumentException('Odaberite osnovu procjene.');
        $facts = ['reason' => $post['reason'], 'evidence' => trim($post['evidence']), 'legal_act' => trim($post['legal_act'])];
        $submitted = $post['facts'] ?? [];
        if (!is_array($submitted)) throw new InvalidArgumentException('Neispravan unos činjenica.');
        foreach ($submitted as $key => $value) {
            if (!isset(self::EXEMPTION_FACTS[$key]) || !in_array($value, ['', 'yes', 'no'], true)) {
                throw new InvalidArgumentException('Neispravna činjenica.');
            }
            if ($value !== '') $facts[$key] = $value === 'yes';
        }
        return $core->recordExemptionAssessment($post['collection'], $post['id'], $post['outlet'],
            $post['obligation'], $facts, $operator, $post['row_revision'], $post['register_head']);
    }

    /** Render an authenticated, read-only review plus explicit record form. */
    public static function renderExemptions(Core $core, string $url, string $csrfHtml, array $query): string
    {
        $collection = is_string($query['collection'] ?? null) ? $query['collection'] : 'products';
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        $outlet = is_string($query['outlet'] ?? null) ? $query['outlet'] : '';
        $groups = ['products' => 'Roba', 'services' => 'Usluge', 'on_request' => 'Cijena na upit'];
        if (!isset($groups[$collection])) $collection = 'products';
        $page = max(1, min(200, (int) (is_scalar($query['page'] ?? null) ? $query['page'] : 1)));
        $html = '<section class="bazna-panel bazna-catalog-editor"><h2>Zakonske iznimke</h2><p>Procjenjuju se konkretne cijene, zasebno prema oba pravilnika NN 132/2026. Procjena ne uklanja stavke iz cjenika i ne predstavlja pravnu potvrdu. Ne unosite osobne podatke u dokaz.</p>';
        foreach ($groups as $key => $label) {
            $html .= '<p><a href="' . Core::esc($url . '&collection=' . $key) . '">' . Core::esc($label) . '</a></p>';
        }
        $rows = $core->read('draft.json')[$collection] ?? [];
        if ($id === '') {
            $html .= '<h3>Odaberite stavku — ' . Core::esc($groups[$collection]) . '</h3>';
            foreach (array_slice($rows, ($page - 1) * 60, 60) as $row) {
                $link = $url . '&' . http_build_query(['collection' => $collection,
                    'id' => $row['id'], 'outlet' => $row['outlet'] ?? ''], '', '&', PHP_QUERY_RFC3986);
                $html .= '<p><a href="' . Core::esc($link) . '">' . Core::esc((string) $row['naziv']) .
                    '</a> · ' . Core::esc((string) (($row['outlet'] ?? '') ?: 'Glavni katalog')) . '</p>';
            }
            if (!$rows) $html .= '<p>Nema stavki za procjenu.</p>';
            if ($page > 1) $html .= '<p><a href="' . Core::esc($url . '&collection=' . $collection . '&page=' . ($page - 1)) . '">Prethodna stranica</a></p>';
            if ($page * 60 < count($rows)) $html .= '<p><a href="' . Core::esc($url . '&collection=' . $collection . '&page=' . ($page + 1)) . '">Sljedeća stranica</a></p>';
            return $html . '</section>';
        }
        $matches = array_values(array_filter($rows, static fn(array $r): bool =>
            ($r['id'] ?? '') === $id && ($r['outlet'] ?? '') === $outlet));
        if (count($matches) !== 1) return $html . '<p>Stavka više nije dostupna ili nije jedinstvena.</p></section>';
        $html .= '<h3>' . Core::esc((string) $matches[0]['naziv']) . '</h3>';
        $actionUrl = $url . '&' . http_build_query(['collection' => $collection, 'id' => $id, 'outlet' => $outlet], '', '&', PHP_QUERY_RFC3986);
        foreach (['display' => 'Isticanje bazne cijene (1583)', 'publication' => 'Objava cjenika (1584)'] as $obligation => $label) {
            $state = $core->exemptionAssessmentStatus($collection, $id, $outlet, $obligation);
            $html .= '<details class="bazna-entry" open><summary>' . Core::esc($label) . '</summary><p role="status">' .
                Core::esc(self::EXEMPTION_STATUS[$state['status']] ?? 'Potrebna procjena') . '</p>';
            $html .= '<form method="post" action="' . Core::esc($actionUrl) . '">' . $csrfHtml;
            foreach (['action' => 'record_exemption', 'collection' => $collection, 'id' => $id, 'outlet' => $outlet,
                'obligation' => $obligation, 'row_revision' => $state['row_revision'], 'register_head' => $state['register_head']] as $name => $value) {
                $html .= '<input type="hidden" name="' . Core::esc($name) . '" value="' . Core::esc($value) . '">';
            }
            $html .= '<label class="bazna-field">Osnova procjene<select name="reason" required><option value="">Odaberite</option>';
            foreach (self::EXEMPTION_REASONS as $key => $text) $html .= '<option value="' . Core::esc($key) . '">' . Core::esc($text) . '</option>';
            $html .= '</select></label><label class="bazna-field">Oznaka dokaza i obrazloženje<input name="evidence" required minlength="12" maxlength="800"></label>' .
                '<label class="bazna-field">Poseban propis ili pravni akt (ako je primjenjivo)<input name="legal_act" maxlength="500"></label>';
            $html .= '<div class="bazna-fields-grid">';
            foreach (self::EXEMPTION_FACTS as $key => $text) {
                $html .= '<label class="bazna-field">' . Core::esc($text) . '<select name="facts[' . Core::esc($key) .
                    ']"><option value="">Nije utvrđeno</option><option value="yes">Da</option><option value="no">Ne</option></select></label>';
            }
            $html .= '</div><button type="submit">Spremi procjenu</button></form></details>';
        }
        $html .= '<h3>Prethodne procjene</h3>';
        $count = 0;
        foreach (array_reverse($core->exemptionRegister()['events']) as $event) {
            if ($event['collection'] !== $collection || $event['id'] !== $id || $event['outlet'] !== $outlet) continue;
            $html .= '<details class="bazna-entry"><summary>' . Core::esc($event['created_at'] . ' — ' .
                (self::EXEMPTION_STATUS[$event['assessment']['status']] ?? 'Potrebna procjena')) . '</summary><p>' .
                Core::esc($event['assessment']['rulebook']) . '</p><p>' .
                Core::esc($event['facts']['evidence']) . '</p></details>';
            if (++$count === 20) break;
        }
        if ($count === 0) $html .= '<p>Nema prethodnih procjena.</p>';
        return $html . '</section>';
    }

    public static function render(string $tab, array $draft, string $url,
        string $csrfHtml, int $page = 1): string
    {
        $collection = self::collection($tab);
        $rows = $draft[$collection] ?? [];
        if (!is_array($rows)) $rows = [];
        $page = max(1, min(1000, $page));
        $start = ($page - 1) * 60;
        $outlets = $draft['outlets'] ?? [];
        $headline = ['products' => 'Proizvodi', 'services' => 'Usluge', 'outlets' => 'Poslovnice', 'on_request' => 'Cijena na upit'][$collection];
        $html = '<section class="bazna-panel bazna-catalog-editor"><h2>' . Core::esc($headline) .
            '</h2><p class="bazna-muted">Svi podaci ostaju u nacrtu do zasebne objave. ' .
            'Bazna cijena unosi se samo na temelju dokaza, a pravilo najniže cijene u 30 dana je neovisno.</p>';

        if ($collection === 'on_request') {
            $html .= '<p class="bazna-muted">Cijena na upit nije automatsko zakonsko izuzeće. '
                . 'Unaprijed određene usporedive cijene (npr. sat rada) unesite u cjenik usluga. '
                . 'Zasebno provjerite članak 4. obaju pravilnika NN 132/2026.</p>';
        }

        $html .= '<details class="bazna-entry bazna-new-entry"' . (!$rows ? ' open' : '') .
            '><summary><strong>+ Dodaj ' . ($collection === 'outlets' ? 'poslovnicu' :
            ($collection === 'products' ? 'proizvod' : 'uslugu')) . '</strong></summary>';
        $html .= '<form method="post" action="' . Core::esc($url) . '">' . $csrfHtml .
            '<input type="hidden" name="action" value="save_item">' .
            '<input type="hidden" name="collection" value="' . Core::esc($collection) . '">' .
            '<input type="hidden" name="index" value="-1">' .
            self::fields($collection, [], $outlets, false) .
            '<button type="submit">Spremi novu stavku</button></form></details>';

        $html .= '<div class="bazna-entry-count" role="status">Ukupno: <strong>' .
            count($rows) . '</strong> · Prikaz: ' . (count($rows) ? ($start + 1) : 0) .
            '–' . min($start + 60, count($rows)) . '</div>';
        foreach (array_slice($rows, $start, 60, true) as $index => $row) {
            if (!is_array($row)) continue;
            $title = (string) ($row[$collection === 'outlets' ? 'name' : 'naziv'] ?? '');
            $detail = $collection === 'outlets'
                ? (string) ($row['code'] ?? '')
                : ($collection === 'on_request' ? 'Cijena na upit' : (string) ($row['maloprodajna_cijena'] ?? '') . ' €');
            $hash = hash('sha256', json_encode($row,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $identity = '<input type="hidden" name="collection" value="' . Core::esc($collection) . '">' .
                '<input type="hidden" name="index" value="' . $index . '">' .
                '<input type="hidden" name="expected_hash" value="' . $hash . '">';
            $html .= '<details class="bazna-entry"><summary><span class="bazna-entry-name">' .
                Core::esc($title) . '</span><span class="bazna-entry-price">' .
                Core::esc($detail) . '</span></summary>';
            $html .= '<form method="post" action="' . Core::esc($url) . '">' . $csrfHtml .
                $identity . '<input type="hidden" name="action" value="save_item">' .
                self::fields($collection, $row, $outlets, true) .
                '<button type="submit">Spremi izmjene</button></form>';
            $html .= '<form class="bazna-remove-form" method="post" action="' . Core::esc($url) . '">' .
                $csrfHtml . $identity .
                '<input type="hidden" name="action" value="delete_item">' .
                '<label class="bazna-check"><input type="checkbox" name="delete_confirm" value="1" required>' .
                ' Potvrđujem uklanjanje ove stavke iz nacrta.</label>' .
                '<button class="bazna-danger" type="submit">Ukloni iz nacrta</button></form></details>';
        }
        $totalPages = (int) ceil(count($rows) / 60);
        if ($totalPages > 1) {
            $html .= '<nav class="bazna-pagination" aria-label="Stranice kataloga">';
            for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); ++$i) {
                $html .= '<a href="' . Core::esc($url . '&page=' . $i) . '"' .
                    ($i === $page ? ' aria-current="page"' : '') . '>Stranica ' . $i . '</a>';
            }
            $html .= '</nav>';
        }
        return $html . '</section>';
    }
}
