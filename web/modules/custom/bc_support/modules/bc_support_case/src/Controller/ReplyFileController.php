<?php

declare(strict_types=1);

namespace Drupal\bc_support_case\Controller;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\bc_support_mail\CustomerCaseAccess;
use Drupal\bc_support_case\ReplyAudience;
use Drupal\bc_support_case\PreviewImage;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Downloads private outbound support attachments with per-recipient checks.
 */
final class ReplyFileController extends ControllerBase {

  public function download(int $file_id): Response {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_reply_file')) {
      throw new NotFoundHttpException();
    }
    $record = $db->select('bc_support_case_reply_file', 'f')
      ->fields('f')->condition('id', $file_id)->execute()->fetchObject();
    if (!$record) {
      throw new NotFoundHttpException();
    }
    $user = $this->currentUser();
    if (!$user->hasPermission('manage bc support cases')) {
      if (!$user->hasPermission('access bc support own cases')) {
        throw new NotFoundHttpException();
      }
      $email = \Drupal::moduleHandler()->moduleExists('bc_support_mail')
        ? CustomerIdentity::verifiedEmail((int) $user->id()) : NULL;
      if (!$email) {
        throw new NotFoundHttpException();
      }
      if (!CustomerCaseAccess::owns((int) $user->id(), (int) $record->case_id)) {
        throw new NotFoundHttpException();
      }
      $reply = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['kind', 'author_uid', 'recipient', 'cc_addresses'])
        ->condition('id', $record->message_id)
        ->condition('case_id', $record->case_id)
        ->condition('kind', ['reply', 'customer_reply'], 'IN')
        ->execute()->fetchObject();
      $allowed = $reply && (
        ((string) $reply->kind === 'reply' && ReplyAudience::includes(
          (string) $reply->recipient, (string) ($reply->cc_addresses ?? ''), $email
        ))
        || ((string) $reply->kind === 'customer_reply'
          && (int) $reply->author_uid === (int) $user->id())
      );
      if (!$allowed) {
        throw new NotFoundHttpException();
      }
    }

    $data = base64_decode((string) $record->payload, TRUE);
    if ($data === FALSE) {
      throw new NotFoundHttpException();
    }
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $record->filename) ?: 'vedhaeftning';
    $mime = (string) $record->mime;
    $preview = (string) \Drupal::request()->query->get('inline', '') === '1';
    $preview_allowed = in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], TRUE)
      && (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) === $mime
      && (bool) @getimagesizefromstring($data);
    $inline = $preview && $preview_allowed;
    if ($inline) {
      $data = PreviewImage::scale($data, $mime);
      if ($data === NULL) {
        throw new NotFoundHttpException();
      }
    }
    return new Response($data, 200, [
      'Content-Type' => $inline ? $mime : 'application/octet-stream',
      'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $filename . '"',
      'Content-Length' => (string) strlen($data),
      'X-Content-Type-Options' => 'nosniff',
      'Cache-Control' => 'private, no-store, max-age=0',
      'Content-Security-Policy' => "default-src 'none'; sandbox",
    ]);
  }

}
