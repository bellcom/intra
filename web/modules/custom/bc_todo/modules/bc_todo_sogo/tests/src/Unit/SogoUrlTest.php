<?php

namespace Drupal\Tests\bc_todo_sogo\Unit;

use Drupal\bc_todo_sogo\Service\SogoSync;
use Drupal\Tests\UnitTestCase;

/**
 * @group bc_todo_sogo
 */
final class SogoUrlTest extends UnitTestCase {

  public function testAcceptsDedicatedSogoCalendarOnly(): void {
    $this->assertTrue(SogoSync::validUrl('https://sogo.bellcom.dk/SOGo/dav/js@bellcom.dk/Calendar/personal/'));
    $this->assertTrue(SogoSync::validUrl('https://sogo.bellcom.dk/SOGo/dav/js%40bellcom.dk/Calendar/personal/'));
    foreach ([
      'http://sogo.bellcom.dk/SOGo/dav/js@bellcom.dk/Calendar/personal/',
      'https://sogo.bellcom.dk.evil.example/SOGo/dav/js@bellcom.dk/Calendar/personal/',
      'https://sogo.bellcom.dk@evil.example/SOGo/dav/js@bellcom.dk/Calendar/personal/',
      'https://sogo.bellcom.dk:8443/SOGo/dav/js@bellcom.dk/Calendar/personal/',
      'https://sogo.bellcom.dk/SOGo/dav/js@bellcom.dk/Calendar/personal/?secret=x',
      'https://sogo.bellcom.dk/SOGo/dav/js@bellcom.dk/Calendar/../../other/',
      'https://sogo.bellcom.dk/SOGo/dav/js@bellcom.dk/Calendar/personal/#fragment',
    ] as $invalid) {
      $this->assertFalse(SogoSync::validUrl($invalid), $invalid);
    }
  }

}
