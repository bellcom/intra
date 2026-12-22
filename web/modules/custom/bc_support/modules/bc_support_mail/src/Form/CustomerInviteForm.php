<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bc_support_mail\MailSettings;
use Drupal\user\Entity\User;

/**
 * Explicitly send a verification invitation to one pending test account.
 */
final class CustomerInviteForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_mail_customer_invite_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $enabled = MailSettings::get('customer_invites_enabled') === TRUE;
    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('Send et engangslink til én afventende kundebruger. Invitationen aktiverer ikke kontoen, før kunden åbner linket. Kun test med e-mailadresser, du har tilladelse til at sende til.'),
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Kundens e-mailadresse'),
      '#required' => TRUE,
    ];
    $form['confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Jeg vil sende en aktiveringsmail til denne adresse.'),
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send aktiveringslink'),
      '#button_type' => 'primary',
      '#disabled' => !$enabled,
    ];
    if (!$enabled) {
      $form['warning'] = [
        '#type' => 'item',
        '#markup' => $this->t('Invitationer er deaktiveret. Aktivér kundeinvitationer under modulindstillinger, når udgående mail er verificeret.'),
      ];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $email = strtolower(trim((string) $form_state->getValue('email')));
    $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => $email]);
    $user = $users ? reset($users) : NULL;
    if (!$user instanceof User || strcasecmp($user->getAccountName(), $email) !== 0) {
      $this->messenger()->addError($this->t('Ingen afventende BC Support-kunde blev fundet.'));
      return;
    }
    try {
      if (!CustomerIdentity::invite($user)) {
        $this->messenger()->addError($this->t('Mailen blev ikke afsendt. Kontroller mailtransporten.'));
        return;
      }
      $this->messenger()->addStatus($this->t('Aktiveringslinket blev overdraget til mailtransporten.'));
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_mail')->warning('Invitation rejected: @reason', ['@reason' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Invitationen kunne ikke sendes. Kontroller brugerens status og Drupal-loggen.'));
    }
  }

}
