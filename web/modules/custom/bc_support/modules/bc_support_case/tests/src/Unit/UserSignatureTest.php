<?php

declare(strict_types=1);

namespace Drupal\Tests\bc_support_case\Unit;

use Drupal\bc_support_case\UserSignature;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\bc_support_case\UserSignature
 * @group bc_support_case
 */
final class UserSignatureTest extends TestCase {

  public function testNormalizeSignature(): void {
    self::assertSame("Med venlig hilsen\nSupport", UserSignature::normalize(" \r\nMed venlig hilsen\r\nSupport  \r\n"));
    self::assertSame('', UserSignature::normalize(" \r\n "));
    self::assertSame(2000, mb_strlen(UserSignature::normalize(str_repeat('x', 2100))));
  }

}
