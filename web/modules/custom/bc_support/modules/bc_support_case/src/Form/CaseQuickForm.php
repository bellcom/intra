<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseActivity;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Inline ticket metadata changes with AJAX and a normal submit fallback.
 */
final class CaseQuickForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_quick_form';
  }

  public function buildForm(array $form, FormStateInterface $state, $case_id = NULL): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    $case = CaseWorkspace::case((int) $case_id);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $state->set('case_id', (int) $case_id);
    $form['#prefix'] = '<div id="bc-support-quick-wrapper">';
    $form['#suffix'] = '</div>';
    $form['#attributes']['class'][] = 'bc-support-quick-form';

    $selects = [
      'support_group' => ['Gruppe', CaseWorkspace::groups(), $case->support_group ?? ''],
      'assigned_uid' => ['Ansvarlig', CaseWorkspace::assignees(), (int) $case->assigned_uid],
      'case_type' => ['Type', CaseWorkspace::types(), $case->case_type ?? 'issue'],
      'status' => ['Status', CaseWorkspace::statuses(), $case->status],
      'priority' => ['Prioritet', CaseWorkspace::priorities(), $case->priority],
    ];
    foreach ($selects as $name => [$label, $options, $current]) {
      // Preserve legacy values when the option is removed or unconfigured.
      if (!array_key_exists($current, $options)) {
        $options[$current] = $current === '' ? $this->t('Ingen gruppe') : (string) $current;
      }
      $form[$name] = [
        '#type' => 'select',
        '#title' => $this->t($label),
        '#options' => $options,
        '#default_value' => $current,
        '#attributes' => ['class' => ['bc-support-autosave']],
      ];
    }
    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['bc-support-quick-actions']],
    ];
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Opdater'),
      '#button_type' => 'primary',
      '#ajax' => [
        'callback' => '::ajaxRefresh',
        'wrapper' => 'bc-support-quick-wrapper',
      ],
    ];
    // The action is only relevant while another person (or nobody) owns
    // the ticket. AJAX rebuilds the form after assignment and removes it.
    if ((int) $case->assigned_uid !== (int) $this->currentUser()->id()) {
      $form['actions']['take'] = [
        '#type' => 'submit',
        '#value' => $this->t('Tildel til mig'),
        '#ajax' => [
          'callback' => '::ajaxRefresh',
          'wrapper' => 'bc-support-quick-wrapper',
        ],
      ];
    }
    $form['feedback'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-quick-feedback']],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => (string) ($state->get('feedback') ?? ''),
      ],
    ];
    $form['#attached']['library'][] = 'bc_support/case_workspace';
    return $form;
  }

  public function ajaxRefresh(array &$form, FormStateInterface $state): array {
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    $id = (int) $state->get('case_id');
    $case = CaseWorkspace::case($id);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $fields = ['support_group', 'assigned_uid', 'case_type', 'status', 'priority'];
    $values = [];
    $changes = [];
    foreach ($fields as $key) {
      $value = $state->getValue($key);
      if ($key === 'assigned_uid') {
        $value = (int) $value;
      }
      $allowed = match ($key) {
        'support_group' => CaseWorkspace::groups(),
        'assigned_uid' => CaseWorkspace::assignees(),
        'case_type' => CaseWorkspace::types(),
        'status' => CaseWorkspace::statuses(),
        'priority' => CaseWorkspace::priorities(),
      };
      // Preserve an existing legacy value when unchanged; never accept an
      // arbitrary new status, group, assignee or priority from forged POSTs.
      if (!array_key_exists($value, $allowed)
        && (string) $value !== (string) ($case->$key ?? '')) {
        $state->set('feedback', (string) $this->t('Ugyldig værdi. Ingen ændringer gemt.'));
        $state->setRebuild(TRUE);
        return;
      }
      if ((string) $value !== (string) ($case->$key ?? '')) {
        $changes[$key] = ['from' => $case->$key ?? '', 'to' => $value];
        $values[$key] = $value;
      }
    }
    $trigger = $state->getTriggeringElement();
    if ((string) ($trigger['#value'] ?? '') === (string) $this->t('Tildel til mig')) {
      $uid = (int) $this->currentUser()->id();
      if (!isset(CaseWorkspace::assignees()[$uid])) {
        $state->set('feedback', (string) $this->t('Din bruger har ikke medarbejderadgang.'));
        $state->setRebuild(TRUE);
        return;
      }
      if ((int) $case->assigned_uid !== $uid) {
        $changes['assigned_uid'] = ['from' => $case->assigned_uid, 'to' => $uid];
        $values['assigned_uid'] = $uid;
      }
    }
    if ($values) {
      $values['changed'] = \Drupal::time()->getRequestTime();
      \Drupal::database()->update('bc_support_case')->fields($values)
        ->condition('id', $id)->execute();
      CaseActivity::log($id, 'fields_updated', $changes);
      CaseActivity::invalidate($id);
      $excluded = [];
      if (isset($values['assigned_uid']) && (int) $values['assigned_uid'] > 0
        && (int) $case->assigned_uid !== (int) $values['assigned_uid']) {
        $excluded[] = (int) $values['assigned_uid'];
        \Drupal\bc_support_case\StaffNotifications::assigned($id, (int) $values['assigned_uid']);
      }
      \Drupal\bc_support_case\CaseFollowers::notify($id, 'fields_updated', $excluded);
      $state->set('feedback', (string) $this->t('Sagen er opdateret.'));
    }
    else {
      $state->set('feedback', (string) $this->t('Ingen ændringer.'));
    }
    $state->setRebuild(TRUE);
  }

}
