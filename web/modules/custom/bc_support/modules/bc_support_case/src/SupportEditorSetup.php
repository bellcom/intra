<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\editor\Entity\Editor;
use Drupal\filter\Entity\FilterFormat;

/**
 * Installs a small, isolated CKEditor 5 configuration for BC Support.
 */
final class SupportEditorSetup {

  public static function ensureInstalled(): void {
    // The dependency is declared for fresh installs; update existing sites.
    if (!\Drupal::moduleHandler()->moduleExists('ckeditor5')) {
      \Drupal::service('module_installer')->install(['ckeditor5']);
    }

    $format = FilterFormat::load('bc_support_simple');
    if (!$format) {
      $format = FilterFormat::create([
        'format' => 'bc_support_simple',
        'name' => 'BC Support – simpel tekst',
        'status' => TRUE,
        'weight' => 0,
        'filters' => [
          'filter_html' => [
            'status' => TRUE,
            'weight' => -10,
            'settings' => [
              'allowed_html' => '<p> <br> <strong> <em> <ul> <ol> <li> <a href hreflang>',
              'filter_html_help' => FALSE,
              'filter_html_nofollow' => TRUE,
            ],
          ],
          'filter_htmlcorrector' => ['status' => TRUE, 'weight' => 0],
        ],
      ]);
      $format->save();
    }

    $editor = Editor::load('bc_support_simple');
    if (!$editor) {
      $editor = Editor::create([
        'format' => 'bc_support_simple',
        'editor' => 'ckeditor5',
        'status' => TRUE,
        'settings' => [
          'toolbar' => [
            'items' => ['bold', 'italic', '|', 'bulletedList', 'numberedList', '|', 'link', '|', 'undo', 'redo'],
          ],
          'plugins' => [
            'ckeditor5_list' => [
              'properties' => ['reversed' => FALSE, 'startIndex' => FALSE, 'styles' => FALSE],
              'multiBlock' => TRUE,
            ],
          ],
        ],
        'image_upload' => ['status' => FALSE],
      ]);
      $editor->save();
    }

    // Only roles that can work with support cases are granted this format.
    // Avoid granting it globally to anonymous or authenticated users.
    $roles = \Drupal::entityTypeManager()->getStorage('user_role')->loadMultiple();
    foreach ($roles as $role) {
      if ($role->hasPermission('manage bc support cases')
        || $role->hasPermission('access bc support own cases')) {
        $permission = 'use text format bc_support_simple';
        if (!$role->hasPermission($permission)) {
          $role->grantPermission($permission)->save();
        }
      }
    }
  }

}
