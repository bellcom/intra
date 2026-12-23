<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_mail\MailSettings;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Drupal configuration form; overridden values are always read-only.
 */
final class MailSettingsForm extends ConfigFormBase {

  protected function getEditableConfigNames(): array {
    return ['bc_support_mail.settings'];
  }

  public function getFormId(): string {
    return 'bc_support_mail_settings_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['information'] = [
      '#type' => 'item',
      '#markup' => $this->t('Mailindstillinger gemmes i Drupal Configuration API. Adgangskoden gemmes separat i Drupal State, som ikke eksporteres med konfigurationen. Felter overstyret i settings.php er låst.'),
    ];
    $definitions = [
      'enabled' => ['checkbox', $this->t('Aktivér mailimport')],
      'auto_import_enabled' => ['checkbox', $this->t('Importér nye mails automatisk ved Drupal-cron')],
      'host' => ['textfield', $this->t('IMAP-server')],
      'port' => ['number', $this->t('IMAP-port')],
      'folder' => ['textfield', $this->t('IMAP-mappe')],
      'username' => ['textfield', $this->t('IMAP-brugernavn / mailadresse')],
      'customer_invites_enabled' => ['checkbox', $this->t('Send aktiveringsmail automatisk til nye kundekonti ved import')],
      'outbound_reply_enabled' => ['checkbox', $this->t('Tillad udgående supportsvar')],
      'outbound_from_address' => ['email', $this->t('Afsenderadresse for supportsvar')],
      'outbound_signature' => ['textarea', $this->t('Automatisk signatur på supportsvar')],
      'receipt_enabled' => ['checkbox', $this->t('Send automatisk modtagelseskvittering til nye e-mailsager')],
      'receipt_opening_hours' => ['textarea', $this->t('Åbningstider i kvitteringen')],
      'receipt_after_hours_notice' => ['textarea', $this->t('Besked ved henvendelser uden for bemandingstid')],
      'after_hours_auto_reply_enabled' => ['checkbox', $this->t('Send automatisk svar uden for supportens bemandingstid')],
      'staffing_schedule' => ['textarea', $this->t('Ugentlig supportbemanding (dansk tid)')],
    ];

    foreach ($definitions as $key => [$type, $title]) {
      $locked = MailSettings::isLocked($key);
      $form[$key] = [
        '#type' => $type,
        '#title' => $title,
        '#default_value' => MailSettings::get($key),
        '#disabled' => $locked,
        '#description' => $locked ? $this->t('Overstyret: ændres kun i settings.php.') : '',
      ];
      if ($key === 'staffing_schedule') {
        $form[$key]['#description'] = $this->t('En linje per bemandet ugedag, f.eks. 1=08:00-16:00. 1 er mandag og 7 er søndag. Dage uden linje er ubemandede. Tidszone: Europe/Copenhagen. Indstillingen aktiveres først, når automatisk svar er slået til.');
        $form[$key]['#rows'] = 7;
      }
      if ($key === 'port') {
        $form[$key]['#min'] = 1;
        $form[$key]['#max'] = 65535;
      }
      if (in_array($key, ['host', 'folder', 'username'], TRUE)) {
        $form[$key]['#required'] = !$locked;
      }
    }
    $password_locked = MailSettings::isLocked('password');
    $form['password'] = [
      '#type' => 'password',
      '#title' => $this->t('IMAP-adgangskode'),
      '#description' => $password_locked
        ? $this->t('Adgangskoden styres via settings.php og kan ikke redigeres her.')
        : $this->t('Lad feltet være tomt for at bevare den eksisterende adgangskode. Gemmes ikke i eksportérbar konfiguration.'),
      '#disabled' => $password_locked,
      '#attributes' => ['autocomplete' => 'new-password'],
    ];
    $form['password_status'] = [
      '#type' => 'item',
      '#title' => $this->t('Adgangskodestatus'),
      '#markup' => MailSettings::hasPassword()
        ? $this->t('Adgangskoden er tilgængelig.')
        : $this->t('Adgangskoden mangler.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if (!MailSettings::isLocked('host')
      && !preg_match('/^[a-z0-9.-]+$/iD', (string) $form_state->getValue('host'))) {
      $form_state->setErrorByName('host', $this->t('Ugyldigt IMAP-servernavn.'));
    }
    if (!MailSettings::isLocked('folder')
      && !preg_match('/^[A-Za-z0-9_\/-]+$/D', (string) $form_state->getValue('folder'))) {
      $form_state->setErrorByName('folder', $this->t('Ugyldigt IMAP-mappenavn.'));
    }
    $from = MailSettings::isLocked('outbound_from_address')
      ? (string) MailSettings::get('outbound_from_address')
      : (string) $form_state->getValue('outbound_from_address');
    $enabled = MailSettings::isLocked('outbound_reply_enabled')
      ? MailSettings::get('outbound_reply_enabled')
      : (bool) $form_state->getValue('outbound_reply_enabled');
    if ($enabled && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
      $form_state->setErrorByName('outbound_from_address', $this->t('Angiv en gyldig afsenderadresse før udgående svar aktiveres.'));
    }
    $receipt_enabled = MailSettings::isLocked('receipt_enabled')
      ? MailSettings::get('receipt_enabled')
      : (bool) $form_state->getValue('receipt_enabled');
    if ($receipt_enabled && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
      $form_state->setErrorByName('outbound_from_address', $this->t('Angiv en gyldig afsenderadresse før kvitteringer aktiveres.'));
    }
    $auto = MailSettings::isLocked('after_hours_auto_reply_enabled')
      ? (bool) MailSettings::get('after_hours_auto_reply_enabled')
      : (bool) $form_state->getValue('after_hours_auto_reply_enabled');
    $schedule = MailSettings::isLocked('staffing_schedule')
      ? (string) MailSettings::get('staffing_schedule')
      : (string) $form_state->getValue('staffing_schedule', '');
    if ($auto) {
      if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $form_state->setErrorByName('outbound_from_address', $this->t('Angiv en gyldig afsenderadresse før automatisk svar aktiveres.'));
      }
      try {
        if (!\Drupal\bc_support_mail\SupportHours::parse($schedule)) {
          throw new \InvalidArgumentException('Bemandingsplanen er tom.');
        }
      }
      catch (\InvalidArgumentException $e) {
        $form_state->setErrorByName('staffing_schedule', $e->getMessage());
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->configFactory()->getEditable('bc_support_mail.settings');
    foreach (['enabled', 'auto_import_enabled', 'host', 'port', 'folder', 'username', 'customer_invites_enabled', 'outbound_reply_enabled', 'outbound_from_address', 'outbound_signature', 'receipt_enabled', 'receipt_opening_hours', 'receipt_after_hours_notice', 'after_hours_auto_reply_enabled', 'staffing_schedule'] as $key) {
      if (!MailSettings::isLocked($key)) {
        $value = $form_state->getValue($key);
        if (in_array($key, ['enabled', 'auto_import_enabled', 'customer_invites_enabled', 'outbound_reply_enabled', 'receipt_enabled', 'after_hours_auto_reply_enabled'], TRUE)) {
          $value = (bool) $value;
        }
        elseif ($key === 'port') {
          $value = (int) $value;
        }
        $config->set($key, $value);
      }
    }
    $config->save();
    if (!MailSettings::isLocked('password')) {
      $password = $form_state->getValue('password');
      if (is_string($password) && $password !== '') {
        \Drupal::state()->set('bc_support_mail.imap_password', $password);
      }
    }
    parent::submitForm($form, $form_state);
  }

}
