<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\user\Entity\User;

/**
 * Match a new incoming sender to a ticket group and default staff assignee.
 *
 * Exact addresses take priority over domains. A ticket is assigned only
 * during initial creation; subsequent mail cannot override a human decision.
 */
final class CaseAutoAssignment {

  /**
   * @return array{group: string, uid: int}
   */
  public static function forSender(string $sender): array {
    $result = ['group' => '', 'uid' => 0];
    $sender = mb_strtolower(trim($sender));
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
      return $result;
    }
    $config = \Drupal::config('bc_support_case.workspace');
    $groups = array_values((array) ($config->get('groups') ?: []));
    $rules = (array) ($config->get('group_rules') ?: []);
    $domain = mb_substr($sender, (int) mb_strrpos($sender, '@'));
    $matched_domain = '';
    foreach ($rules as $line) {
      if (!is_string($line) || !str_contains($line, '|')) {
        continue;
      }
      [$group, $match] = array_map('trim', explode('|', $line, 2));
      if (!in_array($group, $groups, TRUE)) {
        continue;
      }
      $match = mb_strtolower($match);
      if ($match === $sender) {
        $result['group'] = $group;
        break;
      }
      if ($matched_domain === '' && str_starts_with($match, '@') && $match === $domain) {
        $matched_domain = $group;
      }
    }
    if ($result['group'] === '') {
      $result['group'] = $matched_domain;
    }
    if ($result['group'] !== '') {
      $mapping = (array) ($config->get('group_assignees') ?: []);
      $uid = (int) ($mapping[$result['group']] ?? 0);
      if ($uid > 0) {
        $user = User::load($uid);
        if ($user && $user->isActive() && $user->hasPermission('manage bc support cases')
          && filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL)) {
          $result['uid'] = $uid;
        }
      }
    }
    return $result;
  }

}
