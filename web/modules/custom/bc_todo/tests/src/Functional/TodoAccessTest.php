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

}
