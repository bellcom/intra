<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Controller;

use Drupal\bc_support_case\StaffNotifications;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Small authenticated employee autocomplete for internal notes.
 */
final class MentionController {

  public function search(): JsonResponse {
    $q = trim((string) \Drupal::request()->query->get('q', ''));
    $matches = [];
    foreach (StaffNotifications::employees() as $user) {
      $name = (string) $user->getAccountName();
      $label = (string) $user->getDisplayName();
      if ($q !== '' && !str_contains(mb_strtolower($name . ' ' . $label), mb_strtolower($q))) {
        continue;
      }
      // Notify by the unique Drupal account name, not a mutable display name.
      $matches[] = ['name' => $name, 'label' => $label];
    }
    usort($matches, static fn(array $a, array $b) =>
      strcasecmp($a['label'], $b['label']));
    $result = new JsonResponse(array_slice($matches, 0, 12));
    $result->headers->set('Cache-Control', 'private, no-store');
    return $result;
  }

}
