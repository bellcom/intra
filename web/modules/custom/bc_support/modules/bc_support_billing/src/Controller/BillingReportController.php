<?php

declare(strict_types=1);

namespace Drupal\bc_support_billing\Controller;

use Drupal\bc_support_case\CaseReference;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Ticket-based billing report with the same filters for HTML and CSV.
 */
final class BillingReportController extends ControllerBase {

  private const STATUSES = [
    'open' => 'Ikke klar',
    'ready' => 'Klar til fakturering',
    'invoiced' => 'Faktureret',
  ];

  private function filters(): array {
    $request = \Drupal::request()->query;
    $customer = mb_substr(mb_strtolower(trim((string) $request->get('customer', ''))), 0, 254);
    $status = (string) $request->get('billing_status', '');
    $billable = (string) $request->get('billable', '');
    $assignee = (string) $request->get('assignee', '');
    $from = (string) $request->get('from', '');
    $to = (string) $request->get('to', '');
    if ($status !== '' && !array_key_exists($status, self::STATUSES)) {
      $status = '';
    }
    if (!in_array($billable, ['', '0', '1', '2'], TRUE)) {
      $billable = '';
    }
    if ($assignee !== '' && (!ctype_digit($assignee) || strlen($assignee) > 10)) {
      $assignee = '';
    }
    foreach (['from', 'to'] as $name) {
      $value = $name === 'from' ? $from : $to;
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
      if ($value !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
        || $parsed === FALSE || $parsed->format('Y-m-d') !== $value)) {
        if ($name === 'from') {
          $from = '';
        }
        else {
          $to = '';
        }
      }
    }
    return [
      'customer' => $customer, 'billing_status' => $status,
      'billable' => $billable, 'assignee' => $assignee,
      'from' => $from, 'to' => $to,
    ];
  }

  private function records(array $filters): array {
    $db = \Drupal::database();
    // Determine the customer from the FIRST inbound mail, not a later CC or
    // participant. For portal-created cases use the original case creator.
    $customer_sql = "COALESCE(
      (SELECT LOWER(m.sender) FROM {bc_support_mail_message} m
       WHERE m.case_id = c.id ORDER BY m.id ASC LIMIT 1),
      (SELECT LOWER(u.mail) FROM {users_field_data} u
       WHERE u.uid = c.created_uid LIMIT 1), '')";
    if (!$db->schema()->tableExists('bc_support_mail_message')) {
      $customer_sql = "COALESCE((SELECT LOWER(u.mail) FROM {users_field_data} u
        WHERE u.uid = c.created_uid LIMIT 1), '')";
    }
    $query = $db->select('bc_support_case', 'c');
    $query->leftJoin('bc_support_billing', 'b', 'b.case_id = c.id');
    $query->fields('c', ['id', 'title', 'created', 'assigned_uid']);
    $query->addField('b', 'estimate_minutes');
    $query->addField('b', 'billing_minutes');
    $query->addField('b', 'billable');
    $query->addField('b', 'status', 'billing_status');
    $query->addField('b', 'invoiced_at');
    $query->addExpression($customer_sql, 'customer_email');
    if ($filters['customer'] !== '') {
      $query->where("$customer_sql LIKE :bc_billing_customer",
        [':bc_billing_customer' => '%' . $db->escapeLike($filters['customer']) . '%']);
    }
    if ($filters['billing_status'] !== '') {
      // Unregistered tickets are still open for billing review.
      $query->where('COALESCE(b.status, :bc_billing_default_status) = :bc_billing_requested_status', [
        ':bc_billing_default_status' => 'open',
        ':bc_billing_requested_status' => $filters['billing_status'],
      ]);
    }
    if ($filters['billable'] !== '') {
      $query->where('COALESCE(b.billable, 0) = :bc_billing_requested_billable',
        [':bc_billing_requested_billable' => (int) $filters['billable']]);
    }
    if ($filters['assignee'] !== '') {
      $query->condition('c.assigned_uid', (int) $filters['assignee']);
    }
    // Period means ticket creation date, consistently for billed and open
    // cases. Invoice date is displayed separately for financial reconciliation.
    $zone = new \DateTimeZone('Europe/Copenhagen');
    if ($filters['from'] !== '') {
      $query->condition('c.created', (new \DateTimeImmutable(
        $filters['from'] . ' 00:00:00', $zone))->getTimestamp(), '>=');
    }
    if ($filters['to'] !== '') {
      $end = (new \DateTimeImmutable($filters['to'] . ' 00:00:00', $zone))->modify('+1 day');
      $query->condition('c.created', $end->getTimestamp(), '<');
    }
    $query->orderBy('c.created', 'DESC')->orderBy('c.id', 'DESC');
    // Explicit upper bound for exports as well as HTML. Fail rather than
    // silently presenting an incomplete report as a complete invoice basis.
    $query->range(0, 50001);
    $records = $query->execute()->fetchAll();
    if (count($records) > 50000) {
      throw new \RuntimeException('Rapporten er for stor. Vælg en kortere periode.');
    }
    return $records;
  }

  private static function hours(?int $minutes): string {
    return $minutes === NULL ? '' : number_format($minutes / 60, 2, ',', '');
  }

  private static function billableLabel(?int $value): string {
    return match ($value) {
      1 => 'Ja',
      2 => 'Nej',
      default => 'Ikke afklaret',
    };
  }

  private static function statusLabel(?string $value): string {
    return self::STATUSES[$value ?? 'open'] ?? 'Ikke klar';
  }

  /**
   * Displays summaries and detailed cases; all summaries use filtered rows.
   */
  public function report(): array {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    $filters = $this->filters();
    try {
      $records = $this->records($filters);
    }
    catch (\RuntimeException $e) {
      return ['#markup' => $this->t('Rapporten er for stor. Vælg en kortere periode.')];
    }
    $query = array_filter($filters, static fn($value) => $value !== '');
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-section', 'bc-support-billing-report', 'bc-support-standard-page', 'bc-support-with-sidebar']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/case_workspace']],
      '#cache' => ['contexts' => ['user.permissions', 'url.query_args'], 'max-age' => 0],
      'navigation' => \Drupal\bc_support\SupportNavigation::build('bc_support.reports'),
      'heading' => ['#type' => 'html_tag', '#tag' => 'h1',
        '#plain_text' => (string) $this->t('Faktureringsoversigt')],
      'description' => ['#type' => 'html_tag', '#tag' => 'p',
        '#plain_text' => (string) $this->t('Periode filtreres efter sagens oprettelsesdato. Faktureringsdatoen vises særskilt.')],
      'filters' => \Drupal::formBuilder()->getForm(\Drupal\bc_support_billing\Form\BillingReportFilterForm::class),
      'export' => ['#type' => 'link', '#title' => $this->t('Eksportér CSV til Excel'),
        '#url' => Url::fromRoute('bc_support_billing.export', [], ['query' => $query]),
        '#attributes' => ['class' => ['button']]],
    ];
    $sums = [];
    $total = 0;
    $rows = [];
    $formatter = \Drupal::service('date.formatter');
    foreach ($records as $record) {
      $customer = (string) ($record->customer_email ?: $this->t('Ukendt'));
      $estimate = $record->estimate_minutes !== NULL ? (int) $record->estimate_minutes : NULL;
      $hours = (int) ($record->billing_minutes ?? 0);
      $billable = $record->billable === NULL ? 0 : (int) $record->billable;
      $sums[$customer] ??= ['cases' => 0, 'hours' => 0, 'ready' => 0];
      $sums[$customer]['cases']++;
      if ($billable === 1) {
        $sums[$customer]['hours'] += $hours;
        $total += $hours;
      }
      if ($record->billing_status === 'ready') {
        $sums[$customer]['ready']++;
      }
      $rows[] = [
        ['data' => ['#type' => 'link',
          '#title' => CaseReference::forId((int) $record->id),
          '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $record->id])]],
        $customer,
        (string) $record->title,
        self::hours($estimate),
        self::billableLabel($billable),
        self::hours($record->billing_minutes !== NULL ? (int) $record->billing_minutes : NULL),
        self::statusLabel($record->billing_status),
        $record->invoiced_at
          ? $formatter->format((int) $record->invoiced_at, 'custom', 'd-m-Y') : '',
      ];
    }
    ksort($sums, SORT_NATURAL | SORT_FLAG_CASE);
    $summary_rows = [];
    foreach ($sums as $customer => $stats) {
      $summary_rows[] = [$customer, $stats['cases'], self::hours($stats['hours']), $stats['ready']];
    }
    $build['total'] = ['#type' => 'html_tag', '#tag' => 'p', '#attributes' => ['class' => ['bc-support__panel']],
      '#plain_text' => (string) $this->t('Samlede fakturerbare timer: @hours · Supportsager: @count', [
        '@hours' => self::hours($total), '@count' => count($records),
      ])];
    $build['summary'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-table-scroll']],
      'table' => ['#type' => 'table',
        '#header' => [$this->t('Kunde'), $this->t('Sager'), $this->t('Fakturerbare timer'), $this->t('Klar til fakturering')],
        '#rows' => $summary_rows, '#empty' => $this->t('Ingen registrerede supportsager.'),
        '#attributes' => ['class' => ['bc-support-section__table']]],
    ];
    $build['details_title'] = ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => (string) $this->t('Tickets')];
    $build['details'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-table-scroll']],
      'table' => ['#type' => 'table',
        '#header' => [$this->t('Sagsnummer'), $this->t('Kunde'), $this->t('Emne'),
          $this->t('Estimat'), $this->t('Faktureres'), $this->t('Timer'),
          $this->t('Faktureringsstatus'), $this->t('Faktureret den')],
        '#rows' => $rows, '#empty' => $this->t('Ingen sager matcher filtrene.'),
        '#attributes' => ['class' => ['bc-support-section__table']]],
    ];
    // Reuse the established Support sidebar and content grid.
    $content = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
    ];
    foreach (['heading', 'description', 'filters', 'export', 'total', 'summary', 'details_title', 'details'] as $name) {
      $content[$name] = $build[$name];
      unset($build[$name]);
    }
    $build['sidebar'] = \Drupal\bc_support_case\CaseSidebar::render();
    $build['content'] = $content;
    return $build;
  }

  /**
   * Excel-compatible, UTF-8-BOM CSV; protects against spreadsheet formulas.
   */
  public function export(): Response {
    if (!$this->currentUser()->hasPermission('manage bc support cases')) {
      throw new AccessDeniedHttpException();
    }
    try {
      $records = $this->records($this->filters());
    }
    catch (\RuntimeException $e) {
      return new Response('Rapporten er for stor. Vælg en kortere periode.', 422);
    }
    $stream = fopen('php://temp', 'w+');
    if ($stream === FALSE) {
      throw new \RuntimeException('CSV buffer unavailable.');
    }
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, ['Sagsnummer', 'Kunde', 'Emne', 'Oprettet', 'Estimat (timer)',
      'Faktureres', 'Fakturerbare timer', 'Faktureringsstatus', 'Faktureret den'], ';', '"', '');
    $formatter = \Drupal::service('date.formatter');
    foreach ($records as $r) {
      $cells = [
        CaseReference::forId((int) $r->id),
        (string) $r->customer_email, (string) $r->title,
        $formatter->format((int) $r->created, 'custom', 'd-m-Y'),
        self::hours($r->estimate_minutes !== NULL ? (int) $r->estimate_minutes : NULL),
        self::billableLabel($r->billable !== NULL ? (int) $r->billable : NULL),
        self::hours($r->billing_minutes !== NULL ? (int) $r->billing_minutes : NULL),
        self::statusLabel($r->billing_status),
        $r->invoiced_at ? $formatter->format((int) $r->invoiced_at, 'custom', 'd-m-Y') : '',
      ];
      $cells = array_map(static function ($value): string {
        $value = str_replace(["\r", "\n"], ' ', (string) $value);
        // Excel may interpret spreadsheet formula prefixes even when quoted.
        return preg_match('/^[\x00-\x20]*[=+@-]/', $value) ? "'" . $value : $value;
      }, $cells);
      fputcsv($stream, $cells, ';', '"', '');
    }
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    return new Response($csv === FALSE ? '' : $csv, 200, [
      'Content-Type' => 'text/csv; charset=UTF-8',
      'Content-Disposition' => 'attachment; filename="bc-support-fakturering.csv"',
      'Cache-Control' => 'private, no-store',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

}
