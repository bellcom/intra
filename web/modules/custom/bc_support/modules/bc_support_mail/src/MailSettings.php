<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\Core\Site\Settings;

/**
 * Effective mail configuration with optional, read-only site overrides.
 */
final class MailSettings {

  public static function get(string $key): mixed {
    $legacy = Settings::get('bc_support_mail', []);
    if ($key === 'enabled' && Settings::get('bc_support_mail_enabled', NULL) !== NULL) {
      return Settings::get('bc_support_mail_enabled');
    }
    if ($key === 'customer_invites_enabled' && Settings::get('bc_support_customer_invites_enabled', NULL) !== NULL) {
      return Settings::get('bc_support_customer_invites_enabled');
    }
    if (is_array($legacy) && array_key_exists($key, $legacy)) {
      return $legacy[$key];
    }
    if ($key === 'password') {
      return \Drupal::state()->get('bc_support_mail.imap_password', '');
    }
    return \Drupal::config('bc_support_mail.settings')->get($key);
  }

  public static function isLocked(string $key): bool {
    $legacy = Settings::get('bc_support_mail', []);
    if ($key === 'enabled' && Settings::get('bc_support_mail_enabled', NULL) !== NULL) {
      return TRUE;
    }
    if ($key === 'customer_invites_enabled' && Settings::get('bc_support_customer_invites_enabled', NULL) !== NULL) {
      return TRUE;
    }
    if (is_array($legacy) && array_key_exists($key, $legacy)) {
      return TRUE;
    }
    // Passwords from settings.php are handled above as locked overrides.
    if ($key === 'password') {
      return FALSE;
    }

    // Drupal supports $config overrides in settings.php. If the site
    // declares one explicitly, lock it even if its value is unchanged.
    $declared = $GLOBALS['config']['bc_support_mail.settings'] ?? [];
    if (is_array($declared) && array_key_exists($key, $declared)) {
      return TRUE;
    }
    return \Drupal::config('bc_support_mail.settings')->get($key)
      !== \Drupal::configFactory()->getEditable('bc_support_mail.settings')->get($key);
  }

  public static function hasPassword(): bool {
    $password = self::get('password');
    return is_string($password) && $password !== '';
  }

}
