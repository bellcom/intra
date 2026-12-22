<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * Append-only support audit and case timeline.
 */
final class CaseActivity {

  public static function log(int $case_id, string $action, array $changes = [], string $source = 'ui'): void {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_activity')) {
      return;
    }
    $account = \Drupal::currentUser();
    $db->insert('bc_support_case_activity')->fields([
      'case_id' => $case_id,
      'actor_uid' => (int) $account->id(),
      'action' => $action,
      'source' => mb_substr($source, 0, 32),
      'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}',
      'created' => \Drupal::time()->getRequestTime(),
    ])->execute();
  }

  public static function invalidate(int $case_id): void {
    \Drupal::service('cache_tags.invalidator')->invalidateTags([
      'bc_support_case:' . $case_id,
      'bc_support_case_list',
    ]);
  }

}
