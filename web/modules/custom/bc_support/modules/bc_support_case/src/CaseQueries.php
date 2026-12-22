<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * Shared case counts and small lists for the staff dashboard and queues.
 */
final class CaseQueries {

  public static function countActive(?int $assigned_uid = NULL): int {
    $query = \Drupal::database()->select('bc_support_case', 'c')
      ->condition('c.status', CaseWorkflow::ACTIVE, 'IN');
    if ($assigned_uid !== NULL) {
      $query->condition('c.assigned_uid', $assigned_uid);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  public static function countWaiting(): int {
    return (int) \Drupal::database()->select('bc_support_case', 'c')
      ->condition('c.status', 'waiting')
      ->countQuery()->execute()->fetchField();
  }

  public static function assignedActive(int $uid, int $limit = 5): array {
    return \Drupal::database()->select('bc_support_case', 'c')
      ->fields('c', ['id', 'title', 'status', 'priority', 'changed'])
      ->condition('c.assigned_uid', $uid)
      ->condition('c.status', CaseWorkflow::ACTIVE, 'IN')
      ->orderBy('c.changed', 'DESC')
      ->range(0, $limit)
      ->execute()->fetchAll();
  }

}
