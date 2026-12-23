<?php

namespace Drupal\Tests\bc_todo_sogo\Unit;

use Drupal\bc_todo_sogo\Service\SogoEvents;
use Drupal\Tests\UnitTestCase;

/**
 * @group bc_todo_sogo
 */
final class SogoEventsTest extends UnitTestCase {

  private function calendar(string $event): string {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Bellcom//SOGo Test//DA\r\n"
      . $event . "END:VCALENDAR\r\n";
  }

  private function windowStart(): \DateTimeImmutable {
    return new \DateTimeImmutable('2026-12-23 00:00:00', new \DateTimeZone('Europe/Copenhagen'));
  }

  private function windowEnd(): \DateTimeImmutable {
    return new \DateTimeImmutable('2027-01-30 00:00:00', new \DateTimeZone('Europe/Copenhagen'));
  }

  public function testMeetingWithLocationAndText(): void {
    $ics = $this->calendar(
      "BEGIN:VEVENT\r\nUID:meeting-1@example.org\r\n"
      . "DTSTART:20261224T090000Z\r\nDTEND:20261224T094500Z\r\n"
      . "SUMMARY:Projektmøde\r\nLOCATION:Mødelokale 2\r\n"
      . "DESCRIPTION:Budget og opfølgning\r\nEND:VEVENT\r\n"
    );
    $result = SogoEvents::parse($ics, $this->windowStart(), $this->windowEnd());
    $this->assertCount(1, $result);
    $meeting = reset($result);
    $this->assertSame('Projektmøde', $meeting['title']);
    $this->assertSame('2026-12-24', $meeting['due']);
    $this->assertSame(45, $meeting['duration']);
    $this->assertStringContainsString('Mødested: Mødelokale 2', $meeting['note']);
    $this->assertStringContainsString('Budget og opfølgning', $meeting['note']);
    $this->assertStringContainsString('24.12.2026 10:00–10:45', $meeting['note']);
  }

  public function testRecurrenceHasUniqueKeys(): void {
    $ics = $this->calendar(
      "BEGIN:VEVENT\r\nUID:daily-1@example.org\r\n"
      . "DTSTART:20261224T090000Z\r\nDTEND:20261224T100000Z\r\n"
      . "RRULE:FREQ=DAILY;COUNT=3\r\nSUMMARY:Dagligt møde\r\nEND:VEVENT\r\n"
    );
    $result = SogoEvents::parse($ics, $this->windowStart(), $this->windowEnd());
    $this->assertCount(3, $result);
    $this->assertCount(3, array_unique(array_keys($result)));
    foreach ($result as $meeting) {
      $this->assertSame(60, $meeting['duration']);
    }
  }

  public function testCancelledMeetingIsNotImported(): void {
    $ics = $this->calendar(
      "BEGIN:VEVENT\r\nUID:cancelled@example.org\r\n"
      . "DTSTART:20261224T090000Z\r\nDTEND:20261224T100000Z\r\n"
      . "SUMMARY:Aflyst\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n"
    );
    $this->assertSame([], SogoEvents::parse($ics, $this->windowStart(), $this->windowEnd()));
  }

  public function testLongMeetingsAreCappedAndExplained(): void {
    $ics = $this->calendar(
      "BEGIN:VEVENT\r\nUID:long-meeting@example.org\r\n"
      . "DTSTART:20261224T090000Z\r\nDTEND:20261224T170000Z\r\n"
      . "SUMMARY:Workshop\r\nEND:VEVENT\r\n"
    );
    $result = SogoEvents::parse($ics, $this->windowStart(), $this->windowEnd());
    $meeting = reset($result);
    $this->assertSame(360, $meeting['duration']);
    $this->assertStringContainsString('mere end 6 timer', $meeting['note']);
  }

  public function testMovedSingleMeetingKeepsKey(): void {
    $icsA = $this->calendar(
      "BEGIN:VEVENT\r\nUID:rescheduled@example.org\r\n"
      . "DTSTART:20261224T090000Z\r\nDTEND:20261224T100000Z\r\n"
      . "SUMMARY:Møde\r\nEND:VEVENT\r\n"
    );
    $icsB = str_replace('20261224T090000Z', '20261226T090000Z',
      str_replace('20261224T100000Z', '20261226T100000Z', $icsA));
    $first = SogoEvents::parse($icsA, $this->windowStart(), $this->windowEnd());
    $second = SogoEvents::parse($icsB, $this->windowStart(), $this->windowEnd());
    $this->assertSame(array_keys($first), array_keys($second));
    $this->assertNotSame(reset($first)['fingerprint'], reset($second)['fingerprint']);
  }

}
