<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__, 2) . '/web/src/Core.php';
require_once dirname(__DIR__) . '/bazna/src/Commerce/ImportDraft.php';
use Brendigo\Bazna\Core;
use Drupal\bazna\Commerce\ImportDraft;

function expectCommerce(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$uuid = '12345678-1234-1234-1234-123456789abc';
$remote = ['uuid' => $uuid, 'name' => 'Artikl', 'sku' => 'SKU1', 'price' => '12.30', 'currency' => 'EUR'];
$manual = ['id' => 'local', 'naziv' => 'Ručni artikl', 'maloprodajna_cijena' => '5,00'];
$draft = Core::validateCatalog(['products' => [$manual]]);
$first = ImportDraft::merge($draft, '1', [$remote]);
expectCommerce(count($first['products']) === 2 && $first['products'][0] === $draft['products'][0], 'Manual item remains intact');
expectCommerce($first['products'][1]['historical_verified'] === false, 'Never infer history');
$first['products'][1]['historical_source'] = 'Izvorna evidencija';
$first['products'][1]['sidrena_cijena'] = '8,00';
$first['products'][1]['sidrena_datum'] = '2026-09-10';
$first['products'][1]['reference_scope'] = 'general_goods_services';
$first['products'][1]['historical_method'] = 'reference_day';
$first['products'][1]['historical_verified'] = true;
$remote['price'] = '13.50';
$second = ImportDraft::merge($first, '1', [$remote]);
expectCommerce($second['products'][1]['historical_verified'] && $second['products'][1]['sidrena_cijena'] === '8,00' &&
    $second['products'][1]['maloprodajna_cijena'] === '13.50', 'Preserve historic evidence during price refresh');
$third = ImportDraft::merge($second, '2', [$remote]);
expectCommerce(count($third['products']) === 3 && $third['products'][1] === $second['products'][1], 'Store identity is isolated');
foreach ([[$remote, $remote], [array_replace($remote, ['currency' => 'USD'])],
    [array_replace($remote, ['uuid' => '87654321-1234-1234-1234-123456789abc'])]] as $invalid) {
    $rejected = false;
    try { ImportDraft::merge($second, '1', $invalid); }
    catch (RuntimeException|InvalidArgumentException $ignored) { $rejected = true; }
    expectCommerce($rejected, 'Reject duplicate, foreign currency or missing previously imported variant');
}
echo "PASS: Drupal Commerce draft merge, store isolation and historical evidence preservation\n";
