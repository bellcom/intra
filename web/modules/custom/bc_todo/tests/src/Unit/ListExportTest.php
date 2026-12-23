<?php

namespace Drupal\Tests\bc_todo\Unit;

use Drupal\bc_todo\Service\ListExport;
use Drupal\Tests\UnitTestCase;

/**
 * @group bc_todo
 */
final class ListExportTest extends UnitTestCase {

  public function testExports(): void {
    $task = [
      'id' => 42,
      'title' => '=HYPERLINK("https://example.com")',
      'note' => "Ændring, møde; <script>alert(1)</script>\nDESCRIPTION:tekst",
      'tags' => 'drift,projekt',
      'prio' => 2,
      'duration_minutes' => 45,
      'duedate' => '2027-01-03',
      'compl' => 0,
      'created' => 1700000000,
      'changed' => 1700000001,
      'completed' => 0,
    ];
    $csv = ListExport::csv([$task]);
    $this->assertStringContainsString("'=HYPERLINK", $csv);
    $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
    $this->assertStringContainsString('Prioritet;Tid;Deadline', $csv);
    $this->assertStringContainsString(';0.45;2027-01-03', $csv);
    $ical = ListExport::ical([$task], 'test');
    $this->assertStringContainsString('BEGIN:VTODO', $ical);
    $this->assertStringContainsString('DUE;VALUE=DATE:20270103', $ical);
    $this->assertStringContainsString('PRIORITY:1', $ical);
    $unfolded = str_replace("\r\n ", '', $ical);
    $this->assertStringContainsString('møde\;', $unfolded);
    $this->assertStringContainsString('\\nDESCRIPTION:tekst', $unfolded);
    foreach (explode("\r\n", $ical) as $line) {
      $this->assertLessThanOrEqual(75, strlen($line));
    }
    $rss = ListExport::rss(['name' => 'Fælles & opgaver'], [$task], 'https://example.com/todo?list=1');
    $this->assertStringContainsString('Fælles &amp; opgaver', $rss);
    $this->assertStringNotContainsString('<script>', $rss);
    $this->assertStringContainsString('&amp;lt;script&amp;gt;', $rss);
  }

}
