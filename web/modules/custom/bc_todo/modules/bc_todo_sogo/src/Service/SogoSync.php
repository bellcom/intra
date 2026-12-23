<?php

namespace Drupal\bc_todo_sogo\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;

/**
 * Read-only, per-user SOGo CalDAV synchronizer.
 *
 * The upstream calendar is authoritative only for entries tracked in the map.
 * Unrelated Faciendo tasks are never changed. Failed fetches never delete tasks.
 */
final class SogoSync {

  private const MAX_XML_BYTES = 10000000;
  private const DEFAULT_INTERVAL = 30;

  public function __construct(
    private readonly Connection $database,
    private readonly ClientInterface $http,
    private readonly KeyValueFactoryInterface $keyvalues,
    private readonly StateInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly LoggerChannelFactoryInterface $logger,
    private readonly TimeInterface $time,
  ) {}

  private function store(): \Drupal\Core\KeyValueStore\KeyValueStoreInterface {
    return $this->keyvalues->get('bc_todo_sogo');
  }

  public static function validUrl(string $url): bool {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
      || strtolower((string) ($parts['host'] ?? '')) !== 'sogo.bellcom.dk'
      || (isset($parts['user']) || isset($parts['pass'])) || isset($parts['query']) || isset($parts['fragment'])
      || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
      return FALSE;
    }
    return (bool) preg_match(
      '~^/SOGo/dav/[A-Za-z0-9@._%+-]+/Calendar/[A-Za-z0-9._%-]+/$~D',
      (string) ($parts['path'] ?? ''),
    );
  }

  private function secretKey(): string {
    $path = Settings::get('bc_todo_sogo_key_file', '/etc/bellcom/bc-todo-sogo.key');
    if (!is_string($path) || $path === '' || !is_readable($path)) {
      throw new \RuntimeException('SOGo-krypteringsnøglen er ikke konfigureret på serveren.');
    }
    $key = base64_decode(trim((string) file_get_contents($path)), TRUE);
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
      throw new \RuntimeException('SOGo-krypteringsnøglen er ugyldig.');
    }
    return $key;
  }

  private function encrypt(string $password): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($password, $nonce, $this->secretKey());
    return base64_encode($nonce . $cipher);
  }

  private function decrypt(string $encoded): string {
    $data = base64_decode($encoded, TRUE);
    if ($data === FALSE || strlen($data) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
      throw new \RuntimeException('Ugyldige krypterede kalenderoplysninger.');
    }
    $nonce = substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->secretKey());
    if ($plain === FALSE) {
      throw new \RuntimeException('Kalenderadgangskoden kunne ikke dekrypteres.');
    }
    return $plain;
  }

  public function getSettings(int $uid): array {
    $data = $this->store()->get((string) $uid, []);
    if (!is_array($data)) {
      return [];
    }
    $data['has_password'] = !empty($data['secret']);
    unset($data['secret']);
    $data['last_sync'] = (int) $this->state->get("bc_todo_sogo.last.$uid", 0);
    $data['last_error'] = (string) $this->state->get("bc_todo_sogo.error.$uid", '');
    return $data;
  }

  public function save(int $uid, array $data, string $password = ''): void {
    if (!self::validUrl($data['url'] ?? '')) {
      throw new \InvalidArgumentException('Kun en sikker SOGo CalDAV-kalenderadresse er tilladt.');
    }
    if (!preg_match('/^[^\s:]{1,250}$/', $data['username'] ?? '')) {
      throw new \InvalidArgumentException('Ugyldigt SOGo-brugernavn.');
    }
    $months = (int) ($data['months'] ?? 0);
    $interval = (int) ($data['interval'] ?? 0);
    $list = (int) ($data['list_id'] ?? 0);
    if ($months < 1 || $months > 12 || !in_array($interval, [15, 30, 60, 120], TRUE)) {
      throw new \InvalidArgumentException('Ugyldigt antal måneder eller synkroniseringsinterval.');
    }
    if (!$this->isEligibleDestination($uid, $list)) {
      throw new \InvalidArgumentException('Vælg din egen private liste eller en fælles liste, som er tildelt din Drupal-bruger.');
    }
    $previous = $this->store()->get((string) $uid, []);
    if ($password === '' && empty($previous['secret'])) {
      throw new \InvalidArgumentException('Indtast adgangskoden til SOGo.');
    }
    // Encrypt/validate credentials before touching any existing task mappings.
    $secret = $password !== '' ? $this->encrypt($password) : $previous['secret'];
    $lockKey = "bc_todo_sogo.sync.$uid";
    if (!$this->lock->acquire($lockKey, 90.0)) {
      throw new \RuntimeException('SOGo synkroniserer allerede. Prøv igen, når den er færdig.');
    }
    try {
      if (!$this->isEligibleDestination($uid, $list)) {
        throw new \InvalidArgumentException('Den valgte liste er ikke længere tildelt dig.');
      }
      $transaction = $this->database->startTransaction();
      try {
        $oldList = (int) ($previous['list_id'] ?? 0);
        if ($oldList > 0 && $oldList !== $list) {
          $oldAccessible = $this->isEligibleDestination($uid, $oldList);
          $mapped = $this->database->select('bc_todo_sogo_map', 'm')
            ->fields('m', ['event_key', 'task_id', 'list_id'])
            ->condition('uid', $uid)->execute()->fetchAll(\PDO::FETCH_ASSOC);
          foreach ($mapped as $row) {
            if ((int) $row['list_id'] !== $oldList) {
              continue;
            }
            $key = $row['event_key'];
            if (!$oldAccessible) {
              // Access was revoked: don't touch any tasks in the old list.
              $this->database->delete('bc_todo_sogo_map')
                ->condition('uid', $uid)->condition('event_key', $key)->execute();
              continue;
            }
            $taskId = (int) $row['task_id'];
            $task = $this->database->select('bc_todo_task', 't')
              ->fields('t', ['list_id'])->condition('id', $taskId)
              ->execute()->fetchAssoc();
            if ($task && (int) $task['list_id'] !== $oldList) {
              // A task was deliberately moved manually. Leave it untouched.
              continue;
            }
            if ($task) {
              $this->database->update('bc_todo_task')
                ->fields(['list_id' => $list, 'manual_order' => 0])
                ->condition('id', $taskId)->condition('list_id', $oldList)->execute();
            }
            $this->database->update('bc_todo_sogo_map')
              ->fields(['list_id' => $list])
              ->condition('uid', $uid)->condition('event_key', $key)->execute();
          }
        }
        $this->store()->set((string) $uid, [
          'url' => $data['url'],
          'username' => $data['username'],
          'secret' => $secret,
          'months' => $months,
          'interval' => $interval,
          'list_id' => $list,
          'enabled' => (bool) ($data['enabled'] ?? TRUE),
        ]);
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    finally {
      $this->lock->release($lockKey);
    }
  }

  public function disable(int $uid): void {
    $data = $this->store()->get((string) $uid, []);
    if ($data) {
      $data['enabled'] = FALSE;
      $this->store()->set((string) $uid, $data);
    }
  }

  /**
   * Only own private lists or shared lists explicitly assigned to this user.
   *
   * Ownership of a shared list alone does not grant synchronization access:
   * the assignment in bc_todo_list_assignment is authoritative.
   *
   * @return array<int, string>
   *   Eligible list IDs and names for the current user's settings form.
   */
  public function eligibleLists(int $uid): array {
    if ($uid < 1) {
      return [];
    }
    $query = $this->database->select('bc_todo_list', 'l')
      ->fields('l', ['id', 'name', 'shared']);
    $assignment = $query->leftJoin('bc_todo_list_assignment', 'a', 'a.list_id = l.id');
    $query->condition($query->orConditionGroup()
      ->condition($query->andConditionGroup()
        ->condition('l.owner', $uid)
        ->condition('l.shared', 0))
      ->condition($query->andConditionGroup()
        ->condition('l.shared', 1)
        ->condition($assignment . '.uid', $uid)));
    $query->orderBy('l.shared')->orderBy('l.name')->orderBy('l.id');
    $options = [];
    foreach ($query->execute() as $row) {
      $options[(int) $row->id] = ((int) $row->shared ? 'Fælles (tildelt dig): ' : 'Privat: ') . $row->name;
    }
    return $options;
  }

  private function isEligibleDestination(int $uid, int $list): bool {
    return $list > 0 && array_key_exists($list, $this->eligibleLists($uid));
  }

  public function runDue(): void {
    $now = $this->time->getRequestTime();
    $processed = 0;
    foreach ($this->store()->getAll() as $uid => $data) {
      if (!is_array($data) || empty($data['enabled']) || !ctype_digit((string) $uid)) {
        continue;
      }
      $uid = (int) $uid;
      $last = (int) $this->state->get("bc_todo_sogo.last.$uid", 0);
      if ($last && $now - $last < max(15, (int) ($data['interval'] ?? self::DEFAULT_INTERVAL)) * 60) {
        continue;
      }
      // Avoid oversized cron executions when there are many user calendars.
      if (++$processed > 3) {
        break;
      }
      try {
        $this->sync($uid);
      }
      catch (\Throwable $e) {
        $this->state->set("bc_todo_sogo.error.$uid", 'Synkronisering mislykkedes. Kontakt administrator.');
        $this->logger->get('bc_todo_sogo')->error('SOGo synchronization failed for uid @uid: @type', [
          '@uid' => $uid, '@type' => get_class($e),
        ]);
        // Avoid retrying every minute after failed credentials or connectivity.
        $this->state->set("bc_todo_sogo.last.$uid", $now);
      }
    }
  }

  /**
   * @return array{created: int, updated: int, removed: int, total: int}
   */
  public function sync(int $uid): array {
    $data = $this->store()->get((string) $uid, []);
    if (!$data || empty($data['enabled'])) {
      throw new \RuntimeException('Aktivér først SOGo-synkroniseringen.');
    }
    if (!self::validUrl((string) ($data['url'] ?? '')) ||
        !$this->isEligibleDestination($uid, (int) ($data['list_id'] ?? 0))) {
      throw new \RuntimeException('Kalender eller destinationsliste er ikke længere gyldig.');
    }
    $lockKey = "bc_todo_sogo.sync.$uid";
    if (!$this->lock->acquire($lockKey, 90.0)) {
      throw new \RuntimeException('Kalenderen bliver allerede synkroniseret.');
    }
    try {
      $zone = new \DateTimeZone('Europe/Copenhagen');
      $from = new \DateTimeImmutable('today -7 days', $zone);
      $until = (new \DateTimeImmutable('today', $zone))->modify('+' . (int) $data['months'] . ' months');
      $until = $until->modify('+1 day');
      $events = $this->fetch($data['url'], $data['username'], $this->decrypt($data['secret']), $from, $until);
      // An administrator may revoke a shared-list assignment while CalDAV is fetching.
      // Recheck before writing meeting details into the destination.
      if (!$this->isEligibleDestination($uid, (int) $data['list_id'])) {
        throw new \RuntimeException('Listens brugerbinding er ændret. Synkronisering blev afbrudt.');
      }
      $result = $this->apply($uid, (int) $data['list_id'], $events, $from->getTimestamp(), $until->getTimestamp());
      $this->state->set("bc_todo_sogo.last.$uid", $this->time->getRequestTime());
      $this->state->set("bc_todo_sogo.error.$uid", '');
      return $result;
    }
    finally {
      $this->lock->release($lockKey);
    }
  }

  private function fetch(string $url, string $username, string $password, \DateTimeImmutable $from, \DateTimeImmutable $until): array {
    $start = $from->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $end = $until->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $xml = '<?xml version="1.0" encoding="utf-8"?>'
      . '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
      . '<d:prop><d:getetag/><c:calendar-data/></d:prop>'
      . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
      . '<c:time-range start="' . $start . '" end="' . $end . '"/>'
      . '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
    $response = $this->http->request('REPORT', $url, [
      'auth' => [$username, $password],
      'headers' => [
        'Depth' => '1',
        'Content-Type' => 'application/xml; charset=utf-8',
        'Accept' => 'application/xml',
      ],
      'body' => $xml,
      'timeout' => 40,
      'connect_timeout' => 8,
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'stream' => TRUE,
      'verify' => TRUE,
    ]);
    if ($response->getStatusCode() !== 207) {
      throw new \RuntimeException('SOGo afviste kalenderforespørgslen (HTTP ' . $response->getStatusCode() . ').');
    }
    // Read the full stream in bounded chunks. A single stream->read() may
    // return less than requested without reaching EOF.
    $stream = $response->getBody();
    $body = '';
    while (!$stream->eof()) {
      $chunk = $stream->read(min(65536, self::MAX_XML_BYTES + 1 - strlen($body)));
      if ($chunk === '' && !$stream->eof()) {
        throw new \RuntimeException('Ufuldstændigt CalDAV-svar fra SOGo.');
      }
      $body .= $chunk;
      if (strlen($body) > self::MAX_XML_BYTES) {
        throw new \RuntimeException('SOGo-kalenderrespons overstiger størrelsesgrænsen.');
      }
    }
    if (str_contains(strtoupper($body), '<!DOCTYPE') ||
        str_contains(strtoupper($body), '<!ENTITY')) {
      throw new \RuntimeException('SOGo-kalenderrespons er ugyldigt eller for stort.');
    }
    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    try {
      if (!$document->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new \RuntimeException('SOGo returnerede ugyldigt CalDAV XML.');
      }
    }
    finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }
    if ($document->documentElement?->localName !== 'multistatus' ||
        $document->documentElement?->namespaceURI !== 'DAV:') {
      throw new \RuntimeException('SOGo returnerede ikke et CalDAV multistatus-svar.');
    }
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
    // A partial 207 can contain rejected entries. Treat any response
    // failure as an error rather than mistakenly deleting missing meetings.
    $xpath->registerNamespace('d', 'DAV:');
    $responses = $xpath->query('/d:multistatus/d:response');
    if ($responses === FALSE) {
      throw new \RuntimeException('Ugyldig CalDAV-svarstruktur.');
    }
    foreach ($responses as $item) {
      $statuses = $xpath->query('./d:status | ./d:propstat/d:status', $item);
      if (!$statuses || !$statuses->length) {
        throw new \RuntimeException('CalDAV-svar uden status.');
      }
      foreach ($statuses as $status) {
        if (!preg_match('~HTTP/\\d(?:\\.\\d)?\\s+200(?:\\s|$)~i', trim($status->textContent))) {
          throw new \RuntimeException('Delvist eller afvist CalDAV-resultat fra SOGo.');
        }
      }
    }
    $calendarData = $xpath->query('//c:calendar-data');
    if ($calendarData === FALSE) {
      throw new \RuntimeException('SOGo-respons kunne ikke læses.');
    }
    $events = [];
    foreach ($calendarData as $node) {
      $ical = trim($node->textContent);
      if ($ical === '') {
        continue;
      }
      foreach (SogoEvents::parse($ical, $from, $until) as $key => $meeting) {
        if (isset($events[$key])) {
          throw new \RuntimeException('Møde-ID blev returneret flere gange af SOGo.');
        }
        $events[$key] = $meeting;
        if (count($events) > SogoEvents::MAX_EVENTS) {
          throw new \RuntimeException('For mange møder. Vælg færre måneder.');
        }
      }
    }
    return $events;
  }

  private function apply(int $uid, int $list, array $events, int $from, int $until): array {
    $transaction = $this->database->startTransaction();
    try {
      $mapped = $this->database->select('bc_todo_sogo_map', 'm')->fields('m')
        ->condition('uid', $uid)->execute()->fetchAllAssoc('event_key', \PDO::FETCH_ASSOC);
      $now = $this->time->getRequestTime();
      $created = $updated = $removed = 0;
      foreach ($events as $key => $event) {
        $prior = $mapped[$key] ?? NULL;
        $task = $prior ? $this->database->select('bc_todo_task', 't')
          ->fields('t', ['id', 'list_id'])
          ->condition('id', (int) $prior['task_id'])->execute()->fetchAssoc() : NULL;
        if ($task && (int) $task['list_id'] !== $list) {
          // A user deliberately moved this task away. Keep its mapping
          // so future runs don't recreate duplicates in the original list.
          continue;
        }
        $fields = [
          'title' => $event['title'],
          'note' => $event['note'],
          'tags' => 'Møde',
          'prio' => 2,
          'duedate' => $event['due'],
          'duration_minutes' => $event['duration'],
        ];
        if (!$task) {
          $taskId = (int) $this->database->insert('bc_todo_task')->fields($fields + [
            'list_id' => $list, 'created' => $now, 'changed' => $now,
          ])->execute();
          $created++;
        }
        else {
          $taskId = (int) $task['id'];
          if ($prior['fingerprint'] !== $event['fingerprint']) {
            $fields['changed'] = $now;
            $this->database->update('bc_todo_task')->fields($fields)
              ->condition('id', $taskId)->condition('list_id', $list)->execute();
            $updated++;
          }
        }
        $this->database->merge('bc_todo_sogo_map')
          ->keys(['uid' => $uid, 'event_key' => $key])
          ->fields([
            'task_id' => $taskId,
            'list_id' => $list,
            'starts_at' => $event['start'],
            'fingerprint' => $event['fingerprint'],
          ])->execute();
      }
      // An unexpectedly empty response might reflect an interrupted or
      // broken server-side calendar query. Require two complete empty scans
      // before removing tracked meetings from the queried window.
      $emptyKey = "bc_todo_sogo.empty.$uid";
      $emptyCount = $events ? 0 : (int) $this->state->get($emptyKey, 0) + 1;
      $this->state->set($emptyKey, $emptyCount);
      if ($events || $emptyCount >= 2) {
        foreach ($mapped as $key => $old) {
          if (isset($events[$key]) || (int) $old['list_id'] !== $list ||
              (int) $old['starts_at'] < $from || (int) $old['starts_at'] >= $until) {
            continue;
          }
          $this->database->delete('bc_todo_task')->condition('id', (int) $old['task_id'])
            ->condition('list_id', $list)->execute();
          $this->database->delete('bc_todo_sogo_map')
            ->condition('uid', $uid)->condition('event_key', $key)->execute();
          $removed++;
        }
      }
      unset($transaction);
      return ['created' => $created, 'updated' => $updated, 'removed' => $removed, 'total' => count($events)];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
