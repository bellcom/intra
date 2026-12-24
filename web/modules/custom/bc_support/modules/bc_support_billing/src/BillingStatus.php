<?php

declare(strict_types=1);

namespace Drupal\bc_support_billing;

use Drupal\bc_support_case\CaseActivity;
use Drupal\Core\Session\AccountInterface;

/**
 * Changes only billing status; never edits estimates or billable hours.
 */
final class BillingStatus {

  public const LABELS = [
    'open' => 'Ikke klar',
    'ready' => 'Klar til fakturering',
    'invoiced' => 'Faktureret',
  ];

  /**
   * Apply a status transition, refusing stale or unauthorized updates.
   *
   * @return bool
   *   TRUE if changed; FALSE if the status was already identical.
   */
  public static function change(int $case_id, string $next, string $expected, AccountInterface $account): bool {
    if (!$account->hasPermission('manage bc support cases')
      || !$account->hasPermission('edit bc support billing')) {
      throw new \RuntimeException('Du har ikke adgang til at ændre fakturering.');
    }
    if (!isset(self::LABELS[$next]) || !isset(self::LABELS[$expected])) {
      throw new \InvalidArgumentException('Ugyldig faktureringsstatus.');
    }
    $can_close = $account->hasPermission('close bc support billing');
    if (($next === 'invoiced' || $expected === 'invoiced') && !$can_close) {
      throw new \RuntimeException('Kun en faktureringsansvarlig kan afslutte eller genåbne fakturering.');
    }
    $name = 'bc_support_billing.' . $case_id;
    $lock = \Drupal::lock();
    if (!$lock->acquire($name, 30)) {
      throw new \RuntimeException('Sagen bliver allerede ændret af en anden bruger.');
    }
    try {
      $db = \Drupal::database();
      $record = $db->select('bc_support_billing', 'b')
        ->fields('b', ['billable', 'billing_minutes', 'status', 'invoiced_at'])
        ->condition('case_id', $case_id)->execute()->fetchObject();
      $current = (string) ($record->status ?? 'open');
      if ($current !== $expected) {
        throw new \RuntimeException('Status er ændret af en anden bruger. Genindlæs rapporten.');
      }
      if ($next === $current) {
        return FALSE;
      }
      if (!$record) {
        throw new \RuntimeException('Åbn først faktureringen på supportsagen og registrér timer.');
      }
      if ($next !== 'open' && ((int) $record->billable !== 1
        || (int) $record->billing_minutes < 1)) {
        throw new \RuntimeException('Sagen skal være fakturerbar og have registrerede timer.');
      }
      $now = \Drupal::time()->getRequestTime();
      $fields = [
        'status' => $next,
        'invoiced_at' => $next === 'invoiced'
          ? ($current === 'invoiced' ? $record->invoiced_at : $now)
          : NULL,
        'changed' => $now,
        'changed_uid' => (int) $account->id(),
      ];
      $transaction = $db->startTransaction();
      try {
        $db->update('bc_support_billing')->fields($fields)
          ->condition('case_id', $case_id)->execute();
        CaseActivity::log($case_id, 'billing_status_changed', [
          'from' => $current,
          'to' => $next,
          'invoiced_at' => $fields['invoiced_at'],
        ]);
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        \Drupal::logger('bc_support_billing')->error(
          'Report billing status save failed for case @id (@type).',
          ['@id' => $case_id, '@type' => get_class($e)]
        );
        throw new \RuntimeException('Faktureringsstatus kunne ikke gemmes.', 0, $e);
      }
      CaseActivity::invalidate($case_id);
      return TRUE;
    }
    finally {
      $lock->release($name);
    }
  }

}
