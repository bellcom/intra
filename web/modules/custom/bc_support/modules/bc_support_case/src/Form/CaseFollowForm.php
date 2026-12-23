<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseFollowers;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CSRF-protected one-click per-user follow toggle.
 */
final class CaseFollowForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_follow_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $case_id = NULL): array {
    $id = (int) $case_id;
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    if (!CaseWorkspace::case($id)) {
      throw new NotFoundHttpException();
    }
    $following = CaseFollowers::follows($id, (int) $this->currentUser()->id());
    $form_state->set('case_id', $id);
    $form['#attributes']['class'][] = 'bc-support-follow-form';
    $form['#cache'] = ['contexts' => ['user'], 'max-age' => 0];
    $form['toggle'] = [
      '#type' => 'submit',
      '#value' => $following ? $this->t('✓ Følger') : $this->t('Følg'),
      '#attributes' => [
        'class' => ['bc-support-follow-button', $following ? 'is-following' : ''],
        'title' => $following
          ? (string) $this->t('Klik for at stoppe med at følge sagen')
          : (string) $this->t('Få mail, når sagen ændres'),
        'aria-pressed' => $following ? 'true' : 'false',
      ],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $id = (int) $form_state->get('case_id');
    try {
      $uid = (int) $this->currentUser()->id();
      $following = CaseFollowers::follows($id, $uid);
      CaseFollowers::set($id, $uid, !$following);
      $this->messenger()->addStatus(!$following
        ? $this->t('Du følger nu sagen og får mail ved nye hændelser.')
        : $this->t('Du følger ikke længere sagen.'));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Følgerstatus kunne ikke gemmes.'));
      \Drupal::logger('bc_support_case')->error('Follow toggle failed: @error', ['@error' => get_class($e)]);
    }
    $form_state->setRedirect('bc_support_case.view', ['case_id' => $id]);
  }

}
