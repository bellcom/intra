<?php

namespace Drupal\bc_todo_sogo\Service;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Parse a CalDAV calendar resource into bounded Faciendo meeting instances.
 */
final class SogoEvents {

  public const MAX_EVENTS = 2000;

  /**
   * @return array<string, array{start: int, title: string, note: string, due: string, duration: int, fingerprint: string}>
   */
  public static function parse(string $ical, \DateTimeImmutable $from, \DateTimeImmutable $until): array {
    $calendar = Reader::read($ical);
    if (!$calendar instanceof VCalendar) {
      throw new \UnexpectedValueException('Kalenderdata er ikke VCALENDAR.');
    }
    $zone = new \DateTimeZone('Europe/Copenhagen');
    $expanded = $calendar->expand($from, $until, $zone);
    $events = [];
    foreach ($expanded->select('VEVENT') as $event) {
      if (!isset($event->UID, $event->DTSTART)) {
        throw new \UnexpectedValueException('Møde uden UID eller starttid.');
      }
      if (isset($event->STATUS) && strtoupper((string) $event->STATUS) === 'CANCELLED') {
        continue;
      }
      // All-day entries have no meeting duration/time.
      if (!$event->DTSTART->hasTime()) {
        continue;
      }
      $start = $event->DTSTART->getDateTime($zone);
      $end = isset($event->DTEND)
        ? $event->DTEND->getDateTime($zone)
        : NULL;
      if (!$end && isset($event->DURATION)) {
        $end = (clone $start)->add(new \DateInterval((string) $event->DURATION));
      }
      if (!$end) {
        $end = clone $start;
      }
      $seconds = $end->getTimestamp() - $start->getTimestamp();
      if ($seconds < 0) {
        throw new \UnexpectedValueException('Møde har ugyldig varighed.');
      }
      if ($end <= $from || $start >= $until) {
        continue;
      }

      $uid = trim((string) $event->UID);
      if ($uid === '') {
        throw new \UnexpectedValueException('Møde uden gyldig UID.');
      }
      // Sabre may expand RRULE instances without RECURRENCE-ID.
      // DTSTART keeps those occurrences distinct and stable across runs;
      // explicit recurrence IDs take precedence for moved exceptions.
      $original = isset($event->{'RECURRENCE-ID'})
        ? (string) $event->{'RECURRENCE-ID'}
        : $start->format('Ymd\THis');
      $key = hash('sha256', $uid . "\x1f" . $original);
      $title = trim((string) ($event->SUMMARY ?? ''));
      if ($title === '') {
        $title = '(Møde uden titel)';
      }
      $title = mb_substr($title, 0, 250);
      $location = trim((string) ($event->LOCATION ?? ''));
      $description = trim((string) ($event->DESCRIPTION ?? ''));
      $startLocal = $start->setTimezone($zone);
      $endLocal = $end->setTimezone($zone);
      $notes = ['Tidspunkt: ' . $startLocal->format('d.m.Y H:i') . '–' . $endLocal->format('H:i')];
      if ($location !== '') {
        $notes[] = 'Mødested: ' . $location;
      }
      if ($description !== '') {
        $notes[] = $description;
      }
      $minutesActual = (int) ceil($seconds / 60);
      if ($minutesActual > 360) {
        $notes[] = 'Bemærk: Mødet varer mere end 6 timer. Faciendo viser højst 6.00.';
      }
      $note = mb_substr(implode("\n\n", $notes), 0, 20000);
      $result = [
        'start' => $start->getTimestamp(),
        'title' => $title,
        'note' => $note,
        'due' => $startLocal->format('Y-m-d'),
        'duration' => min(360, $minutesActual),
      ];
      $result['fingerprint'] = hash('sha256', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
      if (isset($events[$key])) {
        throw new \UnexpectedValueException('Gentaget kalenderforekomst (UID).');
      }
      $events[$key] = $result;
      if (count($events) > self::MAX_EVENTS) {
        throw new \UnexpectedValueException('For mange møder. Vælg færre måneder.');
      }
    }
    return $events;
  }

}
