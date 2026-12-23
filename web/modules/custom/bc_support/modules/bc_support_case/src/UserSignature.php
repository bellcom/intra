<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * The optional plain-text support signature of each Drupal staff account.
 */
final class UserSignature {

  private const KEY = 'reply_signature';
  private const MAX_LENGTH = 2000;

  public static function normalize(string $signature): string {
    $signature = str_replace(["\r\n", "\r"], "\n", $signature);
    return mb_substr(trim($signature), 0, self::MAX_LENGTH);
  }

  public static function get(int $uid): string {
    if ($uid < 1) {
      return '';
    }
    return self::normalize((string) (\Drupal::service('user.data')
      ->get('bc_support_case', $uid, self::KEY) ?? ''));
  }

  public static function save(int $uid, string $signature): void {
    if ($uid < 1) {
      throw new \InvalidArgumentException('A saved Drupal user is required.');
    }
    $signature = self::normalize($signature);
    if ($signature === '') {
      \Drupal::service('user.data')->delete('bc_support_case', $uid, self::KEY);
    }
    else {
      \Drupal::service('user.data')->set('bc_support_case', $uid, self::KEY, $signature);
    }
  }

}
