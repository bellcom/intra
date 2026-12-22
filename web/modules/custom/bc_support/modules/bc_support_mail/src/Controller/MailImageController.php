<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Controller;

use Drupal\bc_support_mail\MailImages;
use Drupal\bc_support_case\PreviewImage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams imported raster images only to authorized users.
 */
final class MailImageController {

  public function view(int $image_id): Response {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_image')) {
      throw new NotFoundHttpException();
    }
    $image = $db->select('bc_support_mail_image', 'i')
      ->fields('i')->condition('id', $image_id)->execute()->fetchObject();
    if (!$image || !MailImages::allowed((int) $image->case_id, (int) $image->message_id)) {
      throw new NotFoundHttpException();
    }
    $data = base64_decode((string) $image->image_data, TRUE);
    if (!is_string($data)) {
      throw new NotFoundHttpException();
    }
    $preview = (string) \Drupal::request()->query->get('preview', '') === '1';
    if ($preview) {
      $data = PreviewImage::scale($data, (string) $image->mime);
      if ($data === NULL) {
        throw new NotFoundHttpException();
      }
    }
    return new Response($data, 200, [
      'Content-Type' => $image->mime,
      'Content-Disposition' => 'inline',
      'X-Content-Type-Options' => 'nosniff',
      'Cache-Control' => 'private, no-store, max-age=0',
      'Content-Security-Policy' => "default-src 'none'; sandbox",
    ]);
  }

}
