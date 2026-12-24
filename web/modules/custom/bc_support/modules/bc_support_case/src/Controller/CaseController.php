<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\bc_support_case\SupportText;

/**
 * Lists BC Support cases.
 */
final class CaseController extends ControllerBase {

  /**
   * Builds the case list.
   */
  public function listing(): array {
    $request = \Drupal::request();
    $queue = \Drupal\bc_support_case\CaseSidebar::validQueue((string) $request->query->get('queue', 'inbox'));
    $group = (string) $request->query->get('group', '');
    $db = \Drupal::database();
    $query = $db->select('bc_support_case', 'c')
      ->fields('c', ['id', 'title', 'status', 'priority', 'assigned_uid', 'created_uid', 'changed']);
    \Drupal\bc_support_case\CaseSidebar::apply($query, $queue, $group);

    $search = mb_substr(trim((string) $request->query->get('q', '')), 0, 100);
    // Keep the selected queue and filters when opening or leaving a ticket.
    $list_query = array_intersect_key($request->query->all(), array_flip([
      'queue', 'group', 'q', 'status', 'priority', 'assignee', 'page', 'sort', 'dir',
    ]));
    $status = (string) $request->query->get('status', '');
    $priority = (string) $request->query->get('priority', '');
    $assignee = (string) $request->query->get('assignee', '');
    if (isset(\Drupal\bc_support_case\CaseWorkflow::statuses()[$status])) {
      $query->condition('c.status', $status);
    }
    if (isset(\Drupal\bc_support_case\CaseWorkflow::priorities()[$priority])) {
      $query->condition('c.priority', $priority);
    }
    if ($assignee !== '' && ctype_digit($assignee) &&
      array_key_exists((int) $assignee, \Drupal\bc_support_case\CaseWorkspace::assignees())) {
      $query->condition('c.assigned_uid', (int) $assignee);
    }
    if ($search !== '') {
      $like = '%' . $db->escapeLike($search) . '%';
      $matches = $query->orConditionGroup()
        ->condition('c.title', $like, 'LIKE');
      if (ctype_digit($search)) {
        $matches->condition('c.id', (int) $search);
      }
      // Public references are searchable independently of internal IDs.
      if ($db->schema()->fieldExists('bc_support_case', 'reference')) {
        $reference = strtoupper(trim($search, " []"));
        if (preg_match('/^[A-Z]{3}-[0-9]{3}-[0-9]{5}$/D', $reference)) {
          $matches->condition('c.reference', $reference);
        }
      }
      if ($db->schema()->tableExists('bc_support_mail_message')) {
        // Original sender only: a reply participant must not become the customer.
        $matches->where(
          'EXISTS (SELECT 1 FROM {bc_support_mail_message} m
            WHERE m.case_id = c.id
              AND m.id = (SELECT MIN(m0.id) FROM {bc_support_mail_message} m0 WHERE m0.case_id = c.id)
              AND m.sender LIKE :bc_search_sender)',
          [':bc_search_sender' => $like]
        );
      }
      $matches->where(
        'EXISTS (SELECT 1 FROM {users_field_data} u
          WHERE u.uid = c.created_uid AND u.uid > 0 AND u.mail LIKE :bc_search_user)',
        [':bc_search_user' => $like]
      );
      $query->condition($matches);
    }
    // Server-side sorting before pagination. Never interpolate a request
    // parameter as a SQL identifier: only these explicit keys are accepted.
    // In group queues, the customer's ranking is the shared work order.
    // An explicit column-sort selection still takes precedence.
    $sort = (string) $request->query->get('sort', $queue === 'group' ? 'customer_rank' : 'activity');
    $direction = strtolower((string) $request->query->get('dir', $sort === 'customer_rank' ? 'asc' : 'desc')) === 'asc' ? 'ASC' : 'DESC';
    $sort_columns = [
      'reference' => 'c.reference',
      'subject' => 'c.title',
      'status' => 'c.status',
      'priority' => 'c.priority',
      'activity' => 'c.changed',
    ];
    if ($sort === 'customer' && $db->schema()->tableExists('bc_support_mail_message')) {
      $query->addExpression("COALESCE(
        (SELECT LOWER(m.sender) FROM {bc_support_mail_message} m
         WHERE m.case_id = c.id ORDER BY m.id ASC LIMIT 1),
        (SELECT LOWER(u.mail) FROM {users_field_data} u
         WHERE u.uid = c.created_uid LIMIT 1), '')", 'sort_customer');
      $sort_columns['customer'] = 'sort_customer';
    }
    if ($sort === 'assignee') {
      $query->addExpression("COALESCE(
        (SELECT LOWER(u.name) FROM {users_field_data} u
         WHERE u.uid = c.assigned_uid AND u.default_langcode = 1 LIMIT 1), '')", 'sort_assignee');
      $sort_columns['assignee'] = 'sort_assignee';
    }
    if ($sort === 'replies' || $sort === 'last_reply') {
      $mail_table = $db->schema()->tableExists('bc_support_mail_message');
      $message_table = $db->schema()->tableExists('bc_support_case_message');
      if ($sort === 'replies') {
        $parts = [];
        if ($mail_table) {
          $parts[] = "GREATEST(0, (SELECT COUNT(*) FROM {bc_support_mail_message} m WHERE m.case_id = c.id) - 1)";
        }
        if ($message_table) {
          $parts[] = "(SELECT COUNT(*) FROM {bc_support_case_message} m WHERE m.case_id = c.id AND m.kind = 'reply')";
        }
        $query->addExpression($parts ? implode(' + ', $parts) : '0', 'sort_replies');
        $sort_columns['replies'] = 'sort_replies';
      }
      else {
        $mail_name = $mail_table
          ? "(SELECT LOWER(m.sender) FROM {bc_support_mail_message} m
             WHERE m.case_id = c.id AND m.id <> (SELECT MIN(m0.id) FROM {bc_support_mail_message} m0 WHERE m0.case_id = c.id)
             ORDER BY m.received DESC, m.id DESC LIMIT 1)" : "NULL";
        $mail_time = $mail_table
          ? "COALESCE((SELECT MAX(m.received) FROM {bc_support_mail_message} m
             WHERE m.case_id = c.id AND m.id <> (SELECT MIN(m0.id) FROM {bc_support_mail_message} m0 WHERE m0.case_id = c.id)), 0)" : '0';
        $staff_name = $message_table
          ? "(SELECT LOWER(COALESCE(u.name, 'Medarbejder')) FROM {bc_support_case_message} m
             LEFT JOIN {users_field_data} u ON u.uid = m.author_uid AND u.default_langcode = 1
             WHERE m.case_id = c.id AND m.kind = 'reply'
             ORDER BY m.created DESC, m.id DESC LIMIT 1)" : 'NULL';
        $staff_time = $message_table
          ? "COALESCE((SELECT MAX(m.created) FROM {bc_support_case_message} m
             WHERE m.case_id = c.id AND m.kind = 'reply'), 0)" : '0';
        $query->addExpression("CASE WHEN $mail_time >= $staff_time
          THEN COALESCE($mail_name, '') ELSE COALESCE($staff_name, '') END", 'sort_last_reply');
        $sort_columns['last_reply'] = 'sort_last_reply';
      }
    }
    if ($queue === 'group' && $db->schema()->fieldExists('bc_support_case', 'customer_rank')) {
      $query->addExpression('CASE WHEN c.customer_rank = 0 THEN 1 ELSE 0 END', 'rank_unset');
      $sort_columns['customer_rank'] = 'c.customer_rank';
    }
    $column = $sort_columns[$sort] ?? 'c.changed';
    if ($queue === 'group' && $sort === 'customer_rank') {
      $query->orderBy('rank_unset', 'ASC');
    }
    $query->orderBy($column, $direction)
      ->orderBy('c.id', 'DESC')
      ->extend('Drupal\\Core\\Database\\Query\\PagerSelectExtender')
      ->limit(25);
    $records = $query->execute()->fetchAll();

    $ids = array_map(static fn($record) => (int) $record->id, $records);
    $user_ids = [];
    foreach ($records as $record) {
      $user_ids[] = (int) $record->assigned_uid;
      $user_ids[] = (int) $record->created_uid;
    }
    $user_ids = array_values(array_unique(array_filter($user_ids)));
    $users = $user_ids
      ? \Drupal::entityTypeManager()->getStorage('user')->loadMultiple($user_ids)
      : [];

    $customers = [];
    $last_replies = [];
    $reply_counts = [];
    if ($ids && $db->schema()->tableExists('bc_support_mail_message')) {
      $mails = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['case_id', 'sender', 'received'])
        ->condition('case_id', $ids, 'IN')
        ->orderBy('m.id', 'ASC')->execute();
      foreach ($mails as $mail) {
        $id = (int) $mail->case_id;
        if (!isset($customers[$id])) {
          $customers[$id] = (string) $mail->sender;
          continue;
        }
        // The first email creates a ticket; later emails are replies.
        $reply_counts[$id] = ($reply_counts[$id] ?? 0) + 1;
        if (!isset($last_replies[$id]) || (int) $mail->received >= $last_replies[$id]['time']) {
          $last_replies[$id] = [
            'name' => (string) $mail->sender,
            'time' => (int) $mail->received,
          ];
        }
      }
    }
    if ($ids && $db->schema()->tableExists('bc_support_case_message')) {
      $messages = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['case_id', 'kind', 'author_uid', 'created'])
        ->condition('case_id', $ids, 'IN')
        ->condition('kind', 'reply')->execute()->fetchAll();
      $reply_users = [];
      foreach ($messages as $message) {
        $uid = (int) $message->author_uid;
        if ($uid > 0 && !isset($users[$uid])) {
          $reply_users[$uid] = $uid;
        }
      }
      if ($reply_users) {
        $users += \Drupal::entityTypeManager()->getStorage('user')->loadMultiple($reply_users);
      }
      foreach ($messages as $message) {
        $id = (int) $message->case_id;
        $reply_counts[$id] = ($reply_counts[$id] ?? 0) + 1;
        $uid = (int) $message->author_uid;
        $name = isset($users[$uid]) ? (string) $users[$uid]->getDisplayName() : (string) $this->t('Medarbejder');
        if (!isset($last_replies[$id]) || (int) $message->created >= $last_replies[$id]['time']) {
          $last_replies[$id] = [
            'name' => $name,
            'time' => (int) $message->created,
          ];
        }
      }
    }

    $date = \Drupal::service('date.formatter');
    $status_labels = \Drupal\bc_support_case\CaseWorkflow::statuses();
    $priority_labels = \Drupal\bc_support_case\CaseWorkflow::priorities();
    $ranks = [];
    if ($queue === 'group' && $ids && $db->schema()->fieldExists('bc_support_case', 'customer_rank')) {
      $ranks = $db->select('bc_support_case', 'r')
        ->fields('r', ['id', 'customer_rank'])
        ->condition('id', $ids, 'IN')->execute()->fetchAllKeyed();
    }
    $rows = [];
    foreach ($records as $record) {
      $id = (int) $record->id;
      $assigned_uid = (int) $record->assigned_uid;
      $created_uid = (int) $record->created_uid;
      $customer = $customers[$id] ?? (isset($users[$created_uid])
        ? (string) $users[$created_uid]->getEmail()
        : (string) $this->t('Ukendt'));
      $row = \Drupal\bc_support_case\CaseQueueTable::row(
        $record,
        Url::fromRoute('bc_support_case.view', ['case_id' => $id], ['query' => $list_query]),
        $customer,
        $last_replies[$id]['name'] ?? (string) $this->t('Intet svar endnu'),
        (int) ($reply_counts[$id] ?? 0),
        isset($users[$assigned_uid]) ? (string) $users[$assigned_uid]->getDisplayName() : (string) $this->t('Ikke tildelt')
      );
      if ($queue === 'group') {
        $rank = (int) ($ranks[$id] ?? 0);
        array_unshift($row['data'], $rank > 0 ? (string) $rank : '–');
      }
      $rows[] = $row;
    }
    $titles = [
      'inbox' => $this->t('Aktive supportsager'),
      'mine' => $this->t('Mine supportsager'),
      'unassigned' => $this->t('Ikke tildelte supportsager'),
      'closed' => $this->t('Lukkede og løste supportsager'),
      'group' => $this->t('Ticketgruppe: @name', ['@name' => $group]),
    ];
    $table = \Drupal\bc_support_case\CaseQueueTable::table(
      $rows, (string) $this->t('Ingen supportsager i det valgte filter.'),
      $sort, strtolower($direction), $list_query
    );
    if ($queue === 'group') {
      array_unshift($table['table']['#header'], [
        'data' => [
          '#type' => 'link',
          '#title' => $this->t('Kundeprioritet'),
          '#url' => Url::fromRoute('bc_support_case.list', [], [
            'query' => array_merge(array_diff_key($list_query, ['page' => TRUE]), ['sort' => 'customer_rank', 'dir' => 'asc']),
          ]),
        ],
      ]);
      $table['table']['#attributes']['class'][] = 'bc-support-group-ranked';
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-cases', 'bc-support-with-sidebar']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/case_workspace']],
      '#cache' => ['contexts' => ['user', 'url.query_args'], 'tags' => ['bc_support_case_list'], 'max-age' => 0],
      'navigation' => \Drupal\bc_support\SupportNavigation::build('bc_support_case.list'),
      'sidebar' => \Drupal\bc_support_case\CaseSidebar::render(NULL, $queue, $group),
      'content' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
        'heading' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support-standard-header']],
          'eyebrow' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#plain_text' => (string) $this->t('BC Support / Supportsager'),
            '#attributes' => ['class' => ['bc-support__eyebrow']],
          ],
          'title' => [
            '#type' => 'html_tag',
            '#tag' => 'h1',
            '#plain_text' => (string) ($titles[$queue] ?? $titles['inbox']),
          ],
        ],
        'filters' => \Drupal::formBuilder()->getForm(
          \Drupal\bc_support_case\Form\CaseListFilterForm::class
        ),
        'table_wrap' => $table,
        'pager' => ['#type' => 'pager'],
      ],
    ];
  }

  /**
   * Internal, self-contained workspace for one support ticket.
   */
  public function view(int $case_id): array {
    $db = \Drupal::database();
    $record = \Drupal\bc_support_case\CaseWorkspace::case($case_id);
    if (!$record) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    $request_query = \Drupal::request()->query;
    $return_query = array_intersect_key($request_query->all(), array_flip([
      'queue', 'group', 'q', 'status', 'priority', 'assignee', 'page',
    ]));
    $active_queue = \Drupal\bc_support_case\CaseSidebar::validQueue(
      (string) $request_query->get('queue', 'inbox')
    );
    $active_group = (string) $request_query->get('group', '');
    $tab = (string) $request_query->get('tab', 'general');
    if (!in_array($tab, ['general', 'reply', 'history', 'log', 'audit'], TRUE)) {
      $tab = 'general';
    }
    if ($tab === 'audit' && !$this->currentUser()->hasPermission('view bc support audit')) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    $date = \Drupal::service('date.formatter');
    $recipient = \Drupal\bc_support_case\CaseWorkspace::recipient($record);
    $url = static fn(string $which) => Url::fromRoute('bc_support_case.view',
      ['case_id' => $case_id], [
        'query' => $return_query + ['tab' => $which],
        'fragment' => $which === 'reply' ? 'bc-support-reply-editor' : '',
      ]);
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-internal-ticket', 'bc-support-with-sidebar']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/case_workspace', 'bc_support/note_modal']],
      '#cache' => ['contexts' => ['user.permissions', 'url.query_args:tab'], 'max-age' => 0],
      'navigation' => \Drupal\bc_support\SupportNavigation::build('bc_support_case.view'),
      'sidebar' => \Drupal\bc_support_case\CaseSidebar::render($record, $active_queue, $active_group),
      'content' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
      ],
      'header' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-ticket-header']],
        'back' => [
          '#type' => 'link',
          '#title' => $this->t('← Tilbage til supportsager'),
          '#url' => Url::fromRoute('bc_support_case.list', [], ['query' => $return_query]),
          '#attributes' => ['class' => ['bc-support__back', 'bc-support-ticket-header__back']],
        ],
        'number' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#value' => $this->t('SUPPORTSAG @ref', ['@ref' => \Drupal\bc_support_case\CaseReference::forId((int) $record->id)]),
          '#attributes' => ['class' => ['bc-support__eyebrow']],
        ],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h1',
          '#plain_text' => $record->title,
        ],
        'meta' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['bc-support-ticket-meta']],
          '#plain_text' => (string) $this->t('Kunde: @customer · Oprettet: @created · Opdateret: @updated', [
            '@customer' => $recipient ?? (string) $this->t('Ukendt'),
            '@created' => $date->format((int) $record->created, 'custom', 'd-m-Y H:i'),
            '@updated' => $date->format((int) $record->changed, 'custom', 'd-m-Y H:i'),
          ]),
        ],
      ],
      'actions' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-ticket-actions']],
        'edit' => [
          '#type' => 'link', '#title' => $this->t('Rediger titel / beskrivelse'),
          '#url' => Url::fromRoute('bc_support_case.edit', ['case_id' => $case_id]),
          '#attributes' => ['class' => ['button']],
        ],
        'note' => [
          '#type' => 'link', '#title' => $this->t('Tilføj note'),
          '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $case_id], [
            'query' => $return_query + ['note' => 'add'],
            'fragment' => 'bc-support-notes',
          ]),
          '#attributes' => ['class' => ['button']],
        ],
        'reply' => [
          '#type' => 'link', '#title' => $this->t('Svar'),
          '#url' => $url('reply'),
          '#attributes' => ['class' => ['button']],
        ],
        'follow' => \Drupal::formBuilder()->getForm(\Drupal\bc_support_case\Form\CaseFollowForm::class, $case_id),
      ],
      'faciendo_tasks' => \Drupal\bc_support_case\CaseFaciendo::enabled() && $this->currentUser()->hasPermission('use bc todo')
        ? $this->buildFaciendoTasks($case_id) : [],
      'notes' => $this->buildNotes($case_id),
      'quick' => \Drupal::formBuilder()->getForm(\Drupal\bc_support_case\Form\CaseQuickForm::class, $case_id),
      'tabs' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-ticket-tabs']],
      ],
      'pane' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-ticket-pane']],
      ],
    ];

    if ($this->currentUser()->hasPermission('use bc todo') &&
        \Drupal\bc_support_case\CaseFaciendo::enabled()) {
      // Do not open a required-list form when the case assignee has no
      // eligible Faciendo list. Render an inert control instead of a link.
      $build['#attached']['library'][] = 'bc_support/faciendo_bridge';
      $available_lists = \Drupal\bc_support_case\CaseFaciendo::listOptions(
        (int) $record->assigned_uid,
        (int) $this->currentUser()->id()
      );
      if ($available_lists) {
        $build['actions']['faciendo'] = [
          '#type' => 'link',
          '#title' => $this->t('Faciendo'),
          '#url' => Url::fromRoute('bc_support_case.faciendo_add', ['case_id' => $case_id]),
          '#attributes' => [
            'class' => ['button', 'use-ajax', 'bc-support-faciendo-add'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => '{"width":860,"dialogClass":"bc-support-faciendo-dialog"}',
          ],
        ];
      }
      else {
        $build['actions']['faciendo'] = [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->t('Faciendo'),
          '#attributes' => [
            'class' => ['button', 'bc-support-faciendo-disabled'],
            'aria-disabled' => 'true',
            'title' => $this->t('Den ansvarlige har ingen tilgængelig Faciendo-liste.'),
          ],
        ];
      }
    }

    // Billing is an optional submodule. Keep the case workspace functional
    // when it is not installed or the user lacks billing permissions.
    if (\Drupal::moduleHandler()->moduleExists('bc_support_billing')
      && $this->currentUser()->hasPermission('edit bc support billing')) {
      $build['actions']['billing'] = [
        '#type' => 'link',
        '#title' => $this->t('Fakturering'),
        '#url' => Url::fromRoute('bc_support_billing.edit', ['case_id' => $case_id]),
        '#attributes' => [
          'class' => ['button', 'use-ajax', 'bc-support-billing-open'],
          'data-dialog-type' => 'modal',
          'data-dialog-options' => '{"width":760,"dialogClass":"bc-support-billing-dialog"}',
        ],
      ];
      $build['#attached']['library'][] = 'bc_support/faciendo_bridge';
      $billing = $db->select('bc_support_billing', 'b')
        ->fields('b')->condition('case_id', $case_id)->execute()->fetchObject();
      $billing_status = [
        'open' => $this->t('Ikke klar'),
        'ready' => $this->t('Klar til fakturering'),
        'invoiced' => $this->t('Faktureret'),
      ];
      $billable_label = match ((int) ($billing->billable ?? 0)) {
        1 => $this->t('Ja'), 2 => $this->t('Nej'),
        default => $this->t('Ikke afklaret'),
      };
      $estimate = isset($billing->estimate_minutes)
        ? number_format((int) $billing->estimate_minutes / 60, 2, ',', '') . ' t'
        : '–';
      $hours = isset($billing->billing_minutes)
        ? number_format((int) $billing->billing_minutes / 60, 2, ',', '') . ' t'
        : '–';
      $build['billing_summary'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__panel', 'bc-support-billing-summary']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2',
          '#plain_text' => (string) $this->t('Fakturering')],
        'summary' => ['#type' => 'html_tag', '#tag' => 'p',
          '#plain_text' => (string) $this->t('Faktureres: @yes · Estimat: @estimate · Fakturerbare timer: @hours · Status: @status', [
            '@yes' => $billable_label,
            '@estimate' => $estimate,
            '@hours' => $hours,
            '@status' => $billing_status[$billing->status ?? 'open'] ?? $this->t('Ikke klar'),
          ])],
        'edit' => [
          '#type' => 'link', '#title' => $this->t('Rediger fakturering'),
          '#url' => Url::fromRoute('bc_support_billing.edit', ['case_id' => $case_id]),
          '#attributes' => [
            'class' => ['button', 'use-ajax', 'bc-support-billing-open'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => '{"width":760,"dialogClass":"bc-support-billing-dialog"}',
          ],
        ],
      ];
    }

    if ($this->currentUser()->hasPermission('delete bc support cases')) {
      $build['actions']['delete'] = [
        '#type' => 'link',
        '#title' => $this->t('Slet supportsag'),
        '#url' => Url::fromRoute('bc_support_case.delete', ['case_id' => $case_id]),
        '#attributes' => ['class' => ['button', 'bc-support-delete-case']],
      ];
    }

    foreach (['general' => 'Generelt', 'reply' => 'Svar', 'history' => 'Historik', 'log' => 'Log', 'audit' => 'Audit log'] as $key => $label) {
      if ($key === 'audit' && !$this->currentUser()->hasPermission('view bc support audit')) {
        continue;
      }
      $build['tabs'][$key] = [
        '#type' => 'link',
        '#title' => $this->t($label),
        '#url' => $url($key),
        '#attributes' => [
          'class' => ['bc-support-ticket-tab', $tab === $key ? 'is-active' : ''],
        ],
      ];
    }

    if ($tab === 'general') {
      $build['pane']['correspondence'] = $this->buildCorrespondence($case_id, $record);
      // Sent files are shown with their corresponding message below.
    }
    elseif ($tab === 'reply') {
      // The staff member needs the customer's latest question in view
      // while composing a reply; internal notes and staff mails are excluded.
      $incoming = NULL;
      if ($db->schema()->tableExists('bc_support_mail_message')) {
        $incoming = $db->select('bc_support_mail_message', 'm')
          ->fields('m', ['id', 'sender', 'body', 'html_body', 'received'])
          ->condition('case_id', $case_id)
          ->orderBy('received', 'DESC')
          ->orderBy('id', 'DESC')
          ->range(0, 1)->execute()->fetchObject();
      }
      $portal = NULL;
      if ($db->schema()->tableExists('bc_support_case_message')) {
        $portal = $db->select('bc_support_case_message', 'm')
          ->fields('m', ['author_uid', 'body', 'body_format', 'created'])
          ->condition('case_id', $case_id)
          ->condition('kind', 'customer_reply')
          ->orderBy('created', 'DESC')
          ->orderBy('id', 'DESC')
          ->range(0, 1)->execute()->fetchObject();
      }
      if ($incoming && (!$portal || (int) $incoming->received >= (int) $portal->created)) {
        // MailHtml applies the same strict HTML/CID sanitization as the
        // normal correspondence panel.
        $preview = trim((string) $incoming->html_body) !== ''
          ? \Drupal\bc_support_mail\MailHtml::render(
            (string) $incoming->html_body,
            \Drupal\bc_support_mail\MailImages::inlineSources((int) $incoming->id)
          )
          : SupportText::render((string) $incoming->body, 'plain_text');
        $author = (string) $incoming->sender;
        $received = (int) $incoming->received;
      }
      elseif ($portal) {
        $preview = SupportText::render((string) $portal->body, (string) $portal->body_format);
        $customer_user = \Drupal\user\Entity\User::load((int) $portal->author_uid);
        $author = $customer_user ? (string) $customer_user->getEmail() : (string) $this->t('Kunde');
        $received = (int) $portal->created;
      }
      else {
        $preview = SupportText::render((string) $record->description, (string) ($record->description_format ?? 'plain_text'));
        $author = $recipient ?: (string) $this->t('Kunde');
        $received = (int) $record->created;
      }
      $build['pane']['customer_context'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-reply-context']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $this->t('Seneste henvendelse fra kunden')],
        'meta' => [
          '#type' => 'html_tag', '#tag' => 'small',
          '#plain_text' => $author . ' · ' . $date->format($received, 'custom', 'd-m-Y H:i'),
        ],
        'body' => $preview,
      ];
      $build['pane']['reply_form'] = [
        '#type' => 'container',
        '#attributes' => ['id' => 'bc-support-reply-editor'],
        'form' => \Drupal::formBuilder()->getForm(
          \Drupal\bc_support_case\Form\CaseReplyForm::class, $case_id, 'reply'
        ),
      ];
    }
    elseif ($tab === 'history') {
      $build['pane']['closed_cases'] = $this->buildClosedCaseHistory($record);
    }
    elseif ($tab === 'log') {
      $events = $db->select('bc_support_case_activity', 'a')
        ->fields('a', ['id', 'action', 'source', 'created'])
        ->condition('case_id', $case_id)->orderBy('id', 'DESC')
        ->range(0, 100)->execute()->fetchAll();
      $build['pane']['log_heading'] = [
        '#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Aktiviteter'),
      ];
      foreach ($events as $event) {
        $labels = [
          'fields_updated' => 'Sagsfelter ændret',
          'mail_received' => 'E-mail modtaget',
          'case_created' => 'Sag oprettet',
          'case_edited' => 'Sag redigeret',
          'note_added' => 'Intern note tilføjet',
          'note_edited' => 'Intern note redigeret',
          'reply_sent' => 'Svar sendt',
          'reply_failed' => 'Mailafsendelse mislykkedes',
        ];
        $build['pane']['event_' . $event->id] = $this->entry(
          (string) $this->t($labels[$event->action] ?? $event->action),
          (string) $event->source,
          (int) $event->created
        );
      }
    }
    else {
      $events = $db->select('bc_support_case_activity', 'a')
        ->fields('a')->condition('case_id', $case_id)
        ->orderBy('id', 'DESC')->range(0, 200)->execute()->fetchAll();
      $build['pane']['intro'] = [
        '#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Audit log'),
      ];
      $rows = [];
      foreach ($events as $event) {
        $rows[] = [
          $date->format((int) $event->created, 'custom', 'd-m-Y H:i'),
          (string) $event->actor_uid,
          $event->action,
          $event->source,
          ['data' => ['#type' => 'html_tag', '#tag' => 'pre', '#plain_text' => (string) $event->changes]],
        ];
      }
      $build['pane']['audit'] = [
        '#type' => 'table',
        '#header' => [$this->t('Tid'), $this->t('Bruger-ID'), $this->t('Handling'), $this->t('Kilde'), $this->t('Ændringer')],
        '#rows' => $rows,
        '#empty' => $this->t('Ingen auditposter endnu.'),
        '#attributes' => ['class' => ['bc-support-ticket-audit']],
      ];
    }
    // Move the existing ticket content into the main column while keeping
    // all historical render arrays and access controls unchanged.
    foreach (['header', 'actions', 'billing_summary', 'faciendo_tasks', 'notes', 'quick', 'tabs', 'pane'] as $name) {
      if (!isset($build[$name])) {
        continue;
      }
      $build['content'][$name] = $build[$name];
      unset($build[$name]);
    }
    return $build;
  }

  /**
   * Small linked Faciendo tasks section, placed before internal notes.
   */
  private function buildFaciendoTasks(int $case_id): array {
    $items = \Drupal\bc_support_case\CaseFaciendo::linkedTasks($case_id, $this->currentUser());
    if (!$items) {
      return [];
    }
    $section = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['bc-support-faciendo-overview'],
        'id' => 'bc-support-faciendo-tasks',
      ],
      '#cache' => ['max-age' => 0],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['bc-support-faciendo-overview__heading']],
        '#plain_text' => (string) $this->t('Faciendo-opgaver (@count)', ['@count' => count($items)]),
      ],
      'tasks' => ['#type' => 'container', '#attributes' => ['class' => ['bc-support-faciendo-overview__items']]],
    ];
    $case = \Drupal\bc_support_case\CaseWorkspace::case($case_id);
    $reference = $case && trim((string) ($case->reference ?? '')) !== ''
      ? trim((string) $case->reference)
      : '#' . $case_id;
    $today = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Copenhagen')))->format('Y-m-d');
    $tomorrow = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Copenhagen')))->format('Y-m-d');
    foreach ($items as $task) {
      $id = (int) $task['id'];
      $complete = (int) $task['compl'] === 1;
      $due = (string) ($task['duedate'] ?? '');
      // Reuse the exact date-status color semantics of Faciendo's due badges.
      $status = '';
      if (!$complete && $due !== '') {
        $status = $due < $today ? 'overdue' :
          ($due === $today ? 'today' : ($due === $tomorrow ? 'tomorrow' : ''));
      }
      $classes = ['bc-support-faciendo-overview__task',
        $complete ? 'is-completed' : 'is-open'];
      if ($status !== '') {
        $classes[] = 'is-' . $status;
      }
      $entry = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-faciendo-overview__entry']],
        'link' => [
          '#type' => 'link',
          '#title' => ($complete ? '✓ ' : '') . '[' . $reference . '] ' . $task['title'],
          '#url' => Url::fromRoute('bc_todo.board', [], [
            'query' => ['list' => (int) $task['list_id'], 'task' => $id],
          ]),
          '#attributes' => [
            'class' => $classes,
            'title' => $task['list_name'] . ($due !== '' ? ' · ' . $due : ''),
          ],
        ],
      ];
      if (\Drupal\bc_support_case\CaseFaciendo::deletableTask($case_id, $id, $this->currentUser())) {
        $entry['delete'] = [
          '#type' => 'link',
          '#title' => '×',
          '#url' => Url::fromRoute('bc_support_case.faciendo_delete', [
            'case_id' => $case_id, 'task_id' => $id,
          ]),
          '#attributes' => [
            'class' => ['bc-support-faciendo-overview__delete'],
            'title' => (string) $this->t('Slet Faciendo-opgaven "@title"', ['@title' => $task['title']]),
            'aria-label' => (string) $this->t('Slet Faciendo-opgaven "@title"', ['@title' => $task['title']]),
          ],
        ];
      }
      $section['tasks']['task_' . $id] = $entry;
    }
    return $section;
  }

  /**
   * Small expandable internal notes, visible above case quick actions on all tabs.
   */
  private function buildNotes(int $case_id): array {
    $db = \Drupal::database();
    $section = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'bc-support-notes',
        'class' => ['bc-support-ticket-notes'],
      ],
      '#cache' => ['max-age' => 0],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->t('Interne noter'),
      ],
    ];
    if (!$db->schema()->tableExists('bc_support_case_message')) {
      return $section;
    }
    $notes = $db->select('bc_support_case_message', 'm')
      ->fields('m', ['id', 'author_uid', 'title', 'body', 'body_format', 'created'])
      ->condition('case_id', $case_id)
      ->condition('kind', 'note')
      ->orderBy('id', 'DESC')
      ->range(0, 100)->execute()->fetchAll();

    $uids = array_values(array_unique(array_filter(array_map(
      static fn($note) => (int) $note->author_uid, $notes
    ))));
    $users = $uids ? \Drupal::entityTypeManager()->getStorage('user')->loadMultiple($uids) : [];
    $formatter = \Drupal::service('date.formatter');
    $section['heading']['#value'] = $this->t('Interne noter (@count)', ['@count' => count($notes)]);
    if (!$notes) {
      $section['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Ingen interne noter på sagen endnu.'),
        '#attributes' => ['class' => ['bc-support-ticket-notes__empty']],
      ];
    }
    foreach ($notes as $item) {
      $body = trim((string) $item->body);
      $title = trim((string) $item->title);
      $author = isset($users[(int) $item->author_uid])
        ? (string) $users[(int) $item->author_uid]->getDisplayName()
        : (string) $this->t('Tidligere medarbejder');
      $section['note_' . $item->id] = [
        '#type' => 'html_tag',
        '#tag' => 'details',
        '#attributes' => ['class' => ['bc-support-ticket-note']],
        'summary' => [
          '#type' => 'html_tag',
          '#tag' => 'summary',
          '#attributes' => ['class' => ['bc-support-ticket-note__summary']],
          'info' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#attributes' => ['class' => ['bc-support-ticket-note__meta']],
            '#plain_text' => $author . ' · ' . $formatter->format((int) $item->created, 'custom', 'd-m-Y H:i'),
          ],
          'teaser' => [
            '#type' => 'html_tag',
            '#tag' => 'span',
            '#attributes' => ['class' => ['bc-support-ticket-note__teaser']],
            '#plain_text' => $title !== '' ? $title : (string) $this->t('Intern note'),
          ],
        ],
        'body' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['bc-support-ticket-note__body']],
          'text' => SupportText::render($body, (string) $item->body_format),
        ],
        'edit' => [
          '#type' => 'link',
          '#title' => $this->t('Rediger note'),
          '#url' => Url::fromRoute('bc_support_case.note_edit', [
            'case_id' => $case_id,
            'note_id' => (int) $item->id,
          ]),
          '#attributes' => [
            'class' => ['button', 'button--small', 'use-ajax', 'bc-support-note-edit'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => '{"width":860,"dialogClass":"bc-support-note-dialog"}',
          ],
        ],
      ];
    }
    $expand = \Drupal::request()->query->get('note') === 'add';
    $section['editor'] = [
      '#type' => 'html_tag',
      '#tag' => 'details',
      '#attributes' => [
        'id' => 'bc-support-note-editor',
        'class' => ['bc-support-ticket-note-editor'],
      ] + ($expand ? ['open' => 'open'] : []),
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'summary',
        '#value' => $this->t('Tilføj intern note'),
      ],
      'form' => \Drupal::formBuilder()->getForm(
        \Drupal\bc_support_case\Form\CaseNoteForm::class, $case_id, 'note'
      ),
    ];
    return $section;
  }

  /**
   * List previous closed tickets of the current case's original customer.
   *
   * Imported tickets commonly have created_uid=0, so use the first imported
   * email sender. For web-created cases also include the original user ID.
   * Other customer's tickets must never be shown in this staff-only view.
   */
  private function buildClosedCaseHistory(object $current): array {
    $db = \Drupal::database();
    $id = (int) $current->id;
    $uid = (int) $current->created_uid;
    $sender = NULL;
    if (\Drupal::moduleHandler()->moduleExists('bc_support_mail')
      && $db->schema()->tableExists('bc_support_mail_message')) {
      $sender = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['sender'])
        ->condition('case_id', $id)
        ->orderBy('id', 'ASC')
        ->range(0, 1)->execute()->fetchField() ?: NULL;
    }
    if (!$sender && $uid > 0) {
      $user = \Drupal\user\Entity\User::load($uid);
      $sender = $user ? $user->getEmail() : NULL;
    }
    $sender = is_string($sender) && filter_var($sender, FILTER_VALIDATE_EMAIL)
      ? mb_strtolower($sender) : NULL;
    // Include cases created by the verified Drupal account, even when the
    // current case was imported from IMAP with created_uid=0.
    $customer_uids = $uid > 0 ? [$uid] : [];
    if ($sender) {
      $matched_users = \Drupal::entityTypeManager()->getStorage('user')
        ->loadByProperties(['mail' => $sender]);
      foreach ($matched_users as $matched_user) {
        $customer_uids[] = (int) $matched_user->id();
      }
    }
    $customer_uids = array_values(array_unique(array_filter($customer_uids)));

    $result = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-customer-history']],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->t('Tidligere lukkede supportsager'),
      ],
    ];
    if (!$sender && !$customer_uids) {
      $result['empty'] = [
        '#type' => 'html_tag', '#tag' => 'p',
        '#value' => $this->t('Denne sag har ingen registreret kunde, der kan bruges til at finde historik.'),
      ];
      return $result;
    }

    $query = $db->select('bc_support_case', 'c')
      ->fields('c', ['id', 'title', 'status', 'created', 'changed'])
      ->condition('c.id', $id, '<>')
      ->condition('c.status', 'closed')
      ->orderBy('c.changed', 'DESC')
      ->range(0, 100);

    $identity = $query->orConditionGroup();
    if ($customer_uids) {
      $identity->condition('c.created_uid', $customer_uids, 'IN');
    }
    if ($sender && $db->schema()->tableExists('bc_support_mail_message')) {
      $subquery = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['case_id'])
        ->where('LOWER(m.sender) = :customer_sender', [':customer_sender' => $sender]);
      $identity->condition('c.id', $subquery, 'IN');
    }
    $query->condition($identity);

    $rows = [];
    foreach ($query->execute() as $case) {
      $rows[] = [
        ['data' => Link::fromTextAndUrl(\Drupal\bc_support_case\CaseReference::forId((int) $case->id),
          Url::fromRoute('bc_support_case.view', ['case_id' => $case->id]))->toRenderable()],
        ['data' => Link::fromTextAndUrl($case->title,
          Url::fromRoute('bc_support_case.view', ['case_id' => $case->id]))->toRenderable()],
        $this->statusLabels()[$case->status] ?? $case->status,
        \Drupal::service('date.formatter')->format((int) $case->created, 'custom', 'd-m-Y H:i'),
        \Drupal::service('date.formatter')->format((int) $case->changed, 'custom', 'd-m-Y H:i'),
      ];
    }
    $result['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Nr.'),
        $this->t('Emne'),
        $this->t('Status'),
        $this->t('Oprettet'),
        $this->t('Lukket / senest opdateret'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Kunden har ingen tidligere lukkede supportsager.'),
      '#attributes' => ['class' => ['bc-support-customer-history__table']],
    ];
    return $result;
  }

  /**
   * Customer correspondence, never internal notes.
   *
   * Inbound email and staff replies are displayed together (newest first).
   * Composing another reply does not duplicate the correspondence timeline.
   */
  private function buildCorrespondence(int $case_id, object $record): array {
    return \Drupal\bc_support_case\CaseCorrespondence::build($case_id, $record);
  }

    private function entry(string $heading, string $body, int $created, string $format = 'plain_text'): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-ticket-entry']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'strong', '#plain_text' => $heading],
      'time' => [
        '#type' => 'html_tag', '#tag' => 'small',
        '#value' => \Drupal::service('date.formatter')->format($created, 'custom', 'd-m-Y H:i'),
      ],
      'body' => [
        '#type' => 'html_tag', '#tag' => 'p',
        'text' => SupportText::render($body, $format),
      ],
    ];
  }

  /**
   * Status values.
   */
  public function statusLabels(): array {
    return \Drupal\bc_support_case\CaseWorkflow::statuses();
  }

  /**
   * Priority values.
   */
  public function priorityLabels(): array {
    return \Drupal\bc_support_case\CaseWorkflow::priorities();
  }

}
