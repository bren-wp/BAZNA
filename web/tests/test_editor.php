<?php
/**
 * Shared Web + Joomla catalog editor regression and accessibility tests.
 * No Internet access, WordPress runtime, Shopify secrets or real user data.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Core.php';
require_once dirname(__DIR__) . '/src/AdminCatalog.php';

use Brendigo\Bazna\Core;
use Brendigo\Bazna\AdminCatalog;

function verifyEditor(bool $assertion, string $message): void {
    if (!$assertion) throw new RuntimeException('BAZNA editor test failed: ' . $message);
}
function rowHash(array $row): string {
    return hash('sha256', json_encode(
        $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    ));
}
$root = sys_get_temp_dir() . '/bazna-editor-' . bin2hex(random_bytes(7));
mkdir($root . '/webroot', 0700, true);
$_SERVER['DOCUMENT_ROOT'] = $root . '/webroot';
$core = new Core($root . '/private', 'https://primjer.hr');
$core->saveDraft([
    'products' => [[
        'id' => 'sku-a', 'naziv' => 'Baza <script>alert(1)</script>',
        'maloprodajna_cijena' => '12,49',
        'sidrena_cijena' => '11,99', 'sidrena_datum' => '2026-09-10',
        'historical_verified' => true, 'historical_source' => 'Arhiva cjenika 2026', 'reference_scope' => 'general_goods_services', 'historical_method' => 'reference_day', 'outlet' => 'RI-01',
    ]],
    'services' => [[
        'id' => 'svc-a', 'naziv' => 'Usluga', 'maloprodajna_cijena' => '4,99',
    ]],
    'outlets' => [['code' => 'RI-01', 'name' => 'Rijeka', 'address' => 'Korzo 12']],
]);
$original = $core->read('draft.json');
verifyEditor(count($original['products']) === 1, 'existing product retained');
$render = AdminCatalog::render(
    'proizvodi', $original, 'https://primjer.hr/bazna/admin?tab=proizvodi',
    '<input name="_csrf" type="hidden" value="test-token">'
);
verifyEditor(str_contains($render, 'Bazna cijena') &&
    str_contains($render, 'maloprodajna_cijena') &&
    str_contains($render, 'Spremi izmjene') &&
    str_contains($render, 'Potvrđujem') &&
    str_contains($render, 'test-token'), 'real edit form, CSRF, legal checkbox');
verifyEditor(!str_contains($render, '<script>alert(1)</script>') &&
    str_contains($render, '&lt;script&gt;'),
    'stored text escaped from HTML injection');

foreach (['usluge', 'poslovnice', 'na-upit'] as $tab) {
    $html = AdminCatalog::render($tab, $original, '?bazna=dashboard&tab='.$tab,
        '<input name="csrf" value="joomla">');
    verifyEditor(str_contains($html, $tab === 'na-upit' ? 'Spremi novu stavku' : 'Spremi izmjene'),
        'same UI reused on '.$tab);
}
$serviceView = AdminCatalog::render('usluge', $original, '?tab=usluge', '');
verifyEditor(!str_contains($serviceView, 'name="row[sku]"') &&
    !str_contains($serviceView, 'name="row[ean_barkod]"') &&
    !str_contains($serviceView, 'discount_lowest_30d') &&
    str_contains($serviceView, 'name="row[naziv_posebnog_oblika]"'),
    'Service editor omits goods-only controls and keeps special-sale flag');
$placePost = AdminCatalog::fromPost(['row' => [
    'code' => 'RI-01', 'name' => 'Rijeka', 'address' => 'Korzo 12', 'type' => 'Klasična prodavaonica',
]]);
verifyEditor($placePost['type'] === 'Klasična prodavaonica', 'Required place classification survives POST');
$service = $original['services'][0];
$core->modifyRow('services', 0, array_replace($service, ['sku' => 'OLD-SERVICE-SKU']), rowHash($service));
$service = $core->read('draft.json')['services'][0];
$core->modifyRow('services', 0, ['id' => $service['id'], 'naziv' => $service['naziv'],
    'maloprodajna_cijena' => '4,99', 'naziv_posebnog_oblika' => 'NE'], rowHash($service));
$preserved = $core->read('draft.json')['services'][0];
verifyEditor($preserved['sku'] === 'OLD-SERVICE-SKU' && $preserved['naziv_posebnog_oblika'] === '',
    'Removed goods controls preserve saved service metadata; explicit NE is not a promotion');
$inquiryView = AdminCatalog::render(
    'na-upit', $original, 'https://primjer.hr/bazna/admin?tab=na-upit',
    '<input name="_csrf" value="test">'
);
verifyEditor(str_contains($inquiryView, 'Kriteriji određivanja cijene') &&
    !str_contains($inquiryView, 'Povijesna bazna cijena za usluge na upit'),
    'on-request editor uses a criteria field rather than a fabricated monetary amount');

$inquiryPost = AdminCatalog::fromPost(['row' => [
    'naziv' => 'Montaža', 'kriteriji' => 'Opseg radova', 'outlet' => 'RI-01',
]]);
verifyEditor($inquiryPost['kriteriji'] === 'Opseg radova', 'criteria survive shared admin form');
$core->modifyRow('on_request', -1, $inquiryPost);
$withInquiry = $core->read('draft.json');
verifyEditor(count($withInquiry['on_request']) === 1 &&
    $withInquiry['on_request'][0]['outlet'] === 'RI-01',
    'on-request items are drafted but not automatically published');
verifyEditor($core->onRequestServices()['items'] === [], 'draft inquiries remain private');
$fields = AdminCatalog::fromPost([
    'row' => [
        'naziv' => '  Novi proizvod  ', 'maloprodajna_cijena' => '20,10',
        'historical_verified' => '0',
    ],
]);
verifyEditor($fields['naziv'] === 'Novi proizvod' &&
    $fields['historical_verified'] === false, 'POST typed and sanitized');
verifyEditor(AdminCatalog::indexFromPost(['index' => '0']) === 0, 'edit row index');
try {
    AdminCatalog::fromPost(['row' => ['naziv' => ['nested']]]); // HTTP parameter pollution
    throw new RuntimeException('Nested input was accepted.');
} catch (InvalidArgumentException $ignored) {}
try {
    AdminCatalog::indexFromPost(['index' => '../../etc/passwd']);
    throw new RuntimeException('Unsafe row index was accepted.');
} catch (InvalidArgumentException $ignored) {}

$changed = $original['products'][0];
$changed['maloprodajna_cijena'] = '12,59';
$core->modifyRow('products', 0, $changed, rowHash($original['products'][0]));
verifyEditor($core->read('draft.json')['products'][0]['maloprodajna_cijena'] === '12,59',
    'atomic existing row edit');
try {
    $core->modifyRow('products', 0, $changed, rowHash($original['products'][0]));
    throw new RuntimeException('Stale edit overwrote newer data.');
} catch (InvalidArgumentException $ignored) {}
// Full document imports must not overwrite edits made while a remote
// fetch or a native CMS form was open.
$staleRejected = false;
try {
    $core->saveDraft($original, Core::draftRevision($original));
} catch (InvalidArgumentException $ignored) { $staleRejected = true; }
verifyEditor($staleRejected &&
    $core->read('draft.json')['products'][0]['maloprodajna_cijena'] === '12,59' &&
    count($core->read('draft.json')['on_request']) === 1,
    'Stale full-document import preserves newer price and unrelated inquiry');
$latest = $core->read('draft.json');
$core->saveDraft($latest, Core::draftRevision($latest));
verifyEditor($core->read('draft.json') === $latest, 'Current revision is accepted without data loss');
$missingRejected = false;
try { $core->saveDraft($original, ''); }
catch (InvalidArgumentException $ignored) { $missingRejected = true; }
verifyEditor($missingRejected, 'Missing external revision is rejected');
$newProduct = [
    'naziv' => 'Novi artikl', 'maloprodajna_cijena' => '2,49',
    'outlet' => 'RI-01',
];
$core->modifyRow('products', -1, $newProduct);
$updated = $core->read('draft.json');
verifyEditor(count($updated['products']) === 2 &&
    str_starts_with($updated['products'][1]['id'], 'bazna-'),
    'added product with automatically generated stable ID');
try {
    $core->modifyRow('products', 1, array_merge($updated['products'][1],
        ['id' => 'sku-a']), rowHash($updated['products'][1]));
    throw new RuntimeException('Existing product ID changed.');
} catch (InvalidArgumentException $ignored) {}
try {
    $core->modifyRow('outlets', 0, null, rowHash($updated['outlets'][0]));
    throw new RuntimeException('Outlet deletion orphaned published product.');
} catch (InvalidArgumentException $ignored) {}
$core->modifyRow('products', 1, null, rowHash($updated['products'][1]));
verifyEditor(count($core->read('draft.json')['products']) === 1, 'delete only selected row');
$core->publish();
verifyEditor(str_contains($core->csv('proizvodi', 'RI-01'), '12,59'),
    'edited branch catalog is published with actual RI-01 price');
verifyEditor(!str_contains($core->csv('proizvodi'), '12,59'),
    'branch product is not mixed into webshop-only publication');
verifyEditor(!str_contains($core->csv('proizvodi', 'RI-01'), 'Novi artikl'),
    'deleted row does not leak into published CSV');
$core->modifyRow('services', -1, ['naziv'=>'Nova usluga','maloprodajna_cijena'=>'50,00']);
$core->publish();
$history = $core->archives();
verifyEditor(count($history) >= 4, 'published audit history retained with outlets');

// A second publication with adversarial HTML proves all three adapters
// escape rows at render-time; this is not an external or draft data read.
$mutated = $core->read('draft.json');
$mutated['on_request'] = [[
    'id' => 'q-xss', 'naziv' => '<img src=x onerror=alert(1)>',
    'kriteriji' => '<script>alert(2)</script>', 'outlet' => '',
]];
$core->saveDraft($mutated);
verifyEditor(!str_contains($core->publicCatalogHtml('usluge'), '&lt;img') &&
    !str_contains($core->publicCatalogHtml('usluge'), '<img'),
    'draft query rows are not visible before publication');
$core->publish();
$escapedHtml = $core->publicCatalogHtml('usluge');
verifyEditor(str_contains($escapedHtml, '&lt;img') &&
    str_contains($escapedHtml, '&lt;script&gt;') &&
    !str_contains($escapedHtml, '<img') &&
    !str_contains($escapedHtml, '<script>'),
    'published criteria are escaped for Joomla, Shopify and PHP');
verifyEditor(!str_contains($core->csv('usluge'), '<img'),
    'non-numeric inquiry services never leak into price CSV');
// Private price-only synchronization contract: no publication, no historic
// fields or unrelated records can be changed through this endpoint.
$token = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $token);
$auth = 'Bearer ' . $token;
$publishedBefore = $core->read('published.json');
$draftBefore = $core->read('draft.json');
[$status, $ignored] = $core->syncDraftRequest('GET', true, $auth, '');
verifyEditor($status === 503, 'sync disabled without configured token hash');
[$status, $ignored] = $core->syncDraftRequest('GET', false, $auth, $tokenHash);
verifyEditor($status === 403, 'sync requires HTTPS');
[$status, $ignored] = $core->syncDraftRequest('GET', true, 'Bearer invalid', $tokenHash);
verifyEditor($status === 401, 'sync requires exact bearer secret');
[$status, $snapshot] = $core->syncDraftRequest('GET', true, $auth, $tokenHash);
verifyEditor($status === 200 && $snapshot['mode'] === 'price_draft' &&
    !isset($snapshot['rows'][0]['historical_source']), 'sync omits private evidence');
$patch = ['expected_revision' => $snapshot['revision'], 'operation' => 'update_price',
    'collection' => 'products', 'id' => 'sku-a', 'outlet' => 'RI-01',
    'maloprodajna_cijena' => '13,99'];
[$status, $changed] = $core->syncDraftRequest('POST', true, $auth, $tokenHash, json_encode($patch));
verifyEditor($status === 200 && $changed['published'] === false, 'sync updates private price only');
$draftBefore['products'][0]['maloprodajna_cijena'] = '13,99';
verifyEditor($core->read('draft.json') === $draftBefore &&
    $core->read('published.json') === $publishedBefore, 'sync preserves history and other records');
[$status, $ignored] = $core->syncDraftRequest('POST', true, $auth, $tokenHash, json_encode($patch));
verifyEditor($status === 409, 'stale sync cannot overwrite newer draft');
$patch['expected_revision'] = $changed['revision'];
$patch['historical_verified'] = true;
[$status, $ignored] = $core->syncDraftRequest('POST', true, $auth, $tokenHash, json_encode($patch));
verifyEditor($status === 400 && $core->read('draft.json') === $draftBefore, 'sync rejects evidence injection');
// Real shared exemption form and handler; no publication side effects.
$state = $core->exemptionAssessmentStatus('products', 'sku-a', 'RI-01', 'display');
$initialRegister = $core->exemptionRegister();
$html = AdminCatalog::renderExemptions($core, '?tab=iznimke', '<input name="_csrf" value="test-token">',
    ['collection' => 'products', 'id' => 'sku-a', 'outlet' => 'RI-01']);
verifyEditor(str_contains($html, 'Isticanje bazne cijene (1583)') && str_contains($html, 'Objava cjenika (1584)') &&
    str_contains($html, 'test-token') && str_contains($html, 'record_exemption'), 'Two separate private review forms');
$post = ['collection' => 'products', 'id' => 'sku-a', 'outlet' => 'RI-01', 'obligation' => 'display',
    'row_revision' => $state['row_revision'], 'register_head' => $state['register_head'], 'reason' => 'none',
    'evidence' => 'Provjera <script>alert(1)</script>', 'legal_act' => '',
    'facts' => ['consumer_offer' => 'yes', 'merchant_website' => 'yes']];
$event = AdminCatalog::recordExemption($core, $post, 'fixture-admin');
verifyEditor($event['assessment']['status'] === 'required' && $core->read('published.json') === $publishedBefore,
    'Recording an assessment never changes the public catalog');
$html = AdminCatalog::renderExemptions($core, '?tab=iznimke', '', $post);
verifyEditor(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'), 'Private evidence escaped');
$checkpoint = $core->exemptionCheckpoint();
$state = $core->exemptionAssessmentStatus('products', 'sku-a', 'RI-01', 'publication');
$post['obligation'] = 'publication';
$post['register_head'] = $state['register_head'];
AdminCatalog::recordExemption($core, $post, 'fixture-admin');
verifyEditor($core->verifyExemptionCheckpoint($checkpoint)['current_sequence'] === 2, 'Trusted prefix survives valid append');
$latestRegister = $core->exemptionRegister();
$core->write('legal-exemptions.json', $initialRegister);
$blocked = false;
try { $core->verifyExemptionCheckpoint($checkpoint); } catch (RuntimeException $ignored) { $blocked = true; }
verifyEditor($blocked, 'A valid but older register is rejected by an external checkpoint');
$core->write('legal-exemptions.json', $latestRegister);
function removeEditorTest(string $folder): void {
    foreach (scandir($folder) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $folder . '/' . $entry;
        if (is_dir($path)) removeEditorTest($path);
        else unlink($path);
    }
    rmdir($folder);
}
removeEditorTest($root);
echo "PASS: BAZNA Web/Joomla shared UI, CSRF markup, XSS escaping, typed inputs, atomic CRUD and stable archives\n";
