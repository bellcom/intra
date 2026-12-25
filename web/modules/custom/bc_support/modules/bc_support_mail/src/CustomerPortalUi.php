<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\Core\Url;

/**
 * Shared customer-only BC Support navigation and design.
 */
final class CustomerPortalUi {

  public static function shell(string $title, string $active): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support', 'bc-support-customer-portal']],
      '#attached' => ['library' => ['bc_support/dashboard', 'bc_support/customer_portal']],
      '#cache' => ['contexts' => ['user', 'user.permissions'], 'max-age' => 0],
      'header' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support-customer-header']],
        'eyebrow' => ['#type' => 'html_tag', '#tag' => 'p', '#plain_text' => 'BC Support / Kundeportal'],
        'title' => ['#type' => 'html_tag', '#tag' => 'h1', '#plain_text' => $title],
      ],
      'navigation' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bc-support__navigation', 'bc-support-customer-navigation']],
      ],
    ];
    foreach ([
      'cases' => ['Mine supportsager', 'bc_support_mail.mine'],
      'create' => ['Opret ny supportsag', 'bc_support_case.add'],
      'profile' => ['Min profil', 'bc_support_mail.customer_profile'],
      'logout' => ['Log ud', 'user.logout'],
    ] as $key => [$label, $route]) {
      $attributes = ['class' => ['bc-support__nav-item']];
      if ($key === $active) {
        $attributes['class'][] = 'is-active';
        $attributes['aria-current'] = 'page';
      }
      $build['navigation'][$key] = [
        '#type' => 'link', '#title' => t($label),
        '#url' => Url::fromRoute($route), '#attributes' => $attributes,
      ];
    }
    return $build;
  }

}
