<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

/**
 * Delete a complete BC Support case with its case-owned private uploads.
 *
 * Files embedded as links to public:// or in other Drupal content are not
 * exclusively owned by BC Support and are deliberately left untouched.
 */
final class CaseDeletion {

  /**
   * Case-owned data, deleted before the parent ticket.
   */
  public static function relatedTables(): array {
    return [
      'bc_support_case_reply_file' => 'case_id',
      'bc_support_case_follower' => 'case_id',
      'bc_support_case_todo' => 'case_id',
      'bc_support_billing' => 'case_id',
      'bc_support_mail_image' => 'case_id',
      'bc_support_mail_file' => 'case_id',
      'bc_support_mail_message' => 'case_id',
      'bc_support_case_message' => 'case_id',
      'bc_support_case_activity' => 'case_id',
    ];
  }

  /**
   * Show the scope of deletion before confirmation.
   */
  public static function counts(int $id): array {
    $db = \Drupal::database();
    $counts = [];
    foreach (self::relatedTables() as $table => $column) {
      $counts[$table] = $id > 0 && $db->schema()->tableExists($table)
        ? (int) $db->select($table, 't')
          ->condition($column, $id)->countQuery()->execute()->fetchField()
        : 0;
    }
    return $counts;
  }

  /**
   * Delete all BC Support records for a case in one DB transaction.
   */
  public static function delete(int $id): void {
    if ($id < 1) {
      throw new \RuntimeException('Ugyldigt sagsnummer.');
    }
    $db = \Drupal::database();
    $schema = $db->schema();
    if (!$schema->tableExists('bc_support_case')) {
      throw new \RuntimeException('BC Support-sagstabellen mangler.');
    }
    foreach (self::relatedTables() as $table => $column) {
      if ($schema->tableExists($table) && !$schema->fieldExists($table, $column)) {
        throw new \RuntimeException('Ugyldigt dataskema i ' . $table);
      }
    }
    // Invoiced financial records must not disappear as a side effect of
    // deleting the ticket. Reopen/reconcile billing explicitly first.
    if ($schema->tableExists('bc_support_billing')) {
      $invoiced = $db->select('bc_support_billing', 'b')
        ->fields('b', ['status'])
        ->condition('case_id', $id)->execute()->fetchField();
      if ($invoiced === 'invoiced') {
        throw new \RuntimeException('Fakturerede supportsager kan ikke slettes. Bevar faktureringshistorikken.');
      }
    }
    $transaction = $db->startTransaction();
    try {
      $exists = $db->select('bc_support_case', 'c')
        ->fields('c', ['id'])
        ->condition('id', $id)->execute()->fetchField();
      if (!$exists) {
        throw new \RuntimeException('Supportsagen findes ikke længere.');
      }
      foreach (self::relatedTables() as $table => $column) {
        if ($schema->tableExists($table)) {
          $db->delete($table)->condition($column, $id)->execute();
        }
      }
      if ((int) $db->delete('bc_support_case')->condition('id', $id)->execute() !== 1) {
        throw new \RuntimeException('Supportsagen kunne ikke slettes.');
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);

    \Drupal::state()->delete('bc_support_mail.recipients.' . $id);
    $demo = \Drupal::state()->get('bc_support_demo.cases', []);
    if (is_array($demo) && in_array($id, array_map('intval', $demo), TRUE)) {
      \Drupal::state()->set('bc_support_demo.cases', array_values(array_filter(
        $demo, static fn($value): bool => (int) $value !== $id
      )));
    }
    CaseActivity::invalidate($id);
    \Drupal::logger('bc_support_case')->notice(
      'Support case @id permanently deleted by UID @uid.',
      ['@id' => $id, '@uid' => (int) \Drupal::currentUser()->id()]
    );
  }

}
