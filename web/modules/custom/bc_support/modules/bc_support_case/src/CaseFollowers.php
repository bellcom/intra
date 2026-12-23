<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\bc_support_mail\MailSettings;
use Drupal\Core\Url;
use Drupal\user\Entity\User;

/**
 * Per-user, per-case subscriptions, with deduplicated internal notifications.
 */
final class CaseFollowers {

  public static function follows(int $case_id, int $uid): bool {
    if ($case_id < 1 || $uid < 1) {
      return FALSE;
    }
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_follower')) {
      return FALSE;
    }
    return (bool) $db->select('bc_support_case_follower', 'f')
      ->fields('f', ['uid'])
      ->condition('case_id', $case_id)
      ->condition('uid', $uid)
      ->execute()->fetchField();
  }

  public static function set(int $case_id, int $uid, bool $enabled): void {
    $db = \Drupal::database();
    if (!CaseWorkspace::case($case_id) || !$db->schema()->tableExists('bc_support_case_follower')) {
      throw new \RuntimeException('Supportsagen eller følgerdata mangler. Kør databaseopdatering.');
    }
    $user = User::load($uid);
    if (!$user || !$user->isActive() || !$user->hasPermission('manage bc support cases')) {
      throw new \RuntimeException('Kun BC Support-medarbejdere må følge sager.');
    }
    if ($enabled) {
      $db->merge('bc_support_case_follower')
        ->keys(['case_id' => $case_id, 'uid' => $uid])
        ->fields(['created' => \Drupal::time()->getRequestTime()])
        ->execute();
    }
    else {
      $db->delete('bc_support_case_follower')
        ->condition('case_id', $case_id)
        ->condition('uid', $uid)->execute();
    }
  }

  /**
   * Notify followers excluding acting employee and normal recipients.
   *
   * @param array<int|string> $excluded
   *   User IDs or e-mail addresses already notified in the normal flow.
   */
  public static function notify(int $case_id, string $event, array $excluded = []): void {
    try {
      self::dispatch($case_id, $event, $excluded);
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_case')->error(
        'Follower notification error on case @id (@event): @error',
        ['@id' => $case_id, '@event' => $event, '@error' => get_class($e)]
      );
    }
  }

  private static function dispatch(int $case_id, string $event, array $excluded): void {
    $db = \Drupal::database();
    $case = CaseWorkspace::case($case_id);
    if (!$case || !$db->schema()->tableExists('bc_support_case_follower')) {
      return;
    }
    $from = (string) MailSettings::get('outbound_from_address');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
      \Drupal::logger('bc_support_case')->warning(
        'Follower notification skipped for case @id: no valid outgoing address.',
        ['@id' => $case_id]
      );
      return;
    }
    $skip_uid = [(int) \Drupal::currentUser()->id() => TRUE];
    $skip_mail = [];
    foreach ($excluded as $recipient) {
      if (is_int($recipient)) {
        $skip_uid[$recipient] = TRUE;
      }
      elseif (is_string($recipient) && filter_var(trim($recipient), FILTER_VALIDATE_EMAIL)) {
        $skip_mail[strtolower(trim($recipient))] = TRUE;
      }
    }
    $labels = [
      'mail_received' => 'Ny indgående mail',
      'customer_reply' => 'Kunden har svaret',
      'staff_reply' => 'Nyt svar til kunden',
      'note_added' => 'Ny intern note',
      'note_edited' => 'En intern note er redigeret',
      'case_created' => 'Ny supportsag',
      'case_edited' => 'Supportsag opdateret',
      'fields_updated' => 'Status eller ansvarlig ændret',
    ];
    $label = $labels[$event] ?? 'Supportsagen er ændret';
    $ref = CaseReference::forId($case_id);
    $url = Url::fromRoute('bc_support_case.view', ['case_id' => $case_id], ['absolute' => TRUE])->toString();
    $body = "{$label} på supportsag {$ref}.\n\n";
    $body .= 'Emne: ' . $case->title . "\n";
    $body .= 'Åbn sagen: ' . $url . "\n\n";
    $body .= "Du får denne mail, fordi du følger sagen.\n";
    $body .= "Du kan ophøre med at følge den på sagens side.";
    $uids = $db->select('bc_support_case_follower', 'f')
      ->fields('f', ['uid'])->condition('case_id', $case_id)->execute()->fetchCol();
    $sent = [];
    foreach ($uids as $uid) {
      $uid = (int) $uid;
      if (isset($skip_uid[$uid])) {
        continue;
      }
      $user = User::load($uid);
      if (!$user || !$user->isActive() || !$user->hasPermission('manage bc support cases')) {
        continue;
      }
      $email = strtolower((string) $user->getEmail());
      if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($skip_mail[$email]) || isset($sent[$email])) {
        continue;
      }
      $sent[$email] = TRUE;
      try {
        $result = \Drupal::service('plugin.manager.mail')->mail(
          'bc_support_case', 'staff_notification', $email,
          \Drupal::languageManager()->getDefaultLanguage()->getId(),
          ['from_address' => $from, 'subject' => '[' . $ref . '] ' . $label, 'body' => $body],
          NULL, TRUE
        );
        if (empty($result['result'])) {
          throw new \RuntimeException('Mail transport rejected follower notification.');
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('bc_support_case')->error(
          'Follower mail failed on case @id to UID @uid: @error',
          ['@id' => $case_id, '@uid' => $uid, '@error' => get_class($e)]
        );
      }
    }
  }

}
