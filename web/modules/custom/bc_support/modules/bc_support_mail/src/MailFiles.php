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
      if (!in_array($mime, ['application/pdf', 'text/plain'], TRUE)) {
        continue;
      }
      if ($mime === 'application/pdf' && !str_starts_with($bytes, '%PDF-')) {
        continue;
      }
      $filename = self::filename($part, $section, $mime);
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
    $extension = $mime === 'application/pdf' ? 'pdf' : 'txt';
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
