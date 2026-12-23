<?php

namespace Drupal\bc_todo\Controller;

use Drupal\bc_todo\Service\TodoRepository;
use Drupal\bc_todo\Service\ListExport;
use Drupal\bc_todo\Service\ListImport;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Drupal-only entry points for the BC Todo workspace.
 */
final class TodoController extends ControllerBase {

  public function __construct(private readonly TodoRepository $repository) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_todo.repository'));
  }

  public function board(): array {
    $listUrl = Url::fromRoute('bc_todo.lists')->toString();
    return [
      '#theme' => 'bc_todo_board',
      '#attached' => [
        'library' => ['bc_todo/board'],
        'drupalSettings' => ['bcTodo' => [
          'apiUrl' => substr($listUrl, 0, -strlen('lists')),
          'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
          'sogoUrl' => \Drupal::moduleHandler()->moduleExists('bc_todo_sogo')
            ? Url::fromRoute('bc_todo_sogo.settings')->toString()
            : '',
        ]],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  public function lists(): JsonResponse {
    $lists = $this->repository->lists();
    $uid = (int) $this->currentUser()->id();
    $default = NULL;
    foreach ($lists as $list) {
      if ((int) $list['shared'] && (int) ($list['assigned_uid'] ?? 0) === $uid) {
        $default = (int) $list['id'];
      }
    }
    $users = $this->repository->recipients(TRUE);
    return $this->json([
      'list' => $lists,
      'users' => $users,
      'recipients' => array_values(array_filter($users, static fn(array $u) => $u['id'] !== $uid)),
      'default_list' => $default,
      'current_uid' => $uid,
    ]);
  }

  public function createList(Request $request): JsonResponse {
    $b = $this->body($request);
    if (($b['action'] ?? '') !== 'new') {
      throw new BadRequestHttpException('Ukendt handling.');
    }
    $id = $this->repository->createList(
      $this->string($b, 'name', 80, TRUE),
      ($b['shared'] ?? FALSE) === TRUE,
      $this->optionalUser($b['assigned_uid'] ?? NULL),
    );
    return $this->json(['id' => $id], 201);
  }

  public function changeList(Request $request, string $id): JsonResponse {
    $id = $this->positiveId($id);
    $b = $this->body($request);
    switch ($b['action'] ?? '') {
      case 'edit':
        $this->repository->updateList(
          $id, $this->string($b, 'name', 80, TRUE),
          ($b['shared'] ?? FALSE) === TRUE,
          $this->optionalUser($b['assigned_uid'] ?? NULL),
        );
        break;
      case 'delete':
        $this->repository->deleteList($id);
        break;
      case 'clearCompleted':
        return $this->json(['id' => $id, 'deleted' => $this->repository->clearCompleted($id)]);
      case 'tabOrder':
        if (!is_bool($b['after'] ?? NULL)) {
          throw new BadRequestHttpException('Ugyldig rækkefølge.');
        }
        $this->repository->reorderListTabs($id, $this->positiveId($b['target'] ?? NULL), $b['after']);
        break;
      case 'order':
        if (!is_bool($b['after'] ?? NULL)) {
          throw new BadRequestHttpException('Ugyldig rækkefølge.');
        }
        $this->repository->reorderTask($id, $this->positiveId($b['task'] ?? NULL), $this->positiveId($b['target'] ?? NULL), $b['after']);
        break;
      default:
        throw new BadRequestHttpException('Ukendt handling.');
    }
    return $this->json(['id' => $id]);
  }

  /**
   * Import an uploaded myTinyTodo or Faciendo CSV into an existing list.
   *
   * Validation is completed before the repository inserts anything.
   */
  public function importList(Request $request, string $id): JsonResponse {
    $id = $this->positiveId($id);
    $this->repository->list($id);
    $upload = $request->files->get('file');
    if (!$upload instanceof \Symfony\Component\HttpFoundation\File\UploadedFile ||
        !$upload->isValid() || $upload->getSize() > ListImport::MAX_BYTES ||
        $upload->getSize() <= 0 ||
        strtolower((string) $upload->getClientOriginalExtension()) !== 'csv') {
      throw new BadRequestHttpException('Vælg en gyldig CSV-fil på højst 2 MB.');
    }
    $content = file_get_contents($upload->getPathname());
    if ($content === FALSE) {
      throw new BadRequestHttpException('CSV-filen kunne ikke læses.');
    }
    try {
      $tasks = ListImport::csv($content);
    }
    catch (\InvalidArgumentException $e) {
      throw new BadRequestHttpException($e->getMessage(), $e);
    }
    $count = $this->repository->importTasks($id, $tasks);
    return $this->json(['id' => $id, 'imported' => $count]);
  }

  public function exportList(Request $request, string $id, string $format): Response {
    $id = $this->positiveId($id);
    $list = $this->repository->list($id);
    if ($format === 'rss' && !(int) $list['shared']) {
      throw new NotFoundHttpException();
    }
    $tasks = $this->repository->tasks($id, TRUE, '', 0);
    $url = Url::fromRoute('bc_todo.board', [], ['absolute' => TRUE, 'query' => ['list' => $id]])->toString();
    [$content, $type] = match ($format) {
      'csv' => [ListExport::csv($tasks), 'text/csv; charset=UTF-8'],
      'ics' => [ListExport::ical($tasks, hash('sha256', $request->getSchemeAndHttpHost())), 'text/calendar; charset=UTF-8'],
      'rss' => [ListExport::rss($list, $tasks, $url), 'application/rss+xml; charset=UTF-8'],
      default => throw new NotFoundHttpException(),
    };
    $headers = ['Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
    if ($format !== 'rss') {
      $headers['Content-Disposition'] = 'attachment; filename="bc-todo-' . $id . '.' . $format . '"';
    }
    return new Response($content, 200, $headers);
  }

  private function optionalUser(mixed $value): int {
    return in_array($value, [NULL, 0, '0', ''], TRUE) ? 0 : $this->positiveId($value);
  }

  public function tasks(Request $request): JsonResponse {
    $list = $request->query->getInt('list');
    $search = mb_substr($request->query->getString('s'), 0, 250);
    $rows = $this->repository->tasks(
      $list,
      $request->query->getBoolean('compl'),
      $search,
      $request->query->getInt('sort', 2),
      $request->query->has('priority') ? $request->query->getBoolean('priority') : NULL,
      $request->query->has('title') ? $request->query->getBoolean('title') : NULL,
    );
    return $this->json(['list' => $rows, 'total' => count($rows)]);
  }

  public function createTask(Request $request): JsonResponse {
    $b = $this->body($request);
    $list = $this->positiveId($b['list'] ?? NULL);
    $action = $b['action'] ?? '';
    if ($action === 'newSimple') {
      $input = $this->string($b, 'title', 250, TRUE);
      // Reuse the pinned myTinyTodo parser, namespaced to avoid collisions.
      require_once dirname(__DIR__, 2) . '/upstream/MTTSmartSyntax.php';
      $parsed = \Drupal\bc_todo\Upstream\MTTSmartSyntax::instance()->parse($input);
      $fields = $this->taskFields($parsed);
    }
    elseif ($action === 'newFull') {
      $fields = $this->taskFields($b);
    }
    else {
      throw new BadRequestHttpException('Ukendt handling.');
    }
    return $this->json(['id' => $this->repository->createTask($list, $fields)], 201);
  }

  public function changeTask(Request $request, string $id): JsonResponse {
    $id = $this->positiveId($id);
    $b = $this->body($request);
    $action = $b['action'] ?? '';
    switch ($action) {
      case 'edit':
        $this->repository->changeTask($id, $this->taskFields($b));
        break;
      case 'complete':
        if (!in_array($b['compl'] ?? NULL, [0, 1, FALSE, TRUE], TRUE)) {
          throw new BadRequestHttpException('Ugyldig status.');
        }
        $this->repository->changeTask($id, ['compl' => (int) $b['compl']]);
        break;
      case 'note':
        $this->repository->changeTask($id, ['note' => $this->string($b, 'note', 20000)]);
        break;
      case 'priority':
        $this->repository->changeTask($id, ['prio' => $this->priority($b['prio'] ?? 0)]);
        break;
      case 'move':
        $this->repository->changeTask($id, ['list_id' => $this->positiveId($b['to'] ?? NULL)]);
        break;
      case 'transfer':
        $this->repository->transferTask($id, $this->positiveId($b['from'] ?? NULL), $this->positiveId($b['recipient'] ?? NULL));
        break;
      case 'delete':
        $this->repository->deleteTask($id);
        break;
      default:
        throw new BadRequestHttpException('Ukendt handling.');
    }
    return $this->json(['id' => $id]);
  }

  private function taskFields(array $b): array {
    $due = $this->string($b, 'duedate', 10);
    if ($due !== '') {
      $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $due);
      if (!$d || $d->format('Y-m-d') !== $due) {
        throw new BadRequestHttpException('Ugyldig deadline.');
      }
    }
    $tags = $this->string($b, 'tags', 600);
    $tags = array_values(array_unique(array_filter(array_map('trim', explode(',', $tags)), static fn($x) => $x !== '')));
    return [
      'title' => $this->string($b, 'title', 250, TRUE),
      'note' => $this->string($b, 'note', 20000),
      'tags' => implode(',', $tags),
      'prio' => $this->priority($b['prio'] ?? 0),
      'duedate' => $due === '' ? NULL : $due,
      'duration_minutes' => $this->durationMinutes($b['duration'] ?? ''),
    ];
  }

  /**
   * Interpret H.MM as hours and minutes, NOT decimal hours.
   * Accepted values: 0.15, 0.45, 1.00 ... 6.00.
   */
  private function durationMinutes(mixed $value): int {
    if (!is_string($value) && !is_int($value)) {
      throw new BadRequestHttpException('Ugyldig tidsangivelse.');
    }
    $value = trim((string) $value);
    if ($value === '') {
      return 0;
    }
    if (!preg_match('/^([0-6])(?:[.,]([0-5][0-9]))?$/', $value, $match)) {
      throw new BadRequestHttpException('Brug timer.minutter (fx 0.15 eller 1.30), maks. 6.00.');
    }
    $hours = (int) $match[1];
    $minutes = isset($match[2]) ? (int) $match[2] : 0;
    if ($hours === 6 && $minutes !== 0) {
      throw new BadRequestHttpException('Maksimalt 6.00 timer pr. opgave.');
    }
    return $hours * 60 + $minutes;
  }

  private function priority(mixed $value): int {
    if (!in_array($value, [-1, 0, 1, 2, '-1', '0', '1', '2'], TRUE)) {
      throw new BadRequestHttpException('Ugyldig prioritet.');
    }
    return (int) $value;
  }

  private function positiveId(mixed $value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === FALSE) {
      throw new BadRequestHttpException('Ugyldigt ID.');
    }
    return $id;
  }

  private function string(array $b, string $key, int $max, bool $required = FALSE): string {
    $val = $b[$key] ?? '';
    if (!is_string($val)) {
      throw new BadRequestHttpException('Ugyldigt felt.');
    }
    $val = trim($val);
    if (mb_strlen($val) > $max || ($required && $val === '')) {
      throw new BadRequestHttpException('Ugyldig feltlængde.');
    }
    return $val;
  }

  private function body(Request $request): array {
    if ($request->getContentTypeFormat() !== 'json' || strlen($request->getContent()) > 120000) {
      throw new BadRequestHttpException('Ugyldig anmodning.');
    }
    try {
      $b = json_decode($request->getContent(), TRUE, 16, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new BadRequestHttpException('Ugyldig JSON.', $e);
    }
    if (!is_array($b)) {
      throw new BadRequestHttpException('Ugyldig JSON.');
    }
    return $b;
  }

  private function json(array $data, int $status = 200): JsonResponse {
    return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
  }

}
