<?php

declare(strict_types=1);

namespace Drupal\bazna\Form;

use Brendigo\Bazna\Core;
use Drupal\bazna\Commerce\ImportDraft;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Explicit, permission-checked import into the private draft only.
 */
final class CommerceImportForm extends FormBase {

  public function getFormId(): string {
    return 'bazna_commerce_import_form';
  }

  private function core(): Core {
    require_once dirname(__DIR__, 2) . '/vendor/Core.php';
    $core = new Core((string) getenv('BAZNA_DRUPAL_PRIVATE_DIR'),
      (string) getenv('BAZNA_DRUPAL_PUBLIC_URL'));
    $core->ensurePrivate();
    return $core;
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    if (!\Drupal::moduleHandler()->moduleExists('commerce_product') ||
        !\Drupal::moduleHandler()->moduleExists('commerce_store')) {
      $form['message'] = ['#markup' => '<p>Za uvoz je potrebno uključiti Drupal Commerce i trgovine.</p>'];
      return $form;
    }
    try {
      $core = $this->core();
      if ($form_state->get('bazna_commerce_revision') === NULL) {
        $form_state->set('bazna_commerce_revision', Core::draftRevision($core->read('draft.json')));
      }
      $storage = \Drupal::entityTypeManager()->getStorage('commerce_store');
      $ids = $storage->getQuery()->accessCheck(TRUE)->range(0, 501)->execute();
      if (count($ids) > 500) throw new \RuntimeException('Previše trgovina.');
      $options = [];
      foreach ($storage->loadMultiple($ids) as $store) {
        if ($store->access('view')) $options[(string) $store->id()] = $store->label();
      }
      if ($options === []) throw new \RuntimeException('Nema dostupnih trgovina.');
      $form['store'] = ['#type' => 'select', '#title' => 'Trgovina', '#options' => $options, '#required' => TRUE];
      $form['confirm_prices'] = [
        '#type' => 'checkbox', '#required' => TRUE,
        '#title' => 'Potvrđujem da su pohranjene cijene varijacija stvarne maloprodajne cijene za ovu trgovinu u EUR, s primjenjivim porezima i popustima.',
      ];
      $form['notice'] = ['#markup' => '<p>Uvoz čita aktivne varijacije objavljenih proizvoda, najviše 500 po zahtjevu. Cijene s dinamičkim izračunom, drugim valutama ili posebnim poreznim pravilima nisu automatski preračunate. Povijesne bazne cijene ne izračunavaju se iz današnje cijene. Nacrt se ne objavljuje.</p>'];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['import'] = ['#type' => 'submit', '#value' => 'Uvezi u privatni nacrt', '#button_type' => 'primary'];
    }
    catch (\Throwable $error) {
      $form['message'] = ['#markup' => '<p>Uvoz nije dostupan. Provjerite konfiguraciju i prava pristupa.</p>'];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      if (!$form_state->getValue('confirm_prices') ||
          !\Drupal::moduleHandler()->moduleExists('commerce_product')) {
        throw new \RuntimeException('Uvoz nije potvrđen.');
      }
      $storeId = (string) $form_state->getValue('store');
      ImportDraft::prefix($storeId);
      $manager = \Drupal::entityTypeManager();
      $store = $manager->getStorage('commerce_store')->load($storeId);
      if (!$store || !$store->access('view')) throw new \RuntimeException('Nedostupna trgovina.');
      $core = $this->core();
      $draft = $core->read('draft.json');
      $revision = $form_state->get('bazna_commerce_revision');
      if (!is_string($revision) || !hash_equals($revision, Core::draftRevision($draft))) {
        throw new \RuntimeException('Nacrt je izmijenjen.');
      }
      // Filter by native product-store relation, then select active variations.
      $products = $manager->getStorage('commerce_product');
      $productIds = $products->getQuery()->accessCheck(TRUE)
        ->condition('status', 1)->condition('stores.target_id', $storeId)
        ->range(0, ImportDraft::LIMIT + 1)->execute();
      if (!$productIds || count($productIds) > ImportDraft::LIMIT) {
        throw new \RuntimeException('Nema proizvoda ili je prekoračena granica uvoza.');
      }
      $storage = $manager->getStorage('commerce_product_variation');
      $ids = $storage->getQuery()->accessCheck(TRUE)->condition('status', 1)
        ->condition('product_id', array_values($productIds), 'IN')
        ->sort('variation_id')->range(0, ImportDraft::LIMIT + 1)->execute();
      if (count($ids) > ImportDraft::LIMIT) throw new \RuntimeException('Previše varijacija.');
      $rows = [];
      foreach ($storage->loadMultiple($ids) as $variation) {
        $product = $variation->getProduct();
        if (!$variation->access('view') || !$product || !$product->access('view') ||
            !$product->isPublished() || !$variation->isActive()) {
          throw new \RuntimeException('Proizvod ili varijacija nisu dostupni.');
        }
        $price = $variation->getPrice();
        if ($price === NULL) throw new \RuntimeException('Nedostaje cijena.');
        $rows[] = [
          'uuid' => strtolower($variation->uuid()),
          'name' => $variation->label(),
          'sku' => $variation->getSku(),
          'price' => $price->getNumber(),
          'currency' => $price->getCurrencyCode(),
        ];
      }
      if (count($rows) !== count($ids)) throw new \RuntimeException('Katalog je izmijenjen tijekom uvoza.');
      $core->saveDraft(ImportDraft::merge($draft, $storeId, $rows), $revision);
      $this->messenger()->addStatus('BAZNA: uvezeno varijacija u privatni nacrt: ' . count($rows) . '. Javni cjenik nije izmijenjen.');
      $form_state->setRedirect('bazna.admin');
    }
    catch (\Throwable $error) {
      $this->messenger()->addError('Uvoz nije spremljen. Provjerite valutu, cijene, broj varijacija, postojeći nacrt i pristup trgovini. Osvježite obrazac prije ponovnog pokušaja.');
    }
  }

}
