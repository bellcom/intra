<?php

namespace Drupal\Tests\bc_todo\Kernel;

use Drupal\bc_todo\Service\TodoRepository;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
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
    return new TodoRepository($this->container->get('database'), $account, $this->container->get('datetime.time'));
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

}
