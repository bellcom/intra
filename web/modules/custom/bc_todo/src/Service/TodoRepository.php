<?php

namespace Drupal\bc_todo\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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
    if (!$this->account->hasPermission('manage bc todo')) {
      $query->condition($query->orConditionGroup()
        ->condition('l.owner', $this->account->id())
        ->condition('l.shared', 1));
    }
    $query->orderBy('l.name')->orderBy('l.id');
    return $this->rows($query->execute());
  }

  /**
   * Only active users who can open BC Todo are valid recipients.
   *
   * Never expose another user's private lists, even as transfer targets.
   */
  public function recipients(): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('uid', 0, '>')
      ->condition('uid', (int) $this->account->id(), '<>')
      ->execute();
    $recipients = [];
    foreach ($storage->loadMultiple($ids) as $user) {
      if ($this->isEligibleRecipient($user)) {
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

  private function isEligibleRecipient(mixed $user): bool {
    return $user instanceof UserInterface
      && (int) $user->id() > 0
      && (int) $user->id() !== (int) $this->account->id()
      && $user->isActive()
      && $user->hasPermission('use bc todo');
  }

  public function list(int $id): array {
    $list = $this->database->select('bc_todo_list', 'l')->fields('l')
      ->condition('l.id', $id)->execute()->fetchAssoc();
    if (!$list || (!$this->account->hasPermission('manage bc todo') &&
        (int) $list['owner'] !== (int) $this->account->id() && !(int) $list['shared'])) {
      throw new NotFoundHttpException();
    }
    return $list;
  }

  public function createList(string $name, bool $shared): int {
    return (int) $this->database->insert('bc_todo_list')->fields([
      'name' => $name,
      'owner' => (int) $this->account->id(),
      'shared' => (int) $shared,
      'created' => $this->time->getRequestTime(),
    ])->execute();
  }

  public function tasks(int $list, bool $completed, string $search, int $sort): array {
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
    $query->orderBy('t.compl');
    if ($sort === 1) {
      $query->orderBy('t.prio', 'DESC');
    }
    if ($sort === 1 || $sort === 2) {
      $query->addExpression('CASE WHEN t.duedate IS NULL THEN 1 ELSE 0 END', 'missing_due');
      $query->orderBy('missing_due')->orderBy('t.duedate');
      if ($sort === 2) {
        $query->orderBy('t.prio', 'DESC');
      }
    }
    elseif ($sort === 5) {
      $query->orderBy('t.title');
    }
    else {
      $query->orderBy('t.created', 'DESC');
    }
    $query->orderBy('t.id', 'DESC');
    return $this->rows($query->execute());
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

  public function createTask(int $list, array $fields): int {
    $this->list($list);
    $now = $this->time->getRequestTime();
    return (int) $this->database->insert('bc_todo_task')->fields($fields + [
      'list_id' => $list, 'created' => $now, 'changed' => $now,
    ])->execute();
  }

  public function changeTask(int $id, array $fields): void {
    $task = $this->task($id);
    if (isset($fields['list_id'])) {
      $this->list($fields['list_id']);
    }
    $fields['changed'] = $this->time->getRequestTime();
    if (isset($fields['compl'])) {
      $fields['completed'] = $fields['compl'] ? ($task['completed'] ?: $fields['changed']) : 0;
    }
    $this->database->update('bc_todo_task')->fields($fields)
      ->condition('id', $id)->condition('list_id', $task['list_id'])->execute();
  }

  /**
   * Hand off a task to an eligible user's private receiving list.
   *
   * The caller must be allowed to edit the source. Access to the target is
   * intentionally not required, but the caller chooses a user, never a private
   * list ID. The task keeps its ID, contents and completion history.
   */
  public function transferTask(int $id, int $from, int $recipient): void {
    $task = $this->task($id);
    if ((int) $task['list_id'] !== $from) {
      throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
    }
    $user = $this->entityTypeManager->getStorage('user')->load($recipient);
    if (!$this->isEligibleRecipient($user)) {
      throw new NotFoundHttpException('Modtageren har ikke adgang til BC Todo.');
    }

    $lockName = 'bc_todo.receiving_list.' . $recipient;
    if (!$this->lock->acquire($lockName, 30.0)) {
      throw new ServiceUnavailableHttpException(2, 'Prøv at overføre opgaven igen.');
    }
    try {
      $transaction = $this->database->startTransaction();
      // Recheck the source inside the transaction. The conditional update below
      // also rejects a concurrent move or deletion after this check.
      $task = $this->task($id);
      if ((int) $task['list_id'] !== $from) {
        throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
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
      // A manager can already be viewing a recipient's receiving list.
      if ((int) $target !== $from) {
        $changed = $this->database->update('bc_todo_task')
          ->fields(['list_id' => (int) $target, 'changed' => $this->time->getRequestTime()])
          ->condition('id', $id)
          ->condition('list_id', $from)
          ->execute();
        if ((int) $changed !== 1) {
          throw new ConflictHttpException('Opgaven er flyttet. Genindlæs listen.');
        }
      }
      // Commit while the receiving-list lock is still held.
      unset($transaction);
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $e;
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  public function deleteTask(int $id): void {
    $task = $this->task($id);
    $this->database->delete('bc_todo_task')->condition('id', $id)
      ->condition('list_id', $task['list_id'])->execute();
  }

  private function rows(iterable $result): array {
    $rows = [];
    foreach ($result as $row) {
      $rows[] = (array) $row;
    }
    return $rows;
  }

}
