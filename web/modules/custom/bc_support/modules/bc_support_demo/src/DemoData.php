<?php

declare(strict_types=1);

namespace Drupal\bc_support_demo;

use Drupal\Core\Site\Settings;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Idempotent, scoped demo-data generator. Never touch untracked users.
 */
final class DemoData {

  private const USERS = [
    'bc_demo_customer_1' => [
      'label' => 'Fredericia – Anna',
      'role' => 'bc_support_demo_customer',
      'mail' => 'anna@fredericia.example.invalid',
    ],
    'bc_demo_customer_2' => [
      'label' => 'Rebild – Peter',
      'role' => 'bc_support_demo_customer',
      'mail' => 'peter@rebild.example.invalid',
    ],
    'bc_demo_employee_1' => [
      'label' => 'Bellcom – Mette',
      'role' => 'bc_support_demo_employee',
      'mail' => 'mette@demo.example.invalid',
    ],
    'bc_demo_employee_2' => [
      'label' => 'Bellcom – Jonas',
      'role' => 'bc_support_demo_employee',
      'mail' => 'jonas@demo.example.invalid',
    ],
    'bc_demo_manager' => [
      'label' => 'Bellcom – Supportleder',
      'role' => 'bc_support_demo_manager',
      'mail' => 'leder@demo.example.invalid',
    ],
  ];

  /**
   * Single canonical demo set: realistic groups, states, types and customers.
   *
   * Format: title, description, status, priority, creator, assignee,
   * support group, type, optional note.
   */
  private const CASES = [
    ['Kan ikke logge på medarbejderportalen', 'Fredericia: Adgangskoden er nulstillet, men login afvises stadig.', 'open', 'high', 'bc_demo_customer_1', 'bc_demo_employee_1', 'Fredericia', 'issue', 'Undersøg om kontoen er låst i identitetsudbyderen.'],
    ['Webformular sender ingen kvittering', 'Fredericia: Indsendte formularer gemmes, men borgeren modtager ikke kvitteringsmail.', 'in_progress', 'urgent', 'bc_demo_customer_1', 'bc_demo_employee_2', 'Fredericia', 'incident', 'Se SMTP-log fra sidste indsendelse, inden der ændres opsætning.'],
    ['Opret bruger til nyt kontor', 'Fredericia: Ny kollega skal have adgang til Drupal-redigering.', 'waiting', 'normal', 'bc_demo_customer_1', 'bc_demo_employee_1', 'Fredericia', 'request', 'Afventer kundens godkendelse af rolle og rettigheder.'],
    ['Billeder vises forkert på mobilen', 'Fredericia: Billedstil på forsiden mangler på mobilvisning.', 'open', 'normal', 'bc_demo_customer_1', '', 'Fredericia', 'issue', 'Kan sandsynligvis reproduceres på test.'],
    ['Udtræk af mødestatistik', 'Fredericia: Vi ønsker en CSV-eksport af mødedeltagelse.', 'open', 'low', 'bc_demo_customer_1', 'bc_demo_manager', 'Fredericia', 'request', 'Afklar hvilke personoplysninger der må indgå.'],
    ['SAML-logon efter certifikatskift', 'Rebild: Enkelte brugere sendes tilbage til login efter autentifikation.', 'in_progress', 'urgent', 'bc_demo_customer_2', 'bc_demo_employee_2', 'Rebild', 'incident', 'Sammenlign SAML-logs på test og produktion.'],
    ['Fejl i søgeindeks', 'Rebild: Nyligt publicerede sider optræder ikke i søgningen.', 'waiting', 'high', 'bc_demo_customer_2', 'bc_demo_employee_1', 'Rebild', 'issue', 'Afventer to konkrete side-URLer fra kunden.'],
    ['Ønske om automatisk arkivering', 'Rebild: Afklar tidsplan for arkivering af gamle nyheder.', 'open', 'normal', 'bc_demo_customer_2', '', 'Rebild', 'task', 'Kan planlægges til næste sprint.'],
    ['Mail fra ekstern leverandør afvises', 'Rebild: En leverandør får afvisning ved afsendelse af vedhæftninger.', 'open', 'high', 'bc_demo_customer_2', 'bc_demo_manager', 'Drift', 'issue', 'Kontrollér størrelsesgrænser og sikkerhedspolitik.'],
    ['Opgradering af PHP i testmiljø', 'Drift: Opgrader testserverens PHP-version, og kontroller Drupal-moduler.', 'in_progress', 'normal', 'bc_demo_employee_1', 'bc_demo_employee_1', 'Drift', 'task', 'Tag snapshot og test composer install først.'],
    ['Kontrol af certifikatfornyelse', 'Drift: SSL-certifikater på testmiljøet skal gennemgås.', 'open', 'normal', 'bc_demo_employee_2', 'bc_demo_manager', 'Drift', 'task', 'Tjek udløbsdato og automatisk fornyelse.'],
    ['Vedhæftede filer i supportsvar', 'BC Support: Test, at både PDF og billede kan sendes og gemmes på sagen.', 'waiting', 'high', 'bc_demo_manager', 'bc_demo_employee_2', 'Drift', 'task', 'Test MIME-transport, før afsendelse aktiveres.'],
    ['Åbningstid på kontaktformular', 'Fredericia: Kontaktformularen skal skjules uden for åbningstid.', 'resolved', 'normal', 'bc_demo_customer_1', 'bc_demo_employee_1', 'Fredericia', 'request', 'Løsningen er leveret til kunden og afventer endelig lukning.'],
    ['Oversættelse af menupunkter', 'Fredericia: Forkerte danske tekster i selvbetjeningsmenuen.', 'closed', 'low', 'bc_demo_customer_1', 'bc_demo_employee_2', 'Fredericia', 'issue', 'Oversættelser opdateret og godkendt.'],
    ['Rettelser til nyhedsskabelon', 'Fredericia: Linjeafstand og datoformat skulle justeres.', 'closed', 'normal', 'bc_demo_customer_1', 'bc_demo_employee_1', 'Fredericia', 'request', 'Afsluttet efter godkendelse fra redaktionen.'],
    ['Ryd op i gamle brugerroller', 'Rebild: Udgåede roller må ikke længere kunne vælges.', 'closed', 'normal', 'bc_demo_customer_2', 'bc_demo_employee_2', 'Rebild', 'task', 'Roller kontrolleret og ryddet op.'],
    ['Opdatering af Drupal core', 'Rebild: Planlagt opdatering og regressionstest.', 'closed', 'high', 'bc_demo_customer_2', 'bc_demo_employee_1', 'Rebild', 'task', 'Opdatering verificeret og godkendt på test.'],
    ['Eksport af aktivitetsrapport', 'Rebild: Brugerne ønsker et regneark med historiske aktiviteter.', 'closed', 'low', 'bc_demo_customer_2', 'bc_demo_manager', 'Rebild', 'request', 'Rapport leveret og sagen lukket.'],
  ];

  /**
   * Default groups and sender-domain filters for the one demo set.
   */
  private const DEMO_GROUPS = ['Fredericia', 'Rebild', 'Drift'];

  private const DEMO_RULES = [
    'Fredericia|@fredericia.example.invalid',
    'Rebild|@rebild.example.invalid',
  ];

  /**
   * Reset demo accounts and cases while preserving all non-demo data.
   *
   * @return array{users:int,cases:int}
   *   Counts of demo accounts and cases.
   */
  public static function reset(): array {
    if (Settings::get('bc_support_demo_enabled', FALSE) !== TRUE) {
      throw new \RuntimeException('Demo reset is disabled in settings.php.');
    }

    $state = \Drupal::state();
    $database = \Drupal::database();
    if (!$database->schema()->tableExists('bc_support_case')) {
      throw new \RuntimeException('Missing bc_support_case table.');
    }

    // Preflight all pre-existing identities before changing anything.
    $tracked_users = $state->get('bc_support_demo.users', []);
    $tracked_roles = $state->get('bc_support_demo.roles', []);
    foreach (self::USERS as $name => $details) {
      $existing = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name]);
      if ($existing && (!isset($tracked_users[$name]) || (int) reset($existing)->id() !== (int) $tracked_users[$name])) {
        throw new \RuntimeException("Refusing to replace untracked account: $name");
      }
    }
    foreach (self::roleDefinitions() as $rid => $definition) {
      if (Role::load($rid) && !in_array($rid, $tracked_roles, TRUE)) {
        throw new \RuntimeException("Refusing to modify untracked role: $rid");
      }
    }

    foreach (self::roleDefinitions() as $rid => $definition) {
      $role = Role::load($rid);
      if (!$role) {
        $role = Role::create(['id' => $rid, 'label' => $definition['label']]);
      }
      $role->set('permissions', $definition['permissions']);
      $role->save();
      if (!in_array($rid, $tracked_roles, TRUE)) {
        $tracked_roles[] = $rid;
        $state->set('bc_support_demo.roles', $tracked_roles);
      }
    }

    $users = [];
    foreach (self::USERS as $name => $details) {
      $existing = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name]);
      $user = $existing ? reset($existing) : User::create(['name' => $name]);
      $user->setEmail($details['mail']);
      $user->set('status', 1);
      $user->set('roles', [$details['role']]);
      $user->setPassword(bin2hex(random_bytes(32)));
      $user->save();
      $users[$name] = (int) $user->id();
      $tracked_users[$name] = $users[$name];
      $state->set('bc_support_demo.users', $tracked_users);
    }

    // Demo settings only: merge the predefined groups and rules, preserving
    // custom groups and rules administrators may already have configured.
    $config = \Drupal::configFactory()->getEditable('bc_support_case.workspace');
    $groups = array_values(array_unique(array_merge(
      (array) ($config->get('groups') ?: []), self::DEMO_GROUPS
    )));
    $rules = array_values(array_unique(array_merge(
      (array) ($config->get('group_rules') ?: []), self::DEMO_RULES
    )));
    $config->set('groups', $groups)->set('group_rules', $rules)->save();

    // Replace only cases belonging to this demo set and their own dependent
    // rows. Never delete or rewrite a case associated with actual IMAP mail.
    $tracked_cases = array_map('intval', $state->get('bc_support_demo.cases', []));
    $authored = $database->select('bc_support_case', 'c')
      ->fields('c', ['id'])
      ->condition('created_uid', array_values($users), 'IN')
      ->execute()->fetchCol();
    $old_ids = array_values(array_unique(array_merge($tracked_cases, array_map('intval', $authored))));
    if ($old_ids) {
      foreach (['bc_support_mail_message', 'bc_support_mail_image', 'bc_support_mail_file'] as $table) {
        if ($database->schema()->tableExists($table)) {
          $linked = $database->select($table, 'm')
            ->condition('case_id', $old_ids, 'IN')
            ->countQuery()->execute()->fetchField();
          if ($linked) {
            throw new \RuntimeException('Refusing to delete demo case IDs referenced by imported mail.');
          }
        }
      }
      $transaction = $database->startTransaction();
      try {
        $messages = [];
        if ($database->schema()->tableExists('bc_support_case_message')) {
          $messages = $database->select('bc_support_case_message', 'm')
            ->fields('m', ['id'])->condition('case_id', $old_ids, 'IN')
            ->execute()->fetchCol();
        }
        if ($database->schema()->tableExists('bc_support_case_reply_file') && $messages) {
          $database->delete('bc_support_case_reply_file')
            ->condition('message_id', array_map('intval', $messages), 'IN')->execute();
        }
        foreach (['bc_support_case_message', 'bc_support_case_activity'] as $table) {
          if ($database->schema()->tableExists($table)) {
            $database->delete($table)->condition('case_id', $old_ids, 'IN')->execute();
          }
        }
        $database->delete('bc_support_case')
          ->condition('id', $old_ids, 'IN')->execute();
      }
      finally {
        unset($transaction);
      }
    }

    $state->set('bc_support_demo.cases', []);
    $new_case_ids = [];
    $now = \Drupal::time()->getRequestTime();
    foreach (self::CASES as $i => [$title, $description, $status, $priority, $author, $assignee, $group, $type, $note]) {
      $created = $now - (count(self::CASES) - $i + 2) * 86400;
      $id = (int) $database->insert('bc_support_case')->fields([
        'title' => $title,
        'description' => $description,
        'status' => $status,
        'priority' => $priority,
        'support_group' => $group,
        'case_type' => $type,
        'created_uid' => $users[$author],
        'assigned_uid' => $assignee !== '' ? $users[$assignee] : 0,
        'created' => $created,
        'changed' => $created + 3600,
      ])->execute();
      $new_case_ids[] = $id;
      $state->set('bc_support_demo.cases', $new_case_ids);
      // Seed internal notes without sending messages or contacting customers.
      if ($note !== '' && $database->schema()->tableExists('bc_support_case_message')) {
        $database->insert('bc_support_case_message')->fields([
          'case_id' => $id,
          'author_uid' => $assignee !== '' ? $users[$assignee] : $users['bc_demo_manager'],
          'kind' => 'note',
          'recipient' => '',
          'body' => $note,
          'created' => $created + 1800,
        ])->execute();
      }
      if ($database->schema()->tableExists('bc_support_case_activity')) {
        $database->insert('bc_support_case_activity')->fields([
          'case_id' => $id,
          'actor_uid' => $users[$author],
          'action' => 'case_created',
          'source' => 'demo',
          'changes' => '{}',
          'created' => $created,
        ])->execute();
        if ($status !== 'open') {
          $database->insert('bc_support_case_activity')->fields([
            'case_id' => $id,
            'actor_uid' => $assignee !== '' ? $users[$assignee] : $users['bc_demo_manager'],
            'action' => 'fields_updated',
            'source' => 'demo',
            'changes' => json_encode(['status' => ['from' => 'open', 'to' => $status]], JSON_UNESCAPED_UNICODE),
            'created' => $created + 3600,
          ])->execute();
        }
      }
    }
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case_list']);
    return ['users' => count($users), 'cases' => count($new_case_ids)];
  }

  /**
   * Demo permissions are intentionally distinct from administrator roles.
   */
  private static function roleDefinitions(): array {
    return [
      'bc_support_demo_customer' => [
        'label' => 'BC Support – Demo kunde',
        'permissions' => ['create bc support cases'],
      ],
      'bc_support_demo_employee' => [
        'label' => 'BC Support – Demo medarbejder',
        'permissions' => ['create bc support cases', 'manage bc support cases', 'administer bc support'],
      ],
      'bc_support_demo_manager' => [
        'label' => 'BC Support – Demo leder',
        'permissions' => ['create bc support cases', 'manage bc support cases', 'administer bc support'],
      ],
    ];
  }

}
