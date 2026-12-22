<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Controller;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\bc_support_mail\CustomerCaseAccess;
use Drupal\bc_support_mail\CustomerPortalUi;
use Drupal\bc_support_case\SupportText;
use Drupal\bc_support_case\ReplyAudience;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Customer-only view; never exposes internal notes or assignee information.
 */
final class CustomerPortalController extends ControllerBase {

  /**
   * Return case IDs authored by the user or associated with verified email.
   */
  private function ownCaseIds(): array {
    $uid = (int) $this->currentUser()->id();
    if ($uid < 1) {
      throw new AccessDeniedHttpException();
    }
    return CustomerCaseAccess::idsForUser($uid);
  }

  public function listing(): array {
    $db = \Drupal::database();
    $ids = $this->ownCaseIds();
    $records = $ids ? $db->select('bc_support_case', 'c')
      ->fields('c', ['id', 'title', 'status', 'priority', 'created', 'changed'])
      ->condition('id', $ids, 'IN')->orderBy('changed', 'DESC')
      ->execute()->fetchAll() : [];

    // Only include replies addressed to the verified account, never
    // internal notes, unrelated CC or other participants' incoming mail.
    $verified = CustomerIdentity::verifiedEmail((int) $this->currentUser()->id());
    $visible = [];
    if ($ids && $verified && $db->schema()->tableExists('bc_support_mail_message')) {
      $mails = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['case_id', 'sender', 'received'])
        ->condition('case_id', $ids, 'IN')
        ->condition('sender', $verified)
        ->orderBy('id', 'ASC')->execute();
      foreach ($mails as $mail) {
        $id = (int) $mail->case_id;
        if (!isset($visible[$id]['first_mail'])) {
          $visible[$id]['first_mail'] = TRUE;
          continue;
        }
        $visible[$id]['count'] = ($visible[$id]['count'] ?? 0) + 1;
        if (!isset($visible[$id]['time']) || (int) $mail->received >= $visible[$id]['time']) {
          $visible[$id]['time'] = (int) $mail->received;
          $visible[$id]['sender'] = (string) $this->t('Dig');
        }
      }
    }
    if ($ids && $verified && $db->schema()->tableExists('bc_support_case_message')) {
      $messages = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['case_id', 'author_uid', 'kind', 'recipient', 'cc_addresses', 'created'])
        ->condition('case_id', $ids, 'IN')
        ->condition('kind', ['reply', 'customer_reply'], 'IN')->execute();
      $replies = [];
      $uids = [];
      foreach ($messages as $message) {
        if (($message->kind === 'customer_reply' && (int) $message->author_uid === (int) $this->currentUser()->id())
          || ($message->kind === 'reply' && ReplyAudience::includes((string) $message->recipient, (string) ($message->cc_addresses ?? ''), $verified))) {
          $replies[] = $message;
          if ((int) $message->author_uid > 0) {
            $uids[(int) $message->author_uid] = (int) $message->author_uid;
          }
        }
      }
      $users = $uids ? \Drupal::entityTypeManager()->getStorage('user')->loadMultiple($uids) : [];
      foreach ($replies as $message) {
        $id = (int) $message->case_id;
        $visible[$id]['count'] = ($visible[$id]['count'] ?? 0) + 1;
        if (!isset($visible[$id]['time']) || (int) $message->created >= $visible[$id]['time']) {
          $visible[$id]['time'] = (int) $message->created;
          $uid = (int) $message->author_uid;
          $visible[$id]['sender'] = $message->kind === 'customer_reply'
            ? (string) $this->t('Dig')
            : (isset($users[$uid]) ? (string) $users[$uid]->getDisplayName() : (string) $this->t('BC Support'));
        }
      }
    }
    $rows = [];
    foreach ($records as $record) {
      $id = (int) $record->id;
      $rows[] = \Drupal\bc_support_case\CaseQueueTable::row(
        $record,
        Url::fromRoute('bc_support_mail.mine_view', ['case_id' => $id]),
        $verified ?: (string) $this->currentUser()->getEmail(),
        $visible[$id]['sender'] ?? (string) $this->t('Intet svar endnu'),
        (int) ($visible[$id]['count'] ?? 0),
        (string) $this->t('BC Support')
      );
    }
    $build = CustomerPortalUi::shell((string) $this->t('Mine supportsager'), 'cases');
    $build['#attributes']['class'][] = 'bc-support-cases';
    $build['#attached']['library'][] = 'bc_support/case_workspace';
    $build += [
      'table_wrap' => \Drupal\bc_support_case\CaseQueueTable::table(
        $rows, (string) $this->t('Du har endnu ingen supportsager.')
      ),
    ];
    return $build;
  }

  public function view(int $case_id): array {
    if (!in_array($case_id, $this->ownCaseIds(), TRUE)) {
      throw new NotFoundHttpException();
    }
    $db = \Drupal::database();
    $record = $db->select('bc_support_case', 'c')->fields('c')
      ->condition('id', $case_id)->execute()->fetchObject();
    if (!$record) {
      throw new NotFoundHttpException();
    }

    $build = CustomerPortalUi::shell((string) $record->title, 'cases');
    $build['#attributes']['class'][] = 'bc-support-case-detail';
    $build += [
      'back' => [
        '#type' => 'link', '#title' => $this->t('← Mine supportsager'),
        '#url' => Url::fromRoute('bc_support_mail.mine'),
      ],
      'reply_action' => [
        '#type' => 'link',
        '#title' => $this->t('Svar på supportsagen'),
        '#url' => Url::fromRoute('bc_support_mail.mine_view', ['case_id' => $case_id], [
          'fragment' => 'bc-support-customer-reply-editor',
        ]),
        '#attributes' => ['class' => ['button', 'button--primary', 'bc-support-customer-reply-action']],
      ],
      'title' => [
        '#type' => 'html_tag', '#tag' => 'h1', '#value' => $record->title,
      ],
      'status' => [
        '#type' => 'html_tag', '#tag' => 'p',
        '#value' => $this->t('Status: @status', ['@status' => $record->status]),
      ],

    ];

    $email = CustomerIdentity::verifiedEmail((int) $this->currentUser()->id());
    if (!$email) {
      throw new NotFoundHttpException();
    }
    // Same timeline as the staff case view, filtered for this verified
    // account before either message bodies or attachment links are rendered.
    $build['correspondence'] = \Drupal\bc_support_case\CaseCorrespondence::build(
      $case_id, $record, $email, (int) $this->currentUser()->id()
    );
    $build['#attached']['library'][] = 'bc_support/case_workspace';

    $build['customer_reply'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'bc-support-customer-reply-editor', 'class' => ['bc-support__panel', 'bc-support-customer-reply']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $this->t('Svar på supportsagen')],
      'form' => \Drupal::formBuilder()->getForm(
        \Drupal\bc_support_mail\Form\CustomerReplyForm::class, $case_id
      ),
    ];
    $build['#attached']['library'][] = 'bc_support/customer_reply';
    return $build;
  }

}
