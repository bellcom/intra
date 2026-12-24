<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Form;

use Drupal\bc_support_case\CaseWorkspace;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Human-friendly editor for ticket groups and sender matching rules.
 *
 * Preserve the existing group_rules storage format to avoid migration.
 */
final class CaseWorkspaceSettingsForm extends ConfigFormBase {

  protected function getEditableConfigNames(): array {
    return ['bc_support_case.workspace'];
  }

  public function getFormId(): string {
    return 'bc_support_case_workspace_settings';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('bc_support_case.workspace');
    $groups = array_values((array) ($config->get('groups') ?: []));
    $rules = (array) ($config->get('group_rules') ?: []);
    $default_assignees = (array) ($config->get('group_assignees') ?: []);
    $assignee_options = CaseWorkspace::assignees();
    $form['#attributes']['class'][] = 'bc-support-group-admin';
    $form['#attached']['library'][] = 'bc_support/case_workspace';

    $form['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-admin-intro']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Ticketgrupper')],
      'text' => [
        '#type' => 'html_tag', '#tag' => 'p',
        '#value' => $this->t('Opret grupper, vælg en standardansvarlig Drupal-medarbejder, og opret regler for indgående afsendere. Nye mailsager grupperes og tildeles automatisk. Eksisterende sager ændres ikke.'),
      ],
    ];

    $form['groups_section'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['bc-support-admin-card']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('1. Opret og administrér grupper')],
      'existing' => [
        '#type' => 'table',
        '#tree' => TRUE,
        '#header' => [$this->t('Gruppenavn'), $this->t('Standardansvarlig'), $this->t('Fjern gruppe')],
        '#empty' => $this->t('Ingen grupper endnu. Opret din første gruppe nedenfor.'),
      ],
    ];
    foreach ($groups as $i => $group) {
      $form['groups_section']['existing'][$i] = [
        'name' => ['#plain_text' => $group],
        'assignee' => [
          '#type' => 'select',
          '#title' => $this->t('Standardansvarlig for @group', ['@group' => $group]),
          '#title_display' => 'invisible',
          '#options' => $assignee_options,
          '#default_value' => (int) ($default_assignees[$group] ?? 0),
        ],
        'remove' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Fjern @group', ['@group' => $group]),
          '#title_display' => 'invisible',
        ],
      ];
    }
    $form['groups_section']['new_group'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Ny gruppe'),
      '#placeholder' => $this->t('F.eks. Fredericia'),
      '#maxlength' => 64,
      '#description' => $this->t('Skriv navnet og vælg Gem ændringer nederst. Efter oprettelsen kan du vælge en standardansvarlig.'),
    ];

    $form['rules_section'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['bc-support-admin-card']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('2. Automatisk gruppering af afsendere')],
      'help' => [
        '#type' => 'html_tag', '#tag' => 'p',
        '#value' => $this->t('Eksempel: Vælg Drift, Bestemt e-mailadresse, og skriv drift@bellcom.dk. Nye mailsager placeres i Drift og tildeles gruppens standardansvarlige. En bestemt e-mailadresse har forrang over en domæneregel.'),
      ],
      'existing' => [
        '#type' => 'table',
        '#tree' => TRUE,
        '#header' => [$this->t('Gruppe'), $this->t('Matchtype'), $this->t('Adresse eller domæne'), $this->t('Fjern regel')],
        '#empty' => $this->t('Ingen regler endnu. Tilføj en regel nedenfor.'),
      ],
    ];
    foreach ($rules as $i => $line) {
      if (!str_contains((string) $line, '|')) {
        continue;
      }
      [$group, $match] = array_map('trim', explode('|', (string) $line, 2));
      $domain = str_starts_with($match, '@');
      $form['rules_section']['existing'][$i] = [
        'group' => ['#plain_text' => $group],
        'kind' => ['#plain_text' => $domain ? (string) $this->t('Domæne') : (string) $this->t('E-mailadresse')],
        'value' => ['#plain_text' => ltrim($match, '@')],
        'remove' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Fjern regel @number', ['@number' => $i + 1]),
          '#title_display' => 'invisible',
        ],
      ];
    }
    $options = ['' => $this->t('Vælg gruppe')];
    foreach ($groups as $group) {
      $options[$group] = $group;
    }
    $form['rules_section']['new_rule'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['bc-support-admin-rule-builder']],
      'group' => [
        '#type' => 'select',
        '#title' => $this->t('Gruppe'),
        '#options' => $options,
        '#description' => $this->t('Opret og gem først en gruppe, før du tilføjer regler.'),
      ],
      'kind' => [
        '#type' => 'select',
        '#title' => $this->t('Matchtype'),
        '#options' => [
          'domain' => $this->t('E-maildomæne'),
          'email' => $this->t('Bestemt e-mailadresse'),
        ],
      ],
      'value' => [
        '#type' => 'textfield',
        '#title' => $this->t('Domæne eller e-mail'),
        '#placeholder' => $this->t('fredericia.dk'),
        '#maxlength' => 254,
      ],
    ];

    $types = $config->get('types') ?: [];
    $lines = [];
    foreach ($types as $key => $label) {
      $lines[] = $key . '|' . $label;
    }
    $form['types_section'] = [
      '#type' => 'details',
      '#tree' => TRUE,
      '#title' => $this->t('Avanceret: Sagstyper'),
      '#open' => FALSE,
      'types' => [
        '#type' => 'textarea',
        '#title' => $this->t('Sagstyper – kode|navn pr. linje'),
        '#default_value' => implode("\n", $lines),
        '#required' => TRUE,
        '#description' => $this->t('Kun nødvendigt ved ændringer af sagstyper. Eksisterende kodeværdier må ikke ændres, hvis de bruges af sager.'),
      ],
    ];
    $form = parent::buildForm($form, $form_state);
    $form['actions']['submit']['#value'] = $this->t('Gem ændringer');
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $state): void {
    parent::validateForm($form, $state);
    $config = $this->config('bc_support_case.workspace');
    $existing_groups = array_values((array) ($config->get('groups') ?: []));
    $remove = (array) $state->getValue(['groups_section', 'existing'], []);
    $db = \Drupal::database();
    $groups = [];
    foreach ($existing_groups as $i => $group) {
      if (empty($remove[$i]['remove'])) {
        $groups[] = $group;
      }
      elseif ($db->select('bc_support_case', 'c')
        ->condition('support_group', $group)->countQuery()->execute()->fetchField()) {
        $state->setErrorByName('groups_section', $this->t('Gruppen @group er i brug og kan ikke slettes.', ['@group' => $group]));
      }
    }
    $new = trim((string) $state->getValue(['groups_section', 'new_group'], ''));
    if ($new !== '') {
      if (str_contains($new, '|') || in_array($new, $groups, TRUE)) {
        $state->setErrorByName('new_group', $this->t('Gruppenavnet findes allerede eller indeholder ugyldige tegn.'));
      }
      else {
        $groups[] = $new;
      }
    }
    if (count($groups) > 50) {
      $state->setErrorByName('new_group', $this->t('Der kan højst være 50 grupper.'));
    }
    $state->set('resolved_groups', $groups);
    $assignee_options = CaseWorkspace::assignees();
    $existing_assignees = (array) ($config->get('group_assignees') ?: []);
    $group_assignees = [];
    foreach ($existing_groups as $i => $group) {
      if (!in_array($group, $groups, TRUE)) {
        continue;
      }
      $uid = (int) ($remove[$i]['assignee'] ?? ($existing_assignees[$group] ?? 0));
      if ($uid > 0) {
        if (!isset($assignee_options[$uid])) {
          $state->setErrorByName('groups_section', $this->t('Vælg en aktiv supportmedarbejder som standardansvarlig for @group.', ['@group' => $group]));
        }
        else {
          $group_assignees[$group] = $uid;
        }
      }
    }
    $state->set('resolved_group_assignees', $group_assignees);

    $existing_rules = (array) ($config->get('group_rules') ?: []);
    $rule_removals = (array) $state->getValue(['rules_section', 'existing'], []);
    $rules = [];
    foreach ($existing_rules as $i => $line) {
      if (!empty($rule_removals[$i]['remove'])) {
        continue;
      }
      [$rule_group] = array_pad(explode('|', (string) $line, 2), 2, '');
      if (!in_array($rule_group, $groups, TRUE)) {
        $state->setErrorByName('rules_section', $this->t('En eksisterende regel bruger den fjernede gruppe @group. Fjern også reglen.', ['@group' => $rule_group]));
      }
      $rules[] = $line;
    }
    $new_rule = (array) $state->getValue(['rules_section', 'new_rule'], []);
    $rule_group = (string) ($new_rule['group'] ?? '');
    $rule_value = mb_strtolower(trim((string) ($new_rule['value'] ?? '')));
    if ($rule_group !== '' || $rule_value !== '') {
      $kind = (string) ($new_rule['kind'] ?? 'domain');
      $normalized = $kind === 'domain'
        ? '@' . ltrim($rule_value, '@') : $rule_value;
      $test = str_starts_with($normalized, '@') ? 'user' . $normalized : $normalized;
      if (!in_array($rule_group, $groups, TRUE)
        || !in_array($kind, ['domain', 'email'], TRUE)
        || !filter_var($test, FILTER_VALIDATE_EMAIL)
        || str_contains($normalized, '%')
        || str_contains($normalized, '_')
      ) {
        $state->setErrorByName('new_rule', $this->t('Vælg en eksisterende gruppe, og angiv et gyldigt domæne eller en gyldig e-mailadresse.'));
      }
      else {
        $line = $rule_group . '|' . $normalized;
        if (!in_array($line, $rules, TRUE)) {
          $rules[] = $line;
        }
      }
    }
    if (count($rules) > 100) {
      $state->setErrorByName('rules_section', $this->t('Der kan højst være 100 regler.'));
    }
    $state->set('resolved_rules', $rules);
    $types = $this->parseTypes((string) $state->getValue(['types_section', 'types'], ''));
    if (!$types) {
      $state->setErrorByName('types', $this->t('Der skal findes mindst én sagstype.'));
    }
    foreach (array_keys((array) ($config->get('types') ?: [])) as $key) {
      if (!isset($types[$key]) && $db->select('bc_support_case', 'c')
        ->condition('case_type', $key)->countQuery()->execute()->fetchField()) {
        $state->setErrorByName('types', $this->t('Sagstypen @key bruges af eksisterende sager.', ['@key' => $key]));
      }
    }
    $state->set('resolved_types', $types);
  }

  private function parseTypes(string $input): array {
    $types = [];
    foreach (preg_split('/\R/u', $input) ?: [] as $line) {
      if (trim($line) === '') {
        continue;
      }
      [$key, $label] = array_pad(explode('|', trim($line), 2), 2, '');
      $key = trim($key);
      $label = trim($label);
      if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) || $label === '' || mb_strlen($label) > 60 || isset($types[$key])) {
        return [];
      }
      $types[$key] = $label;
    }
    return $types;
  }

  public function submitForm(array &$form, FormStateInterface $state): void {
    $this->configFactory()->getEditable('bc_support_case.workspace')
      ->set('groups', $state->get('resolved_groups'))
      ->set('group_rules', $state->get('resolved_rules'))
      ->set('group_assignees', $state->get('resolved_group_assignees'))
      ->set('types', $state->get('resolved_types'))
      ->save();
    parent::submitForm($form, $state);
  }

}
