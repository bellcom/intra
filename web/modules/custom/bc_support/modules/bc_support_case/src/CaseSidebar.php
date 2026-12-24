<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Core\Url;

/**
 * Shared ticket navigation and admin-defined dynamic group filters.
 *
 * Group rules select tickets by their original sender's email address or
 * domain, without rewriting the existing manual assignment on the ticket.
 */
final class CaseSidebar {

  /**
   * Supported filter names, including archived tickets.
   */
  public static function validQueue(string $queue): string {
    return in_array($queue, ['inbox', 'mine', 'unassigned', 'closed', 'group'], TRUE)
      ? $queue : 'inbox';
  }

  /**
   * All configured dynamic rules in the form "Group|@domain.dk".
   *
   * Exact email matches are also supported, e.g. "Group|person@domain.dk".
   */
  public static function rules(): array {
    $rows = \Drupal::config('bc_support_case.workspace')->get('group_rules') ?: [];
    $rules = [];
    foreach ($rows as $line) {
      if (!is_string($line) || !str_contains($line, '|')) {
        continue;
      }
      [$group, $match] = array_map('trim', explode('|', $line, 2));
      if ($group === '' || $match === '') {
        continue;
      }
      $rules[$group][] = mb_strtolower($match);
    }
    return $rules;
  }

  /**
   * Apply the current queue to a Drupal DB query with table alias c.
   */
  public static function apply($query, string $queue, string $group = ''): void {
    $queue = self::validQueue($queue);
    if ($queue === 'closed') {
      $query->condition('c.status', CaseWorkflow::FINISHED, 'IN');
      return;
    }
    $query->condition('c.status', CaseWorkflow::ACTIVE, 'IN');
    if ($queue === 'mine') {
      $query->condition('c.assigned_uid', (int) \Drupal::currentUser()->id());
    }
    elseif ($queue === 'unassigned') {
      $query->condition('c.assigned_uid', 0);
    }
    elseif ($queue === 'group') {
      $groups = CaseWorkspace::groups();
      if ($group === '' || !array_key_exists($group, $groups)) {
        // Never allow an invalid group to show all tickets.
        $query->condition('c.id', 0);
        return;
      }
      $conditions = $query->orConditionGroup();
      $conditions->condition('c.support_group', $group);
      // Sender rules are fallback filters for older tickets without a group;
      // explicitly grouped tickets must not show in multiple queues.
      $rules = self::rules()[$group] ?? [];
      $mail_table_exists = \Drupal::database()->schema()->tableExists('bc_support_mail_message');
      foreach ($rules as $index => $match) {
        $domain = str_starts_with($match, '@');
        $mail_parameter = ':bc_support_rule_mail_' . $index;
        $user_parameter = ':bc_support_rule_user_' . $index;
        $operator = $domain ? 'LIKE' : '=';
        // Never match a later participant: only the earliest imported sender.
        $comparison = "LOWER(m.sender) $operator $mail_parameter";
        if ($mail_table_exists) {
          $conditions->where(
            "(c.support_group = '' AND EXISTS (SELECT 1 FROM {bc_support_mail_message} m
              WHERE m.case_id = c.id
                AND m.id = (SELECT MIN(m0.id) FROM {bc_support_mail_message} m0 WHERE m0.case_id = c.id)
                AND $comparison))",
            [$mail_parameter => ($domain ? '%' . $match : $match)]
          );
        }
        // Also include customers who created cases directly in Drupal.
        $conditions->where(
          "(c.support_group = '' AND EXISTS (SELECT 1 FROM {users_field_data} u
            WHERE u.uid = c.created_uid AND u.uid > 0
            AND LOWER(u.mail) $operator $user_parameter))",
          [$user_parameter => ($domain ? '%' . $match : $match)]
        );
      }
      $query->condition($conditions);
    }
  }

  private static function count(string $queue, string $group = ''): int {
    $query = \Drupal::database()->select('bc_support_case', 'c');
    self::apply($query, $queue, $group);
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Sidebar with useful ticket facts and familiar quick filters.
   */
  public static function render(?object $case = NULL, string $active = 'inbox', string $selected_group = ''): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-side']],
      '#cache' => ['contexts' => ['user', 'url.query_args'], 'max-age' => 0],
      'start' => [
        '#type' => 'link',
        '#title' => t('Start / BC Support'),
        '#url' => Url::fromRoute('bc_support.dashboard'),
        '#attributes' => ['class' => ['bc-support-side__start']],
      ],
    ];
    $build['create'] = [
      '#type' => 'link',
      '#title' => t('Opret supportsag'),
      '#url' => Url::fromRoute('bc_support_case.add'),
      '#attributes' => ['class' => ['bc-support-side__create']],
    ];
    if ($case) {
      $recipient = CaseWorkspace::recipient($case);
      $assignees = CaseWorkspace::assignees();
      $groups = CaseWorkspace::groups();
      $formatter = \Drupal::service('date.formatter');
      $source = \Drupal::database()->schema()->tableExists('bc_support_mail_message')
        && \Drupal::database()->select('bc_support_mail_message', 'm')
          ->condition('case_id', (int) $case->id)
          ->countQuery()->execute()->fetchField()
        ? (string) t('E-mail') : (string) t('Webformular');
      $facts = [
        [(string) t('Sagsnummer'), \Drupal\bc_support_case\CaseReference::forId((int) $case->id)],
        [(string) t('Kunde'), $recipient ?: (string) t('Ukendt')],
        [(string) t('Gruppe'), $groups[$case->support_group ?? ''] ?? ($case->support_group ?: (string) t('Ingen gruppe'))],
        [(string) t('Ansvarlig'), $assignees[(int) $case->assigned_uid] ?? (string) t('Ikke tildelt')],
        [(string) t('Type'), CaseWorkspace::types()[$case->case_type] ?? $case->case_type],
        [(string) t('Status'), CaseWorkspace::statuses()[$case->status] ?? $case->status],
        [(string) t('Prioritet'), CaseWorkspace::priorities()[$case->priority] ?? $case->priority],
        [(string) t('Oprettet'), $formatter->format((int) $case->created, 'custom', 'd-m-Y H:i')],
        [(string) t('Opdateret'), $formatter->format((int) $case->changed, 'custom', 'd-m-Y H:i')],
        [(string) t('Kilde'), $source],
      ];
      $build['info'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-side__panel']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Sagsinformation')],
      ];
      foreach ($facts as [$label, $value]) {
        $key = 'fact_' . count($build['info']);
        $build['info'][$key] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support-side__fact']],
          'label' => ['#type' => 'html_tag', '#tag' => 'span', '#plain_text' => (string) $label],
          'value' => ['#type' => 'html_tag', '#tag' => 'strong', '#plain_text' => (string) $value],
        ];
      }
    }
    $build['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-side__panel']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Hurtigfilter')],
    ];
    $items = [
      'inbox' => t('Indbakke'),
      'mine' => t('Mine sager'),
      'unassigned' => t('Ikke tildelt'),
      'closed' => t('Lukkede / løste'),
    ];
    foreach ($items as $key => $label) {
      $build['filters'][$key] = self::link((string) $label, self::count($key),
        ['queue' => $key], $active === $key && $key !== 'group');
    }
    $groups = CaseWorkspace::groups();
    unset($groups['']);
    $build['groups'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-side__panel']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Ticketgrupper')],
    ];
    foreach (array_values($groups) as $index => $group) {
      $build['groups']['group_' . $index] = self::link((string) $group,
        self::count('group', (string) $group),
        ['queue' => 'group', 'group' => $group],
        $active === 'group' && $selected_group === $group);
    }
    if (!$groups) {
      $build['groups']['empty'] = [
        '#type' => 'html_tag', '#tag' => 'p',
        '#attributes' => ['class' => ['bc-support-side__empty']],
        '#value' => t('Ingen grupper oprettet endnu.'),
      ];
    }
    if (\Drupal::currentUser()->hasPermission('administer bc support')) {
      $build['groups']['settings'] = [
        '#type' => 'link',
        '#title' => t('Administrér grupper og regler'),
        '#url' => Url::fromRoute('bc_support_case.workspace_settings'),
        '#attributes' => ['class' => ['bc-support-side__settings']],
      ];
    }
    return $build;
  }

  private static function link(string $label, int $count, array $params, bool $active): array {
    return [
      '#type' => 'link',
      '#title' => $label . ' (' . $count . ')',
      '#url' => Url::fromRoute('bc_support_case.list', [], ['query' => $params]),
      '#attributes' => [
        'class' => ['bc-support-side__filter', $active ? 'is-active' : ''],
      ],
    ];
  }

}
