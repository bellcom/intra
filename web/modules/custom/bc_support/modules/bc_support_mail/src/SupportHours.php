<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

/**
 * Deterministic weekly support coverage in Europe/Copenhagen.
 *
 * One line per weekday: ISO weekday (1=Monday ... 7=Sunday), equals sign,
 * opening and closing times. Example: 1=08:00-16:00.
 * Missing days are unstaffed. Invalid schedules are rejected by the form.
 */
final class SupportHours {

  public static function parse(string $schedule): array {
    $days = [];
    foreach (preg_split('/\r?\n/', trim($schedule)) ?: [] as $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      if (!preg_match('/^([1-7])\s*=\s*([01]\d|2[0-3]):([0-5]\d)\s*-\s*([01]\d|2[0-3]):([0-5]\d)$/D', $line, $m)) {
        throw new \InvalidArgumentException('Ugyldig bemandingsplan. Brug f.eks. 1=08:00-16:00.');
      }
      $day = (int) $m[1];
      $start = (int) $m[2] * 60 + (int) $m[3];
      $end = (int) $m[4] * 60 + (int) $m[5];
      if ($start >= $end || isset($days[$day])) {
        throw new \InvalidArgumentException('Bemandingsplanen har dubletter eller ugyldigt tidsinterval.');
      }
      $days[$day] = [$start, $end];
    }
    return $days;
  }

  /**
   * @return array{staffed: bool, next: string}
   */
  public static function status(int $timestamp, string $schedule): array {
    $days = self::parse($schedule);
    if (!$days) {
      throw new \InvalidArgumentException('Bemandingsplanen er tom.');
    }
    $zone = new \DateTimeZone('Europe/Copenhagen');
    $now = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
    $weekday = (int) $now->format('N');
    $minute = (int) $now->format('G') * 60 + (int) $now->format('i');
    $range = $days[$weekday] ?? NULL;
    if ($range && $minute >= $range[0] && $minute < $range[1]) {
      return ['staffed' => TRUE, 'next' => ''];
    }
    $names = [1 => 'mandag', 2 => 'tirsdag', 3 => 'onsdag', 4 => 'torsdag',
      5 => 'fredag', 6 => 'lørdag', 7 => 'søndag'];
    for ($offset = 0; $offset <= 7; $offset++) {
      $date = $now->setTime(12, 0)->modify('+' . $offset . ' days');
      $day = (int) $date->format('N');
      if (!isset($days[$day])) {
        continue;
      }
      $start = $days[$day][0];
      if ($offset === 0 && $minute >= $start) {
        continue;
      }
      $hour = intdiv($start, 60);
      $minutes = $start % 60;
      $next = $date->setTime($hour, $minutes);
      return [
        'staffed' => FALSE,
        'next' => $names[$day] . ' den ' . $next->format('d-m-Y') . ' kl. ' . $next->format('H:i'),
      ];
    }
    throw new \LogicException('Kan ikke beregne næste bemandingstid.');
  }

}
