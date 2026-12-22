<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Core\Url;
use Drupal\bc_support_case\ReplyAudience;

/**
 * Validate and preserve files attached to outgoing support replies.
 */
final class ReplyAttachments {

  private const MAX_COUNT = 10;
  private const MAX_BYTES = 4194304;
  private const MAX_TOTAL = 26214400;
  /**
   * Read validated temporary file entities; no user-provided filesystem paths.
   *
   * @return array<int, array{filename:string,filemime:string,filecontent:string}>
   *   SMTP attachment parameters.
   */
  public static function validate(array $fids): array {
    if (count($fids) > self::MAX_COUNT) {
      throw new \RuntimeException('Højst 10 filer pr. svar.');
    }
    $files = [];
    $total = 0;
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    foreach ($fids as $fid) {
      $file = $storage->load((int) $fid);
      if (!$file || (int) $file->getOwnerId() !== (int) \Drupal::currentUser()->id()) {
        throw new \RuntimeException('En vedhæftning kunne ikke genkendes.');
      }
      $size = (int) $file->getSize();
      if ($size < 1 || $size > self::MAX_BYTES) {
        throw new \RuntimeException('Hver fil må højst fylde 4 MB.');
      }
      $total += $size;
      if ($total > self::MAX_TOTAL) {
        throw new \RuntimeException('Filerne må tilsammen højst fylde 25 MB.');
      }
      // MIME guessed by filename is untrusted. Validate the actual file
      // bytes below and derive its canonical MIME type from the extension.
      $name = basename(str_replace('\\', '/', $file->getFilename()));
      $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'vedhaeftning';
      $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
      $accepted_extensions = ['pdf', 'txt', 'png', 'jpg', 'jpeg', 'webp', 'docx', 'xlsx'];
      if (!in_array($extension, $accepted_extensions, TRUE)) {
        throw new \RuntimeException('Denne filendelse er ikke understøttet.');
      }
      $bytes = @file_get_contents($file->getFileUri());
      if (!is_string($bytes) || strlen($bytes) !== $size) {
        throw new \RuntimeException('Vedhæftningen kunne ikke læses.');
      }
      // Validate the detected content, not merely the filename.
      $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
      $valid_content = match ($extension) {
        'pdf' => $detected === 'application/pdf',
        'jpg', 'jpeg' => $detected === 'image/jpeg',
        'png' => $detected === 'image/png',
        'webp' => $detected === 'image/webp',
        'txt' => in_array($detected, ['text/plain', 'text/x-php'], TRUE) && !str_contains($bytes, '<?'),
        'docx', 'xlsx' => in_array($detected, [
          'application/zip',
          'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
          'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], TRUE) && (static function (string $uri, string $kind): bool {
          if (!class_exists(\ZipArchive::class)) {
            return FALSE;
          }
          $zip = new \ZipArchive();
          if ($zip->open($uri, \ZipArchive::RDONLY) !== TRUE) {
            return FALSE;
          }
          try {
            return $zip->locateName('[Content_Types].xml') !== FALSE
              && $zip->locateName($kind === 'docx' ? 'word/document.xml' : 'xl/workbook.xml') !== FALSE;
          }
          finally {
            $zip->close();
          }
        })(\Drupal::service('file_system')->realpath($file->getFileUri()) ?: '', $extension),
        default => FALSE,
      };
      if (!$valid_content) {
        throw new \RuntimeException('Filens indhold stemmer ikke med filtypen.');
      }
      // Keep the correct Office MIME type even when finfo reports ZIP.
      $attachment_mime = match ($extension) {
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        default => $detected,
      };
      $files[] = [
        'filename' => mb_substr($name, 0, 180),
        'filemime' => $attachment_mime,
        'filecontent' => $bytes,
      ];
    }
    return $files;
  }

  /**
   * Identical upload limits for staff and customers.
   */
  public static function uploadElement(): array {
    return [
      '#type' => 'managed_file',
      '#title' => t('Vedhæft filer'),
      '#attributes' => ['class' => ['bc-support-reply-attachments']],
      '#attached' => ['library' => ['bc_support/reply_form']],
      '#description' => t('Op til 10 filer, højst 4 MB pr. fil og 25 MB samlet. PDF, TXT, JPG, PNG, WebP, DOCX og XLSX.'),
      '#upload_location' => 'temporary://',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'pdf txt jpg jpeg png webp docx xlsx'],
        'FileSizeLimit' => ['fileLimit' => 4194304],
      ],
      '#multiple' => TRUE,
    ];
  }

  /**
   * Store exact sent attachment bytes after an accepted SMTP send.
   */
  public static function persist(int $case_id, int $message_id, array $attachments): void {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_reply_file')) {
      throw new \RuntimeException('Vedhæftningstabellen mangler.');
    }
    foreach ($attachments as $attachment) {
      $db->insert('bc_support_case_reply_file')->fields([
        'case_id' => $case_id,
        'message_id' => $message_id,
        'filename' => $attachment['filename'],
        'mime' => $attachment['filemime'],
        'payload' => base64_encode($attachment['filecontent']),
        'filesize' => strlen($attachment['filecontent']),
      ])->execute();
    }
  }

  /**
   * Show files directly below the sent reply they belong to.
   *
   * The case controller must have authorized access to the case first.
   * For customers, independently verify both the case and the addressed
   * reply before revealing file metadata.
   */
  public static function renderForMessage(int $case_id, int $message_id, ?string $recipient = NULL): array {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_reply_file')) {
      return [];
    }
    if ($recipient !== NULL) {
      $reply = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['kind', 'author_uid', 'recipient', 'cc_addresses'])
        ->condition('id', $message_id)
        ->condition('case_id', $case_id)
        ->condition('kind', ['reply', 'customer_reply'], 'IN')
        ->execute()->fetchObject();
      $allowed = $reply && (
        ((string) $reply->kind === 'reply' && ReplyAudience::includes(
          (string) $reply->recipient, (string) ($reply->cc_addresses ?? ''), $recipient
        ))
        || ((string) $reply->kind === 'customer_reply'
          && (int) $reply->author_uid === (int) \Drupal::currentUser()->id()
          && \Drupal\bc_support_mail\CustomerIdentity::verifiedEmail((int) $reply->author_uid) === $recipient)
      );
      if (!$allowed) {
        return [];
      }
    }

    $files = $db->select('bc_support_case_reply_file', 'f')
      ->fields('f', ['id', 'filename', 'filesize', 'mime'])
      ->condition('case_id', $case_id)
      ->condition('message_id', $message_id)
      ->orderBy('id', 'ASC')
      ->execute()->fetchAll();
    if (!$files) {
      return [];
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support-message-attachments']],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'strong',
        '#plain_text' => (string) t('Vedhæftninger'),
      ],
      'items' => [
        '#theme' => 'item_list',
        '#items' => [],
        '#attributes' => ['class' => ['bc-support-message-attachment-list']],
      ],
    ];
    foreach ($files as $file) {
      $name = (string) $file->filename;
      $download = Url::fromRoute('bc_support_case.reply_file', [
        'file_id' => (int) $file->id,
      ]);
      $is_image = in_array((string) $file->mime, ['image/jpeg', 'image/png', 'image/webp'], TRUE);

      if ($is_image) {
        // Only the image appears; clicking it downloads the original.
        $preview = Url::fromRoute('bc_support_case.reply_file', [
          'file_id' => (int) $file->id,
        ], ['query' => ['inline' => '1']]);
        $build['preview_' . $file->id] = [
          '#type' => 'inline_template',
          '#template' => '<a href="{{ href }}" class="bc-support-image-link" title="{{ label }}"><img src="{{ src }}" alt="{{ alt }}" loading="lazy" style="display:block;max-width:100%;max-height:420px;width:auto;height:auto;object-fit:contain;margin:.75rem 0 1.25rem;"></a>',
          '#context' => [
            'href' => $download->toString(),
            'src' => $preview->toString(),
            'alt' => $name,
            'label' => (string) t('Download @name', ['@name' => $name]),
          ],
        ];
      }
      else {
        $build['items']['#items'][] = [
          '#type' => 'link',
          '#title' => t('@name (@size KB)', [
            '@name' => $name,
            '@size' => (string) max(1, ceil((int) $file->filesize / 1024)),
          ]),
          '#url' => $download,
          '#attributes' => ['class' => ['bc-support-file-link']],
        ];
      }
    }
    return $build;
  }

  /**
   * Render links only for already-authorized ticket page visitors.
   */
  public static function render(int $case_id, ?string $recipient = NULL): array {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case_reply_file')) {
      return [];
    }
    $query = $db->select('bc_support_case_reply_file', 'f')
      ->fields('f', ['id', 'filename', 'filesize'])->condition('f.case_id', $case_id)
      ->orderBy('f.id', 'ASC');
    if ($recipient !== NULL) {
      $reply_ids = [];
      $messages = $db->select('bc_support_case_message', 'm')
        ->fields('m', ['id', 'recipient', 'cc_addresses'])
        ->condition('case_id', $case_id)
        ->condition('kind', 'reply')->execute();
      foreach ($messages as $message) {
        if (ReplyAudience::includes((string) $message->recipient, (string) ($message->cc_addresses ?? ''), $recipient)) {
          $reply_ids[] = (int) $message->id;
        }
      }
      if (!$reply_ids) {
        return [];
      }
      $query->condition('f.message_id', $reply_ids, 'IN');
    }
    $records = $query->execute()->fetchAll();
    if (!$records) {
      return [];
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support__panel', 'bc-support-reply-attachments']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Vedhæftede filer')],
    ];
    foreach ($records as $item) {
      $build['file_' . $item->id] = [
        '#type' => 'link',
        '#title' => t('@name (@size KB)', [
          '@name' => $item->filename,
          '@size' => (string) ceil((int) $item->filesize / 1024),
        ]),
        '#url' => Url::fromRoute('bc_support_case.reply_file', ['file_id' => $item->id]),
        '#attributes' => ['class' => ['bc-support-file-link']],
      ];
    }
    return $build;
  }

}
