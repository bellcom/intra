<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\Core\Url;

/**
 * Small, private raster image attachments, stored outside public file paths.
 */
final class MailImages {

  /**
   * Import up to four small raster images for a mail.
   */
  public static function import($stream, int $sequence, int $message_id, int $case_id): int {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_image')) {
      return 0;
    }
    $structure = imap_fetchstructure($stream, $sequence);
    if (!$structure) {
      return 0;
    }
    $parts = [];
    self::collect($structure, '', $parts, 0);
    $added = 0;
    foreach (array_slice($parts, 0, 4) as [$section, $part]) {
      if ($db->select('bc_support_mail_image', 'i')
        ->condition('message_id', $message_id)->condition('part_id', $section)
        ->countQuery()->execute()->fetchField()) {
        continue;
      }
      if ((int) ($part->bytes ?? 0) > 2800000) {
        continue;
      }
      $raw = @imap_fetchbody($stream, $sequence, $section, FT_PEEK);
      if (!is_string($raw) || strlen($raw) > 3000000) {
        continue;
      }
      $encoding = (int) ($part->encoding ?? 0);
      $data = $encoding === 3 ? base64_decode($raw, TRUE)
        : ($encoding === 4 ? quoted_printable_decode($raw) : $raw);
      if (!is_string($data) || $data === '' || strlen($data) > 2097152) {
        continue;
      }
      $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
      if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], TRUE)) {
        continue;
      }
      $info = @getimagesizefromstring($data);
      if (!$info || $info[0] > 8000 || $info[1] > 8000) {
        continue;
      }
      $db->insert('bc_support_mail_image')->fields([
        'message_id' => $message_id,
        'case_id' => $case_id,
        'part_id' => $section,
        'mime' => $mime,
        'image_data' => base64_encode($data),
        'content_id' => mb_substr(mb_strtolower(trim((string) ($part->id ?? ''), " \t\r\n<>")), 0, 255),
      ])->execute();
      $added++;
    }
    if ($added) {
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case:' . $case_id]);
    }
    return $added;
  }

  /**
   * CID URLs are private, tied to the exact incoming mail and verified sender.
   */
  public static function inlineSources(int $message_id, ?string $sender = NULL): array {
    $db = \Drupal::database();
    if (!$db->schema()->fieldExists('bc_support_mail_image', 'content_id')) {
      return [];
    }
    $query = $db->select('bc_support_mail_image', 'i')
      ->fields('i', ['id', 'content_id'])
      ->condition('i.message_id', $message_id);
    if ($sender !== NULL) {
      $query->join('bc_support_mail_message', 'm', 'm.id = i.message_id');
      $query->condition('m.sender', $sender);
    }
    $urls = [];
    foreach ($query->execute() as $row) {
      $cid = mb_strtolower(trim((string) $row->content_id, " \t\r\n<>"));
      if ($cid !== '') {
        $urls[$cid] = [
          'href' => Url::fromRoute('bc_support_mail.image', ['image_id' => (int) $row->id])->toString(),
          'src' => Url::fromRoute('bc_support_mail.image', ['image_id' => (int) $row->id], [
            'query' => ['preview' => '1'],
          ])->toString(),
        ];
      }
    }
    return $urls;
  }

  private static function collect(object $part, string $section, array &$found, int $depth): void {
    if ($depth > 8 || count($found) >= 16) {
      return;
    }
    if (!empty($part->parts)) {
      foreach ($part->parts as $index => $child) {
        $next = $section === '' ? (string) ($index + 1) : $section . '.' . ($index + 1);
        self::collect($child, $next, $found, $depth + 1);
      }
    }
    elseif ($section !== '' && (int) ($part->type ?? -1) === 5) {
      $found[] = [$section, $part];
    }
  }

  /**
   * Return markup render arrays only; image bytes never appear in page HTML.
   */
  public static function render(int $case_id, ?string $sender = NULL, ?int $message_id = NULL): array {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_image')) {
      return [];
    }
    $query = $db->select('bc_support_mail_image', 'i')
      ->fields('i', ['id'])
      ->condition('i.case_id', $case_id)
      ->orderBy('i.id', 'ASC');
    if ($message_id !== NULL) {
      $query->condition('i.message_id', $message_id);
    }
    if ($sender !== NULL) {
      $query->join('bc_support_mail_message', 'm', 'm.id = i.message_id');
      $query->condition('m.sender', $sender);
    }
    $ids = $query->execute()->fetchCol();
    if (!$ids) {
      return [];
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['bc-support__panel']],
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => t('Vedhæftede billeder')],
    ];
    foreach ($ids as $id) {
      $build['image_' . $id] = [
        '#type' => 'html_tag',
        '#tag' => 'img',
        '#attributes' => [
          'src' => Url::fromRoute('bc_support_mail.image', ['image_id' => $id], ['query' => ['preview' => '1']])->toString(),
          'alt' => (string) t('Vedhæftet billede'),
          'loading' => 'lazy',
          'class' => ['bc-support-scaled-image'],
        ],
      ];
    }
    return $build;
  }

  /**
   * Authorize staff or a verified sender of the specific message.
   */
  public static function allowed(int $case_id, int $message_id): bool {
    $account = \Drupal::currentUser();
    if ($account->isAnonymous()) {
      return FALSE;
    }
    if ($account->hasPermission('manage bc support cases')) {
      return TRUE;
    }
    if (!$account->hasPermission('access bc support own cases')) {
      return FALSE;
    }
    $db = \Drupal::database();
    $uid = (int) $account->id();
    $sender = CustomerIdentity::verifiedEmail($uid);
    // Ownership of a case does not grant access to incoming attachments
    // sent by other participants. Only staff and the verified sender of
    // this specific message may view its private files or images.
    return $sender !== NULL && (bool) $db->select('bc_support_mail_message', 'm')
      ->condition('id', $message_id)
      ->condition('case_id', $case_id)
      ->condition('sender', $sender)
      ->countQuery()->execute()->fetchField();
  }

}
