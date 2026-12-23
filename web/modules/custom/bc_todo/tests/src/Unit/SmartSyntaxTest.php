<?php

namespace Drupal\Tests\bc_todo\Unit;

use Drupal\bc_todo\Upstream\MTTSmartSyntax;
use Drupal\Tests\UnitTestCase;

/**
 * @group bc_todo
 */
final class SmartSyntaxTest extends UnitTestCase {

  public function testQuickEntry(): void {
    require_once dirname(__DIR__, 3) . '/upstream/MTTSmartSyntax.php';
    $parser = MTTSmartSyntax::instance();
    $this->assertSame([
      'prio' => 2,
      'title' => 'Kontrollér backup',
      'tags' => 'drift,server',
      'duedate' => '2027-01-05',
    ], $parser->parse('+2 Kontrollér backup #drift #server @05.01.2027'));
    $this->assertSame('2028-02-29', $parser->parse('Test @2028-02-29')['duedate']);
    $this->assertNull($parser->parse('Test @99999999999999d')['duedate']);
    $this->assertNull($parser->parse('Test @2027-00-05')['duedate']);
    $this->assertSame('Test navn', $parser->parse('Test navn')['title']);
    $url = 'https://example.com/tasks/@5d';
    $this->assertSame($url, $parser->parse($url)['title']);
    $this->assertNull($parser->parse($url)['duedate']);
    $this->assertSame('Link ' . $url, $parser->parse('Link ' . $url . ' #drift @2027-01-05')['title']);
    $this->assertSame('2027-01-05', $parser->parse($url . ' @2027-01-05')['duedate']);
  }

}
