<?php

declare(strict_types=1);

namespace Drupal\bazna\Commerce;

use Brendigo\Bazna\Core;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only Commerce-to-BAZNA draft projection. No Commerce entity writes.
 */
final class ImportDraft {

  public const LIMIT = 500;

  public static function prefix(string $storeId): string {
    if (!preg_match('/^[1-9][0-9]{0,18}$/D', $storeId)) {
      throw new InvalidArgumentException('Neispravna oznaka trgovine.');
    }
    return 'drupal-commerce-' . $storeId . '-';
  }

  /**
   * Preserve every non-imported row and all merchant historical evidence.
   * Missing imported rows require explicit review; never silently delete them.
   */
  public static function merge(array $draft, string $storeId, array $variations): array {
    $prefix = self::prefix($storeId);
    if ($variations === [] || count($variations) > self::LIMIT) {
      throw new InvalidArgumentException('Uvoz mora sadržavati između 1 i 500 varijacija.');
    }
    $incoming = [];
    foreach ($variations as $variation) {
      if (!is_array($variation) ||
          !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', (string) ($variation['uuid'] ?? '')) ||
          ($variation['currency'] ?? '') !== 'EUR' ||
          !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,4})?$/D', (string) ($variation['price'] ?? ''))) {
        throw new InvalidArgumentException('Varijacija nema valjan identitet ili cijenu u EUR.');
      }
      $id = $prefix . $variation['uuid'];
      if (isset($incoming[$id])) {
        throw new InvalidArgumentException('Duplicirana varijacija.');
      }
      $incoming[$id] = [
        'id' => $id,
        'naziv' => (string) ($variation['name'] ?? ''),
        'sku' => (string) ($variation['sku'] ?? ''),
        'maloprodajna_cijena' => (string) $variation['price'],
        'outlet' => '',
      ];
    }
    $seen = [];
    $result = [];
    foreach ($draft['products'] ?? [] as $row) {
      $id = (string) ($row['id'] ?? '');
      if (!str_starts_with($id, $prefix)) {
        $result[] = $row;
        continue;
      }
      // Never collapse or reassign a merchant's independently edited outlet row.
      if (isset($seen[$id]) || ($row['outlet'] ?? '') !== '' || !isset($incoming[$id])) {
        throw new RuntimeException('Prethodno uvezena varijacija nedostaje ili ima više zapisa. Pregledajte postojeći nacrt.');
      }
      $seen[$id] = TRUE;
      // Only current Commerce fields may change; preserve historic evidence.
      $result[] = array_replace($row, $incoming[$id]);
      unset($incoming[$id]);
    }
    foreach ($incoming as $row) {
      $result[] = $row + ['historical_verified' => FALSE];
    }
    $draft['products'] = $result;
    return Core::validateCatalog($draft);
  }

}
