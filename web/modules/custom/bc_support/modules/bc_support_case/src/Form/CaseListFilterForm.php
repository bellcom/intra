<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseSidebar;
use Drupal\bc_support_case\CaseWorkflow;
use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * One accessible search form with combinable case filters.
 */
final class CaseListFilterForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_case_list_filter_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $query = \Drupal::request()->query;
    $form['#attributes']['class'][] = 'bc-support-queue-filters';
    $form['q'] = [
      '#type' => 'search',
      '#title' => $this->t('Søg supportsager'),
      '#placeholder' => $this->t('Sagsnummer, emne eller kunde'),
      '#default_value' => mb_substr((string) $query->get('q', ''), 0, 100),
      '#maxlength' => 100,
    ];
    $form['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => ['' => $this->t('Alle statusser')] + CaseWorkflow::statuses(),
      '#default_value' => (string) $query->get('status', ''),
    ];
    $form['priority'] = [
      '#type' => 'select',
      '#title' => $this->t('Prioritet'),
      '#options' => ['' => $this->t('Alle prioriteter')] + CaseWorkflow::priorities(),
      '#default_value' => (string) $query->get('priority', ''),
    ];
    $form['assignee'] = [
      '#type' => 'select',
      '#title' => $this->t('Ansvarlig'),
      '#options' => ['' => $this->t('Alle ansvarlige')] + CaseWorkspace::assignees(),
      '#default_value' => (string) $query->get('assignee', ''),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filtrér'),
      '#button_type' => 'primary',
    ];
    $form['actions']['reset'] = [
      '#type' => 'link',
      '#title' => $this->t('Nulstil filtre'),
      '#url' => \Drupal\Core\Url::fromRoute('bc_support_case.list', [], [
        'query' => array_filter([
          'queue' => (string) $query->get('queue', 'inbox'),
          'group' => (string) $query->get('group', ''),
        ], static fn($value) => $value !== ''),
      ]),
      '#attributes' => ['class' => ['button', 'bc-support-reset-filters']],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $original = \Drupal::request()->query;
    $query = [
      'queue' => CaseSidebar::validQueue((string) $original->get('queue', 'inbox')),
      'group' => (string) $original->get('group', ''),
      'sort' => (string) $original->get('sort', 'activity'),
      'dir' => (string) $original->get('dir', 'desc'),
    ];
    foreach (['q', 'status', 'priority', 'assignee'] as $name) {
      $value = trim((string) $form_state->getValue($name, ''));
      if ($value !== '') {
        $query[$name] = $value;
      }
    }
    $form_state->setRedirect('bc_support_case.list', [], [
      'query' => $query,
    ]);
  }

}
