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
    // A staff-approved recipient list overrides the original headers,
    // including the deliberate removal of every CC address.
    $saved = \Drupal::state()->get('bc_support_mail.recipients.' . $case_id);
    if (is_array($saved) && isset($saved['to'], $saved['cc'])
      && self::validAddress((string) $saved['to']) !== NULL
      && is_string($saved['cc'])) {
      return ['to' => (string) $saved['to'], 'cc' => (string) $saved['cc']];
    }
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_message')) {
      return $result;
    }
    $first = $db->select('bc_support_mail_message', 'm')
      ->fields('m')
      ->condition('case_id', $case_id)
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();
    if (!$first) {
      return $result;
    }
    $sender = self::validAddress((string) $first->sender);
    if ($sender !== NULL) {
      $result['to'] = $sender;
    }
    $support = self::validAddress((string) MailSettings::get('username'));
    $from = self::validAddress((string) MailSettings::get('outbound_from_address'));
    $excluded = array_filter([$result['to'], $support, $from]);
    $cc = [];
    foreach (['to_addresses', 'cc_addresses'] as $field) {
      if (!$db->schema()->fieldExists('bc_support_mail_message', $field)) {
        continue;
      }
      $addresses = preg_split('/[,;]+/', (string) ($first->$field ?? '')) ?: [];
      foreach ($addresses as $address) {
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

  public static function validAddress(string $address): ?string {
    $address = mb_strtolower(trim($address));
    if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)
      || preg_match('/[\r\n\x00-\x1f\x7f]/', $address)) {
      return NULL;
    }
    return $address;
  }

}
