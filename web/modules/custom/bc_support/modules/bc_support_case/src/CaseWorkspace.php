<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\user\Entity\User;

/**
 * Controlled internal workspace options and ticket helpers.
 */
final class CaseWorkspace {

  public static function case(int $case_id): ?object {
    $db = \Drupal::database();
    return $db->select('bc_support_case', 'c')
      ->fields('c')->condition('id', $case_id)->execute()->fetchObject() ?: NULL;
  }

  public static function groups(): array {
    $config = \Drupal::config('bc_support_case.workspace');
    $groups = $config->get('groups') ?: [];
    $options = ['' => t('Ingen gruppe')];
    foreach ($groups as $group) {
      if (is_string($group) && $group !== '') {
        $options[$group] = $group;
      }
    }
    return $options;
  }

  public static function types(): array {
    $types = \Drupal::config('bc_support_case.workspace')->get('types');
    return is_array($types) && $types ? $types : [
      'issue' => t('Fejl'),
      'request' => t('Serviceanmodning'),
      'incident' => t('Hændelse'),
      'task' => t('Opgave'),
    ];
  }

  public static function statuses(): array {
    return CaseWorkflow::statuses();
  }

  public static function priorities(): array {
    return CaseWorkflow::priorities();
  }

  public static function assignees(): array {
    $options = [0 => (string) t('Ikke tildelt')];
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $users = $storage->loadByProperties(['status' => 1]);
    foreach ($users as $user) {
      if ($user->hasPermission('manage bc support cases')) {
        $options[(int) $user->id()] = (string) $user->getDisplayName();
      }
    }
    asort($options);
    return $options;
  }

  public static function recipient(object $case): ?string {
    $db = \Drupal::database();
    if ($db->schema()->tableExists('bc_support_mail_message')) {
      // Reply to the original message sender, never an arbitrary form field.
      $sender = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['sender'])->condition('case_id', (int) $case->id)
        ->orderBy('id', 'ASC')->range(0, 1)->execute()->fetchField();
      if (is_string($sender) && filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        return strtolower($sender);
      }
    }
    $uid = (int) $case->created_uid;
    if ($uid > 0) {
      $user = User::load($uid);
      if ($user && $user->isActive() && filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL)) {
        return strtolower($user->getEmail());
      }
    }
    return NULL;
  }

}
