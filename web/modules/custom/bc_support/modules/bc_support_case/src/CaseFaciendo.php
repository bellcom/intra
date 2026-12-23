<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Small, permission-checked bridge between BC Support and Faciendo.
 */
final class CaseFaciendo {

  public static function enabled(): bool {
    $db = \Drupal::database();
    return \Drupal::moduleHandler()->moduleExists('bc_todo')
      && $db->schema()->tableExists('bc_todo_list_assignment')
      && $db->schema()->tableExists('bc_todo_task')
      && $db->schema()->tableExists('bc_support_case_todo');
  }

  /**
   * Public ticket assignee choices; include the currently selected assignee.
   */
  public static function assignees(int $selected = 0): array {
    $users = CaseWorkspace::assignees();
    if ($selected > 0 && !isset($users[$selected])) {
      $account = \Drupal::entityTypeManager()->getStorage('user')->load($selected);
      if ($account && $account->isActive()) {
        $users[$selected] = (string) $account->getDisplayName();
      }
    }
    return $users;
  }

  /**
   * Only the user's assigned shared list and the acting user's own private
   * lists may receive a linked ticket task.
   *
   * @return array<int, string>
   *   Authorized list IDs and labels.
   */
  public static function listOptions(int $assignee, int $actor): array {
    if ($assignee < 1 || !self::enabled()) {
      return [];
    }
    $db = \Drupal::database();
    $options = [];
    $query = $db->select('bc_todo_list_assignment', 'a')
      ->fields('a', ['list_id'])
      ->condition('a.uid', $assignee);
    $query->innerJoin('bc_todo_list', 'l', 'l.id = a.list_id AND l.shared = 1');
    $query->addField('l', 'name');
    foreach ($query->execute() as $row) {
      $options[(int) $row->list_id] = (string) t('Fælles (tildelt): @name', ['@name' => $row->name]);
    }
    if ($assignee === $actor) {
      $private = $db->select('bc_todo_list', 'l')
        ->fields('l', ['id', 'name'])
        ->condition('owner', $actor)
        ->condition('shared', 0)
        ->orderBy('name')
        ->execute();
      foreach ($private as $row) {
        $options[(int) $row->id] = (string) t('Privat: @name', ['@name' => $row->name]);
      }
    }
    return $options;
  }

  /**
   * Active tickets shown in the selector, plus the originating ticket.
   */
  public static function tickets(int $origin): array {
    $query = \Drupal::database()->select('bc_support_case', 'c')
      ->fields('c', ['id', 'title', 'reference'])
      ->condition('status', CaseWorkflow::ACTIVE, 'IN')
      ->orderBy('changed', 'DESC')
      ->range(0, 1000);
    $tickets = [];
    foreach ($query->execute() as $case) {
      $label = $case->reference ?: ('#' . $case->id);
      $tickets[(int) $case->id] = $label . ' · ' . $case->title;
    }
    if ($origin > 0 && !isset($tickets[$origin])) {
      $case = CaseWorkspace::case($origin);
      if ($case) {
        $tickets[$origin] = ($case->reference ?: ('#' . $case->id)) . ' · ' . $case->title;
      }
    }
    return $tickets;
  }

  /**
   * Store a new task and case relation in one transaction.
   */
  public static function create(
    int $caseId,
    int $assignee,
    int $list,
    int $actor,
    array $fields,
    string $requestId,
  ): int {
    if (!self::enabled() || !$actor || !\Drupal::currentUser()->hasPermission('manage bc support cases')
      || !\Drupal::currentUser()->hasPermission('use bc todo')) {
      throw new AccessDeniedHttpException();
    }
    if (!preg_match('/^[a-f0-9]{64}$/D', $requestId)) {
      throw new \InvalidArgumentException('Ugyldig oprettelsesanmodning.');
    }
    $db = \Drupal::database();
    // Acquire the same named lock for simultaneous repeated submissions.
    $lockName = 'bc_support.faciendo.create.' . $requestId;
    if (!\Drupal::lock()->acquire($lockName, 30.0)) {
      throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Opgaven oprettes allerede. Genindlæs supportsagen.');
    }
    try {
      $existing = $db->select('bc_support_case_todo', 'm')
        ->fields('m', ['task_id'])
        ->condition('request_id', $requestId)->execute()->fetchField();
      if ($existing) {
        return (int) $existing;
      }
      $transaction = $db->startTransaction();
      try {
        $case = CaseWorkspace::case($caseId);
      if (!$case) {
        throw new NotFoundHttpException('Supportsagen findes ikke længere.');
      }
      $allowed = self::assignees();
      $assigneeUser = \Drupal::entityTypeManager()->getStorage('user')->load($assignee);
      if (!isset($allowed[$assignee]) || !$assigneeUser || !$assigneeUser->isActive() ||
          !$assigneeUser->hasPermission('use bc todo') ||
          !array_key_exists($list, self::listOptions($assignee, $actor))) {
        throw new AccessDeniedHttpException('Ansvarlig og liste stemmer ikke overens.');
      }
      $now = \Drupal::time()->getRequestTime();
      $taskId = (int) $db->insert('bc_todo_task')->fields($fields + [
        'list_id' => $list, 'created' => $now, 'changed' => $now,
      ])->execute();
        $db->insert('bc_support_case_todo')->fields([
          'case_id' => $caseId, 'task_id' => $taskId,
          'created_uid' => $actor, 'created' => $now,
          'request_id' => $requestId,
        ])->execute();
        unset($transaction);
        return $taskId;
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    finally {
      \Drupal::lock()->release($lockName);
    }
  }

  /**
   * Check access to a task linked to this specific support case.
   *
   * Editing or deleting another user's private task requires BC Todo manager
   * access. For shared lists, the actor must be the assigned Drupal user or
   * a BC Todo manager; generic support access does not permit deletion.
   */
  public static function deletableTask(int $caseId, int $taskId, \Drupal\Core\Session\AccountInterface $account): ?array {
    if (!self::enabled() || !$account->hasPermission('manage bc support cases')
      || !$account->hasPermission('use bc todo') || $caseId < 1 || $taskId < 1) {
      return NULL;
    }
    $db = \Drupal::database();
    $query = $db->select('bc_support_case_todo', 'm');
    $query->innerJoin('bc_todo_task', 't', 't.id = m.task_id');
    $query->innerJoin('bc_todo_list', 'l', 'l.id = t.list_id');
    $assignment = $query->leftJoin('bc_todo_list_assignment', 'a', 'a.list_id = l.id');
    $query->fields('t', ['id', 'list_id', 'title']);
    $query->addField('l', 'shared');
    $query->addField('l', 'owner');
    $query->addField($assignment, 'uid', 'assigned_uid');
    $row = $query->condition('m.case_id', $caseId)
      ->condition('m.task_id', $taskId)->execute()->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $uid = (int) $account->id();
    if (!$account->hasPermission('manage bc todo') &&
        ((int) $row['shared'] === 1
          ? (int) ($row['assigned_uid'] ?? 0) !== $uid
          : (int) $row['owner'] !== $uid)) {
      return NULL;
    }
    return $row;
  }

  /**
   * Delete one linked task, not its support case or other tasks.
   */
  public static function deleteLinkedTask(int $caseId, int $taskId, \Drupal\Core\Session\AccountInterface $account): void {
    if (!self::deletableTask($caseId, $taskId, $account)) {
      throw new AccessDeniedHttpException();
    }
    $db = \Drupal::database();
    $transaction = $db->startTransaction();
    try {
      // Recheck the link under transaction before deleting the task.
      if (!self::deletableTask($caseId, $taskId, $account)) {
        throw new AccessDeniedHttpException();
      }
      $db->delete('bc_support_case_todo')
        ->condition('case_id', $caseId)->condition('task_id', $taskId)->execute();
      $db->delete('bc_todo_task')->condition('id', $taskId)->execute();
      // Calendar-sourced tasks should not be recreated by the SOGo synchronizer.
      if ($db->schema()->tableExists('bc_todo_sogo_map')) {
        $db->delete('bc_todo_sogo_map')->condition('task_id', $taskId)->execute();
      }
      unset($transaction);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Tasks linked to the ticket and readable by the current staff user.
   */
  public static function linkedTasks(int $caseId, AccountInterface $account): array {
    if (!self::enabled()) {
      return [];
    }
    $db = \Drupal::database();
    $query = $db->select('bc_support_case_todo', 'm')
      ->condition('m.case_id', $caseId);
    $query->innerJoin('bc_todo_task', 't', 't.id = m.task_id');
    $query->innerJoin('bc_todo_list', 'l', 'l.id = t.list_id');
    $query->fields('t', ['id', 'title', 'compl', 'duedate', 'duration_minutes', 'list_id']);
    $query->addField('l', 'name', 'list_name');
    if (!$account->hasPermission('manage bc todo')) {
      $query->condition($query->orConditionGroup()
        ->condition('l.shared', 1)
        ->condition('l.owner', (int) $account->id()));
    }
    return $query->orderBy('m.created', 'DESC')->range(0, 30)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

}
