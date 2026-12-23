<?php

namespace Drupal\Tests\bc_todo\Kernel;

use Drupal\bc_todo\Service\TodoRepository;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @group bc_todo
 */
final class TodoRepositoryTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'bc_todo'];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('bc_todo', ['bc_todo_list', 'bc_todo_task']);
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

}
