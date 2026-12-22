<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\ImapImporter;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bc_support_mail\MailSettings;

/**
 * Manual, access-controlled IMAP import.
 */
final class MailImportForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_mail_import_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $configured = (bool) MailSettings::get('host')
      && (bool) MailSettings::get('username') && MailSettings::hasPassword();
    $enabled = MailSettings::get('enabled') === TRUE;

    $form['details'] = [
      '#type' => 'item',
      '#markup' => $this->t('Importen behandler højst 20 nye mails pr. kørsel i kronologisk rækkefølge og husker sin position. Mails markeres ikke som læst eller slettes. Importen opretter sager eller tilføjer svar på eksisterende sager. Hvis automatisk kvittering eller kundeinvitation er aktiveret under Mailindstillinger, kan importen sende rigtige e-mails. Brug derfor kun testafsendere, du kontrollerer.'),
    ];
    $form['status'] = [
      '#type' => 'item',
      '#title' => $this->t('Konfiguration'),
      '#markup' => $this->t('Import: @enabled. IMAP: @configured. PHP IMAP: @extension.', [
        '@enabled' => $enabled ? 'aktiveret' : 'deaktiveret',
        '@configured' => $configured ? 'konfigureret' : 'mangler',
        '@extension' => extension_loaded('imap') ? 'installeret' : 'mangler',
      ]),
    ];
    $form['confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Jeg vil importere testmails til BC Support.'),
      '#required' => TRUE,
      '#access' => $enabled && $configured && extension_loaded('imap'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Hent mails nu'),
      '#button_type' => 'primary',
      '#disabled' => !$enabled || !$configured || !extension_loaded('imap'),
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $result = ImapImporter::run();
      $this->messenger()->addStatus($this->t('Mailimport: @new nye sager, @replies svar, @skipped allerede importerede, @ignored ignorerede, @invited aktiveringsmails overdraget til mailtransporten, @failed mailfejl.', [
        '@new' => $result['new'], '@replies' => $result['replies'],
        '@skipped' => $result['skipped'], '@ignored' => $result['ignored'],
        '@invited' => $result['invited'], '@failed' => $result['invite_failed'],
      ]));
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_mail')->error('Mail import failed: @error', ['@error' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Mailimporten mislykkedes. Se Drupal-loggen.'));
    }
  }

}
