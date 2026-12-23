<?php

namespace Drupal\bc_todo\Service;

/**
 * Parse both original myTinyTodo and BC Todo CSV exports.
 *
 * The parser has no database side effects. An invalid row rejects the entire
 * file before any task can be inserted.
 */
final class ListImport {

  public const MAX_BYTES = 2097152;
  public const MAX_ROWS = 1000;

  /**
   * @return array<int, array<string, int|string|null>>
   */
  public static function csv(string $content): array {
    if ($content === '' || strlen($content) > self::MAX_BYTES ||
        !mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
      throw new \InvalidArgumentException('CSV-filen er tom, for stor eller har ugyldig UTF-8.');
    }
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $stream = fopen('php://temp', 'w+b');
    if ($stream === FALSE) {
      throw new \RuntimeException('Kunne ikke behandle CSV-filen.');
    }
    try {
      fwrite($stream, $content);
      rewind($stream);
      $headLine = fgets($stream);
      if ($headLine === FALSE) {
        throw new \InvalidArgumentException('CSV-filen mangler kolonneoverskrifter.');
      }
      $legacy = ['Completed', 'Priority', 'Task', 'Notes', 'Tags', 'Due', 'DateCreated', 'DateCompleted'];
      $current = ['Titel', 'Bemærkning', 'Tags', 'Prioritet', 'Deadline', 'Afsluttet', 'Oprettet', 'Ændret'];
      $currentWithTime = ['Titel', 'Bemærkning', 'Tags', 'Prioritet', 'Tid', 'Deadline', 'Afsluttet', 'Oprettet', 'Ændret'];
      $delimiter = str_contains($headLine, "\t") ? "\t" : (str_contains($headLine, ';') ? ';' : ',');
      rewind($stream);
      $header = fgetcsv($stream, 0, $delimiter, '"', '');
      $header = array_map('trim', $header ?: []);
      if ($header === $legacy) {
        $mode = 'legacy';
      }
      elseif ($header === $current || $header === $currentWithTime) {
        $mode = 'current';
      }
      else {
        throw new \InvalidArgumentException('Ukendt CSV-format. Eksportér listen som CSV fra myTinyTodo eller Faciendo.');
      }

      $tasks = [];
      $number = 1;
      while (($columns = fgetcsv($stream, 0, $delimiter, '"', '')) !== FALSE) {
        $number++;
        if ($columns === [NULL] || $columns === ['']) {
          continue;
        }
        if (count($columns) !== count($header)) {
          throw new \InvalidArgumentException("CSV-række $number har forkert antal felter.");
        }
        if (count($tasks) >= self::MAX_ROWS) {
          throw new \InvalidArgumentException('Der kan højst importeres 1000 opgaver ad gangen.');
        }
        $row = array_combine($header, $columns);
        if ($mode === 'legacy') {
          $title = (string) $row['Task'];
          $note = (string) $row['Notes'];
          $tags = (string) $row['Tags'];
          $priority = (string) $row['Priority'];
          $due = (string) $row['Due'];
          $completed = (string) $row['Completed'];
          $created = (string) $row['DateCreated'];
          $changed = $created;
          $completedAt = (string) $row['DateCompleted'];
          $duration = '';
        }
        else {
          $title = (string) $row['Titel'];
          $note = (string) $row['Bemærkning'];
          $tags = (string) $row['Tags'];
          $priority = (string) $row['Prioritet'];
          $due = (string) $row['Deadline'];
          $completed = (string) $row['Afsluttet'];
          $created = (string) $row['Oprettet'];
          $changed = (string) $row['Ændret'];
          $completedAt = '';
          $duration = (string) ($row['Tid'] ?? '');
          // The Faciendo export prefixes dangerous spreadsheet formulas with
          // an apostrophe. Remove only that explicitly generated prefix.
          foreach (['title', 'note', 'tags'] as $field) {
            if (preg_match('/^\'(?=\s*[=+\-@]|\t|\r|\n)/u', $$field)) {
              $$field = substr($$field, 1);
            }
          }
        }
        if (trim($title) === '' || mb_strlen($title) > 250 ||
            mb_strlen($note) > 20000 || mb_strlen($tags) > 600) {
          throw new \InvalidArgumentException("Ugyldig titel, bemærkning eller tags på række $number.");
        }
        if (!in_array($priority, ['-1', '0', '1', '2'], TRUE)) {
          throw new \InvalidArgumentException("Ugyldig prioritet på række $number.");
        }
        $status = match ($completed) {
          '0', 'Nej' => 0,
          '1', 'Ja' => 1,
          default => throw new \InvalidArgumentException("Ugyldig afslutningsstatus på række $number."),
        };
        $due = trim($due);
        if ($due !== '') {
          $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $due);
          if (!$date || $date->format('Y-m-d') !== $due) {
            throw new \InvalidArgumentException("Ugyldig deadline på række $number.");
          }
        }
        // H.MM means hours and minutes rather than decimal hours.
        $duration = trim($duration);
        if ($duration === '') {
          $durationMinutes = 0;
        }
        elseif (preg_match('/^([0-6])(?:[.,]([0-5][0-9]))?$/', $duration, $timeMatch)) {
          $durationMinutes = (int) $timeMatch[1] * 60 + (int) ($timeMatch[2] ?? 0);
          if ($durationMinutes > 360) {
            throw new \InvalidArgumentException("Tid må højst være 6.00 på række $number.");
          }
        }
        else {
          throw new \InvalidArgumentException("Ugyldig tidsangivelse på række $number.");
        }
        $createdTime = self::timestamp($created, $number);
        $changedTime = self::timestamp($changed, $number);
        $completedTime = self::timestamp($completedAt, $number);
        $tasks[] = [
          'title' => $title,
          'note' => $note,
          'tags' => $tags,
          'prio' => (int) $priority,
          'duration_minutes' => $durationMinutes,
          'duedate' => $due === '' ? NULL : $due,
          'compl' => $status,
          'created' => $createdTime,
          'changed' => $changedTime ?: $createdTime,
          'completed' => $status ? $completedTime : 0,
        ];
      }
      if (!$tasks) {
        throw new \InvalidArgumentException('CSV-filen indeholder ingen opgaver.');
      }
      return $tasks;
    }
    finally {
      fclose($stream);
    }
  }

  private static function timestamp(string $value, int $row): int {
    $value = trim($value);
    if ($value === '') {
      return 0;
    }
    try {
      $date = new \DateTimeImmutable($value);
      $unix = $date->getTimestamp();
      if ($unix < 0 || $unix > 4294967295) {
        throw new \Exception('Dato uden for gyldigt interval.');
      }
      return $unix;
    }
    catch (\Throwable) {
      throw new \InvalidArgumentException("Ugyldig dato på række $row.");
    }
  }

}
