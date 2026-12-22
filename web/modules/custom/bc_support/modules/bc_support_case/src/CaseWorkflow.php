<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * Canonical ticket statuses and priorities for all staff views.
 *
 * Resolved is not active: it belongs with closed tickets in archive views.
 */
final class CaseWorkflow {

  public const ACTIVE = ['open', 'in_progress', 'waiting', 'on_hold'];
  public const FINISHED = ['resolved', 'closed'];

  public static function statuses(): array {
    return [
      'open' => t('Åben'),
      'in_progress' => t('Under behandling'),
      'waiting' => t('Afventer kunde'),
      'on_hold' => t('On hold'),
      'resolved' => t('Løst'),
      'closed' => t('Lukket'),
    ];
  }

  public static function priorities(): array {
    return [
      'low' => t('Lav'),
      'normal' => t('Normal'),
      'high' => t('Høj'),
      'urgent' => t('Kritisk'),
    ];
  }

  public static function isActive(string $status): bool {
    return in_array($status, self::ACTIVE, TRUE);
  }

}
