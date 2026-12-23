<?php

declare(strict_types=1);

namespace Drupal\Tests\bc_support_case\Unit;

use Drupal\bc_support_case\CaseDeletion;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\bc_support_case\CaseDeletion
 * @group bc_support_case
 */
final class CaseDeletionTest extends TestCase {

  public function testRelatedTables(): void {
    $tables = CaseDeletion::relatedTables();
    self::assertSame([
      'bc_support_case_reply_file',
      'bc_support_case_follower',
      'bc_support_mail_image',
      'bc_support_mail_file',
      'bc_support_mail_message',
      'bc_support_case_message',
      'bc_support_case_activity',
    ], array_keys($tables));
    self::assertSame(['case_id'], array_values(array_unique(array_values($tables))));
  }

}
