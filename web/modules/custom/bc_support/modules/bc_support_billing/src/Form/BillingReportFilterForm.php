<?php

declare(strict_types=1);

namespace Drupal\bc_support_billing\Form;

use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Shared report filters for the UI and CSV endpoint.
 */
final class BillingReportFilterForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_billing_report_filter_form';
  }

  public function buildForm(array $form, FormStateInterface $state): array {
    $query = \Drupal::request()->query;
    $form['#attributes']['class'][] = 'bc-support-queue-filters';
    $form['#attributes']['class'][] = 'bc-support-billing-filters';
    $form['customer'] = [
      '#type' => 'textfield', '#title' => $this->t('Kunde / e-mail'),
      '#maxlength' => 254, '#default_value' => (string) $query->get('customer', ''),
    ];
    $form['billing_status'] = [
      '#type' => 'select', '#title' => $this->t('Faktureringsstatus'),
      '#options' => [
        '' => $this->t('Alle'), 'open' => $this->t('Ikke klar'),
        'ready' => $this->t('Klar til fakturering'),
        'invoiced' => $this->t('Faktureret'),
      ],
      '#default_value' => (string) $query->get('billing_status', ''),
    ];
    $form['billable'] = [
      '#type' => 'select', '#title' => $this->t('Skal faktureres'),
      '#options' => [
        '' => $this->t('Alle'), '0' => $this->t('Ikke afklaret'),
        '1' => $this->t('Ja'), '2' => $this->t('Nej'),
      ],
      '#default_value' => (string) $query->get('billable', ''),
    ];
    $form['assignee'] = [
      '#type' => 'select', '#title' => $this->t('Ansvarlig'),
      '#options' => ['' => $this->t('Alle')] + CaseWorkspace::assignees(),
      '#default_value' => (string) $query->get('assignee', ''),
    ];
    $form['from'] = [
      '#type' => 'date', '#title' => $this->t('Oprettet fra'),
      '#default_value' => (string) $query->get('from', ''),
    ];
    $form['to'] = [
      '#type' => 'date', '#title' => $this->t('Oprettet til'),
      '#default_value' => (string) $query->get('to', ''),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit', '#value' => $this->t('Vis rapport'),
      '#button_type' => 'primary',
    ];
    $form['actions']['reset'] = [
      '#type' => 'link', '#title' => $this->t('Nulstil filtre'),
      '#url' => \Drupal\Core\Url::fromRoute('bc_support_billing.report'),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    $query = [];
    foreach (['customer', 'billing_status', 'billable', 'assignee', 'from', 'to'] as $name) {
      $value = trim((string) $state->getValue($name, ''));
      if ($value !== '') {
        $query[$name] = $value;
      }
    }
    $state->setRedirect('bc_support_billing.report', [], ['query' => $query]);
  }

}
