<?php

declare(strict_types=1);

namespace Drupal\bc_support_billing\Form;

use Drupal\bc_support_case\CaseActivity;
use Drupal\bc_support_case\CaseReference;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\OpenModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Billing details are separate from closing a support case.
 */
final class BillingForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_billing_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $id = (int) $case_id;
    $case = CaseWorkspace::case($id);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $record = \Drupal::database()->select('bc_support_billing', 'b')
      ->fields('b')->condition('case_id', $id)->execute()->fetchObject();
    $form_state->set('case_id', $id);
    $closed = $record && $record->status === 'invoiced';
    $can_close = $this->currentUser()->hasPermission('close bc support billing');
    $read_only = $closed && !$can_close;

    $form['#attributes']['class'][] = 'bc-support-billing-form';
    $form['#prefix'] = '<div id="bc-support-billing-wrapper" class="bc-support bc-support-billing-modal">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'bc_support/dashboard';
    $form['#attached']['library'][] = 'bc_support/faciendo_bridge';
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -100];
    $form['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-standard-header']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h1',
        '#plain_text' => (string) $this->t('Fakturering · @ref', ['@ref' => CaseReference::forId($id)])],
      'subject' => ['#type' => 'html_tag', '#tag' => 'p', '#plain_text' => (string) $case->title],
    ];
    $form['estimate'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Estimeret tid (timer)'),
      '#description' => $this->t('Valgfrit. Brug eksempelvis 2,5 eller 2.5.'),
      '#size' => 12, '#maxlength' => 12,
      '#default_value' => $record && $record->estimate_minutes !== NULL
        ? self::displayHours((int) $record->estimate_minutes) : '',
      '#disabled' => $read_only,
    ];
    $form['billable'] = [
      '#type' => 'radios',
      '#title' => $this->t('Skal opgaven faktureres?'),
      '#options' => [
        '0' => $this->t('Ikke afklaret'),
        '1' => $this->t('Ja'),
        '2' => $this->t('Nej'),
      ],
      '#default_value' => (string) ($record->billable ?? 0),
      '#disabled' => $read_only,
    ];
    $form['billing_hours'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Timer til fakturering'),
      '#description' => $this->t('Angiv faktiske fakturerbare timer, når fakturering er valgt.'),
      '#size' => 12, '#maxlength' => 12,
      '#default_value' => $record && $record->billing_minutes !== NULL
        ? self::displayHours((int) $record->billing_minutes) : '',
      '#disabled' => $read_only,
      '#states' => [
        'visible' => [':input[name="billable"]' => ['value' => '1']],
      ],
    ];
    $form['billing_status'] = [
      '#type' => 'select',
      '#title' => $this->t('Faktureringsstatus'),
      '#options' => $can_close
        ? [
          'open' => $this->t('Ikke klar'),
          'ready' => $this->t('Klar til fakturering'),
          'invoiced' => $this->t('Faktureret'),
        ]
        : [
          'open' => $this->t('Ikke klar'),
          'ready' => $this->t('Klar til fakturering'),
        ],
      '#default_value' => (string) ($record->status ?? 'open'),
      '#disabled' => $read_only,
      '#description' => $can_close
        ? $this->t('Fakturering kan afsluttes og genåbnes her. Faktureringsdato sættes ved afslutning.')
        : $this->t('Du kan gøre sagen klar. Kun faktureringsansvarlige kan afslutte eller genåbne.'),
    ];
    if ($closed && $record->invoiced_at) {
      $form['invoiced_at'] = ['#type' => 'item',
        '#title' => $this->t('Faktureret den'),
        '#markup' => \Drupal::service('date.formatter')->format((int) $record->invoiced_at, 'custom', 'd-m-Y H:i'),
      ];
    }
    if ($read_only) {
      $form['notice'] = ['#type' => 'item',
        '#markup' => $this->t('Faktureringen er afsluttet og kan kun genåbnes af en faktureringsansvarlig.')];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit', '#value' => $this->t('Gem fakturering'),
      '#button_type' => 'primary', '#disabled' => $read_only,
      '#ajax' => ['callback' => '::ajaxSubmit', 'disable-refocus' => TRUE],
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link', '#title' => $this->t('Tilbage til supportsagen'),
      '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $id]),
      '#attributes' => ['class' => ['button', 'dialog-cancel']],
    ];
    return $form;
  }

  private static function displayHours(int $minutes): string {
    return str_replace('.', ',', number_format($minutes / 60, 2, '.', ''));
  }

  private static function parseHours(mixed $value): ?int {
    $value = trim((string) $value);
    if ($value === '') {
      return NULL;
    }
    $value = str_replace(',', '.', $value);
    if (!preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$/D', $value)) {
      throw new \InvalidArgumentException('Angiv et positivt timetal med højst to decimaler.');
    }
    return (int) round((float) $value * 60);
  }

  public function validateForm(array &$form, FormStateInterface $state): void {
    $billable = (string) $state->getValue('billable');
    foreach (['estimate', 'billing_hours'] as $name) {
      if ($name === 'billing_hours' && $billable !== '1') {
        // Hidden browser fields can retain stale values when switching to
        // non-billable. Ignore and clear the value on persistence.
        $state->set($name . '_minutes', NULL);
        continue;
      }
      try {
        $state->set($name . '_minutes', self::parseHours($state->getValue($name)));
      }
      catch (\InvalidArgumentException $e) {
        $state->setErrorByName($name, $e->getMessage());
      }
    }
    if (!in_array($billable, ['0', '1', '2'], TRUE)) {
      $state->setErrorByName('billable', $this->t('Vælg en gyldig faktureringstype.'));
    }
    $id = (int) $state->get('case_id');
    $current = \Drupal::database()->select('bc_support_billing', 'b')
      ->fields('b')->condition('case_id', $id)->execute()->fetchObject();
    if ($current && $current->status === 'invoiced'
      && !$this->currentUser()->hasPermission('close bc support billing')) {
      $state->setErrorByName('billing_status', $this->t('Afsluttet fakturering er låst.'));
    }
    $can_close = $this->currentUser()->hasPermission('close bc support billing');
    $status = (string) $state->getValue('billing_status', 'open');
    if (!$can_close && $status === 'invoiced') {
      $state->setErrorByName('billing_status', $this->t('Du kan ikke afslutte fakturering.'));
    }
    if (!in_array($status, ['open', 'ready', 'invoiced'], TRUE)) {
      $state->setErrorByName('billing_status', $this->t('Ugyldig faktureringsstatus.'));
    }
    if ($billable === '1' && $status !== 'open'
      && (!$state->get('billing_hours_minutes') || $state->get('billing_hours_minutes') < 1)) {
      $state->setErrorByName('billing_hours', $this->t('Angiv antal timer, før sagen kan faktureres.'));
    }
    if ($billable !== '1' && $status !== 'open') {
      $state->setErrorByName('billing_status', $this->t('Kun fakturerbare sager kan markeres klar eller faktureret.'));
    }
    $state->set('validated_status', $status);
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    $id = (int) $state->get('case_id');
    $lock = \Drupal::lock();
    $name = 'bc_support_billing.' . $id;
    if (!$lock->acquire($name, 30)) {
      $this->messenger()->addError($this->t('Fakturering for denne sag bliver allerede ændret.'));
      $state->setRebuild(TRUE);
      return;
    }
    try {
      $db = \Drupal::database();
      $current = $db->select('bc_support_billing', 'b')
        ->fields('b')->condition('case_id', $id)->execute()->fetchObject();
      $can_close = $this->currentUser()->hasPermission('close bc support billing');
      if ($current && $current->status === 'invoiced' && !$can_close) {
        $this->messenger()->addError($this->t('Faktureringen er allerede afsluttet.'));
        return;
      }
      $status = (string) $state->get('validated_status');
      if (!$can_close && $status === 'invoiced') {
        $this->messenger()->addError($this->t('Du kan ikke afslutte fakturering.'));
        return;
      }
      $billable = (int) $state->getValue('billable');
      $minutes = $billable === 1 ? $state->get('billing_hours_minutes') : NULL;
      if ($status !== 'open' && ($billable !== 1 || !$minutes)) {
        $this->messenger()->addError($this->t('Fakturerede sager kræver fakturerbare timer.'));
        return;
      }
      $now = \Drupal::time()->getRequestTime();
      $fields = [
        'estimate_minutes' => $state->get('estimate_minutes'),
        'billable' => $billable,
        'billing_minutes' => $minutes,
        'status' => $status,
        'invoiced_at' => $status === 'invoiced'
          ? (($current && $current->status === 'invoiced') ? $current->invoiced_at : $now)
          : NULL,
        'changed' => $now,
        'changed_uid' => (int) $this->currentUser()->id(),
      ];
      // Use explicit insert/update rather than a merge: this avoids an
      // unnecessary UPDATE when a new billing record is first created.
      $transaction = $db->startTransaction();
      try {
        if ($current) {
          $db->update('bc_support_billing')
            ->fields($fields)->condition('case_id', $id)->execute();
        }
        else {
          $db->insert('bc_support_billing')
            ->fields(['case_id' => $id] + $fields)->execute();
        }
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        \Drupal::logger('bc_support_billing')->error(
          'Save failed for case @id: @type (code @code, @detail).',
          [
            '@id' => $id,
            '@type' => get_class($e),
            '@code' => (string) $e->getCode(),
            // Avoid logging SQL values, ticket content or credentials.
            '@detail' => $e instanceof \Drupal\Core\Database\DatabaseExceptionWrapper
              ? 'database operation failed' : 'application exception',
          ]
        );
        $this->messenger()->addError($this->t('Fakturering kunne ikke gemmes. Se den seneste fejl i Drupal-loggen.'));
        $state->setRebuild(TRUE);
        return;
      }
      // The business record has committed. An audit failure must never
      // misreport an already persisted invoice as an unsuccessful save.
      try {
        CaseActivity::log($id, 'billing_updated', [
          'status' => $status, 'billable' => $billable,
          'estimate_minutes' => $fields['estimate_minutes'],
          'billing_minutes' => $minutes,
        ]);
        CaseActivity::invalidate($id);
      }
      catch (\Throwable $e) {
        \Drupal::logger('bc_support_billing')->warning(
          'Billing saved for case @id but case activity update failed (@type).',
          ['@id' => $id, '@type' => get_class($e)]
        );
      }
      $state->set('billing_saved', TRUE);
      $this->messenger()->addStatus($this->t('Faktureringsoplysningerne er gemt.'));
      if (!\Drupal::request()->isXmlHttpRequest()) {
        $state->setRedirect('bc_support_case.view', ['case_id' => $id]);
      }
    }
    finally {
      $lock->release($name);
    }
  }

  /**
   * Keep invalid forms inside the dialog and close after a confirmed save.
   */
  public function ajaxSubmit(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    if ($form_state->hasAnyErrors() || !$form_state->get('billing_saved')) {
      $response->addCommand(new OpenModalDialogCommand(
        $this->t('Fakturering'),
        $form,
        ['width' => 760, 'dialogClass' => 'bc-support-billing-dialog'],
      ));
      return $response;
    }
    $response->addCommand(new CloseModalDialogCommand());
    $response->addCommand(new RedirectCommand(
      Url::fromRoute('bc_support_case.view', [
        'case_id' => (int) $form_state->get('case_id'),
      ])->toString()
    ));
    return $response;
  }

}
