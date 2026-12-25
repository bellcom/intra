<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Controller;

use Drupal\bc_support_case\CaseWorkspace;
use Drupal\bc_support_case\Form\CaseWorkspaceSettingsForm;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;

/**
 * Read-only overview of the support groups and incoming-mail rules.
 */
final class CaseGroupOverviewController extends ControllerBase {

  public function overview(): array {
    $config = $this->config('bc_support_case.workspace');
    $groups = array_values((array) ($config->get('groups') ?: []));
    $assignees = (array) ($config->get('group_assignees') ?: []);
    $staff = CaseWorkspace::assignees();
    $rules = (array) ($config->get('group_rules') ?: []);

    $build = $this->shell($this->t('Grupper og regler'));
    $build['content']['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Her kan du se, hvordan indgående supportsager grupperes og hvem de automatisk tildeles.'),
    ];

    if ($this->currentUser()->hasPermission('administer bc support')
      || $this->currentUser()->hasPermission('administer bc support groups')) {
      $build['content']['edit'] = [
        '#type' => 'link',
        '#title' => $this->t('Rediger grupper og regler'),
        '#url' => Url::fromRoute('bc_support_case.workspace_settings'),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ];
    }

    $group_rows = [];
    foreach ($groups as $group) {
      if (!is_string($group) || $group === '') {
        continue;
      }
      $uid = (int) ($assignees[$group] ?? 0);
      $group_rows[] = [
        ['data' => ['#plain_text' => $group]],
        ['data' => ['#plain_text' => $uid > 0 ? ($staff[$uid] ?? (string) $this->t('Ikke tilgængelig')) : (string) $this->t('Ikke tildelt')]],
      ];
    }
    $build['content']['groups'] = [
      '#type' => 'table',
      '#caption' => $this->t('Ticketgrupper'),
      '#header' => [$this->t('Gruppe'), $this->t('Standardansvarlig')],
      '#rows' => $group_rows,
      '#empty' => $this->t('Der er endnu ingen grupper.'),
    ];

    $rule_rows = [];
    foreach ($rules as $rule) {
      if (!is_string($rule) || !str_contains($rule, '|')) {
        continue;
      }
      [$group, $match] = array_map('trim', explode('|', $rule, 2));
      if ($group === '' || $match === '') {
        continue;
      }
      $domain = str_starts_with($match, '@');
      $rule_rows[] = [
        ['data' => ['#plain_text' => $group]],
        ['data' => ['#plain_text' => $domain ? (string) $this->t('E-maildomæne') : (string) $this->t('E-mailadresse')]],
        ['data' => ['#plain_text' => ltrim($match, '@')]],
      ];
    }
    $build['content']['rules'] = [
      '#type' => 'table',
      '#caption' => $this->t('Automatisk gruppering af afsendere'),
      '#header' => [$this->t('Gruppe'), $this->t('Matchtype'), $this->t('Adresse eller domæne')],
      '#rows' => $rule_rows,
      '#empty' => $this->t('Ingen automatiske regler er defineret.'),
    ];

    return $build;
  }


  /**
   * Editing keeps the same sidebar as the read-only overview.
   *
   * The route retains its original permission requirement. The form itself
   * remains the existing ConfigFormBase with its original validation.
   */
  public function settings(): array {
    $build = $this->shell($this->t('Rediger grupper og regler'));
    $build['content']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Tilbage til grupper og regler'),
      '#url' => Url::fromRoute('bc_support_case.workspace_overview'),
      '#attributes' => ['class' => ['bc-support-groups-back']],
    ];
    $build['content']['settings_form'] = \Drupal::formBuilder()->getForm(CaseWorkspaceSettingsForm::class);
    return $build;
  }

  /**
   * Shared support shell for both viewing and editing group rules.
   */
  private function shell($title): array {
    $can_manage_cases = $this->currentUser()->hasPermission('manage bc support cases');
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          'bc-support',
          'bc-support-standard-page',
          'bc-support-with-sidebar',
          'bc-support-groups-overview',
        ],
      ],
      '#attached' => [
        'library' => ['bc_support/dashboard', 'bc_support/case_workspace'],
      ],
      '#cache' => [
        'contexts' => ['user', 'user.permissions'],
        'tags' => ['config:bc_support_case.workspace'],
        'max-age' => 0,
      ],
      'navigation' => \Drupal\bc_support\SupportNavigation::build('bc_support_case.list'),
      'sidebar' => $can_manage_cases
        ? \Drupal\bc_support_case\CaseSidebar::render()
        : ['#markup' => ''],
      'content' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
        'heading' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support-standard-header']],
          'eyebrow' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#plain_text' => (string) $this->t('BC Support / Indstillinger'),
            '#attributes' => ['class' => ['bc-support__eyebrow']],
          ],
          'title' => [
            '#type' => 'html_tag',
            '#tag' => 'h1',
            '#plain_text' => (string) $title,
          ],
        ],
      ],
    ];
  }

}
