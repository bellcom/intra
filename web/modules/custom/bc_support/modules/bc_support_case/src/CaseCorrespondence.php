<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\bc_support_mail\MailFiles;
use Drupal\bc_support_mail\MailImages;
use Drupal\user\Entity\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Shared chronological correspondence for staff and customer case views.
 *
 * The controllers first authorize case visibility. When customer mode is
 * requested, we verify the current user again and filter every message.
 */
final class CaseCorrespondence {


  /**
   * The customer's own visible thread, for inclusion below outbound replies.
   * Never includes internal notes or messages addressed only to other parties.
   */
  public static function emailHistory(int $case_id, string $email): string {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return '';
    }
    $db = \Drupal::database();
    $items = [];
    if ($db->schema()->tableExists('bc_support_mail_message')) {
      $incoming = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['body', 'received'])
        ->condition('case_id', $case_id)
        ->condition('sender', $email)
        ->orderBy('received', 'DESC')
        ->range(0, 20)->execute();
      foreach ($incoming as $m) {
        $items[] = ['at' => (int) $m->received, 'label' => 'Kunde', 'body' => (string) $m->body];
      }
    }
    if ($db->schema()->tableExists('bc_support_case_message')) {
      $messages = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['kind', 'author_uid', 'recipient', 'cc_addresses', 'body', 'body_format', 'created'])
        ->condition('case_id', $case_id)
        ->condition('kind', ['reply', 'customer_reply'], 'IN')
        ->orderBy('created', 'DESC')
        ->range(0, 50)->execute();
      foreach ($messages as $m) {
        if ($m->kind === 'reply' && !ReplyAudience::includes(
          (string) $m->recipient, (string) ($m->cc_addresses ?? ''), $email)) {
          continue;
        }
        if ($m->kind === 'customer_reply') {
          $account = User::load((int) $m->author_uid);
          if (!$account || strcasecmp((string) $account->getEmail(), $email) !== 0) {
            continue;
          }
        }
        $items[] = [
          'at' => (int) $m->created,
          'label' => $m->kind === 'reply' ? 'Support' : 'Kunde',
          'body' => SupportText::mailBody((string) $m->body, (string) $m->body_format),
        ];
      }
    }
    usort($items, static fn(array $a, array $b) => $b['at'] <=> $a['at']);
    $items = array_slice($items, 0, 12);
    $lines = [];
    foreach ($items as $item) {
      $date = \Drupal::service('date.formatter')->format($item['at'], 'custom', 'd-m-Y H:i');
      // Inbound email bodies may already quote an earlier support email,
      // including a complete generated history. Include only the fresh part
      // so each message appears once in the outgoing chronological history.
      $fresh = self::freshMailBody((string) $item['body']);
      if ($fresh !== '') {
        $lines[] = $date . ' - ' . $item['label'] . ":\n" . mb_substr($fresh, 0, 1800);
      }
    }
    return implode("\n\n-----\n\n", $lines);
  }

  /**
   * Only display the latest authored portion of mail bodies which contain
   * an earlier generated ticket transcript or a common quoted reply header.
   * Raw original mail content is retained unchanged in the database.
   */
  private static function freshMailBody(string $body): string {
    $parts = preg_split(
      '/(?:\\r?\\n){1,2}--- Tidligere korrespondance ---|(?:\\r?\\n)On .{8,200}wrote:|(?:\\r?\\n)Fra: .{4,200}(?:\\r?\\n)Sendt: /iu',
      $body, 2
    );
    $fresh = $parts[0] ?? $body;
    $quoted = preg_split('/(?:\\r?\\n)>/', $fresh, 2);
    return trim($quoted[0] ?? $fresh);
  }

  public static function build(int $case_id, object $record, ?string $customer_email = NULL, int $customer_uid = 0): array {
    $db = \Drupal::database();
    $customer = $customer_email !== NULL;
    if ($customer && ($customer_uid < 1
      || (int) \Drupal::currentUser()->id() !== $customer_uid
      || CustomerIdentity::verifiedEmail($customer_uid) !== $customer_email
      || !\Drupal\bc_support_mail\CustomerCaseAccess::owns($customer_uid, $case_id))) {
      throw new AccessDeniedHttpException();
    }

    $section = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-correspondence']],
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      '#attached' => ['library' => ['bc_support/correspondence_images']],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#plain_text' => (string) t('Mailkorrespondance'),
      ],
    ];
    $items = [];
    $initial_body = NULL;

    if (\Drupal::moduleHandler()->moduleExists('bc_support_mail')
      && $db->schema()->tableExists('bc_support_mail_message')) {
      $query = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['id', 'sender', 'body', 'html_body', 'received'])
        ->condition('case_id', $case_id)
        ->orderBy('id', 'ASC');
      if ($customer) {
        $query->condition('sender', $customer_email);
      }
      foreach ($query->execute()->fetchAll() as $mail) {
        if ($initial_body === NULL) {
          $initial_body = trim((string) $mail->body);
        }
        $items[] = [
          'timestamp' => (int) $mail->received,
          'order' => (int) $mail->id,
          'source' => 'incoming',
          'label' => (string) t('Modtaget fra @email', ['@email' => $mail->sender]),
          'body' => self::freshMailBody((string) $mail->body),
          'format' => 'plain_text',
          // Prefer the clean extracted text when the mail also quotes an
          // earlier reply. Otherwise HTML would display the quoted content.
          'html_body' => self::freshMailBody((string) $mail->body) !== trim((string) $mail->body)
            ? '' : (string) ($mail->html_body ?? ''),
          'id' => NULL,
          'mail_id' => (int) $mail->id,
        ];
      }
    }

    if ($db->schema()->tableExists('bc_support_case_message')) {
      $messages = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['id', 'kind', 'author_uid', 'recipient', 'cc_addresses', 'body', 'body_format', 'created'])
        ->condition('case_id', $case_id)
        ->condition('kind', ['reply', 'customer_reply'], 'IN')
        ->orderBy('id', 'ASC')->execute()->fetchAll();
      foreach ($messages as $message) {
        $kind = (string) $message->kind;
        if ($customer) {
          if ($kind === 'customer_reply') {
            if ((int) $message->author_uid !== $customer_uid) {
              continue;
            }
          }
          elseif (!ReplyAudience::includes(
            (string) $message->recipient, (string) ($message->cc_addresses ?? ''), $customer_email
          )) {
            continue;
          }
        }
        if ($kind === 'customer_reply') {
          $sender = User::load((int) $message->author_uid);
          $label = (string) t('Svar fra kunden @email', [
            '@email' => $sender ? $sender->getEmail() : (string) t('Ukendt'),
          ]);
        }
        else {
          $label = (string) t('Sendt til @email', ['@email' => $message->recipient]);
          $cc = trim((string) ($message->cc_addresses ?? ''));
          if ($cc !== '') {
            $label .= ' · ' . (string) t('CC: @cc', ['@cc' => $cc]);
          }
        }
        $items[] = [
          'timestamp' => (int) $message->created,
          'order' => (int) $message->id,
          'source' => $kind,
          'label' => $label,
          'body' => (string) $message->body,
          'format' => (string) $message->body_format,
          'html_body' => '',
          'id' => (int) $message->id,
          'mail_id' => NULL,
        ];
      }
    }

    // The same sort order applies to every audience: newest first.
    usort($items, static function (array $a, array $b): int {
      return ($b['timestamp'] <=> $a['timestamp']) ?: ($b['order'] <=> $a['order']);
    });

    if (!$items) {
      $section['heading']['#plain_text'] = (string) t('Kundens henvendelse');
    }
    foreach ($items as $index => $item) {
      $section['message_' . $index] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-ticket-entry']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'strong', '#plain_text' => $item['label']],
        'time' => [
          '#type' => 'html_tag',
          '#tag' => 'small',
          '#plain_text' => \Drupal::service('date.formatter')->format($item['timestamp'], 'custom', 'd-m-Y H:i'),
        ],
        'body' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support-ticket-entry__body']],
          'text' => $item['mail_id'] !== NULL && $item['html_body'] !== ''
            ? \Drupal\bc_support_mail\MailHtml::render(
              $item['html_body'],
              MailImages::inlineSources($item['mail_id'], $customer ? $customer_email : NULL)
            )
            : SupportText::render($item['body'], $item['format']),
        ],
      ];
      if ($item['mail_id'] !== NULL) {
        $section['message_' . $index]['images'] = MailImages::render(
          $case_id, $customer ? $customer_email : NULL, $item['mail_id']
        );
        $section['message_' . $index]['mail_files'] = MailFiles::render(
          $case_id, $customer ? $customer_email : NULL, $item['mail_id']
        );
      }
      if ($item['id'] !== NULL) {
        $section['message_' . $index]['attachments'] = ReplyAttachments::renderForMessage(
          $case_id,
          $item['id'],
          $customer ? $customer_email : NULL
        );
      }
    }

    // Case description is not necessarily the first email. Staff retain
    // the original description; customers only see the public description.
    $description = trim((string) $record->description);
    if ($description !== '' && (!$items || $description !== $initial_body)) {
      $section['description'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-case-detail__description']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) t('Sagsbeskrivelse')],
        'text' => SupportText::render($description, (string) ($record->description_format ?? 'plain_text')),
      ];
    }

    return $section;
  }

}
