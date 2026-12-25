<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Controller;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\bc_support_mail\CustomerCaseAccess;
use Drupal\bc_support_mail\CustomerPortalUi;
use Drupal\bc_support_case\SupportText;
use Drupal\bc_support_case\CaseWorkflow;
use Drupal\bc_support_case\CaseQueueTable;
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
    $records = [];
    if ($ids) {
      $query = $db->select('bc_support_case', 'c')
        ->fields('c', ['id', 'title', 'status', 'priority', 'created', 'changed', 'customer_rank'])
        ->condition('c.id', $ids, 'IN');
      // Previously unranked tickets follow those ranked by the customer.
      $query->addExpression('CASE WHEN c.customer_rank = 0 THEN 1 ELSE 0 END', 'rank_unset');
      $records = $query->orderBy('rank_unset', 'ASC')
        ->orderBy('c.customer_rank', 'ASC')
        ->orderBy('c.changed', 'DESC')
        ->execute()->fetchAll();
    }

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
    // Keep active tickets in the customer's drag-and-drop priority queue.
    // Resolved and closed tickets remain accessible in a separate history,
    // just as they are for support staff, but cannot be reordered.
    $active_records = [];
    $history_records = [];
    foreach ($records as $record) {
      if (in_array((string) $record->status, CaseWorkflow::FINISHED, TRUE)) {
        $history_records[] = $record;
      }
      else {
        $active_records[] = $record;
      }
    }
    usort($history_records, static function (object $a, object $b): int {
      return ((int) $b->changed <=> (int) $a->changed)
        ?: ((int) $b->id <=> (int) $a->id);
    });

    $customer = $verified ?: (string) $this->currentUser()->getEmail();
    $build = CustomerPortalUi::shell((string) $this->t('Mine supportsager'), 'cases');
    $build['#attributes']['class'][] = 'bc-support-cases';
    $build['#attached']['library'][] = 'bc_support/case_workspace';
    $build['active_heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#plain_text' => (string) $this->t('Aktive supportsager (@count)', ['@count' => count($active_records)]),
      '#attributes' => ['class' => ['bc-support-customer-active-heading']],
    ];
    $build['order_form'] = \Drupal::formBuilder()->getForm(
      \Drupal\bc_support_mail\Form\CustomerTicketOrderForm::class,
      $active_records,
      $visible,
      $customer
    );

    $build['history'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-customer-history'], 'id' => 'bc-support-customer-history'],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#plain_text' => (string) $this->t('Historik – lukkede og løste sager (@count)', ['@count' => count($history_records)]),
      ],
      'description' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#plain_text' => (string) $this->t('Her kan du se dine afsluttede supportsager og læse den tidligere korrespondance.'),
      ],
    ];
    $history_rows = [];
    foreach ($history_records as $record) {
      $id = (int) $record->id;
      $history_rows[] = CaseQueueTable::row(
        $record,
        Url::fromRoute('bc_support_mail.mine_view', ['case_id' => $id]),
        $customer,
        (string) ($visible[$id]['sender'] ?? $this->t('Intet svar endnu')),
        (int) ($visible[$id]['count'] ?? 0),
        (string) $this->t('BC Support')
      );
    }
    $build['history']['table_wrap'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-queue-scroll', 'bc-support-customer-history-scroll']],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Sagsnummer'), $this->t('Emne'), $this->t('Kunde'),
          $this->t('Status'), $this->t('Prioritet'), $this->t('Seneste svar fra'),
          $this->t('Antal svar'), $this->t('Ansvarlig'), $this->t('Seneste aktivitet'),
        ],
        '#rows' => $history_rows,
        '#empty' => $this->t('Du har endnu ingen lukkede eller løste supportsager.'),
        '#attributes' => ['class' => ['bc-support-queue-table', 'bc-support-customer-history-table']],
      ],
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
