<?php

namespace Drupal\bc_todo\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Database access. Every list/task operation applies the same access policy.
 */
final class TodoRepository {

  private const RECEIVED_LIST = 'Modtagne opgaver';

  public function __construct(
    private readonly Connection $database,
    private readonly AccountInterface $account,
    private readonly TimeInterface $time,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
  ) {}

  public function lists(): array {
    $query = $this->database->select('bc_todo_list', 'l')->fields('l');
    $alias = $query->leftJoin('bc_todo_list_assignment', 'a', 'a.list_id = l.id');
    $query->addField($alias, 'uid', 'assigned_uid');
    if (!$this->account->hasPermission('manage bc todo')) {
      $query->condition($query->orConditionGroup()
        ->condition('l.owner', $this->account->id())
        ->condition('l.shared', 1));
    }
    $tab = $query->leftJoin('bc_todo_tab_order', 'tab', 'tab.list_id = l.id AND tab.uid = :tab_uid', [':tab_uid' => (int) $this->account->id()]);
    $query->addExpression('COALESCE(' . $tab . '.weight, 2147483647)', 'tab_sort');
    $query->orderBy('tab_sort')->orderBy('l.name')->orderBy('l.id');
    $lists = $this->rows($query->execute());
    foreach ($lists as &$list) {
      $list['can_manage'] = $this->canManage($list);
    }
    return $lists;
  }

  private function canManage(array $list): bool {
    return $this->account->hasPermission('manage bc todo') ||
      (int) $list['owner'] === (int) $this->account->id();
  }

  private function managedList(int $id): array {
    $list = $this->list($id);
    if (!$this->canManage($list)) {
      throw new AccessDeniedHttpException('Kun ejeren eller en administrator kan ændre listen.');
    }
    return $list;
  }

  /** Serialize writes so deletion, assignment, reordering and moving cannot race. */
  private function write(callable $operation): mixed {
    $key = 'bc_todo.write';
    if (!$this->lock->acquire($key, 30.0)) {
      throw new ServiceUnavailableHttpException(2, 'En anden ændring er i gang. Prøv igen.');
    }
    try {
      $transaction = $this->database->startTransaction();
      $result = $operation();
      unset($transaction);
      return $result;
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $e;
    }
    finally {
      $this->lock->release($key);
    }
  }

  /**
   * Only active users who can open BC Todo are valid recipients.
   *
   * Never expose another user's private lists, even as transfer targets.
   */
  public function recipients(bool $includeCurrent = FALSE): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('uid', 0, '>');
    if (!$includeCurrent) {
      $query->condition('uid', (int) $this->account->id(), '<>');
    }
    $ids = $query->execute();
    $recipients = [];
    foreach ($storage->loadMultiple($ids) as $user) {
      if ($this->isEligibleRecipient($user, $includeCurrent)) {
        $recipients[] = [
          'id' => (int) $user->id(),
          'name' => (string) $user->getDisplayName(),
        ];
      }
    }
    usort($recipients, static fn(array $a, array $b) =>
      strnatcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']));
    // Distinguish duplicate display names without exposing email addresses.
    $counts = array_count_values(array_column($recipients, 'name'));
    foreach ($recipients as &$recipient) {
      if ($counts[$recipient['name']] > 1) {
        $recipient['name'] .= ' (#' . $recipient['id'] . ')';
      }
    }
    unset($recipient);
    return $recipients;
  }

  private function isEligibleRecipient(mixed $user, bool $includeCurrent = FALSE): bool {
    return $user instanceof UserInterface
      && (int) $user->id() > 0
      && ($includeCurrent || (int) $user->id() !== (int) $this->account->id())
      && $user->isActive()
      && $user->hasPermission('use bc todo');
  }

  public function list(int $id): array {
    $query = $this->database->select('bc_todo_list', 'l')->fields('l');
    $alias = $query->leftJoin('bc_todo_list_assignment', 'a', 'a.list_id = l.id');
    $query->addField($alias, 'uid', 'assigned_uid');
    $list = $query->condition('l.id', $id)->execute()->fetchAssoc();
    if (!$list || (!$this->canManage($list) && !(int) $list['shared'])) {
      throw new NotFoundHttpException();
    }
    return $list;
  }

  public function createList(string $name, bool $shared, int $assigned = 0): int {
    return $this->write(function () use ($name, $shared, $assigned): int {
      $id = (int) $this->database->insert('bc_todo_list')->fields([
        'name' => $name,
        'owner' => (int) $this->account->id(),
        'shared' => (int) $shared,
        'created' => $this->time->getRequestTime(),
      ])->execute();
      $this->setAssignment($id, $shared, $assigned);
      return $id;
    });
  }

  private function setAssignment(int $list, bool $shared, int $uid): void {
    if (!$shared && $uid) {
      throw new BadRequestHttpException('Kun fælles lister kan knyttes til en bruger.');
    }
    $existing = $this->database->select('bc_todo_list_assignment', 'a')->fields('a', ['uid'])
      ->condition('list_id', $list)->execute()->fetchField();
    if ((int) $existing === $uid) {
      return;
    }
    if ($uid) {
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if (!$this->isEligibleRecipient($user, TRUE)) {
        throw new BadRequestHttpException('Brugeren har ikke adgang til BC Todo.');
      }
      $other = $this->database->select('bc_todo_list_assignment', 'a')->fields('a', ['list_id'])
        ->condition('uid', $uid)->execute()->fetchField();
      if ($other && (int) $other !== $list) {
        throw new ConflictHttpException('Brugeren har allerede en fælles standardliste.');
      }
    }
    $this->database->delete('bc_todo_list_assignment')->condition('list_id', $list)->execute();
    if ($uid) {
      $this->database->insert('bc_todo_list_assignment')->fields(['uid' => $uid, 'list_id' => $list])->execute();
    }
  }

  public function updateList(int $id, string $name, bool $shared, int $assigned): void {
    $this->write(function () use ($id, $name, $shared, $assigned): void {
      $this->managedList($id);
      $this->setAssignment($id, $shared, $assigned);
      $this->database->update('bc_todo_list')->fields(['name' => $name, 'shared' => (int) $shared])
        ->condition('id', $id)->execute();
    });
  }

  /** Save a personal order for the lists the current user can access. */
  public function reorderListTabs(int $moving, int $target, bool $after): void {
    if ($moving === $target) {
      return;
    }
    $this->write(function () use ($moving, $target, $after): void {
      $visible = array_map(static fn(array $list): int => (int) $list['id'], $this->lists());
      if (!in_array($moving, $visible, TRUE) || !in_array($target, $visible, TRUE)) {
        throw new AccessDeniedHttpException('En af listerne er ikke tilgængelig.');
      }
      $order = array_values(array_filter($visible, static fn(int $id): bool => $id !== $moving));
      $index = array_search($target, $order, TRUE) + ($after ? 1 : 0);
      array_splice($order, $index, 0, [$moving]);
      $uid = (int) $this->account->id();
      foreach ($order as $weight => $listId) {
        $this->database->merge('bc_todo_tab_order')
          ->keys(['uid' => $uid, 'list_id' => $listId])
          ->fields(['weight' => $weight])
          ->execute();
      }
    });
  }

  public function deleteList(int $id): void {
    $this->write(function () use ($id): void {
      $this->managedList($id);
      $this->database->delete('bc_todo_task')->condition('list_id', $id)->execute();
      $this->database->delete('bc_todo_list_assignment')->condition('list_id', $id)->execute();
      $this->database->delete('bc_todo_tab_order')->condition('list_id', $id)->execute();
      $this->database->delete('bc_todo_list')->condition('id', $id)->execute();
    });
  }

  public function clearCompleted(int $id): int {
    return $this->write(function () use ($id): int {
      $this->managedList($id);
      return (int) $this->database->delete('bc_todo_task')->condition('list_id', $id)->condition('compl', 1)->execute();
    });
  }

  public function tasks(int $list, bool $completed, string $search, int $sort, ?bool $priority = NULL, ?bool $title = NULL): array {
    $this->list($list);
    $query = $this->database->select('bc_todo_task', 't')->fields('t')
      ->condition('t.list_id', $list);
    if (!$completed) {
      $query->condition('t.compl', 0);
    }
    if ($search !== '') {
      $like = '%' . $this->database->escapeLike($search) . '%';
      $query->condition($query->orConditionGroup()
        ->condition('t.title', $like, 'LIKE')
        ->condition('t.note', $like, 'LIKE')
        ->condition('t.tags', $like, 'LIKE'));
    }
    // The old API uses a single sort code; optional flags enable combinations.
    $legacy = $priority === NULL && $title === NULL;
    $priority ??= $sort === 1;
    $title ??= $sort === 5;
    $date = match ($sort) {
      0, 5 => 0,
      1, 2 => 2,
      4 => 4,
      default => 3,
    };
    $query->orderBy('t.compl');
    // Keep the original single-code priority sort compatible with older clients.
    $legacyPriorityFirst = $legacy && $sort === 1;
    if ($legacyPriorityFirst) {
      $query->orderBy('t.prio', 'DESC');
    }

    $dateField = match ($date) {
      3 => 'created',
      4 => 'changed',
      default => NULL,
    };
    // Creation/modification timestamps need calendar-day groups, not exact
    // timestamp groups, when combined with priority. Use PHP to keep this
    // portable across databases and respect Drupal's active time zone.
    $groupByDay = $dateField !== NULL && $priority;
    if ($date === 2) {
      $query->addExpression('CASE WHEN t.duedate IS NULL THEN 1 ELSE 0 END', 'missing_due');
      $query->orderBy('missing_due')->orderBy('t.duedate');
    }
    elseif ($dateField !== NULL && !$groupByDay) {
      $query->orderBy('t.' . $dateField, 'DESC');
    }

    if (!$legacyPriorityFirst && ($priority || ($legacy && $sort === 2))) {
      $query->orderBy('t.prio', 'DESC');
    }
    if ($title) {
      $query->orderBy('t.title');
    }
    if ($groupByDay) {
      $query->orderBy('t.' . $dateField, 'DESC');
    }
    if ($date === 0 && !$title) {
      $query->addExpression('CASE WHEN t.manual_order = 0 THEN 1 ELSE 0 END', 'unpositioned');
      $query->orderBy('unpositioned')->orderBy('t.manual_order')->orderBy('t.id');
    }
    else {
      $query->orderBy('t.id', 'DESC');
    }
    $rows = $this->rows($query->execute());
    if ($groupByDay) {
      $days = [];
      foreach ($rows as $row) {
        $days[$row['id']] = date('Y-m-d', (int) $row[$dateField]);
      }
      // Stable sort preserves SQL priority/title/time ordering within a day.
      usort($rows, static fn(array $a, array $b): int =>
        ((int) $a['compl'] <=> (int) $b['compl']) ?: strcmp($days[$b['id']], $days[$a['id']]));
    }
    return $rows;
  }

  public function task(int $id): array {
    $task = $this->database->select('bc_todo_task', 't')->fields('t')
      ->condition('t.id', $id)->execute()->fetchAssoc();
    if (!$task) {
      throw new NotFoundHttpException();
    }
    $this->list((int) $task['list_id']);
    return $task;
  }

  /**
   * Append a validated CSV in a single transaction, preserving original dates.
   *
   * Never modifies or deletes the destination list's existing tasks.
   *
   * @param array<int, array<string, mixed>> $tasks
   *   Parsed and validated tasks from ListImport::csv().
   */
  public function importTasks(int $list, array $tasks): int {
    return $this->write(function () use ($list, $tasks): int {
      $this->list($list);
      $now = $this->time->getRequestTime();
      foreach ($tasks as $task) {
        $created = (int) $task['created'] ?: $now;
        $changed = (int) $task['changed'] ?: $created;
        $completed = (int) $task['completed'];
        if ((int) $task['compl'] && !$completed) {
          $completed = $changed;
        }
        $this->database->insert('bc_todo_task')->fields([
          'list_id' => $list,
          'title' => $task['title'],
          'note' => $task['note'],
          'tags' => $task['tags'],
          'prio' => $task['prio'],
          'duration_minutes' => $task['duration_minutes'] ?? 0,
          'duedate' => $task['duedate'],
          'compl' => $task['compl'],
          'created' => $created,
          'changed' => $changed,
          'completed' => $completed,
        ])->execute();
      }
      return count($tasks);
    });
  }

  public function createTask(int $list, array $fields): int {
    return $this->write(function () use ($list, $fields): int {
      $this->list($list);
      $now = $this->time->getRequestTime();
      return (int) $this->database->insert('bc_todo_task')->fields($fields + [
        'list_id' => $list, 'created' => $now, 'changed' => $now,
      ])->execute();
    });
  }

  public function changeTask(int $id, array $fields): void {
    $this->write(function () use ($id, $fields): void {
      $task = $this->task($id);
      if (isset($fields['list_id'])) {
        $this->list($fields['list_id']);
        if ((int) $task['list_id'] !== (int) $fields['list_id']) {
          $fields['manual_order'] = 0;
        }
      }
      $fields['changed'] = $this->time->getRequestTime();
      if (isset($fields['compl'])) {
        $fields['completed'] = $fields['compl'] ? ($task['completed'] ?: $fields['changed']) : 0;
        if ((int) $fields['compl'] !== (int) $task['compl']) {
          $fields['manual_order'] = 0;
        }
      }
      $this->database->update('bc_todo_task')->fields($fields)
        ->condition('id', $id)->condition('list_id', $task['list_id'])->execute();
    });
  }

  /** Move a task relative to another task in the same list and status group. */
  public function reorderTask(int $list, int $id, int $target, bool $after): void {
    $this->write(function () use ($list, $id, $target, $after): void {
      $task = $this->task($id);
      $anchor = $this->task($target);
      if ((int) $task['list_id'] !== $list || (int) $anchor['list_id'] !== $list ||
          (int) $task['compl'] !== (int) $anchor['compl'] || $id === $target) {
        throw new BadRequestHttpException('Opgaverne skal være på samme liste og have samme status.');
      }
      $ids = [];
      foreach ($this->tasks($list, TRUE, '', 0) as $row) {
        if ((int) $row['compl'] === (int) $task['compl'] && (int) $row['id'] !== $id) {
          $ids[] = (int) $row['id'];
        }
      }
      $index = array_search($target, $ids, TRUE);
      if ($index === FALSE) {
        throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
      }
      array_splice($ids, $index + (int) $after, 0, [$id]);
      foreach ($ids as $position => $taskId) {
        $this->database->update('bc_todo_task')->fields(['manual_order' => $position + 1])
          ->condition('id', $taskId)->condition('list_id', $list)->execute();
      }
    });
  }

  /** Hand off a task to an eligible user's private receiving list. */
  public function transferTask(int $id, int $from, int $recipient): void {
    $this->write(function () use ($id, $from, $recipient): void {
      $task = $this->task($id);
      if ((int) $task['list_id'] !== $from) {
        throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
      }
      $user = $this->entityTypeManager->getStorage('user')->load($recipient);
      if (!$this->isEligibleRecipient($user)) {
        throw new NotFoundHttpException('Modtageren har ikke adgang til BC Todo.');
      }
      $target = $this->database->select('bc_todo_list', 'l')
        ->fields('l', ['id'])
        ->condition('owner', $recipient)
        ->condition('shared', 0)
        ->condition('name', self::RECEIVED_LIST)
        ->orderBy('id')
        ->range(0, 1)
        ->execute()->fetchField();
      if (!$target) {
        $target = $this->database->insert('bc_todo_list')->fields([
          'owner' => $recipient,
          'name' => self::RECEIVED_LIST,
          'shared' => 0,
          'created' => $this->time->getRequestTime(),
        ])->execute();
      }
      if ((int) $target !== $from) {
        $changed = $this->database->update('bc_todo_task')
          ->fields(['list_id' => (int) $target, 'manual_order' => 0, 'changed' => $this->time->getRequestTime()])
          ->condition('id', $id)->condition('list_id', $from)->execute();
        if ((int) $changed !== 1) {
          throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
        }
      }
    });
  }

  public function deleteTask(int $id): void {
    $this->write(function () use ($id): void {
      $task = $this->task($id);
      $this->database->delete('bc_todo_task')->condition('id', $id)
        ->condition('list_id', $task['list_id'])->execute();
    });
  }

  private function rows(iterable $result): array {
    $rows = [];
    foreach ($result as $row) {
      $rows[] = (array) $row;
    }
    return $rows;
  }

}
