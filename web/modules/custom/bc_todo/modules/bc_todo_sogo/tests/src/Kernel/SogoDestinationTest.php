<?php

namespace Drupal\Tests\bc_todo_sogo\Kernel;

use Drupal\bc_todo_sogo\Service\SogoSync;
use Drupal\KernelTests\KernelTestBase;

/**
 * @group bc_todo_sogo
 */
final class SogoDestinationTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'bc_todo', 'bc_todo_sogo'];

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('bc_todo', [
      'bc_todo_list', 'bc_todo_task', 'bc_todo_list_assignment',
    ]);
    $this->installSchema('bc_todo_sogo', ['bc_todo_sogo_map']);
  }

  private function destinationService(): SogoSync {
    return new SogoSync(
      $this->container->get('database'),
      $this->container->get('http_client'),
      $this->container->get('keyvalue'),
      $this->container->get('state'),
      $this->container->get('lock'),
      $this->container->get('logger.factory'),
      $this->container->get('datetime.time'),
    );
  }

  private function list(string $name, int $owner, bool $shared): int {
    return (int) $this->container->get('database')
      ->insert('bc_todo_list')->fields([
        'name' => $name, 'owner' => $owner, 'shared' => (int) $shared,
        'created' => 1700000000,
      ])->execute();
  }

  public function testListsRequireExactUserAssignment(): void {
    $db = $this->container->get('database');
    $own = $this->list('Min private', 10, FALSE);
    $other = $this->list('Andens private', 20, FALSE);
    $assigned = $this->list('Tildelt fælles', 20, TRUE);
    $otherAssigned = $this->list('En andens fælles', 10, TRUE);
    $unassigned = $this->list('Ikke tildelt', 10, TRUE);
    $db->insert('bc_todo_list_assignment')->fields([
      'uid' => 10, 'list_id' => $assigned,
    ])->execute();
    $db->insert('bc_todo_list_assignment')->fields([
      'uid' => 20, 'list_id' => $otherAssigned,
    ])->execute();

    $sync = $this->destinationService();
    $options = $sync->eligibleLists(10);

    $this->assertSame('Privat: Min private', $options[$own]);
    $this->assertSame('Fælles (tildelt dig): Tildelt fælles', $options[$assigned]);
    $this->assertArrayNotHasKey($other, $options);
    $this->assertArrayNotHasKey($otherAssigned, $options);
    $this->assertArrayNotHasKey($unassigned, $options);
    $this->assertSame([], $sync->eligibleLists(0));

    // Revocation blocks access immediately, even though list remains shared.
    $db->delete('bc_todo_list_assignment')->condition('uid', 10)->execute();
    $this->assertArrayNotHasKey($assigned, $sync->eligibleLists(10));
  }

}
