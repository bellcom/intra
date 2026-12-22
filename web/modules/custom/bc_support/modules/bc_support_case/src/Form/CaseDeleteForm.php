<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseDeletion;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Two-step confirmation for irrevocable support case deletion.
 */
final class CaseDeleteForm extends ConfirmFormBase {

  private int $caseId = 0;
  private string $caseTitle = '';

  public function getFormId(): string {
    return 'bc_support_case_delete_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL): array {
    if (!$this->currentUser()->hasPermission('delete bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $this->caseId = (int) $case_id;
    $case = CaseWorkspace::case($this->caseId);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $this->caseTitle = (string) $case->title;
    $form = parent::buildForm($form, $form_state);
    $counts = CaseDeletion::counts($this->caseId);
    $form['summary'] = [
      '#type' => 'item',
      '#markup' => $this->t('Sagen, alle beskeder, interne noter, auditlog, indgående mail og private vedhæftninger/billeder i BC Support slettes permanent. Dette kan ikke fortrydes. Offentlige Drupal-filer, som kan være delt med andet indhold, slettes ikke.'),
      '#weight' => -10,
    ];
    $form['counts'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Indgående mails: @n', ['@n' => $counts['bc_support_mail_message']]),
        $this->t('Svar og interne noter: @n', ['@n' => $counts['bc_support_case_message']]),
        $this->t('Private filer: @n', ['@n' => $counts['bc_support_case_reply_file'] + $counts['bc_support_mail_file']]),
        $this->t('Private billeder: @n', ['@n' => $counts['bc_support_mail_image']]),
        $this->t('Auditlogposter: @n', ['@n' => $counts['bc_support_case_activity']]),
      ],
      '#weight' => -9,
    ];
    return $form;
  }

  public function getQuestion(): string {
    return (string) $this->t('Slet supportsag #@id: @title?', [
      '@id' => $this->caseId,
      '@title' => $this->caseTitle,
    ]);
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('bc_support_case.view', ['case_id' => $this->caseId]);
  }

  public function getConfirmText(): string {
    return (string) $this->t('Ja, slet sagen og alt tilknyttet indhold');
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('delete bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $id = $this->caseId;
    if ($id < 1 || !CaseWorkspace::case($id)) {
      throw new NotFoundHttpException();
    }
    $key = 'bc_support.case.delete.' . $id;
    $lock = \Drupal::lock();
    if (!$lock->acquire($key, 30)) {
      $this->messenger()->addError($this->t('Sagen behandles allerede. Prøv igen.'));
      return;
    }
    try {
      CaseDeletion::delete($id);
      $this->messenger()->addStatus($this->t('Supportsag #@id og alle tilknyttede private uploads er slettet.', ['@id' => $id]));
      $form_state->setRedirect('bc_support_case.list');
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_case')->error('Deletion of case @id failed: @error', [
        '@id' => $id,
        '@error' => $e->getMessage(),
      ]);
      $this->messenger()->addError($this->t('Sletningen blev afbrudt. Kontakt administratoren.'));
    }
    finally {
      $lock->release($key);
    }
  }

}
