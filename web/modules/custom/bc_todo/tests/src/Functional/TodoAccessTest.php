<?php

namespace Drupal\Tests\bc_todo\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * @group bc_todo
 */
final class TodoAccessTest extends BrowserTestBase {

  protected static $modules = ['bc_todo'];
  protected $defaultTheme = 'stark';

  public function testBoardAccess(): void {
    $this->drupalGet('todo');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('todo/api/lists');
    $this->assertSession()->statusCodeEquals(403);
    $noAccess = $this->drupalCreateUser([]);
    $this->drupalLogin($noAccess);
    $this->drupalGet('todo');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogout();
    $staff = $this->drupalCreateUser(['use bc todo']);
    $this->drupalLogin($staff);
    $this->drupalGet('todo');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '[data-bc-todo]');
    $this->drupalGet('todo/api/lists');
    $this->assertSession()->statusCodeEquals(200);
  }

  public function testDefaultListAndExportAccess(): void {
    $staff = $this->drupalCreateUser(['use bc todo']);
    $owner = $this->drupalCreateUser(['use bc todo']);
    $db = \Drupal::database();
    $shared = (int) $db->insert('bc_todo_list')->fields([
      'owner' => (int) $owner->id(), 'name' => 'Fælles', 'shared' => 1,
    ])->execute();
    $private = (int) $db->insert('bc_todo_list')->fields([
      'owner' => (int) $owner->id(), 'name' => 'Privat', 'shared' => 0,
    ])->execute();
    $db->insert('bc_todo_list_assignment')->fields(['uid' => (int) $staff->id(), 'list_id' => $shared])->execute();
    $this->drupalGet("todo/api/lists/$shared/export/rss");
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($staff);
    $this->drupalGet('todo/api/lists');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('"default_list":' . $shared);
    $this->drupalGet("todo/api/lists/$shared/export/csv");
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet("todo/api/lists/$shared/export/rss");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('<rss');
    $this->drupalGet("todo/api/lists/$private/export/csv");
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalLogout();
    $this->drupalLogin($owner);
    $this->drupalGet("todo/api/lists/$private/export/rss");
    $this->assertSession()->statusCodeEquals(404);
  }


}
