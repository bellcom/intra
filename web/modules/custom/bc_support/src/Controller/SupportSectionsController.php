<?php

declare(strict_types=1);

namespace Drupal\bc_support\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;

/**
 * Read-only ticket-based customer, email and reporting views.
 */
final class SupportSectionsController extends ControllerBase {

  private function shell(string $title, string $description): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-section', 'bc-support-standard-page', 'bc-support-with-sidebar']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/case_workspace']],
      '#cache' => ['contexts' => ['user', 'user.permissions', 'url.query_args'], 'max-age' => 0],
      'navigation' => \Drupal\bc_support\SupportNavigation::build(\Drupal::routeMatch()->getRouteName()),
      'header' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-section__header', 'bc-support-standard-header']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h1', '#plain_text' => $title],
        'description' => ['#type' => 'html_tag', '#tag' => 'p', '#plain_text' => $description],
      ],
    ];
  }

  /**
   * Match the same navigation/sidebar/content grid as all other staff pages.
   */
  private function finish(array $build): array {
    $content = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
    ];
    foreach (array_keys($build) as $key) {
      if (!str_starts_with((string) $key, '#') && $key !== 'navigation') {
        $content[$key] = $build[$key];
        unset($build[$key]);
      }
    }
    $build['sidebar'] = \Drupal\bc_support_case\CaseSidebar::render();
    $build['content'] = $content;
    return $build;
  }

  private function empty(string $message): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#plain_text' => $message,
      '#attributes' => ['class' => ['bc-support__empty']],
    ];
  }

  /**
   * Customer list inferred from original ticket creators, not mail replies.
   */
  public function customers(): array {
    $build = $this->shell((string) $this->t('Kunder'), (string) $this->t('Kunder med registrerede supportsager. Organisationer kan tilføjes senere.'));
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case')) {
      $build['empty'] = $this->empty((string) $this->t('Sagsmodulet er ikke installeret.'));
      return $this->finish($build);
    }
    $cases = $db->select('bc_support_case', 'c')
      ->fields('c', ['id', 'created_uid', 'status', 'changed'])
      ->orderBy('changed', 'DESC')
      ->range(0, 1000)->execute()->fetchAll();

    $mail_by_case = [];
    if ($db->schema()->tableExists('bc_support_mail_message')) {
      // The first mail per ticket is the original customer; later replies
      // must not cause another participant to be counted as the customer.
      $q = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['case_id', 'sender'])
        ->orderBy('id', 'ASC');
      foreach ($q->execute() as $row) {
        $mail_by_case[(int) $row->case_id] ??= (string) $row->sender;
      }
    }

    $uids = array_values(array_unique(array_filter(array_map(
      static fn($c) => (int) $c->created_uid, $cases
    ))));
    $users = $uids ? \Drupal::entityTypeManager()->getStorage('user')->loadMultiple($uids) : [];
    $customers = [];
    foreach ($cases as $case) {
      $from_mail = isset($mail_by_case[(int) $case->id]);
      $author = $users[(int) $case->created_uid] ?? NULL;
      // Internal staff-created tickets are not customer accounts.
      if (!$from_mail && ($author === NULL || $author->hasPermission('manage bc support cases'))) {
        continue;
      }
      $email = $from_mail
        ? $mail_by_case[(int) $case->id]
        : $author->getEmail();
      $email = mb_strtolower(trim((string) $email));
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        continue;
      }
      if (!isset($customers[$email])) {
        $customers[$email] = ['count' => 0, 'active' => 0, 'latest' => 0, 'case_id' => 0];
      }
      $customers[$email]['count']++;
      if (in_array($case->status, \Drupal\bc_support_case\CaseWorkflow::ACTIVE, TRUE)) {
        $customers[$email]['active']++;
      }
      if ((int) $case->changed > $customers[$email]['latest']) {
        $customers[$email]['latest'] = (int) $case->changed;
        $customers[$email]['case_id'] = (int) $case->id;
      }
    }
    uasort($customers, static fn($a, $b) => $b['latest'] <=> $a['latest']);
    $rows = [];
    $date = \Drupal::service('date.formatter');
    foreach ($customers as $email => $stats) {
      $rows[] = [
        ['data' => Link::fromTextAndUrl($email, Url::fromRoute('bc_support_case.view', ['case_id' => $stats['case_id']]))->toRenderable()],
        $stats['count'],
        $stats['active'],
        $date->format($stats['latest'], 'custom', 'd-m-Y H:i'),
      ];
    }
    $build['list'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-table-scroll']],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Kunde / e-mail'), $this->t('Sager i alt'), $this->t('Aktive sager'), $this->t('Seneste aktivitet')],
        '#rows' => $rows,
        '#empty' => $this->t('Ingen registrerede kunder endnu.'),
        '#attributes' => ['class' => ['bc-support-section__table']],
      ],
    ];
    $build['notice'] = $this->empty((string) $this->t('Oversigten bygger på op til 1.000 seneste sager og viser endnu ikke et selvstændigt kundekartotek.'));
    return $this->finish($build);
  }

  /**
   * Imported mail metadata only, never raw email bodies or credentials.
   */
  public function emails(): array {
    $build = $this->shell((string) $this->t('E-mail'), (string) $this->t('Seneste e-mails importeret til BC Support.'));
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_message')) {
      $build['empty'] = $this->empty((string) $this->t('Mailimport er endnu ikke tilgængelig.'));
      return $this->finish($build);
    }
    $query = $db->select('bc_support_mail_message', 'm')
      ->fields('m', ['case_id', 'sender', 'subject', 'received'])
      ->orderBy('received', 'DESC')
      ->extend('Drupal\\Core\\Database\\Query\\PagerSelectExtender')
      ->limit(30);
    $rows = [];
    $date = \Drupal::service('date.formatter');
    foreach ($query->execute() as $message) {
      $rows[] = [
        $date->format((int) $message->received, 'custom', 'd-m-Y H:i'),
        ['data' => ['#plain_text' => $message->sender]],
        ['data' => Link::fromTextAndUrl((string) $message->subject,
          Url::fromRoute('bc_support_case.view', ['case_id' => $message->case_id]))->toRenderable()],
        ['data' => Link::fromTextAndUrl(\Drupal\bc_support_case\CaseReference::forId((int) $message->case_id),
          Url::fromRoute('bc_support_case.view', ['case_id' => $message->case_id]))->toRenderable()],
      ];
    }
    $build['list'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-table-scroll']],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Modtaget'), $this->t('Afsender'), $this->t('Emne'), $this->t('Sag')],
        '#rows' => $rows,
        '#empty' => $this->t('Ingen importerede mails endnu.'),
        '#attributes' => ['class' => ['bc-support-section__table']],
      ],
    ];
    $build['pager'] = ['#type' => 'pager'];
    if ($this->currentUser()->hasPermission('administer bc support mail') &&
      \Drupal::moduleHandler()->moduleExists('bc_support_mail')) {
      $build['import'] = [
        '#type' => 'link',
        '#title' => $this->t('Mailimport og indstillinger'),
        '#url' => Url::fromRoute('bc_support_mail.import'),
        '#attributes' => ['class' => ['bc-support__all-cases-link']],
      ];
    }
    return $this->finish($build);
  }

  /**
   * Simple real counts, not invented service/SLA performance metrics.
   */
  public function reports(): array {
    $build = $this->shell((string) $this->t('Rapporter'), (string) $this->t('Fordeling af supportsager efter status, prioritet og gruppe.'));
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case')) {
      $build['empty'] = $this->empty((string) $this->t('Ingen sagsdata tilgængelige.'));
      return $this->finish($build);
    }
    if (\Drupal::moduleHandler()->moduleExists('bc_support_billing')
      && $this->currentUser()->hasPermission('view bc support billing reports')) {
      $build['billing_report'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__panel', 'bc-support-section__report']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $this->t('Fakturering')],
        'description' => ['#type' => 'html_tag', '#tag' => 'p',
          '#plain_text' => (string) $this->t('Filtrér fakturerbare timer og eksporter alle relevante supportsager til CSV.')],
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Åbn faktureringsoversigt'),
          '#url' => Url::fromRoute('bc_support_billing.report'),
          '#attributes' => ['class' => ['button']],
        ],
      ];
    }
    $dimensions = [
      'status' => [$this->t('Sager efter status'), [
        'open' => $this->t('Åben'), 'in_progress' => $this->t('Under behandling'),
        'waiting' => $this->t('Afventer kunde'),
        'resolved' => $this->t('Løst'), 'closed' => $this->t('Lukket'),
      ]],
      'priority' => [$this->t('Sager efter prioritet'), [
        'low' => $this->t('Lav'), 'normal' => $this->t('Normal'),
        'high' => $this->t('Høj'), 'urgent' => $this->t('Kritisk'),
      ]],
      'support_group' => [$this->t('Sager efter gruppe'), []],
    ];
    foreach ($dimensions as $column => [$heading, $labels]) {
      $q = $db->select('bc_support_case', 'c');
      $q->addField('c', $column, 'name');
      $q->addExpression('COUNT(*)', 'amount');
      $q->groupBy('c.' . $column);
      $q->orderBy('amount', 'DESC');
      $rows = [];
      foreach ($q->execute() as $item) {
        $label = (string) ($labels[$item->name] ?? ($item->name !== '' ? $item->name : $this->t('Ingen gruppe')));
        $rows[] = [$label, (int) $item->amount];
      }
      $build['report_' . $column] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__panel', 'bc-support-section__report']],
        'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $heading],
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Kategori'), $this->t('Antal sager')],
          '#rows' => $rows,
          '#empty' => $this->t('Ingen data.'),
        ],
      ];
    }

    // Workload per staff member, including unassigned tickets.
    $assignees = \Drupal\bc_support_case\CaseWorkspace::assignees();
    $q = $db->select('bc_support_case', 'c');
    $q->addField('c', 'assigned_uid', 'uid');
    $q->addExpression('COUNT(*)', 'total');
    $q->groupBy('c.assigned_uid');
    $q->orderBy('total', 'DESC');
    $assignee_rows = [];
    foreach ($q->execute() as $item) {
      $uid = (int) $item->uid;
      $assignee_rows[] = [
        $assignees[$uid] ?? ($uid === 0
          ? (string) $this->t('Ikke tildelt')
          : (string) $this->t('Tidligere medarbejder (#@uid)', ['@uid' => $uid])),
        (int) $item->total,
      ];
    }
    $build['report_assignee'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support__panel', 'bc-support-section__report']],
      'title' => [
        '#type' => 'html_tag', '#tag' => 'h2',
        '#plain_text' => (string) $this->t('Sager efter ansvarlig'),
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Medarbejder'), $this->t('Antal sager')],
        '#rows' => $assignee_rows,
        '#empty' => $this->t('Ingen data.'),
      ],
    ];
    return $this->finish($build);
  }

}
