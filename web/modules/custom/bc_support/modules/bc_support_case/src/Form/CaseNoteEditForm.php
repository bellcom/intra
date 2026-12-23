<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseActivity;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\bc_support_case\SupportText;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Ajax\OpenModalDialogCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Edits internal notes without changing sent mail or original timestamps.
 */
final class CaseNoteEditForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_note_edit_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL, $note_id = NULL): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $case_id = (int) $case_id;
    $note_id = (int) $note_id;
    if (!CaseWorkspace::case($case_id)) {
      throw new NotFoundHttpException();
    }
    $note = \Drupal::database()->select('bc_support_case_message', 'm')
      ->fields('m', ['id', 'title', 'body', 'body_format'])
      ->condition('id', $note_id)
      ->condition('case_id', $case_id)
      ->condition('kind', 'note')
      ->execute()->fetchObject();
    if (!$note) {
      throw new NotFoundHttpException();
    }
    $form_state->set('case_id', $case_id);
    $form_state->set('note_id', $note_id);
    $modal = (bool) $form_state->get('bc_support_modal')
      || (string) \Drupal::request()->query->get('_wrapper_format', '') === 'drupal_modal';
    $form_state->set('bc_support_modal', $modal);
    $form['#prefix'] = '<div id="bc-support-note-modal-wrapper" class="bc-support bc-support-note-modal">';
    $form['#suffix'] = '</div>';
    $form['#attributes']['class'][] = 'bc-support-note-edit-form';
    $form['#attached']['library'][] = 'bc_support/note_modal';
    $form['#attached']['library'][] = 'bc_support/note_mentions';
    $form['#attributes']['class'][] = 'bc-support-note-mentions';
    $form['help'] = [
      '#type' => 'item',
      '#markup' => $this->t('Ændringer i interne noter logges og sendes ikke som e-mail.'),
    ];
    $form['note_title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Notetitel'),
      '#required' => TRUE,
      '#maxlength' => 160,
      '#default_value' => (string) $note->title ?: (string) $this->t('Intern note'),
    ];
    $form['body'] = SupportText::editor(
      (string) $this->t('Intern note'),
      (string) $note->body,
      (string) $note->body_format,
      10
    );
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Gem ændringer'),
      '#button_type' => 'primary',
    ];
    if ($modal) {
      $form['actions']['submit']['#ajax'] = [
        'callback' => '::ajaxSubmit',
        'disable-refocus' => TRUE,
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Annuller'),
      '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $case_id], [
        'fragment' => 'bc-support-notes',
      ]),
      '#attributes' => ['class' => ['bc-support-note-modal-cancel', 'button']],
    ];
    return $form;
  }

  /**
   * Validate before any database update, including AJAX submissions.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if (trim((string) $form_state->getValue('note_title')) === '') {
      $form_state->setErrorByName('note_title', $this->t('Notetitel er påkrævet.'));
    }
    try {
      $form_state->set('bc_support_validated_body', SupportText::submitted($form_state->getValue('body')));
    }
    catch (\InvalidArgumentException $e) {
      $form_state->setErrorByName('body', $e->getMessage());
    }
  }

  /**
   * Close the modal after a successful save, or redisplay validation errors.
   */
  public function ajaxSubmit(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    if ($form_state->hasAnyErrors() || !$form_state->get('bc_support_note_saved')) {
      $response->addCommand(new OpenModalDialogCommand(
        $this->t('Rediger intern note'),
        $form,
        ['width' => 860, 'dialogClass' => 'bc-support-note-dialog']
      ));
      return $response;
    }
    $response->addCommand(new CloseModalDialogCommand());
    $response->addCommand(new InvokeCommand('body', 'trigger', ['bcSupportNoteSaved']));
    return $response;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $case_id = (int) $form_state->get('case_id');
    $note_id = (int) $form_state->get('note_id');
    $title = trim((string) $form_state->getValue('note_title'));
    $submitted_body = $form_state->get('bc_support_validated_body');
    if (!is_array($submitted_body)) {
      return;
    }
    $body = $submitted_body['value'];
    $format = $submitted_body['format'];
    if ($title === '' || $body === '') {
      $this->messenger()->addError($this->t('Notetitel og indhold er påkrævet.'));
      return;
    }
    $db = \Drupal::database();
    $existing = $db->select('bc_support_case_message', 'm')
      ->fields('m', ['title', 'body', 'body_format'])
      ->condition('id', $note_id)
      ->condition('case_id', $case_id)
      ->condition('kind', 'note')
      ->execute()->fetchObject();
    if (!$existing || !CaseWorkspace::case($case_id)) {
      throw new NotFoundHttpException();
    }
    if ($existing->title !== $title || $existing->body !== $body || $existing->body_format !== $format) {
      $old_mentions = \Drupal\bc_support_case\StaffNotifications::mentions((string) $existing->body);
      $updated = $db->update('bc_support_case_message')
        ->fields(['title' => $title, 'body' => $body, 'body_format' => $format])
        ->condition('id', $note_id)
        ->condition('case_id', $case_id)
        ->condition('kind', 'note')
        ->execute();
      if ($updated) {
        $db->update('bc_support_case')
          ->fields(['changed' => \Drupal::time()->getRequestTime()])
          ->condition('id', $case_id)->execute();
        CaseActivity::log($case_id, 'note_edited', [
          'note_id' => $note_id,
          'previous_title' => (string) $existing->title,
          'old_body_hash' => hash('sha256', (string) $existing->body),
          'new_body_hash' => hash('sha256', $body),
        ]);
        CaseActivity::invalidate($case_id);
        $mentioned_uids = \Drupal\bc_support_case\StaffNotifications::mentions($body);
        \Drupal\bc_support_case\StaffNotifications::mentionsSaved($case_id, $note_id, $body, $old_mentions);
        \Drupal\bc_support_case\CaseFollowers::notify($case_id, 'note_edited', $mentioned_uids);
      }
    }
    $this->messenger()->addStatus($this->t('Den interne note er opdateret.'));
    $form_state->set('bc_support_note_saved', TRUE);
    if (!$form_state->get('bc_support_modal')) {
      $form_state->setRedirectUrl(Url::fromRoute('bc_support_case.view', [
        'case_id' => $case_id,
      ], ['fragment' => 'bc-support-notes']));
    }
  }

}
