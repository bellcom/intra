<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bc_support_case\Controller\CaseController;
use Drupal\bc_support_case\SupportText;
use Drupal\bc_support_mail\CustomerPortalUi;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Form for adding and editing BC Support cases.
 */
final class CaseForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bc_support_case_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL): array {
    $can_manage = $this->currentUser()->hasPermission('manage bc support cases');
    $record = NULL;
    $case_id = $case_id !== NULL ? (int) $case_id : NULL;

    if ($case_id !== NULL && !$can_manage) {
      throw new AccessDeniedHttpException();
    }
    if ($case_id !== NULL) {
      $record = \Drupal::database()->select('bc_support_case', 'c')
        ->fields('c')
        ->condition('id', $case_id)
        ->execute()->fetchObject();
      if (!$record) {
        throw new NotFoundHttpException();
      }
    }

    $form_state->set('case_id', $case_id);
    if (!$can_manage && $case_id === NULL) {
      // Customer creation stays within the BC Support customer workspace.
      $shell = CustomerPortalUi::shell((string) $this->t('Opret ny supportsag'), 'create');
      $form['#attributes']['class'][] = 'bc-support';
      $form['#attributes']['class'][] = 'bc-support-customer-portal';
      $form['#attributes']['class'][] = 'bc-support-customer-create';
      $form['#attached']['library'] = array_merge(
        $shell['#attached']['library'], ['bc_support/case_create']
      );
      $form['header'] = $shell['header'];
      $form['navigation'] = $shell['navigation'];
      $form['intro'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['bc-support__subtitle']],
        '#plain_text' => (string) $this->t('Beskriv din henvendelse herunder.'),
      ];
    }
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Emne'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#default_value' => $record->title ?? '',
    ];
    $form['description'] = SupportText::editor(
      (string) $this->t('Beskrivelse'),
      (string) ($record->description ?? ''),
      $record ? (string) ($record->description_format ?? 'plain_text') : SupportText::preferredFormat(),
      7
    );

    // Customers can submit a ticket, but cannot set its internal fields.
    if ($can_manage) {
      $controller = new CaseController();
      $user_options = [0 => $this->t('Ikke tildelt')];
      $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['status' => 1]);
      foreach ($users as $user) {
        $user_options[$user->id()] = $user->getDisplayName();
      }
      $form['status'] = [
        '#type' => 'select',
        '#title' => $this->t('Status'),
        '#options' => $controller->statusLabels(),
        '#default_value' => $record->status ?? 'open',
        '#required' => TRUE,
      ];
      $form['priority'] = [
        '#type' => 'select',
        '#title' => $this->t('Prioritet'),
        '#options' => $controller->priorityLabels(),
        '#default_value' => $record->priority ?? 'normal',
        '#required' => TRUE,
      ];
      $form['assigned_uid'] = [
        '#type' => 'select',
        '#title' => $this->t('Ansvarlig medarbejder'),
        '#options' => $user_options,
        '#default_value' => $record->assigned_uid ?? 0,
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $record ? $this->t('Gem ændringer') : $this->t('Opret supportsag'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Annuller'),
      '#url' => Url::fromRoute(
        $can_manage ? ($record ? 'bc_support_case.view' : 'bc_support_case.list') : 'bc_support_mail.mine',
        $can_manage && $record ? ['case_id' => $case_id] : []
      ),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $can_manage = $this->currentUser()->hasPermission('manage bc support cases');
    $now = \Drupal::time()->getRequestTime();
    try {
      $description = SupportText::submitted($form_state->getValue('description'));
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      return;
    }
    $values = [
      'title' => $form_state->getValue('title'),
      'description' => $description['value'],
      'description_format' => $description['format'],
      'status' => $can_manage ? $form_state->getValue('status') : 'open',
      'priority' => $can_manage ? $form_state->getValue('priority') : 'normal',
      'assigned_uid' => $can_manage ? (int) $form_state->getValue('assigned_uid') : 0,
      'changed' => $now,
    ];
    $id = $can_manage ? $form_state->get('case_id') : NULL;
    $previous_assignee = $id !== NULL
      ? (int) (\Drupal\bc_support_case\CaseWorkspace::case((int) $id)->assigned_uid ?? 0)
      : 0;
    if ($id !== NULL) {
      \Drupal::database()->update('bc_support_case')
        ->fields($values)
        ->condition('id', $id)
        ->execute();
      \Drupal\bc_support_case\CaseActivity::log((int) $id, 'case_edited');
      $this->messenger()->addStatus($this->t('Supportsagen er opdateret.'));
    }
    else {
      $values['created'] = $now;
      $values['created_uid'] = (int) $this->currentUser()->id();
      $id = (int) \Drupal::database()->insert('bc_support_case')
        ->fields($values)
        ->execute();
      // Allocate the same immutable public reference used by incoming mail.
      \Drupal\bc_support_case\CaseReference::forId($id);
      \Drupal\bc_support_case\CaseActivity::log($id, 'case_created');
      $this->messenger()->addStatus($this->t('Supportsagen er oprettet.'));
    }
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case_list', 'bc_support_case:' . $id]);
    $excluded = [];
    if ($can_manage && $values['assigned_uid'] > 0
      && $values['assigned_uid'] !== $previous_assignee) {
      $excluded[] = $values['assigned_uid'];
      \Drupal\bc_support_case\StaffNotifications::assigned((int) $id, $values['assigned_uid']);
    }
    \Drupal\bc_support_case\CaseFollowers::notify((int) $id, $form_state->get('case_id') === NULL ? 'case_created' : 'case_edited', $excluded);
    // A customer should see the newly created ticket instead of landing
    // on an empty "Create case" form with no way to verify the result.
    $route = $can_manage ? 'bc_support_case.view' : 'bc_support_mail.mine_view';
    $form_state->setRedirect($route, ['case_id' => $id]);
  }

}
