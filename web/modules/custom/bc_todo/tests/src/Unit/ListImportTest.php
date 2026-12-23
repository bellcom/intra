<?php

namespace Drupal\Tests\bc_todo\Unit;

use Drupal\bc_todo\Service\ListImport;
use Drupal\Tests\UnitTestCase;

/**
 * @group bc_todo
 */
final class ListImportTest extends UnitTestCase {

  public function testLegacyCsv(): void {
    $csv = "Completed,Priority,Task,Notes,Tags,Due,DateCreated,DateCompleted\n"
      . "0,2,\"Opgave, med komma\",Bemærkning,\"drift,test\",,2025-12-17 16:19:13 +0100,\n"
      . "1,-1,Afsluttet,,,2026-01-03,2025-12-15 12:00:00 +0100,2025-12-16 12:00:00 +0100\n";
    $rows = ListImport::csv($csv);
    $this->assertCount(2, $rows);
    $this->assertSame('Opgave, med komma', $rows[0]['title']);
    $this->assertSame('Bemærkning', $rows[0]['note']);
    $this->assertSame('drift,test', $rows[0]['tags']);
    $this->assertSame(2, $rows[0]['prio']);
    $this->assertSame(0, $rows[0]['compl']);
    $this->assertSame(1765984753, $rows[0]['created']);
    $this->assertSame('2026-01-03', $rows[1]['duedate']);
    $this->assertSame(1, $rows[1]['compl']);
    $this->assertGreaterThan(0, $rows[1]['completed']);
  }

  public function testFaciendoCsvAndBom(): void {
    $csv = "\xEF\xBB\xBF" . "Titel;Bemærkning;Tags;Prioritet;Deadline;Afsluttet;Oprettet;Ændret\n"
      . "\"'=FORMULA()\";\"''test\";drift;1;;Nej;2025-12-17T15:19:13+00:00;2025-12-18T15:19:13+00:00\n";
    $rows = ListImport::csv($csv);
    $this->assertCount(1, $rows);
    $this->assertSame('=FORMULA()', $rows[0]['title']);
    $this->assertSame("''test", $rows[0]['note']);
    $this->assertSame(1, $rows[0]['prio']);
    $this->assertGreaterThan($rows[0]['created'], $rows[0]['changed']);
  }

  public function testFaciendoCsvWithDuration(): void {
    $csv = "Titel;Bemærkning;Tags;Prioritet;Tid;Deadline;Afsluttet;Oprettet;Ændret\n"
      . "Kort opgave;;;0;0.15;;Nej;;\n"
      . "Lang opgave;;;1;6.00;2027-01-03;Nej;;\n";
    $rows = ListImport::csv($csv);
    $this->assertCount(2, $rows);
    $this->assertSame(15, $rows[0]['duration_minutes']);
    $this->assertSame(360, $rows[1]['duration_minutes']);
  }

  public function testRejectsDurationOverSixHours(): void {
    $csv = "Titel;Bemærkning;Tags;Prioritet;Tid;Deadline;Afsluttet;Oprettet;Ændret\n"
      . "For lang;;;0;6.15;;Nej;;\n";
    $this->expectException(\InvalidArgumentException::class);
    ListImport::csv($csv);
  }

  public function testInvalidRowRejectsWholeFile(): void {
    $csv = "Completed,Priority,Task,Notes,Tags,Due,DateCreated,DateCompleted\n"
      . "0,0,Valid,,,,,\n"
      . "0,99,Invalid,,,,,\n";
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('række 3');
    ListImport::csv($csv);
  }

  public function testRejectsUnknownHeaders(): void {
    $this->expectException(\InvalidArgumentException::class);
    ListImport::csv("foo,bar\nfirst,second\n");
  }

}
