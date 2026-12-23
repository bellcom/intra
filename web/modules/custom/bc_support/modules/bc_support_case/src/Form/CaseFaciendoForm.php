<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseFaciendo;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\OpenModalDialogCommand;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Creates a Faciendo task linked to one active BC Support ticket.
 */
final class CaseFaciendoForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_faciendo_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')
      || !$this->currentUser()->hasPermission('use bc todo') || !CaseFaciendo::enabled()) {
      throw new AccessDeniedHttpException();
    }
    $origin = (int) $case_id ?: (int) $form_state->get('faciendo_origin');
    $case = CaseWorkspace::case($origin);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $form_state->set('faciendo_origin', $origin);
    // Keep one stable nonce across AJAX rebuilds and repeated submissions.
    // The unique database key prevents a second task for the same form.
    $requestId = $form_state->get('faciendo_request_id');
    if (!is_string($requestId) || !preg_match('/^[a-f0-9]{64}$/D', $requestId)) {
      $requestId = bin2hex(random_bytes(32));
      $form_state->set('faciendo_request_id', $requestId);
    }
    $active = CaseFaciendo::tickets($origin);
    $chosenTicket = (int) ($form_state->getValue('support_case', $origin) ?: $origin);
    if (!isset($active[$chosenTicket])) {
      $chosenTicket = $origin;
    }
    $chosenCase = CaseWorkspace::case($chosenTicket);
    // When the ticket changes, default to the new ticket's assignee, title
    // and assigned shared list. Preserve edits when only the assignee changes.
    $triggerName = (string) ($form_state->getTriggeringElement()['#name'] ?? '');
    $ticketChanged = $triggerName === 'support_case';
    $assigneeChanged = $triggerName === 'assigned_uid';
    if ($ticketChanged) {
      $form_state->setValue('assigned_uid', (int) $chosenCase->assigned_uid);
      $form_state->setValue('title', (string) $chosenCase->title);
      $form_state->setValue('list_id', 0);
    }
    elseif ($assigneeChanged) {
      $form_state->setValue('list_id', 0);
    }
    $assignees = CaseFaciendo::assignees((int) $chosenCase->assigned_uid);
    unset($assignees[0]);

    $chosenAssignee = $ticketChanged
      ? (int) $chosenCase->assigned_uid
      : (int) ($form_state->getValue('assigned_uid', (int) $chosenCase->assigned_uid) ?: 0);
    $actor = (int) $this->currentUser()->id();
    $lists = CaseFaciendo::listOptions($chosenAssignee, $actor);
    $preferred = 0;
    $db = \Drupal::database();
    if ($chosenAssignee > 0) {
      $assigned = $db->select('bc_todo_list_assignment', 'a')
        ->fields('a', ['list_id'])->condition('uid', $chosenAssignee)
        ->execute()->fetchField();
      if ($assigned && isset($lists[(int) $assigned])) {
        $preferred = (int) $assigned;
      }
    }
    $chosenList = ($ticketChanged || $assigneeChanged)
      ? $preferred
      : (int) ($form_state->getValue('list_id', $preferred) ?: 0);
    if (!isset($lists[$chosenList])) {
      $chosenList = $preferred ?: (int) array_key_first($lists);
    }
    // Drupal's AJAX rebuild reads raw submitted input before #default_value.
    // Replace dependent raw values too, otherwise the previous ticket's
    // assignee/list/title may remain visually selected after a change.
    if ($ticketChanged || $assigneeChanged) {
      $input = $form_state->getUserInput();
      $input['list_id'] = (string) $chosenList;
      $form_state->setValue('list_id', $chosenList);
      if ($ticketChanged) {
        $input['assigned_uid'] = (string) $chosenAssignee;
        $input['title'] = (string) $chosenCase->title;
        $form_state->setValue('title', (string) $chosenCase->title);
      }
      $form_state->setUserInput($input);
    }

    $form['#prefix'] = '<div id="bc-support-faciendo-form-wrapper" class="bc-support bc-support-faciendo-modal">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'bc_support/faciendo_bridge';
    $form['#attributes']['class'][] = 'bc-support-faciendo-form';
    // AJAX re-renders the dialog rather than the surrounding page: keep
    // both field-validation and save errors visible within the popup.
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -100];
    if ($feedback = $form_state->get('faciendo_feedback')) {
      $form['feedback'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-faciendo-feedback'], 'role' => 'alert'],
        'message' => ['#markup' => \Drupal\Component\Utility\Html::escape((string) $feedback)],
        '#weight' => -99,
      ];
    }
    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('Opret en Faciendo-opgave og knyt den til supportsagen. Standardlisten er den ansvarliges brugertilknyttede fælles liste.'),
    ];
    $form['support_case'] = [
      '#type' => 'select',
      '#title' => $this->t('Supportsag'),
      '#options' => $active,
      '#default_value' => $chosenTicket,
      '#required' => TRUE,
      '#ajax' => [
        'callback' => '::refreshFields',
        'wrapper' => 'bc-support-faciendo-form-wrapper',
      ],
      '#limit_validation_errors' => [],
    ];
    $form['title'] = [
      '#type' => 'textfield', '#title' => $this->t('Opgavens titel'),
      '#required' => TRUE, '#maxlength' => 250,
      '#default_value' => $ticketChanged ? (string) $chosenCase->title
        : (string) $form_state->getValue('title', (string) $chosenCase->title),
    ];
    $form['assignment'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-support-faciendo-fields']]];
    $form['assignment']['assigned_uid'] = [
      '#type' => 'select', '#title' => $this->t('Ansvarlig Drupal-bruger'),
      '#options' => $assignees, '#empty_option' => '- Vælg ansvarlig -',
      '#default_value' => $chosenAssignee, '#required' => TRUE,
      '#ajax' => [
        'callback' => '::refreshFields',
        'wrapper' => 'bc-support-faciendo-form-wrapper',
      ],
      '#limit_validation_errors' => [],
    ];
    $form['assignment']['list_id'] = [
      '#type' => 'select', '#title' => $this->t('Faciendo-liste'),
      '#options' => $lists, '#empty_option' => '- Vælg liste -',
      '#default_value' => $chosenList, '#required' => TRUE,
      '#description' => $this->t('Fælles lister kan kun vælges, når de er tildelt den ansvarlige Drupal-bruger.'),
    ];
    if (!$lists) {
      $form['assignment']['warning'] = [
        '#type' => 'item',
        '#markup' => $this->t('Ingen tilladte Faciendo-lister for denne bruger. Tildel brugeren en fælles liste i Faciendo.'),
      ];
    }
    $form['details'] = ['#type' => 'container', '#attributes' => ['class' => ['bc-support-faciendo-fields']]];
    $form['details']['priority'] = [
      '#type' => 'select', '#title' => $this->t('Prioritet'),
      '#options' => [0 => 'Normal', 1 => '+1 Høj', 2 => '+2 Kritisk', -1 => '-1 Lav'],
      '#default_value' => $form_state->getValue('priority', 0),
    ];
    $form['details']['tags'] = [
      '#type' => 'textfield', '#title' => $this->t('Tags (kommasepareret)'),
      '#maxlength' => 600, '#default_value' => $form_state->getValue('tags', 'Support'),
    ];
    $form['details']['duration'] = [
      '#type' => 'textfield', '#title' => $this->t('Tid (t.mm)'),
      '#maxlength' => 4, '#size' => 8, '#placeholder' => '0.45',
      '#default_value' => $form_state->getValue('duration', ''),
      '#description' => $this->t('Højst 6.00 timer.'),
    ];
    $form['details']['duedate'] = [
      '#type' => 'date', '#title' => $this->t('Deadline'),
      '#required' => FALSE,
      '#default_value' => $form_state->getValue('duedate') ?: '',
      '#attributes' => ['autocomplete' => 'off'],
    ];
    $form['note'] = [
      '#type' => 'textarea', '#title' => $this->t('Bemærkning'),
      '#rows' => 3, '#default_value' => $form_state->getValue('note', ''),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit', '#value' => $this->t('Opret Faciendo-opgave'),
      '#button_type' => 'primary',
    ];
    // Always use the AJAX callback, including after Drupal rebuilds the
    // form and the original modal wrapper query parameter is no longer present.
    // Otherwise saving succeeds but the dialog remains open.
    $form['actions']['submit']['#ajax'] = [
      'callback' => '::ajaxSubmit',
      'disable-refocus' => TRUE,
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link', '#title' => $this->t('Annuller'),
      '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $origin]),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  public function refreshFields(array &$form, FormStateInterface $form_state): array {
    $form_state->set('faciendo_modal', TRUE);
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $origin = (int) $form_state->get('faciendo_origin');
    $ticket = (int) $form_state->getValue('support_case');
    $uid = (int) $form_state->getValue('assigned_uid');
    $list = (int) $form_state->getValue('list_id');
    $tickets = CaseFaciendo::tickets($origin);
    if (!isset($tickets[$ticket])) {
      $form_state->setErrorByName('support_case', $this->t('Vælg en aktiv supportsag.'));
    }
    $assignees = CaseFaciendo::assignees((int) (CaseWorkspace::case($ticket)?->assigned_uid ?? 0));
    $user = $uid > 0 ? \Drupal::entityTypeManager()->getStorage('user')->load($uid) : NULL;
    if ($uid < 1 || !isset($assignees[$uid]) || !$user || !$user->isActive() ||
        !$user->hasPermission('use bc todo')) {
      $form_state->setErrorByName('assigned_uid', $this->t('Den ansvarlige skal være en aktiv medarbejder med adgang til Faciendo.'));
    }
    $options = CaseFaciendo::listOptions($uid, (int) $this->currentUser()->id());
    if (!isset($options[$list])) {
      $form_state->setErrorByName('list_id', $this->t('Vælg en Faciendo-liste, som den ansvarlige har adgang til.'));
    }
    $value = trim((string) $form_state->getValue('duration'));
    if ($value !== '' && !preg_match('/^([0-6])(?:[.,]([0-5][0-9]))?$/', $value, $matches)) {
      $form_state->setErrorByName('duration', $this->t('Brug timer.minutter, fx 0.15 eller 1.30. Maks. 6.00.'));
    }
    elseif ($value !== '' && (int) $matches[1] * 60 + (int) ($matches[2] ?? 0) > 360) {
      $form_state->setErrorByName('duration', $this->t('Maksimalt 6.00 timer.'));
    }
    $date = (string) $form_state->getValue('duedate');
    if ($date !== '') {
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
      if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        $form_state->setErrorByName('duedate', $this->t('Ugyldig deadline.'));
      }
    }
    if (mb_strlen((string) $form_state->getValue('note')) > 20000) {
      $form_state->setErrorByName('note', $this->t('Bemærkningen er for lang.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $duration = trim((string) $form_state->getValue('duration'));
    preg_match('/^([0-6])(?:[.,]([0-5][0-9]))?$/', $duration, $time);
    $minutes = $duration === '' ? 0 : (int) $time[1] * 60 + (int) ($time[2] ?? 0);
    $tags = array_unique(array_filter(array_map('trim',
      explode(',', (string) $form_state->getValue('tags')))));
    $fields = [
      'title' => trim((string) $form_state->getValue('title')),
      'note' => (string) $form_state->getValue('note'),
      'tags' => implode(',', $tags),
      'prio' => (int) $form_state->getValue('priority'),
      'duedate' => trim((string) $form_state->getValue('duedate')) ?: NULL,
      'duration_minutes' => $minutes,
    ];
    try {
      $taskId = CaseFaciendo::create(
        (int) $form_state->getValue('support_case'),
        (int) $form_state->getValue('assigned_uid'),
        (int) $form_state->getValue('list_id'),
        (int) $this->currentUser()->id(),
        $fields,
        (string) $form_state->get('faciendo_request_id'),
      );
      $form_state->set('faciendo_saved', TRUE);
      $form_state->set('faciendo_task_id', $taskId);
      $this->messenger()->addStatus($this->t('Faciendo-opgaven er oprettet og knyttet til supportsagen.'));
      // A regular non-AJAX POST must still redirect normally.
      // AJAX requests are completed exclusively by ajaxSubmit().
      if (!\Drupal::request()->isXmlHttpRequest()) {
        $form_state->setRedirect('bc_support_case.view', [
          'case_id' => (int) $form_state->getValue('support_case'),
        ]);
      }
    }
    catch (\Throwable $e) {
      // The exception message may contain database SQL, user notes or titles.
      // Never log meeting/ticket contents or credentials.
      \Drupal::logger('bc_support_case')->error('Faciendo creation failed for support case @case, user @uid, list @list: @type (code @code).', [
        '@case' => (int) $form_state->getValue('support_case'),
        '@uid' => (int) $form_state->getValue('assigned_uid'),
        '@list' => (int) $form_state->getValue('list_id'),
        '@type' => get_class($e),
        '@code' => (string) $e->getCode(),
      ]);
      $form_state->set('faciendo_saved', FALSE);
      $feedback = $e instanceof \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
        ? 'Den ansvarlige bruger eller den valgte liste giver ikke adgang til at oprette opgaven.'
        : 'Kunne ikke gemme opgaven. Se Drupal-loggen for den registrerede fejltype.';
      $form_state->set('faciendo_feedback', $feedback);
      $this->messenger()->addError($feedback);
      $form_state->setRebuild(TRUE);
    }
  }

  public function ajaxSubmit(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    if ($form_state->hasAnyErrors() || !$form_state->get('faciendo_saved')) {
      $response->addCommand(new OpenModalDialogCommand(
        $this->t('Opret Faciendo-opgave'),
        $form,
        ['width' => 860, 'dialogClass' => 'bc-support-faciendo-dialog'],
      ));
      return $response;
    }
    $response->addCommand(new CloseModalDialogCommand());
    $response->addCommand(new RedirectCommand(
      Url::fromRoute('bc_support_case.view', [
        'case_id' => (int) $form_state->getValue('support_case'),
      ])->toString()
    ));
    return $response;
  }

}
