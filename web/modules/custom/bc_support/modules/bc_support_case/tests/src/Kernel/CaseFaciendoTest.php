<?php

declare(strict_types=1);

namespace Drupal\Tests\bc_support_case\Kernel;

use Drupal\bc_support_case\CaseFaciendo;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * @group bc_support_case
 */
final class CaseFaciendoTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'bc_support_case', 'bc_todo'];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('bc_todo', [
      'bc_todo_list', 'bc_todo_task', 'bc_todo_list_assignment',
    ]);
    $this->installSchema('bc_support_case', [
      'bc_support_case', 'bc_support_case_todo',
    ]);
  }

  private function list(string $name, int $owner, bool $shared): int {
    return (int) $this->container->get('database')
      ->insert('bc_todo_list')->fields([
        'owner' => $owner, 'name' => $name,
        'shared' => (int) $shared, 'created' => 1700000000,
      ])->execute();
  }

  /**
   * A repeated modal request cannot produce multiple task link rows.
   */
  public function testRequestTokenUniqueConstraint(): void {
    $db = $this->container->get('database');
    $list = $this->list('Fælles testliste', 10, TRUE);
    $first = (int) $db->insert('bc_todo_task')->fields([
      'list_id' => $list, 'title' => 'Første opgave',
      'note' => '', 'tags' => '', 'created' => 1700000000, 'changed' => 1700000000,
    ])->execute();
    $second = (int) $db->insert('bc_todo_task')->fields([
      'list_id' => $list, 'title' => 'Gentaget opgave',
      'note' => '', 'tags' => '', 'created' => 1700000001, 'changed' => 1700000001,
    ])->execute();
    $requestId = str_repeat('a', 64);
    $db->insert('bc_support_case_todo')->fields([
      'case_id' => 42, 'task_id' => $first, 'created_uid' => 10,
      'created' => 1700000000, 'request_id' => $requestId,
    ])->execute();
    $this->expectException(\Exception::class);
    $db->insert('bc_support_case_todo')->fields([
      'case_id' => 42, 'task_id' => $second, 'created_uid' => 10,
      'created' => 1700000001, 'request_id' => $requestId,
    ])->execute();
  }

  public function testAssignedListAndTaskOverviewAreAccessControlled(): void {
    $db = $this->container->get('database');
    $private = $this->list('Privat bruger 10', 10, FALSE);
    $otherPrivate = $this->list('Andens private', 20, FALSE);
    $shared = $this->list('Bruger 20 fælles', 10, TRUE);
    $unassigned = $this->list('Ingen tildeling', 20, TRUE);
    $db->insert('bc_todo_list_assignment')->fields([
      'uid' => 20, 'list_id' => $shared,
    ])->execute();

    $this->assertSame(
      [$shared => 'Fælles (tildelt): Bruger 20 fælles'],
      CaseFaciendo::listOptions(20, 10),
    );
    $this->assertSame(
      [$private => 'Privat: Privat bruger 10'],
      CaseFaciendo::listOptions(10, 10),
    );
    $this->assertNotContains($otherPrivate, array_keys(CaseFaciendo::listOptions(10, 10)));
    $this->assertNotContains($unassigned, array_keys(CaseFaciendo::listOptions(20, 10)));

    $case = (int) $db->insert('bc_support_case')->fields([
      'title' => 'En supportsag', 'assigned_uid' => 20,
      'created' => 1700000000, 'changed' => 1700000000,
    ])->execute();
    $now = 1700000000;
    $task = (int) $db->insert('bc_todo_task')->fields([
      'list_id' => $shared, 'title' => 'Faciendo-opgave',
      'note' => '', 'tags' => '', 'created' => $now, 'changed' => $now,
    ])->execute();
    $secret = (int) $db->insert('bc_todo_task')->fields([
      'list_id' => $otherPrivate, 'title' => 'Skjult opgave',
      'note' => '', 'tags' => '', 'created' => $now, 'changed' => $now,
    ])->execute();
    foreach ([$task, $secret] as $taskId) {
      $db->insert('bc_support_case_todo')->fields([
        'case_id' => $case, 'task_id' => $taskId,
        'created_uid' => 10, 'created' => $now,
      ])->execute();
    }

    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(20);
    $account->method('hasPermission')->willReturn(FALSE);
    $result = CaseFaciendo::linkedTasks($case, $account);
    $this->assertCount(1, $result);
    $this->assertSame($task, (int) $result[0]['id']);
    $this->assertSame('Faciendo-opgave', $result[0]['title']);
    $this->assertSame('Bruger 20 fælles', $result[0]['list_name']);
  }

}
