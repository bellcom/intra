<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\Core\Url;

/**
 * Imports small, private non-image email attachments.
 */
final class MailFiles {

  public static function import($stream, int $sequence, int $mail_id, int $case_id): int {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_file')) {
      return 0;
    }
    $structure = @imap_fetchstructure($stream, $sequence);
    if (!$structure) {
      return 0;
    }
    $parts = [];
    self::collect($structure, '', $parts, 0);
    $added = 0;
    foreach (array_slice($parts, 0, 8) as [$section, $part]) {
      if ($db->select('bc_support_mail_file', 'f')
        ->condition('mail_id', $mail_id)->condition('part_id', $section)
        ->countQuery()->execute()->fetchField()) {
        continue;
      }
      if ((int) ($part->bytes ?? 0) > 5600000) {
        continue;
      }
      $raw = @imap_fetchbody($stream, $sequence, $section, FT_PEEK);
      if (!is_string($raw) || strlen($raw) > 5800000) {
        continue;
      }
      $encoding = (int) ($part->encoding ?? 0);
      $bytes = $encoding === 3 ? base64_decode($raw, TRUE) :
        ($encoding === 4 ? quoted_printable_decode($raw) : $raw);
      if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 4194304) {
        continue;
      }
      $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
      $filename = self::filename($part, $section, $mime);
      $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
      $office = $extension === 'docx' || $extension === 'xlsx';
      if ($office) {
        // Office Open XML is a ZIP container. Inspect mandatory internal
        // structure, not merely the MIME type reported by the sender.
        if (!in_array($mime, [
          'application/zip',
          'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
          'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], TRUE) || !self::validOfficePackage($bytes, $extension)) {
          continue;
        }
        $mime = $extension === 'docx'
          ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
          : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
      }
      elseif ($extension === 'doc') {
        // Legacy Word files use the OLE compound-file container.
        if (!str_starts_with($bytes, "\\xd0\\xcf\\x11\\xe0\\xa1\\xb1\\x1a\\xe1")) {
          continue;
        }
        $mime = 'application/msword';
      }
      elseif (!in_array($mime, ['application/pdf', 'text/plain'], TRUE)
        || ($mime === 'application/pdf' && !str_starts_with($bytes, '%PDF-'))) {
        continue;
      }
      $db->insert('bc_support_mail_file')->fields([
        'mail_id' => $mail_id,
        'case_id' => $case_id,
        'part_id' => $section,
        'filename' => $filename,
        'mime' => $mime,
        'payload' => base64_encode($bytes),
        'filesize' => strlen($bytes),
      ])->execute();
      $added++;
    }
    if ($added) {
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case:' . $case_id]);
    }
    return $added;
  }

  /**
   * Validate ZIP/Office package structure without extracting any content.
   */
  private static function validOfficePackage(string $bytes, string $kind): bool {
    if (!class_exists(\ZipArchive::class) || !str_starts_with($bytes, 'PK')) {
      return FALSE;
    }
    $path = tempnam(sys_get_temp_dir(), 'bc-support-office-');
    if ($path === FALSE) {
      return FALSE;
    }
    try {
      if (file_put_contents($path, $bytes) !== strlen($bytes)) {
        return FALSE;
      }
      $zip = new \ZipArchive();
      if ($zip->open($path, \ZipArchive::RDONLY) !== TRUE) {
        return FALSE;
      }
      try {
        return $zip->locateName('[Content_Types].xml') !== FALSE
          && $zip->locateName($kind === 'docx' ? 'word/document.xml' : 'xl/workbook.xml') !== FALSE;
      }
      finally {
        $zip->close();
      }
    }
    finally {
      @unlink($path);
    }
  }

  private static function collect(object $part, string $section, array &$result, int $depth): void {
    if ($depth > 8 || count($result) >= 20) {
      return;
    }
    if (!empty($part->parts)) {
      foreach ($part->parts as $i => $child) {
        self::collect($child, $section === '' ? (string) ($i + 1) : $section . '.' . ($i + 1), $result, $depth + 1);
      }
    }
    elseif ($section !== '' && ((int) ($part->type ?? -1) === 3
      || ((int) ($part->type ?? -1) === 0 && strtoupper((string) ($part->disposition ?? '')) === 'ATTACHMENT'))) {
      $result[] = [$section, $part];
    }
  }

  private static function filename(object $part, string $section, string $mime): string {
    $name = '';
    foreach (['dparameters', 'parameters'] as $key) {
      foreach ($part->$key ?? [] as $param) {
        if (in_array(strtolower((string) ($param->attribute ?? '')), ['filename', 'name'], TRUE)) {
          $name = (string) ($param->value ?? '');
          break 2;
        }
      }
    }
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name) ?? '';
    // Keep an original, safe Office extension for the download.
    $extension = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
      'doc', 'docx', 'xlsx' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
      default => $mime === 'application/pdf' ? 'pdf' : 'txt',
    };
    $name = trim($name, '._-');
    if ($name === '') {
      $name = 'vedhaeftning-' . str_replace('.', '-', $section);
    }
    $stem = pathinfo($name, PATHINFO_FILENAME);
    return mb_substr($stem ?: 'vedhaeftning', 0, 100) . '.' . $extension;
  }

  public static function render(int $case_id, ?string $sender = NULL, ?int $message_id = NULL): array {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_file')) {
      return [];
    }
    $query = $db->select('bc_support_mail_file', 'f')
      ->fields('f', ['id', 'filename', 'filesize'])
      ->condition('f.case_id', $case_id)->orderBy('f.id', 'ASC');
    if ($message_id !== NULL) {
      $query->condition('f.mail_id', $message_id);
    }
    if ($sender !== NULL) {
      $query->join('bc_support_mail_message', 'm', 'm.id = f.mail_id');
      $query->condition('m.sender', $sender);
    }
    $rows = $query->execute()->fetchAll();
    if (!$rows) {
      return [];
    }
    $render = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support__panel']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Vedhæftede filer fra e-mail')],
    ];
    foreach ($rows as $file) {
      $render['file_' . $file->id] = [
        '#type' => 'link',
        '#title' => t('@name (@size KB)', [
          '@name' => $file->filename,
          '@size' => (string) ceil($file->filesize / 1024),
        ]),
        '#url' => Url::fromRoute('bc_support_mail.file', ['file_id' => $file->id]),
      ];
    }
    return $render;
  }

}
