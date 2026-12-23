<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\bc_support_mail\MailSettings;
use Drupal\Component\Utility\Html;
use Drupal\Core\Url;
use Drupal\user\Entity\User;

/**
 * Internal staff-only email notifications, entirely separate from customer mail.
 */
final class StaffNotifications {

  /**
   * Only active users with access to the internal support workspace.
   */
  public static function employees(): array {
    $users = \Drupal::entityTypeManager()->getStorage('user')
      ->loadByProperties(['status' => 1]);
    return array_filter($users, static fn($user): bool =>
      (int) $user->id() > 0
      && $user->hasPermission('manage bc support cases')
      && filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL) !== FALSE
    );
  }

  /**
   * Resolve explicit @account-name mentions in persisted note content.
   *
   * The submitted text itself is authoritative; forged frontend IDs
   * cannot cause notifications to arbitrary user accounts.
   */
  public static function mentions(string $body): array {
    $text = Html::decodeEntities(strip_tags($body));
    $found = [];
    foreach (self::employees() as $user) {
      $account = (string) $user->getAccountName();
      if ($account === '' || mb_strlen($account) > 80) {
        continue;
      }
      $pattern = '/(?<![\p{L}\p{N}_])@' . preg_quote($account, '/') .
        '(?![\p{L}\p{N}_])/iu';
      if (preg_match($pattern, $text) === 1) {
        $found[(int) $user->id()] = (int) $user->id();
      }
    }
    return array_values($found);
  }

  /**
   * Mail the new assignee once, including case creation with an owner.
   */
  public static function assigned(int $case_id, int $uid): void {
    if ($uid < 1) {
      return;
    }
    try {
      self::send($case_id, $uid, 'assignment', 0);
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_case')->error('Assignment notification failed: @error', ['@error' => get_class($e)]);
    }
  }

  /**
   * Notify newly mentioned employees after a successful note save.
   *
   * @param int[] $previous
   *   Previously mentioned user IDs. Excluded on note edits.
   */
  public static function mentionsSaved(int $case_id, int $note_id, string $body, array $previous = []): void {
    $previous = array_map('intval', $previous);
    foreach (self::mentions($body) as $uid) {
      if (!in_array($uid, $previous, TRUE)
        && $uid !== (int) \Drupal::currentUser()->id()) {
        try {
          self::send($case_id, $uid, 'mention', $note_id);
        }
        catch (\Throwable $e) {
          \Drupal::logger('bc_support_case')->error('Mention notification failed: @error', ['@error' => get_class($e)]);
        }
      }
    }
  }

  private static function send(int $case_id, int $uid, string $type, int $note_id): void {
    $case = CaseWorkspace::case($case_id);
    $user = User::load($uid);
    if (!$case || !$user || !$user->isActive()
      || !$user->hasPermission('manage bc support cases')
      || !filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL)) {
      return;
    }
    $from = (string) MailSettings::get('outbound_from_address');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
      \Drupal::logger('bc_support_case')->warning(
        'Staff notification not sent for case @id: no valid configured sender.',
        ['@id' => $case_id]
      );
      return;
    }
    $ref = CaseReference::forId($case_id);
    $url = Url::fromRoute('bc_support_case.view', ['case_id' => $case_id], [
      'absolute' => TRUE,
      'fragment' => $type === 'mention' ? 'bc-support-notes' : '',
    ])->toString();
    $subject = $type === 'mention'
      ? '[' . $ref . '] Du er nævnt i en intern note'
      : '[' . $ref . '] Supportsagen er tildelt dig';
    $body = $type === 'mention'
      ? "Du er nævnt i en intern note i supportsag {$ref}.\n\n"
      : "Du er ansvarlig for supportsag {$ref}.\n\n";
    $body .= 'Emne: ' . $case->title . "\n";
    $body .= 'Åbn sagen: ' . $url . "\n";
    $body .= "\nDenne besked er kun til interne BC Support-medarbejdere.";
    try {
      $result = \Drupal::service('plugin.manager.mail')->mail(
        'bc_support_case', 'staff_notification', $user->getEmail(),
        \Drupal::languageManager()->getDefaultLanguage()->getId(),
        ['from_address' => $from, 'subject' => $subject, 'body' => $body],
        NULL, TRUE
      );
      if (empty($result['result'])) {
        throw new \RuntimeException('Mail transport rejected notification.');
      }
      CaseActivity::log($case_id, $type === 'mention'
        ? 'mention_notification_sent' : 'assignment_notification_sent', [
          'uid' => $uid,
          'note_id' => $note_id,
        ], 'notification');
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_case')->error(
        'Internal notification failed for case @id, user @uid, type @type: @error',
        ['@id' => $case_id, '@uid' => $uid, '@type' => $type, '@error' => get_class($e)]
      );
    }
  }

}
