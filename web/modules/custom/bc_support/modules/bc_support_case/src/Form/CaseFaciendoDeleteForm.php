<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseFaciendo;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation before deleting one task linked to a support ticket.
 */
final class CaseFaciendoDeleteForm extends ConfirmFormBase {

  private int $caseId = 0;
  private int $taskId = 0;
  private string $taskTitle = '';

  public function getFormId(): string {
    return 'bc_support_case_faciendo_delete';
  }

  public function getQuestion(): string {
    return (string) $this->t('Slet Faciendo-opgaven "@title"?', ['@title' => $this->taskTitle]);
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('bc_support_case.view', ['case_id' => $this->caseId]);
  }

  public function getConfirmText(): string {
    return (string) $this->t('Slet opgaven');
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL, $task_id = NULL): array {
    $this->caseId = (int) $case_id;
    $this->taskId = (int) $task_id;
    if (!CaseWorkspace::case($this->caseId)) {
      throw new NotFoundHttpException();
    }
    $task = CaseFaciendo::deletableTask($this->caseId, $this->taskId, $this->currentUser());
    if (!$task) {
      throw new AccessDeniedHttpException();
    }
    $this->taskTitle = $task['title'];
    $form = parent::buildForm($form, $form_state);
    $form['description'] = [
      '#markup' => $this->t('Opgaven slettes permanent fra Faciendo, og forbindelsen til supportsagen fjernes. Supportsagen bliver ikke slettet.'),
      '#weight' => -5,
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    CaseFaciendo::deleteLinkedTask($this->caseId, $this->taskId, $this->currentUser());
    $this->messenger()->addStatus($this->t('Faciendo-opgaven er slettet.'));
    $form_state->setRedirect('bc_support_case.view', ['case_id' => $this->caseId]);
  }

}
