<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\user\Entity\User;

/**
 * Explicit email ownership verification for pending customer accounts.
 */
final class CustomerIdentity {

  private const LIFETIME = 86400;

  /**
   * Send a single-use activation link to an existing pending support customer.
   *
   * Returns FALSE on mail-delivery failure. Does not activate the account.
   */
  public static function invite(User $user): bool {
    if (MailSettings::get('customer_invites_enabled') !== TRUE) {
      throw new \RuntimeException('Customer invitations are disabled in BC Support configuration.');
    }
    if (!$user->hasRole('bc_support_customer') || $user->isActive()
      || !$user->id() || !filter_var($user->getEmail(), FILTER_VALIDATE_EMAIL)
      || strcasecmp($user->getAccountName(), $user->getEmail()) !== 0) {
      throw new \RuntimeException('The user is not an eligible pending support customer.');
    }
    $uid = (int) $user->id();

    // One pending invitation per account, and a 10-minute send throttle.
    $state = \Drupal::state();
    $record = $state->get('bc_support_mail.activation.' . $uid, []);
    $now = \Drupal::time()->getRequestTime();
    if (!empty($record['sent']) && $record['sent'] > $now - 600) {
      throw new \RuntimeException('An activation invitation was sent recently.');
    }

    $token = bin2hex(random_bytes(32));
    $url = \Drupal\Core\Url::fromRoute('bc_support_mail.activate', [
      'uid' => $uid,
      'token' => $token,
    ], ['absolute' => TRUE])->toString();
    // Persist the token before dispatch so a synchronously delivered link
    // can be validated immediately. Delete it if transport rejects the mail.
    $state->set('bc_support_mail.activation.' . $uid, [
      'hash' => hash('sha256', $token),
      'expires' => $now + self::LIFETIME,
      'sent' => $now,
      'mail' => strtolower($user->getEmail()),
    ]);
    try {
      $result = \Drupal::service('plugin.manager.mail')->mail(
        'bc_support_mail',
        'customer_activation',
        $user->getEmail(),
        $user->getPreferredLangcode(),
        ['activation_url' => $url],
        NULL,
        TRUE
      );
    }
    catch (\Throwable $e) {
      // A transport exception must not leave the user throttled with a
      // token that was never accepted for delivery.
      $state->delete('bc_support_mail.activation.' . $uid);
      throw $e;
    }

    if (empty($result['result'])) {
      $state->delete('bc_support_mail.activation.' . $uid);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Check a pending customer's invitation without consuming it.
   */
  public static function validInvitation(int $uid, string $token): bool {
    $user = User::load($uid);
    if (!$user || $user->isActive() || !$user->hasRole('bc_support_customer')) {
      return FALSE;
    }
    $record = \Drupal::state()->get('bc_support_mail.activation.' . $uid, []);
    $now = \Drupal::time()->getRequestTime();
    return !empty($record['hash'])
      && !empty($record['expires'])
      && $record['expires'] >= $now
      && !empty($record['mail'])
      && hash_equals((string) $record['mail'], strtolower($user->getEmail()))
      && hash_equals((string) $record['hash'], hash('sha256', $token));
  }

  /**
   * Verify invitation and save initial password, then activate the account.
   *
   * The token alone is insufficient: the password is supplied by its
   * recipient through the activation form. Never use current logged-in user.
   */
  public static function activate(int $uid, string $token, string $password): bool {
    $lock = \Drupal::lock();
    $lock_name = 'bc_support_mail.activation.' . $uid;
    if (!$lock->acquire($lock_name, 20)) {
      return FALSE;
    }
    try {
      if (!self::validInvitation($uid, $token)) {
        return FALSE;
      }
      $user = User::load($uid);
      if (!$user) {
        return FALSE;
      }
      $user->setPassword($password);
      $user->activate();
      $user->save();
      \Drupal::state()->set('bc_support_mail.verified.' . $uid, strtolower($user->getEmail()));
      \Drupal::state()->delete('bc_support_mail.activation.' . $uid);
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case_list']);
      return TRUE;
    }
    finally {
      $lock->release($lock_name);
    }
  }

  /**
   * Return an ownership-verified email only for an active customer account.
   */
  public static function verifiedEmail(int $uid): ?string {
    $user = User::load($uid);
    if (!$user || !$user->isActive() || !$user->hasRole('bc_support_customer')) {
      return NULL;
    }
    $verified = \Drupal::state()->get('bc_support_mail.verified.' . $uid);
    $email = strtolower($user->getEmail());
    return is_string($verified) && hash_equals($verified, $email) ? $email : NULL;
  }

}
