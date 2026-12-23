<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseActivity;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\bc_support_case\ReplyAttachments;
use Drupal\bc_support_case\SupportText;
use Drupal\bc_support_mail\MailSettings;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Internal notes and staff replies are independent, explicit actions.
 */
class CaseMessageForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_message_form';
  }

  public function buildForm(array $form, FormStateInterface $state, $case_id = NULL, $kind = 'note'): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $case = CaseWorkspace::case((int) $case_id);
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $kind = $kind === 'reply' ? 'reply' : 'note';
    $state->set('case_id', (int) $case_id);
    $state->set('kind', $kind);
    $recipient = CaseWorkspace::recipient($case);
    $outgoing_enabled = \Drupal::moduleHandler()->moduleExists('bc_support_mail')
      && MailSettings::get('outbound_reply_enabled') === TRUE
      && filter_var((string) MailSettings::get('outbound_from_address'), FILTER_VALIDATE_EMAIL);
    $original = $kind === 'reply' && \Drupal::moduleHandler()->moduleExists('bc_support_mail')
      ? \Drupal\bc_support_mail\ReplyRecipients::forCase((int) $case_id, (string) ($recipient ?? ''))
      : ['to' => (string) ($recipient ?? ''), 'cc' => ''];
    $form['description'] = [
      '#type' => 'item',
      '#markup' => $kind === 'reply'
        ? $this->t('Svar til kunden: @email. Svaret sendes kun ved tryk på Send svar.', [
          '@email' => $recipient ?: (string) $this->t('Ingen gyldig modtager'),
        ])
        : $this->t('Intern note – vises aldrig på kundesiden og sendes ikke som e-mail.'),
    ];
    if ($kind === 'note') {
      $form['#attributes']['class'][] = 'bc-support-note-mentions';
      $form['#attached']['library'][] = 'bc_support/note_mentions';
      $form['note_title'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Notetitel'),
        '#required' => TRUE,
        '#maxlength' => 160,
      ];
    }
    $form['body'] = SupportText::editor(
      (string) ($kind === 'reply' ? $this->t('Svar til kunden') : $this->t('Intern note')),
      '',
      SupportText::preferredFormat(),
      8
    );
    if ($kind === 'reply') {
      $form['addresses'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Modtagere af dette svar'),
        '#description' => $this->t('Forslag fra den oprindelige indsendelse. Kontrollér og ret adresserne før afsendelse.'),
      ];
      $form['addresses']['from'] = [
        '#type' => 'item',
        '#title' => $this->t('Fra'),
        '#markup' => \Drupal\Component\Utility\Html::escape((string) MailSettings::get('outbound_from_address')),
        '#description' => $this->t('Afsenderen ændres under BC Support – Mailindstillinger.'),
      ];
      $form['addresses']['to'] = [
        '#type' => 'email',
        '#title' => $this->t('Til'),
        '#required' => TRUE,
        '#default_value' => $original['to'],
        '#maxlength' => 254,
      ];
      $form['addresses']['cc'] = [
        '#type' => 'textfield',
        '#title' => $this->t('CC'),
        '#default_value' => $original['cc'],
        '#description' => $this->t('Kommaadskilte adresser. Højst 10. CC-modtagere kan se hinandens adresser.'),
        '#maxlength' => 1000,
      ];
      $form['attachments'] = ReplyAttachments::uploadElement();
    }
    if ($kind === 'reply' && !$outgoing_enabled) {
      $form['warning'] = [
        '#type' => 'item',
        '#markup' => $this->t('Udgående svar er slået fra. Konfigurér afsender og aktivering under BC Support – Mailindstillinger.'),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $kind === 'reply' ? $this->t('Send svar') : $this->t('Gem intern note'),
      '#button_type' => 'primary',
      '#disabled' => $kind === 'reply' && !$outgoing_enabled,
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $id = (int) $state->get('case_id');
    $kind = (string) $state->get('kind');
    try {
      $submitted_body = SupportText::submitted($state->getValue('body'));
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      return;
    }
    $body = $submitted_body['value'];
    $body_format = $submitted_body['format'];
    $case = CaseWorkspace::case($id);
    if (!$case || $body === '') {
      throw new NotFoundHttpException();
    }
    if ($kind === 'note' && trim((string) $state->getValue('note_title')) === '') {
      $this->messenger()->addError($this->t('Notetitel er påkrævet.'));
      return;
    }
    // A simultaneous double-click must not dispatch the same email twice.
    $lock = \Drupal::lock();
    $lock_name = 'bc_support_case.submit.' . $id . '.' . $kind . '.' . (int) $this->currentUser()->id();
    if (!$lock->acquire($lock_name, 180.0)) {
      $this->messenger()->addError($this->t('En afsendelse eller gemning er allerede i gang for denne sag.'));
      return;
    }
    try {
      $recipient = '';
      if ($kind === 'reply') {
      if (!\Drupal::moduleHandler()->moduleExists('bc_support_mail')
        || MailSettings::get('outbound_reply_enabled') !== TRUE
        || !filter_var((string) MailSettings::get('outbound_from_address'), FILTER_VALIDATE_EMAIL)) {
        $this->messenger()->addError($this->t('Udgående supportsvar er ikke aktiveret eller korrekt konfigureret.'));
        return;
      }
      $recipient = \Drupal\bc_support_mail\ReplyRecipients::validAddress((string) $state->getValue('to')) ?? '';
      $cc = [];
      $cc_raw = trim((string) $state->getValue('cc', ''));
      $cc_parts = $cc_raw === '' ? [] : (preg_split('/[,;]+/', $cc_raw) ?: []);
      if (count($cc_parts) > 10) {
        $this->messenger()->addError($this->t('Højst 10 CC-modtagere. Ingen mail er sendt.'));
        return;
      }
      foreach ($cc_parts as $part) {
        $email = \Drupal\bc_support_mail\ReplyRecipients::validAddress($part);
        if ($email === NULL) {
          $this->messenger()->addError($this->t('Ugyldig CC-adresse. Ingen mail er sendt.'));
          return;
        }
        if ($email !== $recipient) {
          $cc[$email] = $email;
        }
      }
      $cc = array_values($cc);
      $reply_to = (string) MailSettings::get('username');
      if (!filter_var($reply_to, FILTER_VALIDATE_EMAIL)) {
        $this->messenger()->addError($this->t('IMAP-mailboksens adresse mangler. Svaret blev ikke sendt.'));
        return;
      }
      if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $this->messenger()->addError($this->t('Modtageren kunne ikke verificeres. Svaret blev ikke sendt.'));
        return;
      }
      $fids = array_values(array_filter(array_map('intval', (array) $state->getValue('attachments', []))));
      try {
        $attachments = ReplyAttachments::validate($fids);
        if ($attachments && !\Drupal::database()->schema()->tableExists('bc_support_case_reply_file')) {
          $this->messenger()->addError($this->t('Tabellen til vedhæftninger mangler. Kør først databaseopdateringen.'));
          return;
        }
        if ($attachments && !self::supportsMimeAttachments()) {
          $this->messenger()->addError($this->t('Den valgte mailbackend er ikke verificeret til vedhæftninger. Ingen mail er sendt. Drupal SMTP understøttes direkte; andre mailbackends kræver særskilt integration og en testmail.'));
          return;
        }
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Vedhæftningerne kunne ikke godkendes: @reason', ['@reason' => $e->getMessage()]));
        return;
      }
      // Drupal core PhpMail always converts HTML to plain text. Refuse a
      // silently degraded message rather than tell staff it was sent formatted.
      $mailer = \Drupal::service('plugin.manager.mail')->getInstance([
        'module' => 'bc_support_case', 'key' => 'staff_reply',
      ]);
      // Both core mail plugins serialize the message as text/plain. Even
      // Drupal core SymfonyMailer creates Email::text(), not Email::html().
      // Do not report a formatted mail as delivered when its HTML is lost.
      if ($mailer instanceof \Drupal\Core\Mail\Plugin\Mail\PhpMail
        || $mailer instanceof \Drupal\Core\Mail\Plugin\Mail\SymfonyMailer) {
        $this->messenger()->addError($this->t('Den valgte mailtransport understøtter ikke HTML-mails. Vælg en HTML-kompatibel SMTP-mailbackend før afsendelse.'));
        return;
      }
      // Only accept mail as sent when the configured mail transport succeeds.
      // Never persist failed attempts as sent correspondence.
      try {
        $result = \Drupal::service('plugin.manager.mail')->mail(
          'bc_support_case',
          'staff_reply',
          $recipient,
          \Drupal::languageManager()->getDefaultLanguage()->getId(),
          ['case_id' => $id, 'subject' => (string) $case->title,
            'body' => $body, 'body_format' => $body_format, 'attachments' => $attachments,
            'outbound_from_address' => (string) MailSettings::get('outbound_from_address'),
            'cc' => $cc, 'signature' => \Drupal\bc_support_case\UserSignature::get((int) $this->currentUser()->id())],
          $reply_to,
          TRUE
        );
        if (empty($result['result'])) {
          throw new \RuntimeException('Mail transport returned failure.');
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('bc_support_case')->error('Case reply transport failed for ticket @id: @type', [
          '@id' => $id, '@type' => get_class($e),
        ]);
        CaseActivity::log($id, 'reply_failed', ['recipient' => $recipient]);
        $this->messenger()->addError($this->t('Mailen kunne ikke sendes. Intet svar er registreret som sendt.'));
        return;
      }
    }
    $now = \Drupal::time()->getRequestTime();
    $db = \Drupal::database();
    // Mail has already been accepted for delivery. If persisting its local
    // history fails, never present the failure as an unsent message: a user
    // retry could produce a duplicate customer email.
    try {
      $transaction = $db->startTransaction();
      $message_id = (int) $db->insert('bc_support_case_message')->fields([
      'case_id' => $id,
      'author_uid' => (int) $this->currentUser()->id(),
      'kind' => $kind,
      'title' => $kind === 'note' ? trim((string) $state->getValue('note_title')) : '',
      'recipient' => $recipient,
      'cc_addresses' => $kind === 'reply' ? implode(', ', $cc) : '',
      'body' => $body,
      'body_format' => $body_format,
      'created' => $now,
    ])->execute();
      if ($kind === 'reply' && !empty($attachments)) {
        ReplyAttachments::persist($id, $message_id, $attachments);
      }
      $db->update('bc_support_case')->fields(['changed' => $now])
        ->condition('id', $id)->execute();
      CaseActivity::log($id, $kind === 'reply' ? 'reply_sent' : 'note_added', [
      'recipient' => $recipient,
      'attachment_count' => $kind === 'reply' ? count($attachments ?? []) : 0,
      'cc_count' => $kind === 'reply' ? count($cc ?? []) : 0,
    ]);
      CaseActivity::invalidate($id);
      unset($transaction);
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      \Drupal::logger('bc_support_case')->error(
        'Ticket @id: post-send storage failed (@type). Inspect sent mail before retrying.',
        ['@id' => $id, '@type' => get_class($e)]
      );
      $this->messenger()->addError($kind === 'reply'
        ? $this->t('Mailen er overdraget til afsendelse, men kunne ikke gemmes fuldt i historikken. Send IKKE igen, før support har kontrolleret sagen.')
        : $this->t('Noten kunne ikke gemmes. Kontrollér sagen før nyt forsøg.'));
      return;
    }
    if ($kind === 'note') {
      $mentioned_uids = \Drupal\bc_support_case\StaffNotifications::mentions($body);
      \Drupal\bc_support_case\StaffNotifications::mentionsSaved($id, $message_id, $body);
      \Drupal\bc_support_case\CaseFollowers::notify($id, 'note_added', $mentioned_uids);
    }
    if ($kind === 'reply') {
      \Drupal\bc_support_case\CaseFollowers::notify($id, 'staff_reply', array_merge([$recipient], $cc));
      // Persist only after the send and ticket history both succeeded.
      // A deliberately empty CC list must stay empty on subsequent replies.
      \Drupal::state()->set('bc_support_mail.recipients.' . $id, [
        'to' => $recipient,
        'cc' => implode(', ', $cc),
      ]);
    }
    $this->messenger()->addStatus($kind === 'reply'
      ? $this->t('Svaret er overdraget til mailtransporten.')
      : $this->t('Den interne note er gemt.'));
    $state->setRedirectUrl(Url::fromRoute('bc_support_case.view', ['case_id' => $id], [
      'query' => ['tab' => 'general'],
      'fragment' => $kind === 'note' ? 'bc-support-notes' : '',
    ]));
    }
    finally {
      $lock->release($lock_name);
    }
  }


  /**
   * Check the actual sender, even when Mail System wraps it in an Adapter.
   *
   * Mail System uses separate formatter and sender plugins. Only the sender
   * determines whether the validated attachment bytes reach PHPMailer.
   * Do not allow arbitrary adapters or merely installed SMTP modules.
   */
  public static function supportsMimeAttachments(): bool {
    if (!\Drupal::moduleHandler()->moduleExists('smtp')) {
      return FALSE;
    }
    $manager = \Drupal::service('plugin.manager.mail');
    $mailer = $manager->getInstance([
      'module' => 'bc_support_case',
      'key' => 'staff_reply',
    ]);
    if ($mailer instanceof \Drupal\smtp\Plugin\Mail\SMTPMailSystem) {
      return TRUE;
    }
    if (!$mailer instanceof \Drupal\mailsystem\Adapter
      || !$manager instanceof \Drupal\mailsystem\MailsystemManager) {
      return FALSE;
    }

    // MailsystemManager::getPluginInstance() is protected. Resolve the
    // configured sender with the same precedence as Mail System itself,
    // then validate the instantiated sender rather than the wrapper.
    $config = \Drupal::config('mailsystem.settings');
    foreach ([
      'modules.bc_support_case.staff_reply.sender',
      'modules.bc_support_case.none.sender',
      'modules.bc_support_case.sender',
      'defaults.sender',
      'defaults',
    ] as $key) {
      $plugin_id = $config->get($key);
      if ($plugin_id !== NULL) {
        return $manager->createInstance($plugin_id)
          instanceof \Drupal\smtp\Plugin\Mail\SMTPMailSystem;
      }
    }
    return FALSE;
  }
}
