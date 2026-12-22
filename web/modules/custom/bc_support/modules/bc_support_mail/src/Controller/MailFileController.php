<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Controller;

use Drupal\bc_support_mail\MailImages;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Restricted download of inbound support PDF and text attachments.
 */
final class MailFileController {

  public function download(int $file_id): Response {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_file')) {
      throw new NotFoundHttpException();
    }
    $file = $db->select('bc_support_mail_file', 'f')
      ->fields('f')->condition('id', $file_id)->execute()->fetchObject();
    if (!$file || !MailImages::allowed((int) $file->case_id, (int) $file->mail_id)) {
      throw new NotFoundHttpException();
    }
    $data = base64_decode((string) $file->payload, TRUE);
    if ($data === FALSE) {
      throw new NotFoundHttpException();
    }
    $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) $file->filename) ?: 'vedhaeftning';
    return new Response($data, 200, [
      'Content-Type' => 'application/octet-stream',
      'Content-Disposition' => 'attachment; filename="' . $filename . '"',
      'Content-Length' => (string) strlen($data),
      'X-Content-Type-Options' => 'nosniff',
      'Cache-Control' => 'private, no-store, max-age=0',
      'Content-Security-Policy' => "default-src 'none'; sandbox",
    ]);
  }

}
