<?php

declare(strict_types=1);

namespace Drupal\bc_support;

use Drupal\Core\Url;

/**
 * Consistent staff navigation across all BC Support workspace pages.
 */
final class SupportNavigation {

  public static function build(string $route_name): array {
    $items = [
      ['Overblik', 'bc_support.dashboard'],
      ['Supportsager', 'bc_support_case.list'],
      ['Kunder', 'bc_support.customers'],
      ['E-mail', 'bc_support.emails'],
      ['Rapporter', 'bc_support.reports'],
    ];
    $active = match (TRUE) {
      $route_name === 'bc_support.dashboard' => 'bc_support.dashboard',
      str_starts_with($route_name, 'bc_support_case.') => 'bc_support_case.list',
      $route_name === 'bc_support.customers' => 'bc_support.customers',
      $route_name === 'bc_support.emails',
      str_starts_with($route_name, 'bc_support_mail.') => 'bc_support.emails',
      $route_name === 'bc_support.reports' => 'bc_support.reports',
      default => '',
    };
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-top-nav-shell']],
      '#attached' => ['library' => ['bc_support/dashboard']],
      '#cache' => ['contexts' => ['user.permissions', 'route'], 'max-age' => 0],
      'nav' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['bc-support__navigation', 'bc-support-top-navigation'],
          'role' => 'navigation',
          'aria-label' => (string) t('BC Support-navigation'),
        ],
      ],
    ];
    foreach ($items as [$label, $route]) {
      if ($route === 'bc_support.dashboard' && !\Drupal::currentUser()->hasPermission('manage bc support cases')) {
        continue;
      }
      if ($route !== 'bc_support.dashboard' && !\Drupal::currentUser()->hasPermission('manage bc support cases')) {
        continue;
      }
      $attributes = ['class' => ['bc-support__nav-item']];
      if ($active === $route) {
        $attributes['class'][] = 'is-active';
        $attributes['aria-current'] = 'page';
      }
      $build['nav'][$route] = [
        '#type' => 'link',
        '#title' => t($label),
        '#url' => Url::fromRoute($route),
        '#attributes' => $attributes,
      ];
    }
    return $build;
  }

}
