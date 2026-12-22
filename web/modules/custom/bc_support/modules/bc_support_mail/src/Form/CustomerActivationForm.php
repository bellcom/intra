<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Single-use email activation and initial password setup.
 *
 * The target account is determined exclusively by the emailed token.
 * Current Drupal login state does not affect which account is activated.
 */
final class CustomerActivationForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_mail_customer_activation_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $uid = NULL, $token = NULL): array {
    $uid = (int) $uid;
    $token = (string) $token;
    if (!CustomerIdentity::validInvitation($uid, $token)) {
      throw new AccessDeniedHttpException('Aktiveringslinket er ugyldigt, udløbet eller allerede brugt.');
    }

    $form_state->set('bc_support_target_uid', $uid);
    $form_state->set('bc_support_activation_token', $token);

    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('Bekræft din e-mailadresse ved at vælge en adgangskode til din nye BC Support-konto. Du behøver ikke kende et gammelt kodeord.'),
    ];
    $form['password'] = [
      '#type' => 'password_confirm',
      '#required' => TRUE,
      '#size' => 40,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Aktivér konto og gem adgangskode'),
      '#button_type' => 'primary',
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // Drupal's password_confirm element replaces pass1/pass2 with the
    // validated password string. Accept the submitted string directly.
    $password_value = $form_state->getValue('password');
    $password = is_string($password_value) ? $password_value
      : (is_array($password_value) ? (string) ($password_value['pass1'] ?? '') : '');
    if (mb_strlen($password) < 12) {
      $form_state->setErrorByName('password', $this->t('Vælg en adgangskode på mindst 12 tegn.'));
    }
    $uid = (int) $form_state->get('bc_support_target_uid');
    $token = (string) $form_state->get('bc_support_activation_token');
    if (!CustomerIdentity::validInvitation($uid, $token)) {
      $form_state->setErrorByName('password', $this->t('Aktiveringslinket er ugyldigt eller udløbet. Bed om en ny invitation.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Drupal's password_confirm element replaces pass1/pass2 with the
    // validated password string. Accept the submitted string directly.
    $password_value = $form_state->getValue('password');
    $password = is_string($password_value) ? $password_value
      : (is_array($password_value) ? (string) ($password_value['pass1'] ?? '') : '');
    $uid = (int) $form_state->get('bc_support_target_uid');
    $token = (string) $form_state->get('bc_support_activation_token');

    if (!CustomerIdentity::activate($uid, $token, $password)) {
      $this->messenger()->addError($this->t('Aktiveringslinket kunne ikke bruges. Bed om en ny invitation.'));
      $form_state->setRedirect('user.login');
      return;
    }

    $this->messenger()->addStatus($this->t('Din BC Support-konto er aktiveret. Log ind med din e-mailadresse og din nye adgangskode.'));
    $form_state->setRedirectUrl(Url::fromRoute('user.login'));
  }

}
