<?php

declare(strict_types=1);

namespace Drupal\bc_support_billing\Form;

use Drupal\bc_support_billing\BillingStatus;
use Drupal\bc_support_case\CaseReference;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Inline billing status controls and a protected bulk-action form.
 */
final class BillingReportTableForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_billing_report_table_form';
  }

  /**
   * @param object[] $records
   *   Filtered case rows, limited by the report controller.
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $records = []): array {
    $can_edit = $this->currentUser()->hasPermission('manage bc support cases')
      && $this->currentUser()->hasPermission('edit bc support billing');
    $can_close = $can_edit && $this->currentUser()->hasPermission('close bc support billing');
    $form['#attributes']['class'][] = 'bc-support-billing-list';
    $form['#attached']['library'][] = 'bc_support_billing/report_actions';
    $form['#cache'] = ['contexts' => ['user', 'url.query_args'], 'max-age' => 0];
    $form['#prefix'] = '<div class="bc-support-billing-table-wrapper">';
    $form['#suffix'] = '</div>';

    $statuses = [];
    foreach ($records as $record) {
      $statuses[(int) $record->id] = (string) ($record->billing_status ?: 'open');
    }
    if (!$form_state->has('visible_statuses')) {
      $form_state->set('visible_statuses', $statuses);
    }
    $visible = (array) $form_state->get('visible_statuses');
    $options = $can_close ? BillingStatus::LABELS : array_diff_key(BillingStatus::LABELS, ['invoiced' => TRUE]);

    if ($can_edit) {
      $form['bulk'] = [
        '#type' => 'container',
        '#tree' => TRUE,
        '#attributes' => ['class' => ['bc-support-billing-bulk']],
        'action' => [
          '#type' => 'select',
          '#title' => $this->t('Handling på markerede sager'),
          '#options' => ['' => $this->t('- Vælg handling -'),
            'ready' => $this->t('Markér klar til fakturering')]
            + ($can_close ? ['invoiced' => $this->t('Markér faktureret')] : [])
            + ['open' => $this->t('Markér ikke klar')],
        ],
        'submit' => [
          '#type' => 'submit',
          '#value' => $this->t('Udfør handling'),
          '#name' => 'bc_billing_bulk_submit',
          '#submit' => ['::submitBulk'],
          '#button_type' => 'primary',
        ],
      ];
      // Use the same plain HTML checkbox as the ticket rows. The site
      // theme renders Drupal Form API checkboxes with an extra visual box.
      $form['bulk']['select_all'] = [
        '#type' => 'container',
        '#weight' => -10,
        '#attributes' => ['class' => ['bc-billing-select-all']],
        'checkbox' => [
          '#type' => 'html_tag',
          '#tag' => 'input',
          '#attributes' => [
            'type' => 'checkbox',
            'id' => 'bc-billing-select-all',
            'data-bc-billing-select-all' => '1',
            'class' => ['bc-billing-checkbox'],
            'aria-label' => (string) $this->t('Vælg alle viste sager'),
          ],
        ],
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => $this->t('Vælg alle viste sager'),
          '#attributes' => ['for' => 'bc-billing-select-all'],
        ],
      ];
    }
    $form['tickets'] = [
      '#type' => 'table',
      '#tree' => TRUE,
      '#header' => [
        $can_edit ? $this->t('Vælg') : '',
        $this->t('Sagsnummer'),
        $this->t('Kunde'),
        $this->t('Emne'),
        $this->t('Estimat'),
        $this->t('Faktureres'),
        $this->t('Timer'),
        $this->t('Faktureringsstatus'),
        $this->t('Faktureret den'),
      ],
      '#empty' => $this->t('Ingen sager matcher filtrene.'),
      '#attributes' => ['class' => ['bc-support-section__table', 'bc-support-billing-ticket-table']],
    ];
    $format = \Drupal::service('date.formatter');
    foreach ($records as $record) {
      $id = (int) $record->id;
      if (!isset($visible[$id])) {
        continue;
      }
      $status = (string) ($record->billing_status ?: 'open');
      $can_change = $can_edit && ($can_close || $status !== 'invoiced');
      // Render a native checkbox inside the table cell. The current theme
      // drops Form API checkboxes nested in table cells; use plain HTML
      // attributes and validate every posted ID against visible_statuses.
      $form['tickets'][$id]['pick'] = $can_edit ? [
        '#type' => 'html_tag',
        '#tag' => 'input',
        '#attributes' => [
          'type' => 'checkbox',
          'name' => 'billing_selected[' . $id . ']',
          'value' => '1',
          'aria-label' => (string) $this->t('Vælg @ref', ['@ref' => CaseReference::forId($id)]),
          'data-bc-billing-select' => '1',
          'class' => ['bc-billing-row-checkbox', 'bc-billing-checkbox'],
        ] + (!$can_change ? ['disabled' => 'disabled'] : []),
      ] : ['#markup' => ''];
      $form['tickets'][$id]['reference'] = [
        '#type' => 'link',
        '#title' => CaseReference::forId($id),
        '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $id]),
      ];
      $form['tickets'][$id]['customer'] = ['#plain_text' => (string) ($record->customer_email ?: $this->t('Ukendt'))];
      $form['tickets'][$id]['subject'] = ['#plain_text' => (string) $record->title];
      $form['tickets'][$id]['estimate'] = ['#plain_text' => self::hours($record->estimate_minutes)];
      $form['tickets'][$id]['billable'] = ['#plain_text' => match ((int) ($record->billable ?? 0)) {
        1 => 'Ja', 2 => 'Nej', default => 'Ikke afklaret',
      }];
      $form['tickets'][$id]['hours'] = ['#plain_text' => self::hours($record->billing_minutes)];
      $form['tickets'][$id]['status'] = $can_change ? [
        '#type' => 'select',
        '#title' => $this->t('Faktureringsstatus for @ref', ['@ref' => CaseReference::forId($id)]),
        '#title_display' => 'invisible',
        '#options' => $options,
        '#default_value' => $status,
        '#attributes' => [
          'data-bc-billing-status' => '1',
          'data-bc-billing-case-id' => (string) $id,
          'data-bc-billing-current' => $status,
        ],
      ] : ['#plain_text' => BillingStatus::LABELS[$status] ?? 'Ikke klar'];
      $form['tickets'][$id]['invoiced'] = [
        '#plain_text' => $record->invoiced_at
          ? $format->format((int) $record->invoiced_at, 'custom', 'd-m-Y') : '',
      ];
    }

    if ($can_edit) {
      $form['single_id'] = ['#type' => 'hidden', '#default_value' => ''];
      $form['single_submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Gem ændret status'),
        '#name' => 'bc_billing_single_submit',
        '#submit' => ['::submitSingle'],
        '#attributes' => ['data-bc-billing-single-submit' => '1', 'class' => ['bc-billing-single-submit']],
      ];

    }
    return $form;
  }

  private static function hours(mixed $minutes): string {
    return $minutes === NULL ? '' : number_format((int) $minutes / 60, 2, ',', '');
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Per-button handlers execute the changes.
  }

  private function redirectBack(FormStateInterface $form_state): void {
    $form_state->setRedirect('bc_support_billing.report', [], [
      'query' => \Drupal::request()->query->all(),
    ]);
  }

  /**
   * Status dropdown changed: update only the targeted record.
   */
  public function submitSingle(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->getValue('single_id');
    $visible = (array) $form_state->get('visible_statuses');
    if (!isset($visible[$id])) {
      $this->messenger()->addError($this->t('Vælg en synlig supportsag.'));
      $this->redirectBack($form_state);
      return;
    }
    $status = (string) $form_state->getValue(['tickets', $id, 'status'], '');
    try {
      $changed = BillingStatus::change($id, $status, $visible[$id], $this->currentUser());
      $this->messenger()->addStatus($changed
        ? $this->t('Faktureringsstatus er opdateret for @ref.', ['@ref' => CaseReference::forId($id)])
        : $this->t('Faktureringsstatus er uændret.'));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($e->getMessage());
    }
    $this->redirectBack($form_state);
  }

  /**
   * Apply one action to selected visible tickets with per-case validation.
   */
  public function submitBulk(array &$form, FormStateInterface $form_state): void {
    $action = (string) $form_state->getValue(['bulk', 'action'], '');
    $visible = (array) $form_state->get('visible_statuses');
    if (!isset(BillingStatus::LABELS[$action])) {
      $this->messenger()->addError($this->t('Vælg en gyldig handling.'));
      $this->redirectBack($form_state);
      return;
    }
    // Read the native checkbox inputs. Only IDs in the server-side report
    // snapshot are eligible, regardless of tampered POST values.
    $selected = [];
    $input = $form_state->getUserInput();
    $posted = $input['billing_selected'] ?? [];
    if (!is_array($posted)) {
      $posted = [];
    }
    foreach ($posted as $raw_id => $checked) {
      $id = (int) $raw_id;
      if ((string) $raw_id === (string) $id && $id > 0
        && (string) $checked === '1' && isset($visible[$id])) {
        $selected[$id] = $visible[$id];
      }
    }
    if (!$selected) {
      $this->messenger()->addError($this->t('Vælg mindst én supportsag.'));
      $this->redirectBack($form_state);
      return;
    }
    if (count($selected) > 200) {
      $this->messenger()->addError($this->t('Du kan højst ændre 200 supportsager ad gangen. Filtrér rapporten, og prøv igen.'));
      $this->redirectBack($form_state);
      return;
    }
    $success = 0;
    $unchanged = 0;
    $failed = 0;
    foreach ($selected as $id => $expected) {
      try {
        BillingStatus::change($id, $action, $expected, $this->currentUser())
          ? $success++ : $unchanged++;
      }
      catch (\Throwable $e) {
        $failed++;
        $this->messenger()->addError($this->t('@ref: @message', [
          '@ref' => CaseReference::forId($id), '@message' => $e->getMessage(),
        ]));
      }
    }
    $this->messenger()->addStatus($this->t('Opdateret: @success. Uændret: @unchanged. Fejlede: @failed.', [
      '@success' => $success, '@unchanged' => $unchanged, '@failed' => $failed,
    ]));
    $this->redirectBack($form_state);
  }

}
