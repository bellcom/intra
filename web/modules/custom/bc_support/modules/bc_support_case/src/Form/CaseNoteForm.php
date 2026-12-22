<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

/**
 * Independent Form API identity for internal staff notes.
 */
final class CaseNoteForm extends CaseMessageForm {

  public function getFormId(): string {
    return 'bc_support_case_note_form';
  }

}
