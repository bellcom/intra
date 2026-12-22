<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

/**
 * Determines which support cases a customer may open.
 *
 * A later, unverified From header must never grant access to a case.
 */
final class CustomerCaseAccess {

  public static function idsForUser(int $uid): array {
    if ($uid < 1) {
      return [];
    }
    $db = \Drupal::database();
    $ids = $db->select('bc_support_case', 'c')
      ->fields('c', ['id'])
      ->condition('created_uid', $uid)
      ->execute()->fetchCol();

    $verified = CustomerIdentity::verifiedEmail($uid);
    if ($verified && $db->schema()->tableExists('bc_support_mail_message')) {
      $incoming = $db->select('bc_support_mail_message', 'm')
        ->distinct()->fields('m', ['case_id'])
        ->condition('m.sender', $verified)
        ->where('m.id = (SELECT MIN(first_mail.id) FROM {bc_support_mail_message} first_mail WHERE first_mail.case_id = m.case_id)')
        ->execute()->fetchCol();
      $ids = array_merge($ids, $incoming);
    }
    return array_values(array_unique(array_map('intval', $ids)));
  }

  public static function owns(int $uid, int $case_id): bool {
    return $case_id > 0 && in_array($case_id, self::idsForUser($uid), TRUE);
  }

}
