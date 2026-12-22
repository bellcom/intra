<?php

declare(strict_types=1);

namespace Drupal\Tests\bc_support_mail\Unit;

use Drupal\bc_support_mail\ReplyRecipients;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\bc_support_mail\ReplyRecipients
 */
final class ReplyRecipientsTest extends TestCase {

  /**
   * @dataProvider validAddresses
   */
  public function testValidAddress(string $input, string $expected): void {
    self::assertSame($expected, ReplyRecipients::validAddress($input));
  }

  public static function validAddresses(): array {
    return [
      'lowercase' => ['Test.User@Example.COM', 'test.user@example.com'],
      'trim' => ['  support@example.com  ', 'support@example.com'],
      'plus' => ['User+case@example.com', 'user+case@example.com'],
    ];
  }

  /**
   * @dataProvider invalidAddresses
   */
  public function testInvalidAddress(string $input): void {
    self::assertNull(ReplyRecipients::validAddress($input));
  }

  public static function invalidAddresses(): array {
    return [
      'empty' => [''],
      'missing host' => ['user@'],
      'newline' => ["user@example.com\nBcc: other@example.com"],
      'comma list' => ['one@example.com, two@example.com'],
      'overlong' => [str_repeat('a', 250) . '@example.com'],
    ];
  }

  public function testHeaderDeduplicatesAndRejectsBadAddresses(): void {
    $items = [
      (object) ['mailbox' => 'First', 'host' => 'Example.com'],
      (object) ['mailbox' => 'first', 'host' => 'example.com'],
      (object) ['mailbox' => 'invalid', 'host' => ''],
      (object) ['mailbox' => 'second', 'host' => 'example.com'],
    ];
    self::assertSame(
      'first@example.com, second@example.com',
      ReplyRecipients::fromHeader($items)
    );
  }

}
