<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Immutable, random, human-readable public references for support cases.
 */
final class CaseReference {

  public static function forId(int $id): string {
    if ($id < 1) {
      throw new \InvalidArgumentException('Invalid support case ID.');
    }
    $db = \Drupal::database();
    if (!$db->schema()->fieldExists('bc_support_case', 'reference')) {
      throw new \RuntimeException('Support case reference database update is missing.');
    }
    $stored = $db->select('bc_support_case', 'c')
      ->fields('c', ['reference'])->condition('id', $id)
      ->execute()->fetchField();
    if ($stored === FALSE) {
      throw new \RuntimeException('Support case not found.');
    }
    if (is_string($stored) && $stored !== '') {
      return $stored;
    }
    for ($attempt = 0; $attempt < 20; $attempt++) {
      $letters = '';
      for ($i = 0; $i < 3; $i++) {
        $letters .= chr(random_int(65, 90));
      }
      $candidate = sprintf('%s-%03d-%05d', $letters, random_int(0, 999), random_int(0, 99999));
      try {
        $db->update('bc_support_case')->fields(['reference' => $candidate])
          ->condition('id', $id)->isNull('reference')->execute();
      }
      catch (IntegrityConstraintViolationException $e) {
        continue;
      }
      $stored = $db->select('bc_support_case', 'c')
        ->fields('c', ['reference'])->condition('id', $id)
        ->execute()->fetchField();
      if (is_string($stored) && $stored !== '') {
        return $stored;
      }
    }
    throw new \RuntimeException('Could not allocate a unique case reference.');
  }

  /**
   * Finds a case by new reference or legacy BC-number.
   *
   * This identifies the case only; mail sender verification remains mandatory.
   */
  public static function caseIdFromSubject(string $subject): int {
    $db = \Drupal::database();
    if (preg_match('/\[([A-Z]{3}-[0-9]{3}-[0-9]{5})\]/i', $subject, $match)
      && $db->schema()->fieldExists('bc_support_case', 'reference')) {
      return (int) ($db->select('bc_support_case', 'c')->fields('c', ['id'])
        ->condition('reference', strtoupper($match[1]))->execute()->fetchField() ?: 0);
    }
    if (preg_match('/\[BC-([0-9]+)\]/i', $subject, $match)) {
      return (int) ($db->select('bc_support_case', 'c')->fields('c', ['id'])
        ->condition('id', (int) $match[1])->execute()->fetchField() ?: 0);
    }
    return 0;
  }

}
