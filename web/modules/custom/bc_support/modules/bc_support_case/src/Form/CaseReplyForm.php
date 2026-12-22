<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

/**
 * Independent Form API identity for customer-facing email replies.
 */
final class CaseReplyForm extends CaseMessageForm {

  public function getFormId(): string {
    return 'bc_support_case_reply_form';
  }

}
