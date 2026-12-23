<?php

namespace Drupal\bc_todo\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Database access. Every list/task operation applies the same access policy.
 */
final class TodoRepository {

  public function __construct(
    private readonly Connection $database,
    private readonly AccountInterface $account,
    private readonly TimeInterface $time,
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
