<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\CustomerPortalUi;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\user\Entity\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Edit the customer's own contact details without changing login identity.
 */
final class CustomerProfileForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_customer_profile_form';
  }

  private function customer(): User {
    $user = User::load((int) $this->currentUser()->id());
    if (!$user || !$user->isActive() || !$user->hasRole('bc_support_customer')
      || !$this->currentUser()->hasPermission('access bc support own cases')
      || $this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    return $user;
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $user = $this->customer();
    $stored = \Drupal::service('user.data')->get('bc_support_mail', (int) $user->id(), 'customer_profile');
    $data = is_array($stored) ? $stored : [];
    $shell = CustomerPortalUi::shell((string) $this->t('Min profil'), 'profile');
    $form['#attached'] = $shell['#attached'];
    $form['#attributes']['class'][] = 'bc-support';
    $form['#attributes']['class'][] = 'bc-support-customer-portal';
    $form['#attributes']['class'][] = 'bc-support-customer-profile-form';
    $form['header'] = $shell['header'];
    $form['navigation'] = $shell['navigation'];
    $form['information'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support__panel', 'bc-support-customer-profile']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $this->t('Kontaktoplysninger')],
      'email' => [
        '#type' => 'item',
        '#title' => $this->t('E-mailadresse / login'),
        '#markup' => \Drupal\Component\Utility\Html::escape((string) $user->getEmail()),
        '#description' => $this->t('E-mailadressen kan ikke ændres her, da den bruges til at verificere adgang til dine supportsager.'),
      ],
      'name' => [
        '#type' => 'textfield',
        '#title' => $this->t('Navn'),
        '#default_value' => (string) ($data['name'] ?? ''),
        '#maxlength' => 120,
      ],
      'company' => [
        '#type' => 'textfield',
        '#title' => $this->t('Virksomhed / organisation'),
        '#default_value' => (string) ($data['company'] ?? ''),
        '#maxlength' => 160,
      ],
      'phone' => [
        '#type' => 'textfield',
        '#title' => $this->t('Telefon'),
        '#default_value' => (string) ($data['phone'] ?? ''),
        '#maxlength' => 40,
      ],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Gem mine oplysninger'),
      '#button_type' => 'primary',
    ];
    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Tilbage til mine supportsager'),
      '#url' => Url::fromRoute('bc_support_mail.mine'),
      '#attributes' => ['class' => ['button']],
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    foreach (['name' => 120, 'company' => 160, 'phone' => 40] as $key => $limit) {
      $value = trim((string) $form_state->getValue($key, ''));
      if (mb_strlen($value) > $limit || preg_match('/[\\x00-\\x1F\\x7F]/u', $value)) {
        $form_state->setErrorByName('information][' . $key, $this->t('Ugyldige tegn eller for lang tekst.'));
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $user = $this->customer();
    $data = [];
    foreach (['name', 'company', 'phone'] as $key) {
      $data[$key] = trim((string) $form_state->getValue($key, ''));
    }
    \Drupal::service('user.data')->set('bc_support_mail', (int) $user->id(), 'customer_profile', $data);
    $this->messenger()->addStatus($this->t('Dine kontaktoplysninger er gemt.'));
    $form_state->setRedirect('bc_support_mail.customer_profile');
  }

}
