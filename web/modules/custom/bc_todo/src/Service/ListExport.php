<?php

namespace Drupal\bc_todo\Service;

/**
 * Export plain task data. Access is enforced by TodoRepository and the route.
 */
final class ListExport {

  private static function csvCell(string $value): string {
    // Prevent action/formula evaluation by spreadsheet applications.
    return preg_match('/^(?:\s*[=+\-@]|[\t\r\n])/u', $value) ? "'" . $value : $value;
  }

  public static function csv(array $tasks): string {
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, ['Titel', 'Bemærkning', 'Tags', 'Prioritet', 'Tid', 'Deadline', 'Afsluttet', 'Oprettet', 'Ændret'], ';', '"', '');
    foreach ($tasks as $task) {
      fputcsv($stream, [
        self::csvCell((string) $task['title']),
        self::csvCell((string) $task['note']),
        self::csvCell((string) $task['tags']),
        (int) $task['prio'],
        (int) ($task['duration_minutes'] ?? 0) > 0
          ? sprintf('%d.%02d', intdiv((int) $task['duration_minutes'], 60), (int) $task['duration_minutes'] % 60)
          : '',
        (string) $task['duedate'],
        (int) $task['compl'] ? 'Ja' : 'Nej',
        gmdate('c', (int) $task['created']),
        gmdate('c', (int) $task['changed']),
      ], ';', '"', '');
    }
    rewind($stream);
    $content = stream_get_contents($stream);
    fclose($stream);
    return $content;
  }

  private static function icalText(string $text): string {
    return str_replace(["\\", ";", ",", "\r\n", "\r", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], $text);
  }

  private static function fold(string $line): string {
    $parts = [];
    $limit = 75;
    while (strlen($line) > $limit) {
      $part = mb_strcut($line, 0, $limit, 'UTF-8');
      $parts[] = $part;
      $line = substr($line, strlen($part));
      $limit = 74;
    }
    $parts[] = $line;
    return implode("\r\n ", $parts);
  }

  public static function ical(array $tasks, string $site): string {
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Bellcom//BC Todo//DA', 'CALSCALE:GREGORIAN'];
    foreach ($tasks as $task) {
      $lines[] = 'BEGIN:VTODO';
      $lines[] = 'UID:bc-todo-' . (int) $task['id'] . '@' . $site;
      $lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z', (int) $task['changed']);
      $lines[] = 'SUMMARY:' . self::icalText((string) $task['title']);
      $lines[] = 'DESCRIPTION:' . self::icalText((string) $task['note']);
      if ($task['tags'] !== '') {
        $lines[] = 'CATEGORIES:' . implode(',', array_map([self::class, 'icalText'], explode(',', $task['tags'])));
      }
      if ($task['duedate'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $task['duedate'])) {
        $lines[] = 'DUE;VALUE=DATE:' . str_replace('-', '', $task['duedate']);
      }
      $lines[] = 'PRIORITY:' . match ((int) $task['prio']) { 2 => 1, 1 => 3, -1 => 9, default => 5 };
      $lines[] = 'STATUS:' . ((int) $task['compl'] ? 'COMPLETED' : 'NEEDS-ACTION');
      if ((int) $task['compl'] && (int) $task['completed']) {
        $lines[] = 'COMPLETED:' . gmdate('Ymd\THis\Z', (int) $task['completed']);
      }
      $lines[] = 'END:VTODO';
    }
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
  }

  private static function xml(string $text): string {
    $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  public static function rss(array $list, array $tasks, string $url): string {
    $link = self::xml($url);
    $name = self::xml((string) $list['name']);
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
      '<rss version="2.0"><channel><title>' . $name . '</title><link>' . $link .
      '</link><description>BC Todo - fælles opgaver</description>';
    foreach ($tasks as $task) {
      $description = (string) $task['note'];
      $xml .= '<item><title>' . self::xml((string) $task['title']) . '</title><link>' . $link .
        '</link><guid isPermaLink="false">' . self::xml($url . '#task-' . (int) $task['id']) .
        '</guid><description>' . self::xml(htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</description><pubDate>' .
        gmdate(DATE_RSS, (int) $task['changed']) . '</pubDate></item>';
    }
    return $xml . '</channel></rss>';
  }

}
