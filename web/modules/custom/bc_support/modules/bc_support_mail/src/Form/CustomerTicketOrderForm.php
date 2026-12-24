<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\CustomerCaseAccess;
use Drupal\bc_support_case\CaseQueueTable;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Save an authorized customer's priorities onto their actual ticket records.
 */
final class CustomerTicketOrderForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_customer_ticket_order_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, array $records = [], array $visible = [], string $customer = ''): array {
    $ids = array_map(static fn(object $record): int => (int) $record->id, $records);
    $form_state->set('visible_ids', $ids);
    $form['#attributes']['class'][] = 'bc-support-customer-order-form';
    $form['#attached']['library'][] = 'bc_support/customer_ticket_order';
    $form['#cache'] = ['contexts' => ['user'], 'max-age' => 0];
    $form['help'] = [
      '#type' => 'html_tag', '#tag' => 'p',
      '#plain_text' => (string) $this->t('Træk en supportsag ved håndtaget for at prioritere den. Brug pilene som alternativ. Ændringer gemmes automatisk.'),
      '#attributes' => ['class' => ['bc-support-order-help']],
    ];
    $form['order'] = [
      '#type' => 'hidden', '#default_value' => implode(',', $ids),
      '#attributes' => ['data-bc-support-order-value' => '1'],
    ];
    $form['save'] = [
      '#type' => 'submit', '#value' => $this->t('Gem rækkefølge'),
      '#attributes' => ['class' => ['bc-support-order-save']],
    ];
    $headers = [
      $this->t('Flyt'), $this->t('Sagsnummer'), $this->t('Emne'),
      $this->t('Kunde'), $this->t('Status'), $this->t('Prioritet'),
      $this->t('Seneste svar fra'), $this->t('Antal svar'),
      $this->t('Ansvarlig'), $this->t('Seneste aktivitet'),
    ];
    $rows = [];
    foreach ($records as $record) {
      $id = (int) $record->id;
      $row = CaseQueueTable::row(
        $record, Url::fromRoute('bc_support_mail.mine_view', ['case_id' => $id]),
        $customer, (string) ($visible[$id]['sender'] ?? $this->t('Intet svar endnu')),
        (int) ($visible[$id]['count'] ?? 0), (string) $this->t('BC Support')
      );
      array_unshift($row['data'], [
        'data' => [
          '#type' => 'inline_template',
          '#template' => '<span class="bc-support-order-controls"><button type="button" class="bc-support-order-handle" draggable="true" data-bc-case-id="{{ id }}" aria-label="{{ drag }}">&#9776;</button><button type="button" class="bc-support-order-up" aria-label="{{ up }}">&#8593;</button><button type="button" class="bc-support-order-down" aria-label="{{ down }}">&#8595;</button></span>',
          '#context' => [
            'id' => $id,
            'drag' => (string) $this->t('Træk supportsag'),
            'up' => (string) $this->t('Flyt op'),
            'down' => (string) $this->t('Flyt ned'),
          ],
        ],
      ]);
      $row['data-case-id'] = (string) $id;
      $row['class'][] = 'bc-support-order-row';
      $rows[] = $row;
    }
    $form['table'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-queue-scroll', 'bc-support-order-scroll']],
      'list' => [
        '#type' => 'table', '#header' => $headers,
        '#rows' => $rows, '#empty' => $this->t('Du har endnu ingen supportsager.'),
        '#attributes' => ['class' => ['bc-support-queue-table', 'bc-support-order-table']],
      ],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    if ($uid < 1 || !$this->currentUser()->hasPermission('access bc support own cases')) {
      $this->messenger()->addError($this->t('Du kan ikke ændre rækkefølgen.'));
      return;
    }
    $visible = array_map('intval', (array) $form_state->get('visible_ids'));
    $raw = (string) $form_state->getValue('order', '');
    if (!$visible && $raw === '') {
      return;
    }
    if (!preg_match('/^\d+(?:,\d+)*$/D', $raw)) {
      $this->messenger()->addError($this->t('Ugyldig rækkefølge.'));
      return;
    }
    $ids = array_map('intval', explode(',', $raw));
    $sorted = $ids;
    $original = $visible;
    sort($sorted, SORT_NUMERIC);
    sort($original, SORT_NUMERIC);
    if ($sorted !== $original || count($ids) !== count(array_unique($ids))) {
      $this->messenger()->addError($this->t('Listen har ændret sig. Genindlæs og prøv igen.'));
      return;
    }
    if (array_diff($ids, CustomerCaseAccess::idsForUser($uid))) {
      $this->messenger()->addError($this->t('En supportsag er ikke længere tilgængelig.'));
      return;
    }
    $db = \Drupal::database();
    if (!$db->schema()->fieldExists('bc_support_case', 'customer_rank')) {
      $this->messenger()->addError($this->t('Rangordning er ikke installeret. Kør databaseopdateringen.'));
      return;
    }
    $lock = \Drupal::lock();
    $lock_name = 'bc_support_customer_order.' . $uid;
    if (!$lock->acquire($lock_name, 30)) {
      $this->messenger()->addError($this->t('En anden sortering er ved at blive gemt.'));
      return;
    }
    try {
      if (array_diff($ids, CustomerCaseAccess::idsForUser($uid))) {
        throw new \RuntimeException('Adgang til en supportsag er ændret.');
      }
      $transaction = $db->startTransaction();
      try {
        foreach ($ids as $index => $id) {
          $db->update('bc_support_case')->fields(['customer_rank' => $index + 1])
            ->condition('id', $id)->execute();
        }
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_mail')->error(
        'Ticket priority order save failed for UID @uid (@type).',
        ['@uid' => $uid, '@type' => get_class($e)]
      );
      $this->messenger()->addError($this->t('Rækkefølgen kunne ikke gemmes.'));
      return;
    }
    finally {
      $lock->release($lock_name);
    }
    $this->messenger()->addStatus($this->t('Rækkefølgen er gemt og vises også i supportgrupperne.'));
    $form_state->setRedirect('bc_support_mail.mine');
  }

}
