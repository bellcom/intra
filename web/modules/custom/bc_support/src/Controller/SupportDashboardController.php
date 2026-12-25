<?php

declare(strict_types=1);

namespace Drupal\bc_support\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Dashboard embedded in the existing Drupal intranet.
 */
final class SupportDashboardController extends ControllerBase {

  /**
   * Shared /support entry for staff and verified customer accounts.
   *
   * Never expose the staff dashboard to users without staff permissions.
   */
  public function entry(): array|RedirectResponse {
    $account = $this->currentUser();
    if ($account->hasPermission('manage bc support cases')) {
      return $this->dashboard();
    }
    if ($account->hasPermission('access bc support own cases')) {
      return new RedirectResponse(Url::fromRoute('bc_support_mail.mine')->toString());
    }
    throw new AccessDeniedHttpException();
  }

  /**
   * Builds an overview without suggesting unfinished features are available.
   */
  public function dashboard(): array {
    $cases_available = \Drupal::moduleHandler()->moduleExists('bc_support_case')
      && $this->currentUser()->hasPermission('manage bc support cases');
    $counts = ['open' => '—', 'waiting' => '—', 'mine' => '—'];
    if ($cases_available) {
      $db = \Drupal::database();
      $counts['open'] = (string) \Drupal\bc_support_case\CaseQueries::countActive();
      $counts['waiting'] = (string) \Drupal\bc_support_case\CaseQueries::countWaiting();
      $counts['mine'] = (string) \Drupal\bc_support_case\CaseQueries::countActive((int) $this->currentUser()->id());
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-dashboard', 'bc-support-with-sidebar']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/case_workspace']],
      '#cache' => ['contexts' => ['user.permissions', 'user'], 'tags' => ['bc_support_case_list'], 'max-age' => 0],
      'heading' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__heading', 'bc-support-ticket-header', 'bc-support-dashboard-header']],
        'identity' => [
          '#type' => 'container',
          'eyebrow' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#attributes' => ['class' => ['bc-support__eyebrow']],
            '#value' => $this->t('Bellcom / Intranet'),
          ],
          'title' => [
            '#type' => 'html_tag',
            '#tag' => 'h1',
            '#attributes' => ['class' => ['bc-support__title']],
            '#value' => $this->t('BC Support'),
          ],
          'subtitle' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#attributes' => ['class' => ['bc-support__subtitle']],
            '#value' => $this->t('Dit samlede arbejdsområde for support.'),
          ],
        ],
        'version' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#attributes' => ['class' => ['bc-support__version']],
          '#value' => $this->t('Supportoverblik'),
        ],
      ],
      'navigation' => \Drupal\bc_support\SupportNavigation::build('bc_support.dashboard'),
      'main' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__main']],
        'metrics' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support__metrics']],
        ],
        'workspace' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support__workspace']],
          'activity' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['bc-support__panel']],
            'title' => [
              '#type' => 'html_tag',
              '#tag' => 'h2',
              '#value' => $this->t('Dine supportsager'),
            ],
            'empty' => [
              '#type' => 'html_tag',
              '#tag' => 'p',
              '#attributes' => ['class' => ['bc-support__empty']],
              '#value' => $this->t('Sagslisten bliver tilgængelig, når sagsmodulet er installeret.'),
            ],
          ],
          'modules' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['bc-support__panel']],
            'title' => [
              '#type' => 'html_tag',
              '#tag' => 'h2',
              '#value' => $this->t('Arbejdsområder'),
            ],
            'items' => [
              '#type' => 'container',
              '#attributes' => ['class' => ['bc-support__modules']],
            ],
          ],
        ],
      ],
    ];

    if ($cases_available) {
      // Only show active cases assigned to the signed-in staff member.
      $my_cases = \Drupal\bc_support_case\CaseQueries::assignedActive((int) $this->currentUser()->id());

      unset($build['main']['workspace']['activity']['empty']);
      if ($my_cases) {
        $build['main']['workspace']['activity']['list'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['bc-support__my-cases']],
        ];
        $status_labels = \Drupal\bc_support_case\CaseWorkflow::statuses();
        foreach ($my_cases as $case) {
          $build['main']['workspace']['activity']['list']['case_' . $case->id] = [
            '#type' => 'container',
            '#attributes' => ['class' => ['bc-support__my-case']],
            'reference' => [
              '#type' => 'link',
              '#title' => \Drupal\bc_support_case\CaseReference::forId((int) $case->id),
              '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $case->id]),
              '#attributes' => [
                'class' => [
                  'bc-support__my-case-ref',
                  'bc-support-case-ref--' . preg_replace('/[^a-z_]/', '', (string) $case->status),
                ],
              ],
            ],
            'title' => [
              '#type' => 'link',
              '#title' => (string) $case->title,
              '#url' => Url::fromRoute('bc_support_case.view', ['case_id' => $case->id]),
              '#attributes' => ['class' => ['bc-support__my-case-title']],
            ],
            'meta' => [
              '#type' => 'html_tag',
              '#tag' => 'span',
              '#attributes' => [
                'class' => [
                  'bc-support__my-case-meta',
                  'bc-support-case-ref--' . preg_replace('/[^a-z_]/', '', (string) $case->status),
                ],
              ],
              '#value' => $status_labels[$case->status] ?? $case->status,
            ],
          ];
        }
      }
      else {
        $build['main']['workspace']['activity']['empty'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['bc-support__empty', 'bc-support__my-cases-empty']],
          '#value' => $this->t('Du har ingen aktive supportsager tildelt lige nu.'),
        ];
      }
      $build['main']['workspace']['activity']['link'] = [
        '#type' => 'link',
        '#title' => $this->t('Se supportsager'),
        '#url' => Url::fromRoute('bc_support_case.list'),
        '#attributes' => ['class' => ['bc-support__all-cases-link']],
      ];
    }

    foreach ([
      [$this->t('Åbne sager'), $counts['open']],
      [$this->t('Afventer svar'), $counts['waiting']],
      [$this->t('Mine sager'), $counts['mine']],
    ] as $index => [$title, $number]) {
      $build['main']['metrics']['metric_' . $index] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__metric']],
        'number' => [
          '#type' => 'html_tag',
          '#tag' => 'strong',
          '#attributes' => ['class' => ['bc-support__metric-number']],
          '#value' => $number,
        ],
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $title,
        ],
      ];
    }

    foreach ([
      [$this->t('Sagsstyring'), $this->t('Registrering, prioritering og historik')],
      [$this->t('Kunder'), $this->t('Organisationer og kontaktpersoner')],
      [$this->t('Mailintegration'), $this->t('Indgående og udgående korrespondance')],
    ] as $index => [$title, $description]) {
      $build['main']['workspace']['modules']['items']['module_' . $index] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__module']],
        'name' => [
          '#type' => 'html_tag',
          '#tag' => 'strong',
          '#value' => $title,
        ],
        'description' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $description,
        ],

      ];
    }

    // Same overall grid and sidebar as the ticket list and ticket detail.
    // Avoid a second, visually unrelated page title above the tabs.
    $build['sidebar'] = $cases_available
      ? \Drupal\bc_support_case\CaseSidebar::render()
      : ['#markup' => ''];
    $build['content'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-with-sidebar__content']],
      'heading' => $build['heading'],
      'main' => $build['main'],
    ];
    unset($build['heading'], $build['main']);
    return $build;
  }

}
