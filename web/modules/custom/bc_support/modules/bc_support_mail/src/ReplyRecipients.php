<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

/**
 * Extracts original message recipients without trusting unverified senders.
 *
 * Addresses are hints for an authorized staff member, not permissions.
 */
final class ReplyRecipients {

  /**
   * Prefill the reply form using the original inbound email.
   *
   * @return array{to: string, cc: string}
   */
  public static function forCase(int $case_id, string $fallback): array {
    $result = ['to' => $fallback, 'cc' => ''];
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_message')) {
      return $result;
    }
    // Incoming CC can change during a case. Use the most recent inbound mail
    // when it is newer than the last staff response. Otherwise preserve
    // the staff-approved To/CC selection, including intentionally empty CC.
    $latest = $db->select('bc_support_mail_message', 'm')
      ->fields('m')
      ->condition('case_id', $case_id)
      ->orderBy('received', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()->fetchObject();
    $saved = \Drupal::state()->get('bc_support_mail.recipients.' . $case_id);
    $last_reply = 0;
    if ($db->schema()->tableExists('bc_support_case_message')) {
      $last_reply = (int) $db->select('bc_support_case_message', 'm')
        ->fields('m', ['created'])
        ->condition('case_id', $case_id)
        ->condition('kind', 'reply')
        ->orderBy('created', 'DESC')
        ->range(0, 1)->execute()->fetchField();
    }
    $approved = is_array($saved) && isset($saved['to'], $saved['cc'])
      && self::validAddress((string) $saved['to']) !== NULL
      && is_string($saved['cc']);
    if ($approved) {
      // Staff's last approved recipient set is authoritative. A normal
      // customer Reply often omits all CC headers: that is not removal.
      $result = ['to' => (string) $saved['to'], 'cc' => (string) $saved['cc']];
    }
    if (!$latest || ($approved && (int) $latest->received <= $last_reply)) {
      return $result;
    }
    if (!$approved) {
      $sender = self::validAddress((string) $latest->sender);
      if ($sender !== NULL) {
        $result['to'] = $sender;
      }
    }
    $support = self::validAddress((string) MailSettings::get('username'));
    $from = self::validAddress((string) MailSettings::get('outbound_from_address'));
    $excluded = array_filter([$result['to'], $support, $from]);
    $cc = [];
    // Preserve all staff-approved CCs even if the latest customer message
    // contains no CC. Add new recipients introduced by the customer.
    foreach (preg_split('/[,;]+/', $result['cc']) ?: [] as $address) {
      $email = self::validAddress($address);
      if ($email !== NULL && !in_array($email, $excluded, TRUE)) {
        $cc[$email] = $email;
      }
    }
    foreach (['to_addresses', 'cc_addresses'] as $field) {
      if (!$db->schema()->fieldExists('bc_support_mail_message', $field)) {
        continue;
      }
      foreach (preg_split('/[,;]+/', (string) ($latest->$field ?? '')) ?: [] as $address) {
        $email = self::validAddress($address);
        if ($email !== NULL && !in_array($email, $excluded, TRUE)) {
          $cc[$email] = $email;
        }
      }
    }
    $result['cc'] = implode(', ', array_slice(array_values($cc), 0, 10));
    return $result;
  }

  /**
   * Extract valid recipient addresses from IMAP header address objects.
   */
  public static function fromHeader(mixed $items): string {
    if (!is_array($items)) {
      return '';
    }
    $addresses = [];
    foreach ($items as $item) {
      if (!is_object($item)) {
        continue;
      }
      $address = self::validAddress(
        (string) ($item->mailbox ?? '') . '@' . (string) ($item->host ?? '')
      );
      if ($address !== NULL) {
        $addresses[$address] = $address;
      }
    }
    return implode(', ', array_slice(array_values($addresses), 0, 25));
  }


  /**
   * Match a reply only to an existing participant, not arbitrary subjects.
   * Email headers are not identity proof and never grant portal permissions.
   */
  public static function participantForCase(int $case_id, string $sender): bool {
    $sender = self::validAddress($sender) ?? '';
    if ($case_id < 1 || $sender === '') {
      return FALSE;
    }
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case')) {
      return FALSE;
    }
    if ($db->schema()->tableExists('bc_support_mail_message')) {
      $mails = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['sender', 'to_addresses', 'cc_addresses'])
        ->condition('case_id', $case_id)
        ->execute();
      foreach ($mails as $mail) {
        if (self::validAddress((string) $mail->sender) === $sender
          || self::contains($mail->to_addresses ?? '', $sender)
          || self::contains($mail->cc_addresses ?? '', $sender)) {
          return TRUE;
        }
      }
    }
    if ($db->schema()->tableExists('bc_support_case_message')) {
      $outgoing = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['recipient', 'cc_addresses'])
        ->condition('case_id', $case_id)
        ->condition('kind', 'reply')->execute();
      foreach ($outgoing as $message) {
        if (self::validAddress((string) $message->recipient) === $sender
          || self::contains($message->cc_addresses ?? '', $sender)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  private static function contains(string $addresses, string $email): bool {
    foreach (preg_split('/[,;]+/', $addresses) ?: [] as $address) {
      if (self::validAddress($address) === $email) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * RFC Message-ID references are case hints; participant checks remain required.
   */
  public static function caseFromReferences(string $headers, string $sender): int {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_message')) {
      return 0;
    }
    preg_match_all('/<[^<>\r\n]{3,254}>/', $headers, $matches);
    $ids = array_slice(array_unique($matches[0] ?? []), -20);
    if (!$ids) {
      return 0;
    }
    $query = $db->select('bc_support_mail_message', 'm')
      ->fields('m', ['case_id'])
      ->condition('message_id', $ids, 'IN')
      ->orderBy('id', 'DESC')
      ->range(0, 20);
    foreach ($query->execute() as $record) {
      if (self::participantForCase((int) $record->case_id, $sender)) {
        return (int) $record->case_id;
      }
    }
    return 0;
  }

  public static function validAddress(string $address): ?string {
    $address = mb_strtolower(trim($address));
    if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)
      || preg_match('/[\r\n\x00-\x1f\x7f]/', $address)) {
      return NULL;
    }
    return $address;
  }

}
