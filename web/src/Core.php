<?php
/**
 * BAZNA platform-neutral catalog and publication engine.
 * PHP 8.1+, no WordPress/Joomla/Shopify dependency and no external SDK.
 * Private storage MUST live outside the publicly served document root.
 */
declare(strict_types=1);

namespace Brendigo\Bazna;

use InvalidArgumentException;
use RuntimeException;

final class Core
{
    public const VERSION = '1.1.8';
    public const FIELDS = [
        'id', 'naziv', 'vrsta', 'sku', 'marka', 'neto_kolicina', 'ean_barkod', 'jedinica_mjere',
        'cijena_jedinice_mjere', 'maloprodajna_cijena',
        'naziv_posebnog_oblika', 'sidrena_cijena', 'sidrena_datum',
        'historical_source', 'reference_scope', 'historical_method',
        'barkod', 'dostupnost', 'slika_url',
    ];
    /**
     * Immutable v1 client feed schema. PRIVATE documentary evidence is held
     * in draft/published JSON outside DocumentRoot but NEVER sent in public
     * CSV/XML or returned to Android/Windows clients.
     *
     * Do not derive this from FIELDS: administrative fields can be added
     * without silently expanding the public API or exposing invoice IDs.
     */
    public const PUBLIC_FIELDS = [
        'id', 'naziv', 'vrsta', 'sku', 'marka', 'neto_kolicina', 'ean_barkod', 'jedinica_mjere',
        'cijena_jedinice_mjere', 'maloprodajna_cijena',
        'naziv_posebnog_oblika', 'sidrena_cijena', 'sidrena_datum',
        'barkod', 'dostupnost', 'slika_url',
    ];
    public const KINDS = ['proizvodi', 'usluge'];
    public const REFERENCE_DATES = ['legacy_fmcg' => '2025-05-02', 'general_goods_services' => '2026-09-10'];

    public function __construct(private readonly string $storage, private readonly string $baseUrl,
        private readonly ?array $traderConfiguration = null)
    {
        if (!preg_match('#^https://[a-z0-9.-]+(?::443)?(?:/[a-zA-Z0-9._~-]+)*/?$#Di', $baseUrl)) {
            throw new InvalidArgumentException('BAZNA_PUBLIC_URL mora biti javna HTTPS adresa bez upita.');
        }
        if (!str_starts_with($storage, '/') || str_contains($storage, '..')) {
            throw new InvalidArgumentException('BAZNA_PRIVATE_DIR mora biti apsolutna privatna putanja.');
        }
    }

    public function base(): string { return rtrim($this->baseUrl, '/'); }
    public function storage(): string { return $this->storage; }
    public function host(): string { return (string) parse_url($this->baseUrl, PHP_URL_HOST); }
    public function basePath(): string { return rtrim((string) parse_url($this->baseUrl, PHP_URL_PATH), '/') . '/'; }
    public function link(string $path): string { return $this->base() . '/' . ltrim($path, '/'); }

    public function ensurePrivate(): void
    {
        // Avoid realpath on a nonexistent path: enforce outside root at startup.
        $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $data = rtrim($this->storage, '/');
        if ($root !== '' && ($data === $root || str_starts_with($data, $root . '/'))) {
            throw new RuntimeException('BAZNA_PRIVATE_DIR ne smije biti unutar DOCUMENT_ROOT.');
        }
        if (!is_dir($this->storage) && !mkdir($this->storage, 0700, true) && !is_dir($this->storage)) {
            throw new RuntimeException('Privatna mapa nije dostupna.');
        }
        $realRoot = $root === '' ? false : realpath($root);
        $realData = realpath($this->storage);
        if ($realRoot !== false && $realData !== false &&
            ($realData === $realRoot || str_starts_with($realData, rtrim($realRoot, '/') . '/'))) {
            throw new RuntimeException('BAZNA_PRIVATE_DIR vodi u javni DocumentRoot.');
        }
        if (!is_writable($this->storage)) {
            throw new RuntimeException('Privatna mapa nema dozvolu pisanja.');
        }
    }

    public static function validateItem(array $input, string $kind = 'proizvodi'): array
    {
        $row = [];
        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? '';
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new InvalidArgumentException('Neispravan stupac: ' . $field);
            }
            $value = trim((string) $value);
            if (strlen($value) > 800 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                throw new InvalidArgumentException('Predugačak ili neispravan podatak: ' . $field);
            }
            $row[$field] = $value;
        }
        // The HOK templates express the special-sale flag as DA/NE.
        // Store explicit negative input as empty; keep real sale descriptions.
        if (in_array(strtolower($row['naziv_posebnog_oblika']), ['ne', 'no', 'false', '0'], true)) {
            $row['naziv_posebnog_oblika'] = '';
        }
        if ($row['naziv'] === '' || strlen($row['naziv']) > 240 || $row['maloprodajna_cijena'] === '') {
            throw new InvalidArgumentException('Naziv i aktualna maloprodajna cijena su obvezni.');
        }
        foreach (['maloprodajna_cijena', 'sidrena_cijena', 'cijena_jedinice_mjere'] as $money) {
            if ($row[$money] !== '' && !preg_match('/^\d{1,9}(?:[,.]\d{1,4})?$/D', $row[$money])) {
                throw new InvalidArgumentException('Neispravan iznos: ' . $money);
            }
        }
        if (strlen($row['historical_source']) > 500 ||
            ($row['reference_scope'] !== '' && !isset(self::REFERENCE_DATES[$row['reference_scope']])) ||
            ($row['historical_method'] !== '' && !in_array($row['historical_method'], [
                'reference_day', 'first_offer', 'discount_lowest_30d', 'discount_previous_retail',
            ], true))) {
            throw new InvalidArgumentException('Neispravan izvor, referentna skupina ili metoda bazne cijene.');
        }
        // Incomplete evidence is permitted in PRIVATE drafts. Only a complete
        // and explicitly attested record can be marked verified; publish()
        // makes incomplete drafts inaccessible through public CSV/XML/HTML.
        $verified = ($input['historical_verified'] ?? false) === true;
        $date = $row['sidrena_datum'];
        if ($date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) ||
            !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
            throw new InvalidArgumentException('Datum bazne cijene mora biti valjan YYYY-MM-DD.');
        }
        if ($verified && ($row['sidrena_cijena'] === '' ||
            self::legalEvidenceIssue(array_merge($row, ['historical_verified' => true]), $kind) !== '')) {
            throw new InvalidArgumentException('Potvrda povijesne cijene zahtijeva dokaz, referentnu skupinu, metodu i datum.');
        }
        if ($row['ean_barkod'] !== '' && !self::validEan($row['ean_barkod'])) {
            throw new InvalidArgumentException('EAN-8/EAN-13 kontrolna znamenka nije valjana.');
        }
        if ($row['neto_kolicina'] !== '' &&
            !preg_match('/^\\d{1,9}(?:[,.]\\d{1,5})?$/D', $row['neto_kolicina'])) {
            throw new InvalidArgumentException('Neto količina nije valjana.');
        }
        if ($row['slika_url'] !== '') {
            $urlHost = parse_url($row['slika_url'], PHP_URL_HOST);
            if (parse_url($row['slika_url'], PHP_URL_SCHEME) !== 'https' || !$urlHost) {
                throw new InvalidArgumentException('Fotografija mora imati HTTPS URL.');
            }
        }
        $row['historical_verified'] = ($input['historical_verified'] ?? false) === true;
        $outlet = $input['outlet'] ?? '';
        if (!is_string($outlet) || !preg_match('/^[a-zA-Z0-9-]{0,64}$/D', $outlet)) {
            throw new InvalidArgumentException('Oznaka poslovnice nije valjana.');
        }
        $row['outlet'] = $outlet;
        return $row;
    }

    /**
     * Services with individually agreed prices: descriptive criteria are
     * public only after explicit publication, never numeric CSV/XML entries.
     */
    public static function validateInquiry(array $input): array
    {
        foreach (['id', 'naziv', 'kriteriji', 'outlet'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                throw new InvalidArgumentException('Neispravno polje usluge na upit.');
            }
        }
        $id = trim($input['id'] ?? '');
        $name = trim($input['naziv'] ?? '');
        $criteria = trim($input['kriteriji'] ?? '');
        $outlet = trim($input['outlet'] ?? '');
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id) ||
            $name === '' || strlen($name) > 240 || $criteria === '' ||
            strlen($criteria) > 800 ||
            !preg_match('/^[A-Za-z0-9-]{0,64}$/D', $outlet) ||
            preg_match('/[\\x00-\\x1F]/', $name . $criteria)) {
            throw new InvalidArgumentException('Usluga na upit treba naziv, kriterije i valjanu poslovnicu.');
        }
        return ['id' => $id, 'naziv' => $name, 'kriteriji' => $criteria, 'outlet' => $outlet];
    }

    public static function validateCatalog(array $document): array
    {
        $outlets = $document['outlets'] ?? [];
        $products = $document['products'] ?? [];
        $services = $document['services'] ?? [];
        $inquiries = $document['on_request'] ?? [];
        if (!is_array($outlets) || !array_is_list($outlets) || count($outlets) > 500 ||
            !is_array($products) || !array_is_list($products) || count($products) > 10000 ||
            !is_array($services) || !array_is_list($services) || count($services) > 10000 ||
            !is_array($inquiries) || !array_is_list($inquiries) || count($inquiries) > 500) {
            throw new InvalidArgumentException('Neispravna veličina kataloga ili poslovnica.');
        }
        $seen = [];
        $cleanOutlets = [];
        foreach ($outlets as $outlet) {
            if (!is_array($outlet)) throw new InvalidArgumentException('Neispravna poslovnica.');
            $code = trim((string) ($outlet['code'] ?? ''));
            $name = trim((string) ($outlet['name'] ?? ''));
            $address = trim((string) ($outlet['address'] ?? ''));
            $type = trim((string) ($outlet['type'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $code) ||
                isset($seen[strtolower($code)]) || $name === '' || strlen($name) > 240 ||
                strlen($address) > 400 || strlen($type) > 100 ||
                preg_match('/[\x00-\x1F]/', $address . $type)) {
                throw new InvalidArgumentException('Oznaka, naziv ili adresa poslovnice nisu valjani.');
            }
            $seen[strtolower($code)] = true;
            $outletClean = ['code' => $code, 'name' => $name, 'address' => $address];
            if ($type !== '') $outletClean['type'] = $type;
            $cleanOutlets[] = $outletClean;
        }
        $result = ['outlets' => $cleanOutlets, 'products' => [], 'services' => [], 'on_request' => []];
        foreach (['products', 'services'] as $collection) {
            foreach ($document[$collection] ?? [] as $input) {
                if (!is_array($input)) throw new InvalidArgumentException('Neispravna stavka.');
                $row = self::validateItem($input, $collection === 'products' ? 'proizvodi' : 'usluge');
                if ($row['outlet'] !== '' && !isset($seen[strtolower($row['outlet'])])) {
                    throw new InvalidArgumentException('Stavka je pridružena nepostojećoj poslovnici.');
                }
                $row['vrsta'] = $collection === 'products' ? 'proizvod' : 'usluga';
                $result[$collection][] = $row;
            }
        }
        $seenInquiry = [];
        foreach ($inquiries as $input) {
            if (!is_array($input)) throw new InvalidArgumentException('Neispravna usluga na upit.');
            $row = self::validateInquiry($input);
            if (isset($seenInquiry[$row['id']]) ||
                ($row['outlet'] !== '' && !isset($seen[strtolower($row['outlet'])]))) {
                throw new InvalidArgumentException('Duplikat usluge na upit ili nepoznata poslovnica.');
            }
            $seenInquiry[$row['id']] = true;
            $result['on_request'][] = $row;
        }
        return $result;
    }

    private function file(string $name): string
    {
        if (!preg_match('/^[a-z0-9-]+\.json$/D', $name)) throw new InvalidArgumentException('Neispravna datoteka.');
        return rtrim($this->storage, '/') . '/' . $name;
    }

    public function read(string $file): array
    {
        $path = $this->file($file);
        if (!is_file($path)) return ['outlets' => [], 'products' => [], 'services' => [], 'on_request' => []];
        if (filesize($path) > 8 * 1024 * 1024) throw new RuntimeException('Katalog prelazi dopuštenu veličinu.');
        $value = json_decode((string) file_get_contents($path), true, 40, JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new RuntimeException('Neispravna spremljena datoteka.');
        return $value;
    }

    public function write(string $file, array $data): void
    {
        $this->ensurePrivate();
        $path = $this->file($file);
        $lock = fopen($path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Pohrana je zauzeta.');
        try {
            $temp = tempnam($this->storage, '.bazna-');
            if ($temp === false) throw new RuntimeException('Nema mjesta za pohranu.');
            try {
                $bytes = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (strlen($bytes) > 8 * 1024 * 1024 || file_put_contents($temp, $bytes, LOCK_EX) !== strlen($bytes)) {
                    throw new RuntimeException('Pohrana nije uspjela.');
                }
                chmod($temp, 0600);
                if (!rename($temp, $path)) throw new RuntimeException('Zamjena pohrane nije uspjela.');
            } finally {
                if (is_file($temp)) unlink($temp);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * One cross-process lock serializes the WHOLE catalog transaction.
     * Per-file atomic renames alone do not protect concurrent read/modify/write
     * operations or preserve previous prices while two admins publish.
     */
    private function catalogTransaction(callable $action): mixed
    {
        $this->ensurePrivate();
        $handle = fopen(rtrim($this->storage, '/') . '/catalog-transaction.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Nije moguće zaključati BAZNA katalog.');
        }
        try {
            $this->recoverPublicationLocked();
            return $action();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * An existing attestation is revoked when any of its underlying historic
     * inputs change. This also applies to entire JSON/Shopify catalog imports:
     * a copied "verified=true" flag may not survive a changed reference price.
     */
    private static function revokeStaleEvidence(array $before, array $after): array
    {
        $inputs = ['sidrena_cijena', 'sidrena_datum', 'historical_source',
            'reference_scope', 'historical_method'];
        foreach (['products', 'services'] as $kind) {
            $oldRows = [];
            foreach ($before[$kind] ?? [] as $row) {
                if (is_array($row) && is_scalar($row['id'] ?? null)) {
                    $key = json_encode([(string) $row['id'], (string) ($row['outlet'] ?? '')], JSON_THROW_ON_ERROR);
                    // Ambiguous legacy rows cannot carry an old attestation.
                    $oldRows[$key] = array_key_exists($key, $oldRows) ? false : $row;
                }
            }
            foreach ($after[$kind] ?? [] as $index => $row) {
                if (!is_array($row) || !is_scalar($row['id'] ?? null)) continue;
                $key = json_encode([(string) $row['id'], (string) ($row['outlet'] ?? '')], JSON_THROW_ON_ERROR);
                $old = $oldRows[$key] ?? null;
                if ($old === false) {
                    $after[$kind][$index]['historical_verified'] = false;
                    continue;
                }
                // A first documented attestation is permitted while editing
                // an earlier unverified draft. Only an ALREADY attested
                // historic value can carry a stale checked flag forward.
                if (!is_array($old) || ($old['historical_verified'] ?? false) !== true) continue;
                foreach ($inputs as $field) {
                    if ((string) ($old[$field] ?? '') !== (string) ($row[$field] ?? '')) {
                        $after[$kind][$index]['historical_verified'] = false;
                        break;
                    }
                }
            }
        }
        return $after;
    }

    /** Opaque revision of the exact private draft, not of its public projection. */
    public static function draftRevision(array $document): string
    {
        return hash('sha256', json_encode($document,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Full-document writers must carry the revision observed before editing
     * or remote fetching. Check it under the same lock as the replacement.
     * The optional argument remains for existing trusted local callers.
     */
    public function syncDraftRequest(string $method, bool $https, string $authorization,
        string $tokenHash, string $body = ''): array
    {
        $error = static fn(int $status, string $code): array => [$status, ['error' => $code]];
        if (!$https) return $error(403, 'https_required');
        if (!preg_match('/^[a-f0-9]{64}$/D', $tokenHash)) return $error(503, 'sync_disabled');
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization, $matches) ||
            !hash_equals($tokenHash, hash('sha256', $matches[1]))) {
            return $error(401, 'unauthorized');
        }
        if (!in_array($method, ['GET', 'POST'], true)) return $error(405, 'method_not_allowed');
        if (strlen($body) > 16384) return $error(413, 'request_too_large');
        if ($method === 'GET') {
            $draft = $this->read('draft.json');
            $rows = [];
            $identities = [];
            foreach (['products', 'services'] as $collection) {
                foreach ($draft[$collection] ?? [] as $row) {
                    $id = (string) ($row['id'] ?? '');
                    $outlet = (string) ($row['outlet'] ?? '');
                    $key = json_encode([$collection, $id, $outlet], JSON_THROW_ON_ERROR);
                    if ($id === '' || isset($identities[$key])) {
                        return $error(409, 'ambiguous_identity');
                    }
                    $identities[$key] = true;
                    $rows[] = ['id' => $id, 'collection' => $collection,
                        'outlet' => $outlet, 'naziv' => (string) $row['naziv'],
                        'sku' => (string) ($row['sku'] ?? ''),
                        'maloprodajna_cijena' => (string) $row['maloprodajna_cijena']];
                    if (count($rows) > 5000) return $error(413, 'catalog_too_large');
                }
            }
            $result = ['schema' => 1, 'mode' => 'price_draft',
                'revision' => self::draftRevision($draft), 'rows' => $rows];
            if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 1048576) {
                return $error(413, 'catalog_too_large');
            }
            return [200, $result];
        }
        try {
            $input = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $error(400, 'invalid_json');
        }
        $keys = ['expected_revision', 'operation', 'collection', 'id', 'outlet', 'maloprodajna_cijena'];
        if (!is_array($input) || count($input) !== count($keys)) return $error(400, 'invalid_request');
        foreach ($keys as $key) {
            if (!isset($input[$key]) || !is_string($input[$key])) return $error(400, 'invalid_request');
        }
        if ($input['operation'] !== 'update_price' ||
            !in_array($input['collection'], ['products', 'services'], true) ||
            !preg_match('/^[a-f0-9]{64}$/D', $input['expected_revision']) ||
            $input['id'] === '' || strlen($input['id']) > 800 ||
            !preg_match('/^[A-Za-z0-9-]{0,64}$/D', $input['outlet']) ||
            !preg_match('/^\d{1,9}(?:[,.]\d{1,2})?$/D', $input['maloprodajna_cijena'])) {
            return $error(400, 'invalid_request');
        }
        return $this->catalogTransaction(function () use ($input, $error): array {
            $draft = $this->read('draft.json');
            $revision = self::draftRevision($draft);
            if (!hash_equals($revision, $input['expected_revision'])) {
                return [409, ['error' => 'revision_conflict', 'revision' => $revision]];
            }
            $collection = $input['collection'];
            $matches = [];
            foreach ($draft[$collection] ?? [] as $index => $row) {
                if ((string) ($row['id'] ?? '') === $input['id'] &&
                    (string) ($row['outlet'] ?? '') === $input['outlet']) $matches[] = $index;
            }
            if (count($matches) !== 1) return $error(409, 'ambiguous_or_missing_identity');
            $index = $matches[0];
            // Validate the changed row without normalizing unrelated legacy records.
            $changed = $draft[$collection][$index];
            $changed['maloprodajna_cijena'] = $input['maloprodajna_cijena'];
            try {
                self::validateItem($changed, $collection === 'products' ? 'proizvodi' : 'usluge');
            } catch (InvalidArgumentException $exception) {
                return $error(422, 'invalid_existing_row');
            }
            $draft[$collection][$index] = $changed;
            $this->write('draft.json', $draft);
            return [200, ['ok' => true, 'schema' => 1, 'published' => false,
                'revision' => self::draftRevision($draft)]];
        });
    }

    public function saveDraft(array $document, ?string $expectedRevision = null): void
    {
        $this->catalogTransaction(function () use ($document, $expectedRevision): void {
            $before = $this->read('draft.json');
            if ($expectedRevision !== null &&
                (!preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) ||
                 !hash_equals(self::draftRevision($before), $expectedRevision))) {
                throw new InvalidArgumentException('Nacrt je izmijenjen u drugoj sesiji. Osvježite podatke prije spremanja.');
            }
            $prepared = self::revokeStaleEvidence($before, $document);
            $this->write('draft.json', self::validateCatalog($prepared));
        });
    }

    /**
     * Update a single item from the same UI used by standalone PHP and Joomla.
     * Reject a stale form rather than overwriting another admin's changes.
     * $index is -1 for a new row; otherwise a zero-based draft row index.
     */
    public function modifyRow(string $collection, int $index, ?array $row, string $expectedHash = ''): void
    {
        if (!in_array($collection, ['products', 'services', 'outlets', 'on_request'], true) ||
            $index < -1 || $index > 10000) {
            throw new InvalidArgumentException('Nevaljana zbirka ili indeks retka.');
        }
        $this->catalogTransaction(function () use ($collection, $index, $row, $expectedHash): void {
            $draft = $this->read('draft.json');
            $before = $draft;
            $rows = $draft[$collection] ?? [];
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new RuntimeException('Neispravan zapis kataloga.');
            }
            if ($index === -1) {
                if ($row === null) throw new InvalidArgumentException('Nema retka za brisanje.');
                if ($expectedHash !== '') throw new InvalidArgumentException('Nevaljan novi redak.');
                if ($collection !== 'outlets' && trim((string) ($row['id'] ?? '')) === '') {
                    $row['id'] = 'bazna-' . bin2hex(random_bytes(8));
                }
                $rows[] = $row;
            } else {
                if (!isset($rows[$index]) || !is_array($rows[$index]) ||
                    !preg_match('/^[a-f0-9]{64}$/D', $expectedHash)) {
                    throw new InvalidArgumentException('Redak više ne postoji ili zahtjev nema verziju.');
                }
                $actualHash = hash('sha256', json_encode($rows[$index],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                if (!hash_equals($actualHash, $expectedHash)) {
                    throw new InvalidArgumentException('Podaci su izmijenjeni u drugoj sesiji. Osvježite stranicu.');
                }
                if ($row === null) {
                    array_splice($rows, $index, 1);
                } else {
                    // IDs and outlet codes are stable references. Renaming an
                    // outlet requires an explicit migration, not an implicit
                    // deletion of its assigned products and archived links.
                    $identity = $collection === 'outlets' ? 'code' : 'id';
                    if ((string) ($rows[$index][$identity] ?? '') !==
                        (string) ($row[$identity] ?? '')) {
                        throw new InvalidArgumentException('Identifikator postojećeg retka nije moguće mijenjati.');
                    }
                    // Hidden/non-applicable UI fields remain stored across upgrades.
                    // An explicitly submitted empty value still clears that field.
                    $rows[$index] = array_replace($rows[$index], $row);
                }
            }
            $draft[$collection] = $rows;
            $draft = self::revokeStaleEvidence($before, $draft);
            $validated = self::validateCatalog($draft);
            if ($collection !== 'outlets') {
                $seen = [];
                foreach ($validated[$collection] as $item) {
                    $id = (string) ($item['id'] ?? '');
                    if ($id === '' || isset($seen[$id])) {
                        throw new InvalidArgumentException('Šifra stavke mora biti jedinstvena.');
                    }
                    $seen[$id] = true;
                }
            }
            $this->write('draft.json', $validated);
        });
    }

    /**
     * Atomic publication. Auto mode is idempotent and refuses an incomplete
     * official catalog; manual publication stays available for legacy clients.
     * No website traffic or WP-Cron is needed when a server scheduler invokes
     * bin/publish.php periodically.
     */
    /** Complete a durable publication intent before another writer proceeds.
     * Each component remains separately bounded by the legacy JSON size limit.
     * The marker contains only checksums, never duplicate catalog contents.
     */
    /** Operator-only independent, authenticated backup. Destination must
     * be a new directory outside the live catalog and document root. */
    public function createIndependentBackup(string $destination, string $key, bool $encrypted = true): void
    {
        self::backupKey($key);
        $this->catalogTransaction(function () use ($destination, $key, $encrypted): void {
            $target = self::newBackupPath($destination, $this->storage);
            $temp = $target . '.partial-' . bin2hex(random_bytes(12));
            if (!mkdir($temp, 0700)) throw new RuntimeException('Nije moguće pripremiti sigurnosnu kopiju.');
            // Incomplete copies remain clearly named .partial and never
            // replace an existing verified backup.
            $files = [];
            $names = ['draft.json', 'published.json', 'archive.json', 'legal-exemptions.json'];
            // Never make a verified copy of a corrupt advisory register.
            $this->exemptionRegister();
            $this->verifyStoredExports($this->read('published.json'));
            foreach ($this->read('archive.json')['versions'] ?? [] as $entry) {
                $id = $entry['id'] ?? '';
                if (!is_string($id) || !preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $id) ||
                    ($entry['file'] ?? '') !== 'archive-' . $id . '.json') {
                    throw new RuntimeException('Neispravan indeks arhive.');
                }
                $this->indexedArchiveSnapshot($entry);
                $names[] = $entry['file'];
            }
            if (count($names) > 10004 || count(array_unique($names)) !== count($names)) {
                throw new RuntimeException('Prevelik ili dupliciran indeks sigurnosne kopije.');
            }
            foreach ($names as $name) {
                $source = $this->file($name);
                if (is_link($source)) throw new RuntimeException('Nedopuštena poveznica u pohrani.');
                if (!is_file($source)) {
                    if (str_starts_with($name, 'archive-')) throw new RuntimeException('Nedostaje arhivski cjenik.');
                    continue;
                }
                if ($encrypted) {
                    $plain = self::backupReadJson($source);
                    $bytes = self::encryptBackupBytes($plain, $key, $this->base(), $name);
                    self::backupWrite($temp . '/' . $name, $bytes);
                    $files[$name] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                        'encrypted' => true];
                } else {
                    $files[$name] = self::copyBackupFile($source, $temp . '/' . $name);
                }
            }
            ksort($files, SORT_STRING);
            $manifest = json_encode(['schema' => $encrypted ? 2 : 1, 'site' => $this->base(), 'created_at' => gmdate('c'),
                'files' => $files], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            self::backupWrite($temp . '/manifest.json', $manifest);
            self::backupWrite($temp . '/manifest.hmac', hash_hmac('sha256', $manifest, $key));
            self::verifyIndependentBackup($temp, $key, $this->base());
            if (file_exists($target) || is_link($target) || !rename($temp, $target)) {
                throw new RuntimeException('Sigurnosna kopija nije zaključena.');
            }
        });
    }

    private static function backupKey(string $key): void
    {
        if (strlen($key) !== 32) throw new InvalidArgumentException('Potreban je zaseban 256-bitni ključ sigurnosne kopije.');
    }

    private static function newBackupPath(string $path, string $excluded): string
    {
        if (!str_starts_with($path, '/') || str_contains($path, '..') || str_ends_with($path, '/') ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', basename($path))) {
            throw new InvalidArgumentException('Neispravna odredišna putanja.');
        }
        $parent = realpath(dirname($path));
        if ($parent === false || !is_dir($parent)) throw new RuntimeException('Odredišna mapa ne postoji.');
        $target = rtrim($parent, '/') . '/' . basename($path);
        $live = realpath($excluded);
        $public = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        foreach ([$live, $public] as $blocked) {
            if ($blocked !== false && ($target === $blocked || str_starts_with($target, rtrim($blocked, '/') . '/'))) {
                throw new RuntimeException('Odredište mora biti izvan izvorne i javne pohrane.');
            }
        }
        if (file_exists($target) || is_link($target)) throw new RuntimeException('Odredište već postoji.');
        return $target;
    }

    private static function backupWrite(string $path, string $bytes): void
    {
        $stream = fopen($path, 'xb');
        if ($stream === false) throw new RuntimeException('Neuspjelo spremanje sigurnosne kopije.');
        try {
            if (!chmod($path, 0600) || fwrite($stream, $bytes) !== strlen($bytes) ||
                !fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Neuspjelo trajno spremanje sigurnosne kopije.');
            }
        } finally { fclose($stream); }
    }

    /** AES-256-GCM with a fresh 96-bit nonce for each file.
     * Domain separation binds ciphertext to its exact installation and filename.
     * Manifest authentication retains the schema-1 key contract.
     */
    private static function encryptionKey(string $key): string
    {
        return hash_hkdf('sha256', $key, 32, 'BAZNA independent backup AES-256-GCM v2');
    }

    private static function encryptBackupBytes(string $plain, string $key, string $site, string $name): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::encryptionKey($key),
            OPENSSL_RAW_DATA, $nonce, $tag, "BAZNA-BACKUP-V2\0" . $site . "\0" . $name, 16);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            throw new RuntimeException('Šifriranje sigurnosne kopije nije uspjelo.');
        }
        return $nonce . $tag . $cipher;
    }

    private static function decryptBackupBytes(string $bytes, string $key, string $site, string $name): string
    {
        if (strlen($bytes) < 28 || strlen($bytes) > 8388636) {
            throw new RuntimeException('Neispravan šifrirani zapis.');
        }
        $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', self::encryptionKey($key),
            OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16),
            "BAZNA-BACKUP-V2\0" . $site . "\0" . $name);
        if (!is_string($plain) || !is_array(json_decode($plain, true, 40, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Autentičnost šifriranog zapisa nije potvrđena.');
        }
        return $plain;
    }

    private static function backupReadJson(string $source): string
    {
        if (is_link($source) || !is_file($source) || filesize($source) > 8 * 1024 * 1024) {
            throw new RuntimeException('Neispravna datoteka sigurnosne kopije.');
        }
        $bytes = file_get_contents($source, false, null, 0, 8 * 1024 * 1024 + 1);
        if (!is_string($bytes) || strlen($bytes) > 8 * 1024 * 1024 ||
            !is_array(json_decode($bytes, true, 40, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Neispravni podaci sigurnosne kopije.');
        }
        return $bytes;
    }

    private static function copyBackupFile(string $source, string $target): array
    {
        $bytes = self::backupReadJson($source);
        self::backupWrite($target, $bytes);
        return ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    public static function verifyIndependentBackup(string $directory, string $key, string $site): array
    {
        self::backupKey($key);
        if (!is_dir($directory) || is_link($directory)) throw new RuntimeException('Nedostaje sigurnosna kopija.');
        foreach (['manifest.json', 'manifest.hmac'] as $name) {
            if (is_link($directory . '/' . $name) || !is_file($directory . '/' . $name)) {
                throw new RuntimeException('Nedostaje manifest sigurnosne kopije.');
            }
        }
        $manifest = file_get_contents($directory . '/manifest.json', false, null, 0, 2097153);
        $mac = file_get_contents($directory . '/manifest.hmac', false, null, 0, 65);
        if (!is_string($manifest) || strlen($manifest) > 2097152 || !is_string($mac) ||
            !hash_equals(hash_hmac('sha256', $manifest, $key), $mac)) {
            throw new RuntimeException('Autentičnost sigurnosne kopije nije potvrđena.');
        }
        $doc = json_decode($manifest, true, 10, JSON_THROW_ON_ERROR);
        $schema = $doc['schema'] ?? null;
        if (!in_array($schema, [1, 2], true) || ($doc['site'] ?? null) !== rtrim($site, '/') ||
            !is_array($doc['files'] ?? null) || count($doc['files']) > 10004) {
            throw new RuntimeException('Sigurnosna kopija ne pripada ovoj instalaciji.');
        }
        $expected = ['manifest.json', 'manifest.hmac'];
        foreach ($doc['files'] as $name => $entry) {
            if (!preg_match('/^(?:draft|published|archive|legal-exemptions|archive-[0-9]{14}-[a-f0-9]{12})\.json$/D', $name)) {
                throw new RuntimeException('Neispravna datoteka manifesta.');
            }
            $path = $directory . '/' . $name;
            if (is_link($path) || !is_file($path) || !is_int($entry['size'] ?? null) ||
                $entry['size'] < 0 || $entry['size'] > ($schema === 2 ? 8388636 : 8388608) ||
                ($schema === 2 ? (($entry['encrypted'] ?? null) !== true) : array_key_exists('encrypted', $entry)) ||
                filesize($path) !== $entry['size'] ||
                !is_string($entry['sha256'] ?? null) ||
                !hash_equals($entry['sha256'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Integritet sigurnosne kopije nije potvrđen.');
            }
            if ($schema === 2) {
                $bytes = file_get_contents($path, false, null, 0, 8388637);
                if (!is_string($bytes) || !hash_equals($entry['sha256'], hash('sha256', $bytes))) {
                    throw new RuntimeException('Šifrirani zapis se promijenio tijekom provjere.');
                }
                self::decryptBackupBytes($bytes, $key, rtrim($site, '/'), $name);
            }
            $expected[] = $name;
        }
        $actual = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) throw new RuntimeException('Neočekivane datoteke sigurnosne kopije.');
        return $doc['files'];
    }

    /** Restore only into a NEW directory; never overwrite active data. */
    public static function restoreIndependentBackup(string $backup, string $destination, string $key, string $site): void
    {
        $files = self::verifyIndependentBackup($backup, $key, $site);
        $target = self::newBackupPath($destination, $backup);
        $temp = $target . '.partial-' . bin2hex(random_bytes(12));
        if (!mkdir($temp, 0700)) throw new RuntimeException('Nije moguće pripremiti oporavak.');
        foreach ($files as $name => $entry) {
            if (($entry['encrypted'] ?? false) === true) {
                $source = $backup . '/' . $name;
                if (is_link($source)) throw new RuntimeException('Nedopuštena poveznica.');
                $bytes = file_get_contents($source, false, null, 0, 8388637);
                if (!is_string($bytes) || strlen($bytes) !== $entry['size'] ||
                    !hash_equals($entry['sha256'], hash('sha256', $bytes))) {
                    throw new RuntimeException('Datoteka se promijenila tijekom oporavka.');
                }
                self::backupWrite($temp . '/' . $name,
                    self::decryptBackupBytes($bytes, $key, rtrim($site, '/'), $name));
            } else {
                $copied = self::copyBackupFile($backup . '/' . $name, $temp . '/' . $name);
                if ($copied !== $entry) throw new RuntimeException('Datoteka se promijenila tijekom oporavka.');
            }
        }
        // No automatic promotion into an existing installation.
        if (file_exists($target) || is_link($target) || !rename($temp, $target)) {
            throw new RuntimeException('Oporavak nije zaključen.');
        }
    }


    /**
     * Private append-only application register. Checksums detect accidental
     * damage, not malicious replacement by a privileged storage operator.
     * Authorization is the responsibility of the private operator entrypoint.
     */
    public function exemptionRegister(): array
    {
        $path = $this->file('legal-exemptions.json');
        if (is_link($path)) throw new RuntimeException('Nedopuštena poveznica registra.');
        if (!is_file($path)) return ['schema' => 1, 'events' => [], 'head' => str_repeat('0', 64)];
        $register = $this->read('legal-exemptions.json');
        if (($register['schema'] ?? null) !== 1 || !is_array($register['events'] ?? null) ||
            !array_is_list($register['events']) || count($register['events']) > 2000) {
            throw new RuntimeException('Neispravan registar iznimaka.');
        }
        $previous = str_repeat('0', 64);
        foreach ($register['events'] as $index => $event) {
            if (!is_array($event)) throw new RuntimeException('Neispravan zapis registra.');
            $hash = $event['hash'] ?? '';
            unset($event['hash']);
            if (($event['sequence'] ?? null) !== $index + 1 ||
                ($event['previous'] ?? '') !== $previous ||
                !is_string($hash) || !hash_equals(self::draftRevision($event), $hash)) {
                throw new RuntimeException('Integritet registra nije potvrđen.');
            }
            $previous = $hash;
        }
        if (($register['head'] ?? '') !== $previous) {
            throw new RuntimeException('Završna kontrolna vrijednost registra nije potvrđena.');
        }
        return $register;
    }

    private function exemptionRow(string $collection, string $id, string $outlet): array
    {
        if (!in_array($collection, ['products', 'services', 'on_request'], true) ||
            $id === '' || strlen($id) > 800 || !preg_match('/^[A-Za-z0-9-]{0,64}$/D', $outlet)) {
            throw new InvalidArgumentException('Neispravna oznaka stavke registra.');
        }
        $matches = [];
        foreach ($this->read('draft.json')[$collection] ?? [] as $row) {
            if (($row['id'] ?? '') === $id && ($row['outlet'] ?? '') === $outlet) $matches[] = $row;
        }
        if (count($matches) !== 1) throw new InvalidArgumentException('Stavka ne postoji ili oznaka nije jedinstvena.');
        return $matches[0];
    }

    /** Record a new advisory assessment, never modify the catalog or feed. */
    public function recordExemptionAssessment(string $collection, string $id, string $outlet,
        string $obligation, array $facts, string $operator, string $expectedRowRevision,
        string $expectedRegisterHead): array
    {
        if (trim($operator) === '' || strlen($operator) > 120 || preg_match('/[\x00-\x1f]/', $operator)) {
            throw new InvalidArgumentException('Nedostaje oznaka ovlaštenog operatera.');
        }
        $allowed = ['reason', 'evidence', 'consumer_offer', 'merchant_website', 'legal_act',
            'price_determined_by_legal_act', 'restricted_consumer_group_or_payment',
            'exclusive_individual_offer', 'consumer_specific_needs', 'not_objectively_comparable',
            'standard_comparable_price_element', 'dynamic_formation', 'no_objectively_comparable_elements',
            'cannot_link_elements_to_reference_date', 'price_displayed_on_machine',
            'intermediary_channel_only', 'selling_or_advertising_merchant_products'];
        foreach ($facts as $name => $value) {
            if (!in_array($name, $allowed, true) ||
                (in_array($name, ['reason', 'evidence', 'legal_act'], true)
                    ? (!is_string($value) || strlen($value) > 800 || preg_match('/[\x00-\x1f]/', $value))
                    : !is_bool($value))) {
                throw new InvalidArgumentException('Neispravno polje procjene.');
            }
        }
        if (!is_string($facts['evidence'] ?? null) || strlen(trim($facts['evidence'])) < 12 ||
            !is_string($facts['reason'] ?? null) || trim($facts['reason']) === '') {
            throw new InvalidArgumentException('Potrebni su konkretna osnova i dokumentirani dokaz.');
        }
        return $this->catalogTransaction(function () use ($collection, $id, $outlet, $obligation,
            $facts, $operator, $expectedRowRevision, $expectedRegisterHead): array {
            $row = $this->exemptionRow($collection, $id, $outlet);
            $revision = self::draftRevision($row);
            $register = $this->exemptionRegister();
            if (!hash_equals($revision, $expectedRowRevision) ||
                !hash_equals($register['head'], $expectedRegisterHead)) {
                throw new InvalidArgumentException('Podaci ili registar su izmijenjeni. Ponovite pregled.');
            }
            if (count($register['events']) >= 2000) {
                throw new RuntimeException('Registar je dosegnuo granicu. Potreban je kontrolirani arhivski postupak.');
            }
            $facts['item_id'] = $id;
            $facts['reviewed_for'] = $obligation;
            $assessment = self::assessExemption($facts, $obligation);
            $event = ['sequence' => count($register['events']) + 1, 'previous' => $register['head'],
                'created_at' => gmdate('c'), 'operator' => $operator, 'collection' => $collection,
                'id' => $id, 'outlet' => $outlet, 'row_revision' => $revision,
                'facts' => $facts, 'assessment' => $assessment];
            $event['hash'] = self::draftRevision($event);
            $register['events'][] = $event;
            $register['head'] = $event['hash'];
            $this->write('legal-exemptions.json', $register);
            return $event;
        });
    }

    /** Private review: an amended/deleted row invalidates the last assessment. */
    public function exemptionAssessmentStatus(string $collection, string $id, string $outlet,
        string $obligation): array
    {
        if (!in_array($obligation, ['display', 'publication'], true)) {
            throw new InvalidArgumentException('Neispravna vrsta obveze.');
        }
        $row = $this->exemptionRow($collection, $id, $outlet);
        $revision = self::draftRevision($row);
        $register = $this->exemptionRegister();
        $result = ['status' => 'review_required', 'row_revision' => $revision,
            'register_head' => $register['head'], 'may_omit_from_feed' => false];
        foreach (array_reverse($register['events']) as $event) {
            if ($event['collection'] !== $collection || $event['id'] !== $id ||
                $event['outlet'] !== $outlet || $event['assessment']['obligation'] !== $obligation) continue;
            $result['status'] = hash_equals($event['row_revision'], $revision)
                ? $event['assessment']['status'] : 'stale_review_required';
            $result['last_event'] = $event['hash'];
            break;
        }
        return $result;
    }


    /** Store this checkpoint outside the live catalog on trusted media. */
    public function exemptionCheckpoint(): array
    {
        $register = $this->exemptionRegister();
        return ['schema' => 1, 'site' => $this->base(), 'sequence' => count($register['events']),
            'head' => $register['head']];
    }

    /** Verify an independently retained trusted prefix; later valid appends are allowed. */
    public function verifyExemptionCheckpoint(array $checkpoint): array
    {
        $sequence = $checkpoint['sequence'] ?? null;
        $head = $checkpoint['head'] ?? null;
        if (($checkpoint['schema'] ?? null) !== 1 || ($checkpoint['site'] ?? null) !== $this->base() ||
            !is_int($sequence) || $sequence < 0 || !is_string($head) || !preg_match('/^[a-f0-9]{64}$/D', $head)) {
            throw new InvalidArgumentException('Neispravna neovisna kontrolna vrijednost.');
        }
        $register = $this->exemptionRegister();
        $actual = $sequence === 0 ? str_repeat('0', 64) : ($register['events'][$sequence - 1]['hash'] ?? '');
        if ($sequence > count($register['events']) || !hash_equals($head, $actual)) {
            throw new RuntimeException('Registar ne odgovara neovisno spremljenoj kontrolnoj vrijednosti.');
        }
        return ['verified_prefix' => $sequence, 'current_sequence' => count($register['events']), 'head' => $register['head']];
    }

    public function recoverPublication(): void
    {
        $this->catalogTransaction(static function (): void {});
    }

    private function recoverPublicationLocked(): void
    {
        $marker = $this->file('publication-pending.json');
        if (!is_file($marker)) return;
        $intent = $this->read('publication-pending.json');
        $archive = $intent['archive_file'] ?? '';
        if (($intent['schema'] ?? null) !== 1 || !is_string($archive) ||
            ($archive !== '' && !preg_match('/^archive-[0-9]{14}-[a-f0-9]{12}\.json$/D', $archive))) {
            throw new RuntimeException('Neispravan zapis oporavka objave.');
        }
        foreach (['before', 'next', 'history'] as $key) {
            if (!is_string($intent[$key] ?? null) ||
                !preg_match('/^[a-f0-9]{64}$/D', $intent[$key])) {
                throw new RuntimeException('Neispravna kontrolna vrijednost oporavka.');
            }
        }
        foreach (['publication-next.json', 'publication-history.json'] as $file) {
            if (!is_file($this->file($file))) throw new RuntimeException('Nedostaje zapis oporavka objave.');
        }
        $next = $this->read('publication-next.json');
        $history = $this->read('publication-history.json');
        $current = $this->read('published.json');
        $currentHash = self::draftRevision($current);
        if (!hash_equals($intent['next'], self::draftRevision($next)) ||
            !hash_equals($intent['history'], self::draftRevision($history)) ||
            (!hash_equals($intent['before'], $currentHash) && !hash_equals($intent['next'], $currentHash)) ||
            !isset($next['published_at'], $next['publication_sequence'])) {
            throw new RuntimeException('Integritet nedovršene objave nije potvrđen.');
        }
        if ($archive !== '' && (!is_file($this->file($archive)) ||
            !hash_equals($intent['before'], self::draftRevision($this->read($archive))))) {
            throw new RuntimeException('Izvorni arhivski cjenik nije potvrđen.');
        }
        $this->verifyStoredExports($next);
        // Index is installed first, so a newly visible publication always has
        // a reachable predecessor. Replaying these writes is idempotent.
        $this->write('archive.json', $history);
        $this->write('published.json', $next);
        if (!unlink($marker)) throw new RuntimeException('Oporavak objave nije zaključen.');
        // Staging files may remain after a crash; without a marker they are
        // inert and will be replaced by the next publication.
    }

    public function publish(bool $onlyWhenChanged = false, bool $requireOfficial = false): array
    {
        return $this->catalogTransaction(function () use ($onlyWhenChanged, $requireOfficial): array {
            $catalog = self::validateCatalog($this->read('draft.json'));
            // Public compatibility feeds and official feeds MUST agree:
            // manual publication cannot bypass the documentary check.
            // Preserve drafts and the last published snapshot on failure.
            foreach (['products' => 'proizvodi', 'services' => 'usluge'] as $collection => $kind) {
                foreach ($catalog[$collection] as $index => $row) {
                    if ($row['sidrena_cijena'] === '') continue;
                    $issue = self::legalEvidenceIssue($row, $kind);
                    if ($issue !== '') {
                        throw new RuntimeException(
                            'Javna objava blokirana: ' . $kind . ', redak ' . ($index + 1) .
                            ', provjerite ' . $issue . '.'
                        );
                    }
                }
            }
            $existing = $this->read('published.json');
            $identity = $this->officialIdentity();
            // Freeze the actual main-place identity for new strict publications.
            // Legacy non-strict snapshots retain their historical fallback.
            $mainStore = null;
            if ($this->traderConfiguration !== null || ($requireOfficial && $catalog['outlets'] !== [])) {
                $mainStore = [
                    'type' => $this->traderSetting('BAZNA_MAIN_STORE_TYPE'),
                    'address' => $this->traderSetting('BAZNA_MAIN_STORE_ADDRESS'),
                    'code' => $this->traderSetting('BAZNA_MAIN_STORE_CODE'),
                ];
            }
            if ($requireOfficial) {
                if ($identity === '') {
                    throw new RuntimeException('Objava službenog cjenika nije moguća bez valjanog OIB-a ili matičnog broja.');
                }
                foreach (array_merge([''], array_column($catalog['outlets'], 'code')) as $outlet) {
                    foreach (self::KINDS as $kind) {
                        $missing = $this->officialMissing($kind, $outlet, $catalog);
                        if ($missing !== []) {
                            $first = $missing[0];
                            throw new RuntimeException(
                                'Objava službenog cjenika za ' . $kind . ' / ' .
                                ($outlet !== '' ? $outlet : 'glavni katalog') .
                                ': nedostaje ' . $first['field'] . ' u retku ' . $first['row'] . '.'
                            );
                        }
                        // The filename also needs the exact shop/outlet type,
                        // registered address and code; never invent them.
                        $candidate = $catalog;
                        $candidate['published_at'] = gmdate('c');
                        $candidate['official_identity'] = $identity;
                        if ($mainStore !== null) $candidate['official_main_store'] = $mainStore;
                        $this->officialFilename($kind, 'csv', $outlet, $candidate);
                    }
                }
            }
            // Never publish duplicates or modify the archive on an unchanged
            // scheduled run, including when verified identity remains stable.
            if ($onlyWhenChanged && isset($existing['published_at']) &&
                array_intersect_key($existing, $catalog) === $catalog &&
                ($existing['official_identity'] ?? '') === $identity &&
                ($existing['official_main_store'] ?? null) === $mainStore) {
                $this->verifyStoredExports($existing);
                return $existing;
            }
            $timestamp = gmdate('c');
            $this->verifyStoredExports($existing);
            // Complete the next snapshot before touching archive files.
            $catalog['published_at'] = $timestamp;
            $catalog['publication_sequence'] = max(1, (int) ($existing['publication_sequence'] ?? 0) + 1);
            $catalog['official_identity'] = $identity;
            if ($mainStore !== null) $catalog['official_main_store'] = $mainStore;
            if ($requireOfficial) $catalog = $this->freezeOfficialExports($catalog);
            // Retain archives indefinitely until merchant-supervised legal
            // retention review. Prevent two concurrent publishes from losing
            // one archive-index update.
            $history = $this->read('archive.json');
            $archiveFile = '';
            if (isset($existing['published_at'])) {
                $versions = $history['versions'] ?? [];
                $archiveId = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
                $archiveFile = 'archive-' . $archiveId . '.json';
                $this->write($archiveFile, $existing);
                array_unshift($versions, [
                    'id' => $archiveId, 'file' => $archiveFile,
                    'published_at' => $existing['published_at'],
                    'snapshot_sha256' => self::draftRevision($existing),
                ]);
                $history['versions'] = $versions;
            }
            $this->write('publication-next.json', $catalog);
            $this->write('publication-history.json', $history);
            $this->write('publication-pending.json', [
                'schema' => 1, 'archive_file' => $archiveFile,
                'before' => self::draftRevision($existing),
                'next' => self::draftRevision($catalog),
                'history' => self::draftRevision($history),
            ]);
            $this->recoverPublicationLocked();
            return $catalog;
        });
    }

    /** Published snapshot only. Never serves draft inquiry criteria. */
    public function onRequestServices(string $outlet = '', string $query = ''): array
    {
        if (!preg_match('/^[a-zA-Z0-9-]{0,64}$/D', $outlet) ||
            strlen($query) > 100 || preg_match('/[\\x00-\\x1F]/', $query)) {
            throw new InvalidArgumentException('Neispravan javni upit usluge.');
        }
        $terms = preg_split('/\\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($terms === false) throw new InvalidArgumentException('Neispravna pretraga.');
        $published = $this->read('published.json');
        $items = [];
        foreach ($published['on_request'] ?? [] as $row) {
            if ($outlet !== '' && ($row['outlet'] ?? '') !== $outlet) continue;
            $haystack = (string) ($row['naziv'] ?? '') . ' ' .
                (string) ($row['kriteriji'] ?? '');
            $matches = true;
            foreach ($terms as $term) {
                if (function_exists('mb_stripos')
                    ? mb_stripos($haystack, $term, 0, 'UTF-8') === false
                    : stripos($haystack, $term) === false) {
                    $matches = false;
                    break;
                }
            }
            if (!$matches) continue;
            $items[] = [
                'id' => $row['id'], 'name' => $row['naziv'],
                'criteria' => $row['kriteriji'], 'outlet' => $row['outlet'],
            ];
        }
        return ['schema' => 1, 'items' => $items];
    }

    /**
     * Reuse one published-only HTML table on Web PHP, Joomla and Shopify.
     * Never read draft.json, never infer an unpublished historical price.
     * Search covers both numeric services and price-on-request criteria.
     */
    /**
     * Upgrade-safe public projection for snapshots created before explicit
     * evidence fields existed. Preserve the CURRENT price, while refusing to
     * advertise an unverified historical amount or date as a legal baseline.
     * The private immutable JSON snapshot is not modified.
     */
    private static function safePublicPriceRow(array $row, string $kind): array
    {
        if (trim((string) ($row['sidrena_cijena'] ?? '')) !== '' &&
            self::legalEvidenceIssue($row, $kind) !== '') {
            $row['sidrena_cijena'] = '';
            $row['sidrena_datum'] = '';
        }
        return $row;
    }

    public function publicCatalogHtml(string $kind, string $outlet = '', string $query = ''): string
    {
        if (!in_array($kind, self::KINDS, true) ||
            !preg_match('/^[A-Za-z0-9-]{0,64}$/D', $outlet) ||
            strlen($query) > 256 || preg_match('/[\\x00-\\x1F]/', $query)) {
            throw new InvalidArgumentException('Neispravan javni upit cjenika.');
        }
        $published = $this->read('published.json');
        if (!isset($published['published_at'])) {
            return '<p class="bazna-muted">Javni cjenik još nije objavljen.</p>';
        }
        $terms = preg_split('/\\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($terms === false) throw new InvalidArgumentException('Neispravna pretraga.');
        $matches = static function (string $haystack) use ($terms): bool {
            foreach ($terms as $term) {
                if (function_exists('mb_stripos')) {
                    if (mb_stripos($haystack, $term, 0, 'UTF-8') === false) return false;
                } elseif (stripos($haystack, $term) === false) {
                    return false;
                }
            }
            return true;
        };
        $rows = $published[$kind === 'proizvodi' ? 'products' : 'services'] ?? [];
        $html = '<section class="bazna-panel bazna-table-scroll"><table><thead><tr>' .
            '<th>Naziv</th><th>SKU</th><th>Maloprodajna cijena</th><th>Bazna cijena</th>' .
            '<th>Referentni datum</th><th>Jedinica mjere</th><th>Dostupnost</th>' .
            '</tr></thead><tbody>';
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['outlet'] ?? '') !== $outlet ||
                !$matches(implode(' ', [
                    (string) ($row['naziv'] ?? ''), (string) ($row['sku'] ?? ''),
                    (string) ($row['marka'] ?? ''), (string) ($row['barkod'] ?? ''),
                ]))) {
                continue;
            }
            $row = self::safePublicPriceRow($row, $kind);
            $fields = ['naziv', 'sku', 'maloprodajna_cijena', 'sidrena_cijena',
                'sidrena_datum', 'jedinica_mjere', 'dostupnost'];
            $html .= '<tr>';
            foreach ($fields as $field) {
                $raw = (string) ($row[$field] ?? '');
                $value = $raw === '' ? '—' : $raw;
                if ($raw !== '' && in_array($field, ['maloprodajna_cijena', 'sidrena_cijena'], true)) {
                    $value .= ' €';
                }
                $html .= '<td data-label="' . self::esc([
                    'naziv' => 'Naziv', 'sku' => 'SKU', 'maloprodajna_cijena' => 'Maloprodajna cijena',
                    'sidrena_cijena' => 'Bazna cijena', 'sidrena_datum' => 'Referentni datum',
                    'jedinica_mjere' => 'Jedinica mjere', 'dostupnost' => 'Dostupnost',
                ][$field]) . '">' . self::esc($value) . '</td>';
            }
            $html .= '</tr>';
            ++$count;
        }
        $html .= '</tbody></table>';
        if ($count === 0) $html .= '<p class="bazna-muted">Nema stavki za odabranu pretragu i poslovnicu.</p>';
        $html .= '</section>';
        if ($kind === 'usluge') {
            $html .= '<section class="bazna-panel"><h2>Cijena na upit</h2>' .
                '<p class="bazna-muted">Iznos se određuje prema objavljenim kriterijima; ' .
                'ne dodaje se izmišljena brojčana cijena u CSV/XML.</p>' .
                '<div class="bazna-table-scroll"><table><thead><tr>' .
                '<th>Usluga</th><th>Kriteriji</th><th>Cijena</th></tr></thead><tbody>';
            $inquiryCount = 0;
            foreach ($published['on_request'] ?? [] as $row) {
                if (!is_array($row) || ($row['outlet'] ?? '') !== $outlet ||
                    !$matches((string) ($row['naziv'] ?? '') . ' ' . (string) ($row['kriteriji'] ?? ''))) {
                    continue;
                }
                $html .= '<tr><td data-label="Usluga">' . self::esc((string) ($row['naziv'] ?? '')) .
                    '</td><td data-label="Kriteriji">' . self::esc((string) ($row['kriteriji'] ?? '')) .
                    '</td><td data-label="Cijena">Na upit</td></tr>';
                ++$inquiryCount;
            }
            $html .= '</tbody></table></div>';
            if ($inquiryCount === 0) {
                $html .= '<p class="bazna-muted">Nema objavljenih usluga na upit za odabrane uvjete.</p>';
            }
            $html .= '</section>';
        }
        return $html;
    }

    /** NN 132/2026 article 3: exact public ordering, separate from legacy Android v1 CSV. */
    public const OFFICIAL_FIELDS = [
        'proizvodi' => [
            'naziv', 'sku', 'marka', 'neto_kolicina', 'jedinica_mjere',
            'maloprodajna_cijena', 'poseban_oblik_prodaje',
            'cijena_jedinice_mjere', 'barkod', 'ean_barkod', 'bazna_cijena',
        ],
        'usluge' => ['naziv', 'maloprodajna_cijena', 'poseban_oblik_prodaje', 'bazna_cijena'],
    ];

    public static function validOib(string $oib): bool
    {
        if (!preg_match('/^\d{11}$/D', $oib)) return false;
        $state = 10;
        for ($i = 0; $i < 10; $i++) {
            $state = ($state + (int) $oib[$i]) % 10;
            if ($state === 0) $state = 10;
            $state = ($state * 2) % 11;
        }
        $check = 11 - $state;
        return ($check === 10 ? 0 : $check) === (int) $oib[10];
    }

    public static function validEan(string $value): bool
    {
        if (!preg_match('/^(?:\d{8}|\d{13})$/D', $value)) return false;
        $n = strlen($value) - 1;
        $sum = 0;
        for ($i = 0; $i < $n; $i++) $sum += (int) $value[$i] * (($n - $i) % 2 ? 3 : 1);
        return (10 - $sum % 10) % 10 === (int) $value[$n];
    }

    /** Must be explicitly configured. An unknown identity cannot be invented. */
    private function traderSetting(string $key): string
    {
        if ($this->traderConfiguration !== null) {
            return (string) ($this->traderConfiguration[$key] ?? '');
        }
        return (string) (getenv($key) ?: '');
    }

    public function officialIdentity(): string
    {
        $oib = $this->traderSetting('BAZNA_TRADER_OIB');
        $mb = $this->traderSetting('BAZNA_TRADER_MB');
        if ($oib !== '' && $mb !== '') return '';
        if ($oib !== '') return self::validOib($oib) ? $oib : '';
        return preg_match('/^\d{8}$/D', $mb) ? $mb : '';
    }

    /**
     * Structurally validate one documented NN132 reference; never infer a
     * historic retail price from the current price or a Shopify compareAt.
     * This contract intentionally matches WP Official_Feed::evidence_issue.
     */

    /**
     * Private advisory assessment of one price and one obligation.
     * No status returned here grants permission to omit a published item.
     * Facts and evidence must be separately recorded for each rulebook.
     * Compatible with PHP 7.4 for the WordPress adapter.
     */
    public static function assessExemption(array $facts, string $obligation): array
    {
        $articles = ['display' => '1583', 'publication' => '1584'];
        if (!isset($articles[$obligation])) {
            throw new \InvalidArgumentException('Neispravna vrsta obveze.');
        }
        $result = ['obligation' => $obligation, 'rulebook' => 'NN-132-2026-' . $articles[$obligation],
            'status' => 'review_required', 'reason' => '', 'legal_compliance_certified' => false,
            'may_omit_from_feed' => false];
        $reason = $facts['reason'] ?? '';
        if (!is_string($reason)) return $result;
        $result['reason'] = $reason;
        $proof = $facts['evidence'] ?? '';
        $item = $facts['item_id'] ?? '';
        if (($facts['reviewed_for'] ?? '') !== $obligation ||
            !is_string($item) || trim($item) === '' || strlen($item) > 800 ||
            !is_string($proof) || strlen(trim($proof)) < 12 || strlen($proof) > 800 ||
            preg_match('/[\x00-\x1f]/', $item . $proof)) return $result;
        if ($reason === 'business_only') {
            if (($facts['consumer_offer'] ?? null) === false) $result['status'] = 'scope_candidate';
            return $result;
        }
        if (($facts['consumer_offer'] ?? null) !== true) return $result;
        if ($reason === 'no_website') {
            if ($obligation === 'publication' && ($facts['merchant_website'] ?? null) === false) {
                $result['status'] = 'scope_candidate';
            }
            return $result;
        }
        if ($obligation === 'publication' && ($facts['merchant_website'] ?? null) !== true) return $result;
        if ($reason === 'none') {
            $result['status'] = 'required';
            return $result;
        }
        // Each candidate concerns a concrete price, not a sector/category.
        // Fixed comparable elements may still be subject to both obligations.
        $conditions = [
            'regulated_price' => ['price_determined_by_legal_act'],
            'group_or_payment_discount' => ['restricted_consumer_group_or_payment'],
            'personalized_price' => ['exclusive_individual_offer', 'consumer_specific_needs',
                'not_objectively_comparable'],
            'dynamic_price' => ['dynamic_formation', 'no_objectively_comparable_elements',
                'cannot_link_elements_to_reference_date'],
            'vending_machine' => ['price_displayed_on_machine'],
            'intermediary_channel' => ['intermediary_channel_only'],
        ];
        if (!isset($conditions[$reason])) return $result;
        if ($reason === 'regulated_price') {
            $act = $facts['legal_act'] ?? '';
            if (!is_string($act) || strlen(trim($act)) < 8 || strlen($act) > 500) return $result;
        }
        if (in_array($reason, ['personalized_price', 'dynamic_price'], true) &&
            ($facts['standard_comparable_price_element'] ?? null) !== false) return $result;
        foreach ($conditions[$reason] as $condition) {
            if (($facts[$condition] ?? null) !== true) return $result;
        }
        if ($reason === 'intermediary_channel' && $obligation === 'display' &&
            ($facts['selling_or_advertising_merchant_products'] ?? null) !== true) return $result;
        $result['status'] = 'exemption_candidate';
        return $result;
    }

    public static function legalEvidenceIssue(array $row, string $kind): string
    {
        if (($row['historical_verified'] ?? false) !== true) return 'historical_verified';
        if (strlen(trim((string) ($row['historical_source'] ?? ''))) < 4) return 'historical_source';
        $scope = (string) ($row['reference_scope'] ?? '');
        $method = (string) ($row['historical_method'] ?? '');
        if (!isset(self::REFERENCE_DATES[$scope]) ||
            ($kind === 'usluge' && $scope === 'legacy_fmcg')) return 'reference_scope';
        $reference = self::REFERENCE_DATES[$scope];
        $date = (string) ($row['sidrena_datum'] ?? '');
        if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $date, $m) ||
            !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ||
            $date < $reference ||
            $date > (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zagreb')))->format('Y-m-d')) {
            return 'sidrena_datum';
        }
        if ($method === 'reference_day') return $date === $reference ? '' : 'historical_method';
        if ($method === 'first_offer') return $date > $reference ? '' : 'historical_method';
        if ($method === 'discount_lowest_30d' && $scope === 'legacy_fmcg') return '';
        if ($method === 'discount_previous_retail' && $scope === 'general_goods_services') return '';
        return 'historical_method';
    }

    /** Preview missing historical data, never silently certify a catalog. */
    public function officialMissing(string $kind, string $outlet = '', ?array $snapshot = null): array
    {
        if (!isset(self::OFFICIAL_FIELDS[$kind]) || ($outlet !== '' &&
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $outlet))) {
            throw new InvalidArgumentException('Nepodržana vrsta ili poslovnica.');
        }
        $snapshot ??= $this->read('published.json');
        $rows = $snapshot[$kind === 'proizvodi' ? 'products' : 'services'] ?? [];
        $issues = [];
        foreach ($rows as $index => $row) {
            if (($row['outlet'] ?? '') !== $outlet) continue;
            foreach (['naziv', 'maloprodajna_cijena', 'sidrena_cijena'] as $field) {
                if (trim((string) ($row[$field] ?? '')) === '') {
                    $issues[] = ['row' => $index + 1, 'field' => $field];
                }
            }
            if (trim((string) ($row['sidrena_cijena'] ?? '')) !== '') {
                $evidenceIssue = self::legalEvidenceIssue($row, $kind);
                if ($evidenceIssue !== '') {
                    $issues[] = ['row' => $index + 1, 'field' => $evidenceIssue];
                }
            }
            if (!empty($row['cijena_jedinice_mjere']) && $kind === 'proizvodi') {
                foreach (['jedinica_mjere', 'neto_kolicina'] as $field) {
                    if (trim((string) ($row[$field] ?? '')) === '') {
                        $issues[] = ['row' => $index + 1, 'field' => $field];
                    }
                }
            }
        }
        return $issues;
    }

    /** Strict official projection; never publishes a draft, failed evidence or fake history. */
    public function officialRows(string $kind, string $outlet = '', ?array $snapshot = null): array
    {
        $snapshot ??= $this->read('published.json');
        if (!isset($snapshot['published_at']) ||
            (($snapshot['official_identity'] ?? $this->officialIdentity()) === '')) {
            throw new \RuntimeException('Službeni cjenik zahtijeva objavljene podatke i valjan OIB/MB trgovca.');
        }
        if ($this->officialMissing($kind, $outlet, $snapshot) !== []) {
            throw new \RuntimeException('Službeni cjenik ima neprovjerene ili nepotpune obvezne podatke.');
        }
        $rows = [];
        foreach ($snapshot[$kind === 'proizvodi' ? 'products' : 'services'] ?? [] as $row) {
            if (($row['outlet'] ?? '') !== $outlet) continue;
            $values = [];
            foreach (self::OFFICIAL_FIELDS[$kind] as $field) {
                $values[$field] = match ($field) {
                    'bazna_cijena' => (string) ($row['sidrena_cijena'] ?? ''),
                    'poseban_oblik_prodaje' => !empty($row['naziv_posebnog_oblika']) ? 'da' : 'ne',
                    default => (string) ($row[$field] ?? ''),
                };
            }
            $rows[] = $values;
        }
        return $rows;
    }

    /**
     * Build the HTTP filename and payload from one atomic published snapshot.
     * A concurrent publication must never pair an old filename with new prices.
     */

    /**
     * New official generations retain the exact delivered UTF-8 bytes.
     * Legacy snapshots without a bundle continue using their original API.
     * A present but invalid bundle must never silently fall back to rendering.
     */
    private function storedOfficial(array $snapshot, string $kind, string $format, string $outlet): ?array
    {
        if (!isset(self::OFFICIAL_FIELDS[$kind]) || !in_array($format, ['csv', 'xml'], true) ||
            !in_array($outlet, array_merge([''], array_column($snapshot['outlets'] ?? [], 'code')), true)) {
            throw new InvalidArgumentException('Nepodržana vrsta cjenika ili poslovnica.');
        }
        if (!array_key_exists('official_exports', $snapshot)) return null;
        $bundle = $snapshot['official_exports'];
        $key = $kind . ':' . $format . ':' . $outlet;
        $entry = is_array($bundle) && ($bundle['schema'] ?? null) === 1
            ? ($bundle['files'][$key] ?? null) : null;
        if (!is_array($entry) || !is_string($entry['filename'] ?? null) ||
            !preg_match('/^[A-Za-z0-9_-]{1,1024}\.' . $format . '$/D', $entry['filename']) ||
            !is_string($entry['body'] ?? null) || !is_string($entry['sha256'] ?? null) ||
            !hash_equals(hash('sha256', $entry['filename'] . "\0" . $entry['body']), $entry['sha256'])) {
            throw new RuntimeException('Integritet spremljene službene datoteke nije potvrđen.');
        }
        return $entry;
    }

    private function verifyStoredExports(array $snapshot): void
    {
        if (!array_key_exists('official_exports', $snapshot)) return;
        $count = 0;
        foreach (array_merge([''], array_column($snapshot['outlets'] ?? [], 'code')) as $outlet) {
            foreach (self::KINDS as $kind) {
                foreach (['csv', 'xml'] as $format) {
                    $this->storedOfficial($snapshot, $kind, $format, $outlet);
                    ++$count;
                }
            }
        }
        if (count($snapshot['official_exports']['files']) !== $count) {
            throw new RuntimeException('Neispravan popis spremljenih službenih datoteka.');
        }
    }

    private function officialAvailable(array $snapshot, string $kind, string $outlet): bool
    {
        if (!isset($snapshot['published_at'])) return false;
        try {
            if (array_key_exists('official_exports', $snapshot)) {
                return $this->storedOfficial($snapshot, $kind, 'csv', $outlet) !== null &&
                    $this->storedOfficial($snapshot, $kind, 'xml', $outlet) !== null;
            }
            if (($snapshot['official_identity'] ?? $this->officialIdentity()) === '' ||
                $this->officialMissing($kind, $outlet, $snapshot) !== []) return false;
            $this->officialFilename($kind, 'csv', $outlet, $snapshot);
            return true;
        } catch (\Throwable $error) {
            return false;
        }
    }

    /** Serialize once, before installing a publication intent or archive index. */
    private function freezeOfficialExports(array $snapshot): array
    {
        $files = [];
        foreach (array_merge([''], array_column($snapshot['outlets'], 'code')) as $outlet) {
            foreach (self::KINDS as $kind) {
                foreach (['csv', 'xml'] as $format) {
                    $filename = $this->officialFilename($kind, $format, $outlet, $snapshot);
                    $body = $format === 'csv' ? $this->officialCsv($kind, $outlet, $snapshot)
                        : $this->officialXml($kind, $outlet, $snapshot);
                    $key = $kind . ':' . $format . ':' . $outlet;
                    $files[$key] = ['filename' => $filename, 'body' => $body,
                        'sha256' => hash('sha256', $filename . "\0" . $body)];
                }
            }
        }
        $snapshot['official_exports'] = ['schema' => 1, 'files' => $files];
        $this->verifyStoredExports($snapshot);
        // Existing bounded JSON storage/backup limit. Failure preserves both
        // the complete draft and previous published generation.
        if (strlen(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > 8 * 1024 * 1024) {
            throw new RuntimeException('Službeni cjenik prelazi kapacitet pohrane. Nacrt je sačuvan.');
        }
        return $snapshot;
    }

    public function officialPublication(string $kind, string $format, string $outlet = ''): array
    {
        $snapshot = $this->read('published.json');
        if (!isset($snapshot['published_at'])) {
            throw new RuntimeException('Službeni cjenik nije objavljen.');
        }
        $name = $this->officialFilename($kind, $format, $outlet, $snapshot);
        $body = $format === 'csv'
            ? $this->officialCsv($kind, $outlet, $snapshot)
            : $this->officialXml($kind, $outlet, $snapshot);
        return ['filename' => $name, 'body' => $body, 'format' => $format];
    }

    /** Stable URL; Content-Disposition name includes identity, outlet, type and local timestamp. */
    public function officialFilename(string $kind, string $format, string $outlet = '', ?array $snapshot = null): string
    {
        if (!isset(self::OFFICIAL_FIELDS[$kind]) || !in_array($format, ['csv','xml'], true)) {
            throw new InvalidArgumentException('Neispravna vrsta cjenika.');
        }
        $published = $snapshot ?? $this->read('published.json');
        $stored = $this->storedOfficial($published, $kind, $format, $outlet);
        if ($stored !== null) return $stored['filename'];
        $id = (string) ($published['official_identity'] ?? $this->officialIdentity());
        if ($id === '') throw new \RuntimeException('Konfigurirajte OIB ili matični broj.');
        $date = (new \DateTimeImmutable((string) ($published['published_at'] ?? 'now')))
            ->setTimezone(new \DateTimeZone('Europe/Zagreb'))->format('Ymd_Hi');
        if ($outlet !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $outlet)) {
            throw new InvalidArgumentException('Nevaljana oznaka poslovnice.');
        }
        $place = 'ZA_SVA_PRODAJNA_MJESTA';
        $outlets = $published['outlets'] ?? [];
        if ($outlet !== '' || $outlets !== []) {
            $match = null;
            if ($outlet !== '') {
                foreach ($outlets as $row) {
                    if (($row['code'] ?? '') === $outlet) {
                        $match = $row;
                        break;
                    }
                }
                if ($match === null) throw new \RuntimeException('Poslovnica nije u objavljenom katalogu.');
                $kindOfPlace = (string) ($match['type'] ?? '');
                $address = (string) ($match['address'] ?? '');
                $code = $outlet;
            }
            else {
                // A webshop feed is NOT automatically the same price list as
                // all physical outlets; operator supplies exact place metadata.
                $main = $published['official_main_store'] ?? null;
                $kindOfPlace = is_array($main) ? (string) ($main['type'] ?? '') : $this->traderSetting('BAZNA_MAIN_STORE_TYPE');
                $address = is_array($main) ? (string) ($main['address'] ?? '') : $this->traderSetting('BAZNA_MAIN_STORE_ADDRESS');
                $code = is_array($main) ? (string) ($main['code'] ?? '') : $this->traderSetting('BAZNA_MAIN_STORE_CODE');
            }
            $slug = static function (string $raw): string {
                $raw = strtolower(trim($raw));
                $safe = preg_replace('/[^a-z0-9-]+/', '-', $raw);
                return trim((string) $safe, '-');
            };
            $typeName = $slug($kindOfPlace);
            $street = $slug($address);
            $branch = $slug($code);
            if ($typeName === '' || $street === '' || $branch === '') {
                throw new \RuntimeException('Nedostaju pravni tip prodajnog mjesta, adresa ili oznaka.');
            }
            $place = $typeName . '_' . $street . '_' . $branch;
        }
        $type = $kind === 'proizvodi' ? 'ROBA' : 'USLUGE';
        $sequence = max(1, (int) ($published['publication_sequence'] ?? 1));
        return $id . '_' . $place . '_' . $type . '_' . $sequence . '_' . $date . '.' . $format;
    }

    public function officialCsv(string $kind, string $outlet = '', ?array $snapshot = null): string
    {
        $snapshot ??= $this->read('published.json');
        $stored = $this->storedOfficial($snapshot, $kind, 'csv', $outlet);
        if ($stored !== null) return $stored['body'];
        $rows = $this->officialRows($kind, $outlet, $snapshot);
        $f = fopen('php://temp', 'w+');
        if (!$f) throw new \RuntimeException('CSV nije dostupan.');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, self::OFFICIAL_FIELDS[$kind], ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($f, array_map(static fn($value): string =>
                self::safeCsvCell((string) $value), array_values($row)), ';', '"', '');
        }
        rewind($f);
        $content = (string) stream_get_contents($f);
        fclose($f);
        return $content;
    }

    public function officialXml(string $kind, string $outlet = '', ?array $snapshot = null): string
    {
        $snapshot ??= $this->read('published.json');
        $stored = $this->storedOfficial($snapshot, $kind, 'xml', $outlet);
        if ($stored !== null) return $stored['body'];
        $rows = $this->officialRows($kind, $outlet, $snapshot);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElement('cjenik');
        $dom->appendChild($root);
        foreach ($rows as $row) {
            $entry = $dom->createElement($kind === 'proizvodi' ? 'roba' : 'usluga');
            foreach ($row as $key => $value) {
                $element = $dom->createElement($key);
                $element->appendChild($dom->createTextNode($value));
                $entry->appendChild($element);
            }
            $root->appendChild($entry);
        }
        return (string) $dom->saveXML();
    }

    /**
     * CSV is consumed by spreadsheet applications as well as mobile clients.
     * Preserve ordinary values but prevent a merchant-controlled product
     * name, SKU or other text from becoming executable spreadsheet formula.
     */
    private static function safeCsvCell(string $value): string
    {
        if ($value !== '' && (preg_match('/^[\\x00-\\x1F\\x7F]/', $value) ||
            preg_match('/^\\s*[=+\\-@]/u', $value))) {
            return "'" . $value;
        }
        return $value;
    }

    public function csv(string $kind, string $outlet = '', ?array $snapshot = null): string
    {
        if (!in_array($kind, self::KINDS, true) || ($outlet !== '' &&
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $outlet))) {
            throw new InvalidArgumentException('Nepodržana vrsta ili poslovnica.');
        }
        $published = $snapshot ?? $this->read('published.json');
        $rows = $published[$kind === 'proizvodi' ? 'products' : 'services'] ?? [];
        $handle = fopen('php://temp', 'w+');
        if (!$handle) throw new RuntimeException('CSV nije moguće pripremiti.');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::PUBLIC_FIELDS, ';', '"', '');
        foreach ($rows as $row) {
            if (($row['outlet'] ?? '') !== $outlet) continue;
            $row = self::safePublicPriceRow($row, $kind);
            fputcsv($handle, array_map(static fn($field): string =>
                self::safeCsvCell((string) ($row[$field] ?? '')), self::PUBLIC_FIELDS), ';', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return (string) $csv;
    }

    public function xml(string $kind, string $outlet = ''): string
    {
        $csv = $this->csv($kind, $outlet);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElement('bazna-cjenik');
        $root->setAttribute('vrsta', $kind);
        $doc->appendChild($root);
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, $csv);
        rewind($handle);
        $headers = fgetcsv($handle, 0, ';', '"', '');
        // CSV uses a UTF-8 BOM for spreadsheet compatibility. It is not a
        // valid first character of an XML element name.
        if (is_array($headers) && isset($headers[0])) {
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        }
        while (($values = fgetcsv($handle, 0, ';', '"', '')) !== false) {
            if (count($values) !== count($headers)) continue;
            $entry = $doc->createElement('stavka');
            foreach ($headers as $i => $name) {
                $field = $doc->createElement($name);
                $field->appendChild($doc->createTextNode((string) $values[$i]));
                $entry->appendChild($field);
            }
            $root->appendChild($entry);
        }
        fclose($handle);
        return (string) $doc->saveXML();
    }

    /**
     * Cross-platform legal metadata aligned with the existing WordPress v1
     * contract. This is NOT certification of the merchant's historical data.
     * Proposed rulebooks may change before final publication.
     */
    public function legal(): array
    {
        // Kept byte-for-byte equivalent to the WordPress v1 public legal fields.
        // Test web/tests/test.php enforces full cross-platform parity.
        return array(
                    'schema' => 1,
                    'reviewed_on' => '2026-11-17',
                    'jurisdiction' => 'HR',
                    'rules_revision' => 'NN-132-2026-1583-1584',
                    'consumer_law_revision' => 'NN-59-2026',
                    'unit_price_rule_revision' => 'NN-105-2026',
                    'unit_price_rule_effective_from' => '2026-09-26',
                    'price_reduction_lookback_days' => 30,
                    'discount_baseline_is_anchor_price' => false,
                    // Enacted under NN 132/2026; actual merchant price evidence is NOT certified.
                    'base_price_regulation_status' => 'enacted',
                    'base_price_rule_effective_from' => '2026-11-17',
                    'base_price_is_automatically_derived' => false,
                    'historical_price_verification_required' => true,
                    'legal_compliance_certified' => false,
                    'consumer_30_day_low_is_anchor_price' => false,
                    'consumer_30_day_low_is_base_price' => false,
                    'draft_rulebooks_consultation_until' => '2026-11-13',
                    'final_rulebooks_verified' => true,
                    // The enacted legal rules are active; catalog compliance still requires verification.
                    'implementation' => array(
                        'published_decisions_ready_from' => '2026-11-17',
                        'reference_price_data_entry' => 'verified_manual',
                        'product_service_publication' => 'csv_xml_html',
                        'publication_source_of_truth' => 'wordPress_published_feeds',
                        'new_rules_effective' => true,
                        'unpublished_draft_features' => 'not_automatically_enabled',
                        'discount_30_day_low_independent' => true,
                        'automatic_historical_inference' => false,
                    ),
                    'effective_from' => '2026-11-17',
                    'reference_dates' => array(
                        'legacy_fmcg' => '2025-05-02',
                        'fmcg' => '2025-05-02',
                        'general_goods_services' => '2026-09-10',
                    ),
                    'legacy_categories' => array(
                        'hrana', 'pice', 'kozmetika', 'sredstva_za_ciscenje',
                        'toaletne_potrepstine', 'proizvodi_za_kucanstvo',
                    ),
                    'product_publication_deadline' => '11:00',
                    'service_change_deadline' => '11:00',
                    'timezone' => 'Europe/Zagreb', // Croatian regulatory deadline, regardless of WordPress site timezone.
                    'archive_min_days' => 15,
                    'archive_retention_anchor' => 'replacement_time',
                    'price_list_update_deadline_local' => '11:00',
                    'advertising_print_tv_base_price_required' => true,
                    'reference_fmcg_discount_method' => 'lowest_price_in_30_days_before_discount_start',
                    'reference_general_discount_method' => 'previous_retail_price_before_discount',
                    'formats' => array( 'csv', 'xml' ),
                    'products_required_fields' => array(
                        'naziv', 'sku', 'marka', 'neto_kolicina', 'jedinica_mjere',
                        'maloprodajna_cijena', 'poseban_oblik_prodaje',
                        'cijena_jedinice_mjere', 'barkod', 'ean_barkod', 'bazna_cijena',
                    ),
                    'services_required_fields' => array(
                        'naziv', 'maloprodajna_cijena', 'poseban_oblik_prodaje', 'bazna_cijena',
                    ),
                    'publication_filename_fields' => array( 'identity', 'outlet_or_all', 'goods_or_services', 'sequence', 'YYYYMMDD_HHMM' ),
                    'classification' => 'manual_verified',
                    'historical_prices' => 'not_inferred',
                    'source_urls' => array(
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1583.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1584.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1578.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1579.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_11_132_1580.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1212.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1213.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_110_1309.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_110_1310.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_06_59_728.html',
                        'https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_105_1270.html',
                        'https://mingo.gov.hr/vijesti/ministar-susnjar-kroz-dijalog-s-gospodarstvenicima-do-provedivih-pravila-i-vece-zastite-potrosaca/10461',
                    ),
                );
    }

    public function discovery(string $platform = 'web', ?string $publicRoot = null): array
    {
        $base = rtrim($publicRoot ?? $this->base(), '/');
        $published = $this->read('published.json');
        $draft = $this->read('draft.json');
        $endpoint = $base . '/bazna/v1/cjenici';
        $feeds = [];
        $officialFeeds = [];
        foreach (self::KINDS as $kind) {
            $ready = $this->officialAvailable($published, $kind, '');
            $officialFeeds[$kind] = [
                'csv' => $ready ? $base . '/bazna/v1/sluzbeni/' . $kind . '/csv' : '',
                'xml' => $ready ? $base . '/bazna/v1/sluzbeni/' . $kind . '/xml' : '',
                'available_csv' => $ready,
                'available_xml' => $ready,
            ];
            $feeds[$kind] = [
                'csv' => $endpoint . '/' . $kind . '/csv',
                'xml' => $endpoint . '/' . $kind . '/xml',
                'available_xml' => isset($published['published_at']),
                'available_csv' => isset($published['published_at']),
            ];
        }
        $outlets = [];
        foreach ($published['outlets'] ?? [] as $outlet) {
            $o = ['name' => $outlet['name'], 'code' => $outlet['code'], 'address' => $outlet['address'], 'feeds' => []];
            foreach (self::KINDS as $kind) {
                $o['feeds'][$kind] = [
                    'csv' => $feeds[$kind]['csv'] . '?oznaka=' . rawurlencode($outlet['code']),
                    'xml' => $feeds[$kind]['xml'] . '?oznaka=' . rawurlencode($outlet['code']),
                    'available_xml' => true,
                    'available_csv' => true,
                ];
            }
            $o['official_feeds'] = [];
            foreach (self::KINDS as $kind) {
                $ready = $this->officialAvailable($published, $kind, $outlet['code']);
                $o['official_feeds'][$kind] = [
                    'csv' => $ready ? $officialFeeds[$kind]['csv'] ?: $base . '/bazna/v1/sluzbeni/' . $kind . '/csv' : '',
                    'xml' => $ready ? $officialFeeds[$kind]['xml'] ?: $base . '/bazna/v1/sluzbeni/' . $kind . '/xml' : '',
                    'available_csv' => $ready, 'available_xml' => $ready,
                ];
                if ($ready) {
                    $o['official_feeds'][$kind]['csv'] = $base . '/bazna/v1/sluzbeni/' . $kind . '/csv?oznaka=' . rawurlencode($outlet['code']);
                    $o['official_feeds'][$kind]['xml'] = $base . '/bazna/v1/sluzbeni/' . $kind . '/xml?oznaka=' . rawurlencode($outlet['code']);
                }
            }
            $outlets[] = $o;
        }
        return [
            'api_version' => 1, 'plugin_version' => self::VERSION,
            'branding' => ['name' => 'BAZNA', 'description' => 'Bazne cijene'],
            'platform' => $platform,
            'connection' => [
                'mode' => 'public_read_only', 'authentication_required' => false,
                'csv_publication_required' => true, 'rest_endpoint' => $endpoint,
            ],
            'legal' => $this->legal(),
            'published_at' => $published['published_at'] ?? null,
            // A monotonic sequence distinguishes replacements within one second.
            // No private draft or evidence is included in this public token.
            'publication_revision' => isset($published['published_at'])
                ? hash('sha256', $published['published_at'] . ':' . (string) ($published['publication_sequence'] ?? 0))
                : null,
            'cjenik' => $base . '/bazna/cjenik',
            'archive' => $base . '/bazna/arhiva',
            'type_archive' => $base . '/bazna/v1/arhiva',
            'on_request' => $base . '/bazna/v1/usluge-na-upit',
            'feeds' => $feeds, 'official_feeds' => $officialFeeds, 'outlets' => $outlets,
            'publication' => [
                'csv_ready' => isset($published['published_at']),
                'generated_at' => $published['published_at'] ?? null,
                'pending_changes' => $draft !== [] && $draft !== array_intersect_key($published, $draft),
                'compliance_certified' => false,
            ],
        ];
    }

    /**
     * Immutable verified archive snapshot, including the identity used when
     * it was published. Never serve newly edited drafts as historical exports.
     */
    /** Validate a single indexed snapshot without rewriting legacy archives. */
    private function indexedArchiveSnapshot(array $entry): array
    {
        $id = $entry['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $id) ||
            ($entry['file'] ?? '') !== 'archive-' . $id . '.json') {
            throw new RuntimeException('Neispravan indeks arhive.');
        }
        $path = $this->file($entry['file']);
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Arhivski cjenik nije dostupan.');
        }
        $snapshot = $this->read($entry['file']);
        if (!isset($snapshot['published_at']) ||
            ($entry['published_at'] ?? null) !== $snapshot['published_at']) {
            throw new RuntimeException('Vrijeme arhivske objave nije potvrđeno.');
        }
        if (array_key_exists('snapshot_sha256', $entry)) {
            $checksum = $entry['snapshot_sha256'];
            if (!is_string($checksum) || !preg_match('/^[a-f0-9]{64}$/D', $checksum) ||
                !hash_equals($checksum, self::draftRevision($snapshot))) {
                throw new RuntimeException('Integritet arhivskog cjenika nije potvrđen.');
            }
        }
        $this->verifyStoredExports($snapshot);
        return $snapshot;
    }

    public function archiveSnapshot(string $id): array
    {
        if (!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $id)) {
            throw new InvalidArgumentException('Neispravan identifikator arhive.');
        }
        foreach ($this->read('archive.json')['versions'] ?? [] as $v) {
            if (($v['id'] ?? '') === $id && ($v['file'] ?? '') === 'archive-' . $id . '.json') {
                return $this->indexedArchiveSnapshot($v);
            }
        }
        throw new InvalidArgumentException('Arhivski zapis ne postoji.');
    }

    public function officialArchive(string $id, string $kind, string $format, string $outlet = ''): array
    {
        $snapshot = $this->archiveSnapshot($id);
        if ($outlet !== '' &&
            !in_array($outlet, array_column($snapshot['outlets'] ?? [], 'code'), true)) {
            throw new InvalidArgumentException('Poslovnica ne postoji u arhivskom cjeniku.');
        }
        if (!in_array($format, ['csv','xml'], true)) {
            throw new InvalidArgumentException('Nepodržani službeni format.');
        }
        $name = $this->officialFilename($kind, $format, $outlet, $snapshot);
        $body = $format === 'csv'
            ? $this->officialCsv($kind, $outlet, $snapshot)
            : $this->officialXml($kind, $outlet, $snapshot);
        return ['filename' => $name, 'body' => $body, 'format' => $format];
    }

    /** Public archive landing page using only published, validated archive links. */
    public function publicArchiveHtml(): string
    {
        $html = '<!doctype html><html lang="hr"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1">' .
            '<title>BAZNA — Arhiva cjenika</title><style>' .
            'body{background:#081525;color:#f6f8fc;font:16px system-ui;margin:0}' .
            'main{max-width:900px;margin:auto;padding:20px}a{color:#ffb860}' .
            'li{padding:10px;overflow-wrap:anywhere;border-bottom:1px solid #364b65}' .
            '</style></head><body><main><h1>Arhiva javnih cjenika</h1>' .
            '<p><a href="' . self::esc($this->link('bazna/cjenik')) . '">Aktualni cjenik</a></p>';
        $entries = $this->archives();
        if ($entries === []) {
            $html .= '<p>Nema prethodnih objavljenih cjenika.</p>';
        } else {
            $html .= '<ul>';
            foreach ($entries as $entry) {
                $label = $entry['date'] . ' · ' . ($entry['kind'] === 'proizvodi' ? 'Roba' : 'Usluge') . ' · ' .
                    ($entry['outlet'] === 'webshop' ? 'Glavni katalog' : $entry['outlet']) . ' · ' . strtoupper($entry['format']) .
                    (!empty($entry['official']) ? ' · Službeni cjenik' : '');
                $html .= '<li><a href="' . self::esc($entry['url']) . '">' .
                    self::esc($label) . '</a></li>';
            }
            $html .= '</ul>';
        }
        return $html . '</main></body></html>';
    }

    public function archives(): array
    {
        $out = [];
        $history = $this->read('archive.json')['versions'] ?? [];
        foreach ($history as $v) {
            $id = (string) ($v['id'] ?? '');
            if (!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $id)) continue;
            $date = substr((string) ($v['published_at'] ?? ''), 0, 10);
            // The archived snapshot, not the CURRENT outlet directory, is
            // authoritative. Old outlet links remain stable after renaming or
            // deleting a physical branch in a later publication.
            // A damaged or missing snapshot must not be advertised as an empty price list.
            // Keep the index unchanged for administrator-supervised recovery.
            try {
                $snapshot = $this->indexedArchiveSnapshot($v);
            } catch (\RuntimeException | \JsonException $error) {
                continue;
            }
            $locations = ['webshop'];
            foreach ($snapshot['outlets'] ?? [] as $outlet) {
                $code = $outlet['code'] ?? null;
                if (is_string($code) &&
                    preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $code)) {
                    $locations[] = $code;
                }
            }
            foreach ($locations as $location) {
                foreach (self::KINDS as $kind) {
                    // Keep the original statutory export publicly retrievable
                    // for at least 15 days after replacement (we retain longer).
                    $actualOutlet = $location === 'webshop' ? '' : $location;
                    if (!empty($snapshot['official_identity']) &&
                        $this->officialAvailable($snapshot, $kind, $actualOutlet)) {
                        foreach (['csv', 'xml'] as $format) {
                            try {
                                $this->officialFilename($kind, $format, $actualOutlet, $snapshot);
                                $out[] = [
                                    'date' => $date, 'kind' => $kind, 'outlet' => $location,
                                    'format' => $format,
                                    'official' => true,
                                    'url' => $this->link('bazna/v1/arhiva/' . $id .
                                        '/sluzbeni/' . $kind . '/' . $format) .
                                        ($location === 'webshop' ? '' : '?oznaka=' . rawurlencode($location)),
                                ];
                            } catch (\Throwable $error) {
                                // Old pre-rulebook snapshots are not falsely marked compliant.
                            }
                        }
                    }
                    $out[] = [
                        'date' => $date, 'kind' => $kind, 'outlet' => $location, 'format' => 'csv',
                        'url' => $this->link('bazna/v1/arhiva/' . $id . '/' . $kind . '/csv') .
                            ($location === 'webshop' ? '' : '?oznaka=' . rawurlencode($location)),
                    ];
                }
            }
        }
        return $out;
    }

    public function archiveCsv(string $id, string $kind, string $outlet = ''): string
    {
        if (!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $id)) {
            throw new InvalidArgumentException('Neispravan identifikator arhive.');
        }
        $history = $this->read('archive.json')['versions'] ?? [];
        foreach ($history as $v) {
            if (($v['id'] ?? '') === $id && ($v['file'] ?? '') === 'archive-' . $id . '.json') {
                $snapshot = $this->read($v['file']);
                if ($outlet !== '') {
                    $known = array_column($snapshot['outlets'] ?? [], 'code');
                    if (!in_array($outlet, $known, true)) {
                        throw new InvalidArgumentException('Poslovnica ne postoji u arhivskoj snimci.');
                    }
                }
                return $this->csv($kind, $outlet, $snapshot);
            }
        }
        throw new InvalidArgumentException('Arhivski zapis ne postoji.');
    }

    public static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
