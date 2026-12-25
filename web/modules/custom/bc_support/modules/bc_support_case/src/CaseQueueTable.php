<?php
declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Core\Url;

/**
 * Shared ticket list rendering for staff and verified customers.
 *
 * Callers are responsible for restricting records and message statistics.
 */
final class CaseQueueTable {

  public static function row(object $case, Url $url, string $customer, string $last_reply, int $replies, string $assignee): array {
    $id = (int) $case->id;
    $reference = CaseReference::forId($id);
    $status = preg_replace('/[^a-z_]/', '', (string) $case->status);
    $subject = (string) $case->title;
    $fields = [
      $customer,
      (string) (CaseWorkflow::statuses()[$case->status] ?? $case->status),
      (string) (CaseWorkflow::priorities()[$case->priority] ?? $case->priority),
      $last_reply,
      (string) $replies,
      $assignee,
      \Drupal::service('date.formatter')->format((int) $case->changed, 'custom', 'd-m-Y H:i'),
    ];
    // Every visible value retains its full text in an accessible native
    // tooltip, while CSS truncates it to a single line.
    $cells = array_map(static fn(string $value): array => [
      'data' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#plain_text' => $value,
        '#attributes' => ['class' => ['bc-support-queue-value'], 'title' => $value],
      ],
    ], $fields);
    return [
      'data' => [
        ['data' => [
          '#type' => 'link', '#title' => $reference, '#url' => $url,
          '#attributes' => ['class' => ['bc-support-case-ref', 'bc-support-case-ref--' . $status]],
        ]],
        ['data' => [
          '#type' => 'link',
          '#title' => $subject,
          '#url' => $url,
          '#attributes' => ['class' => ['bc-support-queue-value'], 'title' => $subject],
        ]],
        ...$cells,
      ],
      'class' => ['bc-support-queue-row', 'bc-support-queue-status-' . $status],
    ];
  }

  public static function table(array $rows, string $empty, string $sort = 'activity', string $direction = 'desc', array $filters = []): array {
    $labels = [
      'reference' => t('Sagsnummer'), 'subject' => t('Emne'),
      'customer' => t('Kunde'), 'status' => t('Status'),
      'priority' => t('Prioritet'), 'last_reply' => t('Seneste svar fra'),
      'replies' => t('Antal svar'), 'assignee' => t('Ansvarlig'),
      'activity' => t('Seneste aktivitet'),
    ];
    $headers = [];
    foreach ($labels as $key => $label) {
      $next = $sort === $key && $direction === 'asc' ? 'desc' : 'asc';
      $query = $filters;
      unset($query['page']);
      $query['sort'] = $key;
      $query['dir'] = $next;
      $url = Url::fromRoute('bc_support_case.list', [], ['query' => $query])->toString();
      $marker = $sort === $key ? ($direction === 'asc' ? ' ▲' : ' ▼') : '';
      $headers[] = [
        'data' => [
          '#type' => 'inline_template',
          '#template' => '<a href="{{ url }}" class="bc-support-sort-link" title="{{ hint }}">{{ label }}{{ marker }}</a>',
          '#context' => [
            'url' => $url,
            'hint' => (string) t('Sortér efter @field', ['@field' => $label]),
            'label' => $label,
            'marker' => $marker,
          ],
        ],
      ];
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-queue-scroll']],
      'table' => [
        '#type' => 'table',
        '#attributes' => ['class' => ['bc-support-queue-table']],
        '#header' => $headers,
        '#rows' => $rows,
        '#empty' => $empty,
      ],
    ];
  }

}
