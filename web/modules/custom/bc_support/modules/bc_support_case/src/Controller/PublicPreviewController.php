<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Controller;

use Drupal\bc_support_case\PreviewImage;
use Drupal\image\Entity\ImageStyle;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Return Drupal image style derivative URLs for public site file images.
 */
final class PublicPreviewController {

  public function view(): RedirectResponse {
    $relative = (string) \Drupal::request()->query->get('file', '');
    if ($relative === '' || strlen($relative) > 900
      || !preg_match('~\A[A-Za-z0-9._/-]+\.(?:jpe?g|png|webp|gif)\z~iD', $relative)
      || preg_match('~(?:^|/)\.\.?(?:/|$)~', $relative)
      || str_contains($relative, '//')) {
      throw new NotFoundHttpException();
    }

    $source = 'public://' . $relative;
    $real = \Drupal::service('file_system')->realpath($source);
    $root = \Drupal::service('file_system')->realpath('public://');
    if (!$real || !$root || !str_starts_with($real, rtrim($root, '/') . '/')
      || !is_file($real)) {
      throw new NotFoundHttpException();
    }
    $style = ImageStyle::load(PreviewImage::STYLE);
    if (!$style) {
      throw new NotFoundHttpException();
    }
    $response = new RedirectResponse($style->buildUrl($source), 302);
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

}
