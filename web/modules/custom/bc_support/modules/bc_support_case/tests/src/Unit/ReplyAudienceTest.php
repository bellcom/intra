<?php

declare(strict_types=1);

namespace Drupal\Tests\bc_support_case\Unit;

use Drupal\bc_support_case\ReplyAudience;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Customer-facing outbound reply recipient checks.
 *
 * @coversDefaultClass \Drupal\bc_support_case\ReplyAudience
 */
final class ReplyAudienceTest extends TestCase {

  #[DataProvider('recipients')]
  public function testRecipients(string $to, ?string $cc, string $email, bool $expected): void {
    self::assertSame($expected, ReplyAudience::includes($to, $cc, $email));
  }

  public static function recipients(): array {
    return [
      'to' => ['customer@example.com', '', 'customer@example.com', TRUE],
      'cc' => ['first@example.com', 'customer@example.com', 'customer@example.com', TRUE],
      'case insensitive' => ['FIRST@EXAMPLE.COM', ' SECOND@EXAMPLE.COM ', 'second@example.com', TRUE],
      'semicolon' => ['first@example.com', 'second@example.com;third@example.com', 'third@example.com', TRUE],
      'substring rejected' => ['first@example.com', 'notcustomer@example.com', 'customer@example.com', FALSE],
      'different customer' => ['first@example.com', 'second@example.com', 'third@example.com', FALSE],
      'invalid email' => ['first@example.com', 'second@example.com', 'invalid', FALSE],
      'empty' => ['first@example.com', NULL, '', FALSE],
      'cc prefix attack' => ['first@example.com', 'support@example.com.attacker.test', 'support@example.com', FALSE],
      'cc whitespace' => ['first@example.com', ' second@example.com , third@example.com ', 'third@example.com', TRUE],
      'address injection' => ['first@example.com', 'victim@example.com\nBcc: other@example.com', 'other@example.com', FALSE],
      'no cc' => ['first@example.com', NULL, 'other@example.com', FALSE],
    ];
  }

}
