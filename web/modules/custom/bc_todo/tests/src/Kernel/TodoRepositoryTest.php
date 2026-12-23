<?php

namespace Drupal\Tests\bc_todo\Kernel;

use Drupal\bc_todo\Service\TodoRepository;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @group bc_todo
 */
final class TodoRepositoryTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'bc_todo'];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('bc_todo', ['bc_todo_list', 'bc_todo_task', 'bc_todo_list_assignment']);
  }

  private function repository(int $uid, bool $admin = FALSE): TodoRepository {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('hasPermission')->willReturnCallback(static fn(string $permission) => $permission === 'manage bc todo' && $admin);
    return new TodoRepository(
      $this->container->get('database'),
      $account,
      $this->container->get('datetime.time'),
      $this->container->get('entity_type.manager'),
      $this->container->get('lock'),
    );
  }

  public function testPrivateAndSharedLists(): void {
    $a = $this->repository(10);
    $b = $this->repository(20);
    $admin = $this->repository(30, TRUE);
    $private = $a->createList('Privat', FALSE);
    $shared = $a->createList('Fælles', TRUE);
    $fields = ['title' => 'Test', 'note' => '', 'tags' => 'drift', 'prio' => 1, 'duedate' => '2027-01-03'];
    $secretTask = $a->createTask($private, $fields);
    $commonTask = $a->createTask($shared, $fields);
    $this->assertCount(2, $a->lists());
    $this->assertSame([$shared], array_map('intval', array_column($b->lists(), 'id')));
    $this->assertCount(2, $admin->lists());
    $this->assertSame('Test', $admin->task($secretTask)['title']);
    $this->assertCount(1, $b->tasks($shared, FALSE, 'drift', 2));
    $b->changeTask($commonTask, ['compl' => 1]);
    $this->assertCount(0, $a->tasks($shared, FALSE, '', 2));
    $this->assertCount(1, $a->tasks($shared, TRUE, '', 2));
    foreach ([
      fn() => $b->list($private),
      fn() => $b->tasks($private, TRUE, '', 2),
      fn() => $b->createTask($private, $fields),
      fn() => $b->task($secretTask),
      fn() => $b->changeTask($secretTask, ['compl' => 1]),
      fn() => $b->changeTask($commonTask, ['list_id' => $private]),
      fn() => $b->deleteTask($secretTask),
    ] as $forbidden) {
      try {
        $forbidden();
        $this->fail('Private list or task accessible to another user.');
      }
      catch (NotFoundHttpException) {
        $this->addToAssertionCount(1);
      }
    }
    $this->assertSame(0, (int) $a->task($secretTask)['compl']);
    $b->deleteTask($commonTask);
    $this->assertCount(0, $a->tasks($shared, TRUE, '', 2));
  }

  public function testTransferToEligibleRecipientWithoutPrivateListAccess(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['user']);
    Role::create(['id' => 'todo_test_staff', 'label' => 'Todo test staff', 'permissions' => ['use bc todo']])->save();
    // Reserve uid 1 so the ordinary test accounts are not superusers.
    User::create(['name' => 'test_root', 'status' => 0])->save();
    $sender = User::create(['name' => 'test_sender', 'status' => 1, 'roles' => ['todo_test_staff']]);
    $sender->save();
    $recipient = User::create(['name' => 'test_recipient', 'status' => 1, 'roles' => ['todo_test_staff']]);
    $recipient->save();
    $blocked = User::create(['name' => 'test_blocked', 'status' => 0, 'roles' => ['todo_test_staff']]);
    $blocked->save();
    $noPermission = User::create(['name' => 'test_no_permission', 'status' => 1]);
    $noPermission->save();

    $a = $this->repository((int) $sender->id());
    $b = $this->repository((int) $recipient->id());
    $this->assertSame([(int) $recipient->id()], array_column($a->recipients(), 'id'));
    $source = $a->createList('Privat kilde', FALSE);
    $b->createList('Privat anden liste', FALSE);
    $shared = $b->createList('Modtagne opgaver', TRUE);
    $fields = ['title' => 'Overførsel', 'note' => 'Bevar noten', 'tags' => 'support', 'prio' => 2, 'duedate' => '2027-01-03'];
    $id = $a->createTask($source, $fields);
    $a->changeTask($id, ['compl' => 1]);

    foreach ([$sender->id(), $blocked->id(), $noPermission->id(), 999999] as $invalid) {
      try {
        $a->transferTask($id, $source, (int) $invalid);
        $this->fail('Invalid recipient accepted.');
      }
      catch (NotFoundHttpException) {
        $this->addToAssertionCount(1);
      }
    }
    try {
      $a->transferTask($id, $shared, (int) $recipient->id());
      $this->fail('Stale source accepted.');
    }
    catch (ConflictHttpException) {
      $this->addToAssertionCount(1);
    }
    $a->transferTask($id, $source, (int) $recipient->id());
    $transferred = $b->task($id);
    $receiving = $b->list((int) $transferred['list_id']);
    $this->assertSame('Modtagne opgaver', $receiving['name']);
    $this->assertSame(0, (int) $receiving['shared']);
    $this->assertSame((int) $recipient->id(), (int) $receiving['owner']);
    $this->assertNotSame($shared, (int) $receiving['id']);
    $this->assertSame('Bevar noten', $transferred['note']);
    $this->assertSame('support', $transferred['tags']);
    $this->assertSame(2, (int) $transferred['prio']);
    $this->assertSame('2027-01-03', $transferred['duedate']);
    $this->assertSame(1, (int) $transferred['compl']);
    $this->assertCount(0, $a->tasks($source, TRUE, '', 2));
    try {
      $a->task($id);
      $this->fail('Sender can read recipient private task after transfer.');
    }
    catch (NotFoundHttpException) {
      $this->addToAssertionCount(1);
    }
    $id2 = $a->createTask($source, $fields);
    $a->transferTask($id2, $source, (int) $recipient->id());
    $this->assertSame((int) $receiving['id'], (int) $b->task($id2)['list_id']);
    $this->assertCount(3, $b->lists());
  }

  public function testManageListsAndManualOrder(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['user']);
    Role::create(['id' => 'todo_staff', 'label' => 'Todo staff', 'permissions' => ['use bc todo']])->save();
    User::create(['name' => 'test_root', 'status' => 0])->save();
    $owner = User::create(['name' => 'owner', 'status' => 1, 'roles' => ['todo_staff']]);
    $owner->save();
    $member = User::create(['name' => 'member', 'status' => 1, 'roles' => ['todo_staff']]);
    $member->save();
    $a = $this->repository((int) $owner->id());
    $b = $this->repository((int) $member->id());
    $uid = (int) $member->id();
    $first = $a->createList('Fælles A', TRUE, $uid);
    $second = $a->createList('Fælles B', TRUE);
    $this->assertSame($uid, (int) $b->list($first)['assigned_uid']);
    $this->assertFalse($b->lists()[0]['can_manage']);
    try {
      $a->updateList($second, 'Dublet', TRUE, $uid);
      $this->fail('A user was assigned to two lists.');
    }
    catch (ConflictHttpException) {
      $this->assertSame('Fælles B', $a->list($second)['name']);
    }
    foreach ([
      fn() => $b->updateList($first, 'Uautoriseret', TRUE, $uid),
      fn() => $b->deleteList($first),
      fn() => $b->clearCompleted($first),
    ] as $forbidden) {
      try {
        $forbidden();
        $this->fail('Ordinary shared-list member managed the list.');
      }
      catch (AccessDeniedHttpException) {
        $this->addToAssertionCount(1);
      }
    }
    $fields = ['title' => 'Opgave', 'note' => '', 'tags' => '', 'prio' => 0, 'duedate' => NULL];
    $x = $a->createTask($first, $fields);
    $y = $b->createTask($first, $fields);
    $z = $a->createTask($first, $fields);
    $b->reorderTask($first, $z, $x, FALSE);
    $this->assertSame([$z, $x, $y], array_map('intval', array_column($a->tasks($first, TRUE, '', 0), 'id')));
    $a->changeTask($y, ['compl' => 1]);
    $this->assertSame(1, $a->clearCompleted($first));
    $this->assertCount(2, $a->tasks($first, TRUE, '', 0));
    $a->updateList($first, 'Privat A', FALSE, 0);
    $a->updateList($second, 'Ny standard', TRUE, $uid);
    $this->assertSame($uid, (int) $b->list($second)['assigned_uid']);
    $a->deleteList($second);
    $a->updateList($first, 'Ny fælles A', TRUE, $uid);
    $a->deleteList($first);
    $this->assertCount(0, $a->lists());
    $this->assertCount(0, $b->lists());
  }


  public function testCombinedSorting(): void {
    $repository = $this->repository(10);
    $list = $repository->createList('Sortering', FALSE);
    $fields = ['note' => '', 'tags' => '', 'compl' => 0];
    $a = $repository->createTask($list, $fields + ['title' => 'Zebra', 'prio' => 2, 'duedate' => '2027-01-03', 'created' => strtotime('2027-01-01 09:00'), 'changed' => strtotime('2027-01-03 10:00')]);
    $b = $repository->createTask($list, $fields + ['title' => 'Beta', 'prio' => 1, 'duedate' => '2027-01-01', 'created' => strtotime('2027-01-03 13:00'), 'changed' => strtotime('2027-01-03 14:00')]);
    $c = $repository->createTask($list, $fields + ['title' => 'Alfa', 'prio' => 2, 'duedate' => NULL, 'created' => strtotime('2027-01-02 10:00'), 'changed' => strtotime('2027-01-02 10:00')]);
    $d = $repository->createTask($list, $fields + ['title' => 'Delta', 'prio' => 2, 'duedate' => '2027-01-02', 'created' => strtotime('2027-01-03 09:00'), 'changed' => strtotime('2027-01-02 08:00')]);
    $e = $repository->createTask($list, $fields + ['title' => 'Zulu', 'prio' => 2, 'duedate' => '2027-01-03', 'created' => strtotime('2027-01-01 09:00'), 'changed' => strtotime('2027-01-01 10:00')]);
    $f = $repository->createTask($list, $fields + ['title' => 'Abc', 'prio' => 1, 'duedate' => '2027-01-03', 'created' => strtotime('2027-01-03 20:00'), 'changed' => strtotime('2027-01-03 20:00')]);
    $order = static fn(int $date, bool $priority, bool $title) => array_map('intval', array_column($repository->tasks($list, FALSE, '', $date, $priority, $title), 'id'));

    // Date wins across days; priority wins within the same calendar day.
    $this->assertSame([$b, $d, $e, $a, $f, $c], $order(2, TRUE, FALSE));
    $this->assertSame([$b, $d, $f, $e, $a, $c], $order(2, FALSE, FALSE));
    $this->assertSame([$d, $f, $b, $c, $e, $a], $order(3, TRUE, FALSE));
    $this->assertSame([$a, $f, $b, $c, $d, $e], $order(4, TRUE, FALSE));
    $this->assertSame([$f, $b, $d, $c, $e, $a], $order(3, FALSE, FALSE));
    $this->assertSame([$d, $f, $b, $c, $a, $e], $order(3, TRUE, TRUE));
    $this->assertSame([$c, $d, $a, $e, $f, $b], $order(0, TRUE, TRUE));
    $this->assertSame([$b, $d, $a, $e, $f, $c], $order(2, TRUE, TRUE));
    $this->assertSame([$a, $c, $d, $e, $b, $f], $order(0, TRUE, FALSE));
    $this->assertSame([$a, $b, $c, $d, $e, $f], $order(0, FALSE, FALSE));
    $this->assertSame([$f, $c, $b, $d, $a, $e], $order(0, FALSE, TRUE));
    // Preserve the old API when the independent flags are not passed.
    $this->assertSame([$d, $e, $a, $c, $b, $f], array_map('intval', array_column($repository->tasks($list, FALSE, '', 1), 'id')));
    $this->assertSame($order(2, TRUE, FALSE), array_map('intval', array_column($repository->tasks($list, FALSE, '', 2), 'id')));
    $repository->changeTask($b, ['compl' => 1]);
    $this->assertSame([$d, $e, $a, $f, $c, $b], array_map('intval', array_column($repository->tasks($list, TRUE, '', 2, TRUE, FALSE), 'id')));
  }


}
