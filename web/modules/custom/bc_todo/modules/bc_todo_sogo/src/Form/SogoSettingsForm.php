<?php

namespace Drupal\bc_todo_sogo\Form;

use Drupal\bc_todo_sogo\Service\SogoSync;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Per-user SOGo calendar setup, with optional immediate sync.
 */
final class SogoSettingsForm extends FormBase {

  public function __construct(private readonly SogoSync $sync) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_todo_sogo.sync'));
  }

  public function getFormId(): string {
    return 'bc_todo_sogo_settings';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $uid = (int) $this->currentUser()->id();
    $existing = $this->sync->getSettings($uid);
    $options = [];
    $query = \Drupal::database()->select('bc_todo_list', 'l')
      ->fields('l', ['id', 'name'])
      ->condition('l.owner', $uid)
      ->condition('l.shared', 0)
      ->orderBy('l.name');
    foreach ($query->execute() as $row) {
      $options[$row->id] = $row->name;
    }

    $form['help'] = [
      '#markup' => '<p>Kalenderen læses fra SOGo via CalDAV. Der skrives aldrig tilbage til SOGo. Kun egne private lister kan vælges. Møder oprettes med tagget <strong>Møde</strong> og prioritet <strong>+2</strong>.</p>',
    ];
    $form['username'] = [
      '#type' => 'textfield', '#title' => $this->t('SOGo-brugernavn'),
      '#required' => TRUE, '#maxlength' => 250,
      '#default_value' => $existing['username'] ?? (string) $this->currentUser()->getEmail(),
      '#description' => $this->t('Typisk din e-mailadresse hos Bellcom.'),
    ];
    $form['url'] = [
      '#type' => 'url', '#title' => $this->t('CalDAV-kalenderadresse'),
      '#required' => TRUE, '#maxlength' => 500,
      '#default_value' => $existing['url'] ?? ('https://sogo.bellcom.dk/SOGo/dav/' . rawurlencode((string) $this->currentUser()->getEmail()) . '/Calendar/personal/'),
      '#description' => $this->t('Kun https://sogo.bellcom.dk/SOGo/dav/…/Calendar/…/ accepteres.'),
    ];
    $form['password'] = [
      '#type' => 'password', '#title' => $this->t('SOGo-adgangskode'),
      '#required' => empty($existing['has_password']),
      '#description' => $this->t('Lad feltet stå tomt for at bevare den gemte adgangskode. Adgangskoden lagres krypteret med en lokal servernøgle.'),
      '#attributes' => ['autocomplete' => 'new-password'],
    ];
    $form['list_id'] = [
      '#type' => 'select', '#title' => $this->t('Privat Faciendo-liste'),
      '#required' => TRUE, '#options' => $options,
      '#empty_option' => '- Vælg liste -',
      '#default_value' => $existing['list_id'] ?? NULL,
      '#description' => $this->t('Opret først en privat liste i Faciendo, hvis du ikke har en.'),
    ];
    $form['months'] = [
      '#type' => 'number', '#title' => $this->t('Måneder frem'),
      '#min' => 1, '#max' => 12, '#step' => 1,
      '#required' => TRUE, '#default_value' => $existing['months'] ?? 3,
    ];
    $form['interval'] = [
      '#type' => 'select', '#title' => $this->t('Synkroniseringsinterval'),
      '#options' => [15 => '15 minutter', 30 => '30 minutter', 60 => '1 time', 120 => '2 timer'],
      '#default_value' => $existing['interval'] ?? 30,
      '#description' => $this->t('Synkronisering sker, når Drupal cron kører, tidligst efter det valgte interval.'),
    ];
    $form['enabled'] = [
      '#type' => 'checkbox', '#title' => $this->t('Aktivér løbende synkronisering'),
      '#default_value' => $existing['enabled'] ?? TRUE,
    ];

    if (!empty($existing['last_sync'])) {
      $form['last_sync'] = [
        '#markup' => '<p>Sidste synkroniseringsforsøg: ' . htmlspecialchars(
          date('d.m.Y H:i', (int) $existing['last_sync']), ENT_QUOTES, 'UTF-8',
        ) . '</p>',
      ];
    }
    if (!empty($existing['last_error'])) {
      $form['error'] = ['#markup' => '<p>' . htmlspecialchars($existing['last_error'], ENT_QUOTES, 'UTF-8') . '</p>'];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['save'] = [
      '#type' => 'submit', '#value' => $this->t('Gem indstillinger'),
      '#submit' => ['::submitForm'],
    ];
    $form['actions']['sync'] = [
      '#type' => 'submit', '#value' => $this->t('Gem og synkronisér nu'),
      '#submit' => ['::submitAndSync'],
      '#button_type' => 'primary',
    ];
    $form['actions']['back'] = [
      '#type' => 'link', '#title' => $this->t('Tilbage til Faciendo'),
      '#url' => \Drupal\Core\Url::fromRoute('bc_todo.board'),
    ];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $url = trim((string) $form_state->getValue('url'));
    if (!SogoSync::validUrl($url)) {
      $form_state->setErrorByName('url', $this->t('Kun en sikker SOGo CalDAV-kalenderadresse er tilladt.'));
    }
    $months = $form_state->getValue('months');
    if (!filter_var($months, FILTER_VALIDATE_INT) || $months < 1 || $months > 12) {
      $form_state->setErrorByName('months', $this->t('Vælg mellem 1 og 12 måneder.'));
    }
    if (!$form_state->getValue('list_id')) {
      $form_state->setErrorByName('list_id', $this->t('Vælg en privat liste.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    try {
      $this->sync->save($uid, [
        'url' => trim((string) $form_state->getValue('url')),
        'username' => trim((string) $form_state->getValue('username')),
        'list_id' => $form_state->getValue('list_id'),
        'months' => $form_state->getValue('months'),
        'interval' => $form_state->getValue('interval'),
        'enabled' => $form_state->getValue('enabled'),
      ], (string) $form_state->getValue('password'));
      $this->messenger()->addStatus($this->t('SOGo-indstillingerne er gemt.'));
    }
    catch (\Throwable $e) {
      $form_state->set('sogo_saved', FALSE);
      $this->messenger()->addError($this->t('Kunne ikke gemme SOGo-indstillinger: @message', ['@message' => $e->getMessage()]));
      return;
    }
    $form_state->set('sogo_saved', TRUE);
  }

  public function submitAndSync(array &$form, FormStateInterface $form_state): void {
    $this->submitForm($form, $form_state);
    if (!$form_state->get('sogo_saved')) {
      return;
    }
    try {
      $result = $this->sync->sync((int) $this->currentUser()->id());
      $this->messenger()->addStatus($this->t('SOGo: @created nye, @updated opdaterede og @removed aflyste/fjernede møder (@total fundet).', [
        '@created' => $result['created'],
        '@updated' => $result['updated'],
        '@removed' => $result['removed'],
        '@total' => $result['total'],
      ]));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Kalenderen kunne ikke synkroniseres. Kontrollér adresse, brugernavn og adgangskode.'));
      \Drupal::logger('bc_todo_sogo')->error('Manual sync failed for uid @uid: @type', [
        '@uid' => (int) $this->currentUser()->id(),
        '@type' => get_class($e),
      ]);
    }
  }

}
