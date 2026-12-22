<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * Exact-address authorization for customer-visible outbound replies.
 *
 * Recipient matching is case-insensitive, never substring-based. The caller
 * must separately verify mailbox ownership and case ownership.
 */
final class ReplyAudience {

  public static function includes(string $to, ?string $cc, string $address): bool {
    $address = strtolower(trim($address));
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
      return FALSE;
    }
    foreach (array_merge([$to], preg_split('/[,;]+/', $cc ?? '') ?: []) as $candidate) {
      if (strtolower(trim($candidate)) === $address) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
