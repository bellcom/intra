<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Form;

use Drupal\bc_support_case\CaseActivity;
use Drupal\bc_support_case\CaseWorkflow;
use Drupal\bc_support_case\ReplyAttachments;
use Drupal\bc_support_case\SupportText;
use Drupal\bc_support_case\Form\CaseMessageForm;
use Drupal\bc_support_mail\CustomerCaseAccess;
use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\bc_support_mail\MailSettings;
use Drupal\bc_support_mail\ReplyRecipients;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reply as the verified ticket owner with the staff editor and file limits.
 */
final class CustomerReplyForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_customer_reply_form';
  }

  private function authorizedEmail(int $id): string {
    $user = $this->currentUser();
    if ($id < 1 || !$user->hasPermission('access bc support own cases')
      || $user->hasPermission('manage bc support cases')
      || !CustomerCaseAccess::owns((int) $user->id(), $id)
      || !($email = CustomerIdentity::verifiedEmail((int) $user->id()))) {
      throw new AccessDeniedHttpException();
    }
    return $email;
  }

  /**
   * Use staff-approved CCs for a portal reply. Customer-supplied mail headers
   * are never accepted as a request to add arbitrary recipients here.
   */
  private static function customerCc(int $id, string $customer): array {
    $approved = \Drupal::state()->get('bc_support_mail.recipients.' . $id);
    if (!is_array($approved) || !is_string($approved['cc'] ?? NULL)) {
      return [];
    }
    $support = ReplyRecipients::validAddress((string) MailSettings::get('username'));
    $from = ReplyRecipients::validAddress((string) MailSettings::get('outbound_from_address'));
    $cc = [];
    foreach (preg_split('/[,;]+/', $approved['cc']) ?: [] as $address) {
      $email = ReplyRecipients::validAddress($address);
      if ($email !== NULL && !in_array($email, [$customer, $support, $from], TRUE)) {
        $cc[$email] = $email;
      }
    }
    return array_slice(array_values($cc), 0, 10);
  }

  public function buildForm(array $form, FormStateInterface $state, $case_id = NULL): array {
    $id = (int) $case_id;
    $email = $this->authorizedEmail($id);
    $support = (string) MailSettings::get('username');
    $cc = self::customerCc($id, $email);
    $state->set('case_id', $id);
    $form['#attributes']['class'][] = 'bc-support-customer-reply-form';
    $form['#cache']['max-age'] = 0;
    $form['body'] = SupportText::editor((string) $this->t('Svar til support'), '', SupportText::preferredFormat(), 8);
    $form['addresses'] = [
      '#type' => 'fieldset', '#title' => $this->t('Modtagere af dette svar'),
      'from' => ['#type' => 'item', '#title' => $this->t('Fra'),
        '#markup' => \Drupal\Component\Utility\Html::escape($email)],
      'to' => ['#type' => 'item', '#title' => $this->t('Til'),
        '#markup' => \Drupal\Component\Utility\Html::escape($support)],
      'cc' => ['#type' => 'item', '#title' => $this->t('CC'),
        '#markup' => \Drupal\Component\Utility\Html::escape(
          $cc ? implode(', ', $cc) : (string) $this->t('Ingen')
        )],
    ];
    $form['attachments'] = ReplyAttachments::uploadElement();
    $ready = MailSettings::get('outbound_reply_enabled') === TRUE
      && filter_var($support, FILTER_VALIDATE_EMAIL)
      && filter_var((string) MailSettings::get('outbound_from_address'), FILTER_VALIDATE_EMAIL);
    if (!$ready) {
      $form['warning'] = ['#type' => 'item',
        '#markup' => (string) $this->t('Mail er ikke klar til afsendelse. Kontakt support.')];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit',
      '#value' => $this->t('Send svar'), '#button_type' => 'primary',
      '#disabled' => !$ready];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $state): void {
    $this->authorizedEmail((int) $state->get('case_id'));
    try {
      $state->set('body_validated', SupportText::submitted($state->getValue('body')));
    }
    catch (\InvalidArgumentException $e) {
      $state->setErrorByName('body', $e->getMessage());
    }
    try {
      $fids = array_values(array_filter(array_map('intval', (array) $state->getValue('attachments', []))));
      $state->set('attachments_validated', ReplyAttachments::validate($fids));
    }
    catch (\Throwable $e) {
      $state->setErrorByName('attachments', $e->getMessage());
    }
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    $id = (int) $state->get('case_id');
    $email = $this->authorizedEmail($id);
    $body = $state->get('body_validated');
    $attachments = $state->get('attachments_validated');
    if (!is_array($body) || !is_array($attachments)) {
      $this->messenger()->addError($this->t('Svaret er ikke gyldigt.'));
      return;
    }
    $db = \Drupal::database();
    $case = $db->select('bc_support_case', 'c')->fields('c', ['title'])
      ->condition('id', $id)->execute()->fetchObject();
    if (!$case) {
      throw new NotFoundHttpException();
    }
    $support = (string) MailSettings::get('username');
    $from = (string) MailSettings::get('outbound_from_address');
    $cc = self::customerCc($id, $email);
    if (MailSettings::get('outbound_reply_enabled') !== TRUE
      || !filter_var($support, FILTER_VALIDATE_EMAIL)
      || !filter_var($from, FILTER_VALIDATE_EMAIL)
      || ($attachments && !CaseMessageForm::supportsMimeAttachments())) {
      $this->messenger()->addError($this->t('Mailtransporten er ikke klar til dette svar. Ingen mail er sendt.'));
      return;
    }
    $mailer = \Drupal::service('plugin.manager.mail')->getInstance([
      'module' => 'bc_support_case', 'key' => 'staff_reply',
    ]);
    if ($mailer instanceof \Drupal\Core\Mail\Plugin\Mail\PhpMail
      || $mailer instanceof \Drupal\Core\Mail\Plugin\Mail\SymfonyMailer) {
      $this->messenger()->addError($this->t('Mailtransporten kan ikke sende formaterede svar.'));
      return;
    }
    $lock = \Drupal::lock();
    $name = 'bc_support.customer_reply.' . $id . '.' . (int) $this->currentUser()->id();
    if (!$lock->acquire($name, 180)) {
      $this->messenger()->addError($this->t('Et svar er allerede ved at blive sendt.'));
      return;
    }
    try {
      try {
        $sent = \Drupal::service('plugin.manager.mail')->mail(
          'bc_support_case', 'staff_reply', $support,
          \Drupal::languageManager()->getDefaultLanguage()->getId(),
          ['case_id' => $id, 'subject' => (string) $case->title,
            'body' => $body['value'], 'body_format' => $body['format'],
            'attachments' => $attachments, 'portal_customer_email' => $email,
            'outbound_from_address' => $from, 'signature' => '', 'cc' => $cc],
          $email, TRUE
        );
        if (empty($sent['result'])) {
          throw new \RuntimeException('Mail transport did not accept the message.');
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('bc_support_mail')->error(
          'Customer reply dispatch failed for case @id (@error).', [
            '@id' => $id, '@error' => get_class($e)]);
        $this->messenger()->addError($this->t('Mailen kunne ikke sendes. Dit svar er ikke gemt som sendt.'));
        return;
      }

      // Never retry the email on a storage failure: doing so duplicates it.
      try {
        $transaction = $db->startTransaction();
        $now = \Drupal::time()->getRequestTime();
        $message_id = (int) $db->insert('bc_support_case_message')->fields([
          'case_id' => $id, 'author_uid' => (int) $this->currentUser()->id(),
          'kind' => 'customer_reply', 'title' => '', 'recipient' => $support,
          'cc_addresses' => implode(', ', $cc), 'body' => $body['value'],
          'body_format' => $body['format'], 'created' => $now,
        ])->execute();
        if ($attachments) {
          ReplyAttachments::persist($id, $message_id, $attachments);
        }
        // A customer's successful reply reopens a resolved/closed case.
        // Leave active statuses unchanged and preserve its assignee/group.
        $reopened = $db->update('bc_support_case')
          ->fields(['status' => 'open'])
          ->condition('id', $id)
          ->condition('status', CaseWorkflow::FINISHED, 'IN')
          ->execute();
        $db->update('bc_support_case')->fields(['changed' => $now])
          ->condition('id', $id)->execute();
        if ($reopened) {
          CaseActivity::log($id, 'case_reopened', [
            'reason' => 'customer_reply',
            'status' => 'open',
          ], 'portal');
        }
        CaseActivity::log($id, 'customer_reply_sent', [
          'attachment_count' => count($attachments)], 'portal');
        CaseActivity::invalidate($id);
        unset($transaction);
      }
      catch (\Throwable $e) {
        if (isset($transaction)) {
          $transaction->rollBack();
        }
        \Drupal::logger('bc_support_mail')->error(
          'Customer reply mail sent but storage failed for case @id (@error).', [
            '@id' => $id, '@error' => get_class($e)]);
        $this->messenger()->addError($this->t('Mailen er sendt, men historikken kunne ikke gemmes. Send ikke igen; kontakt support.'));
        return;
      }
      \Drupal\bc_support_case\CaseFollowers::notify($id, 'customer_reply', [$support]);
      $this->messenger()->addStatus($this->t('Dit svar er sendt og gemt.'));
      $state->setRedirect('bc_support_mail.mine_view', ['case_id' => $id], [
        'fragment' => 'bc-support-customer-reply-editor',
      ]);
    }
    finally {
      $lock->release($name);
    }
  }

}
