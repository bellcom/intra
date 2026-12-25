<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\bc_support_case\CaseWorkflow;


/**
 * Read-only IMAP importer; explicitly triggered from an admin form.
 */
final class ImapImporter {

  /**
   * Import up to 20 unprocessed messages, preserving UID progress between runs.
   *
   * @return array{new:int,replies:int,skipped:int,ignored:int,invited:int,invite_failed:int}
   *   Import statistics.
   */
  public static function run(): array {
    if (MailSettings::get('enabled') !== TRUE) {
      throw new \RuntimeException('BC Support mail import is disabled.');
    }
    if (!extension_loaded('imap')) {
      throw new \RuntimeException('PHP IMAP extension is unavailable.');
    }
    $host = MailSettings::get('host') ?? '';
    $username = MailSettings::get('username') ?? '';
    $password = MailSettings::get('password') ?? '';
    $port = (int) (MailSettings::get('port') ?? 993);
    $folder = MailSettings::get('folder') ?? 'INBOX';
    if (!is_string($host) || !preg_match('/^[a-z0-9.-]+$/iD', $host)
      || !is_string($username) || !$username || !is_string($password) || !$password
      || $port < 1 || $port > 65535 || !is_string($folder) || !preg_match('/^[A-Za-z0-9_\/-]+$/D', $folder)) {
      throw new \RuntimeException('IMAP configuration is incomplete or unsafe.');
    }

    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_case') || !$db->schema()->tableExists('bc_support_mail_message')) {
      throw new \RuntimeException('Support case or mail table missing.');
    }

    $mailbox = '{' . $host . ':' . $port . '/imap/ssl/readonly}' . $folder;
    $stream = @imap_open($mailbox, $username, $password, OP_READONLY, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if ($stream === FALSE) {
      // Avoid logging or displaying connection library errors containing secrets.
      imap_errors();
      throw new \RuntimeException('Could not connect to IMAP. Check host, credentials and certificate.');
    }

    $stats = ['new' => 0, 'replies' => 0, 'skipped' => 0, 'ignored' => 0, 'invited' => 0, 'invite_failed' => 0];
    try {
      $status = imap_status($stream, $mailbox, SA_UIDVALIDITY);
      if (!$status || !isset($status->uidvalidity)) {
        throw new \RuntimeException('IMAP UIDVALIDITY unavailable.');
      }
      $validity = (string) $status->uidvalidity;
      // Process the oldest outstanding messages first. Reading only the
      // newest 20 permanently loses messages during a mail backlog.
      // SE_UID gives stable identifiers even when mailbox sequence numbers shift.
      $uids = imap_search($stream, 'ALL', SE_UID);
      if ($uids === FALSE) {
        $uids = [];
      }
      sort($uids, SORT_NUMERIC);
      // UIDVALIDITY identifies the mailbox generation. Reset automatically
      // when the server assigns a new UIDVALIDITY value.
      $cursor_key = 'bc_support_mail.cursor.' . hash('sha256', $host . ':' . $port . '/' . $folder . '/' . $username . '/' . $validity);
      $state = \Drupal::state();
      $cursor = $state->get($cursor_key);
      if ($cursor === NULL) {
        // Preserve the previous first-run scope: do not unexpectedly import
        // years of historical mail or send old receipts/invitations.
        // Subsequent runs resume from this UID and never drop a new backlog.
        $cursor = count($uids) > 20 ? (int) $uids[count($uids) - 21] : 0;
        $state->set($cursor_key, $cursor);
      }
      $cursor = (int) $cursor;
      $handled = 0;
      foreach ($uids as $uid) {
        $uid = (int) $uid;
        if ($uid <= $cursor) {
          continue;
        }
        $exists = $db->select('bc_support_mail_message', 'm')
          ->condition('mailbox', $username)
          ->condition('uidvalidity', $validity)
          ->condition('imap_uid', $uid)
          ->countQuery()->execute()->fetchField();
        if ($exists) {
          $stats['skipped']++;
          $state->set($cursor_key, $uid);
          $cursor = $uid;
          continue;
        }
        if ($handled >= 20) {
          break;
        }
        $sequence = imap_msgno($stream, $uid);
        if (!$sequence) {
          // The message disappeared between search and lookup.
          // Retry this UID on the next import rather than skipping it.
          break;
        }
        $handled++;

        $header = imap_headerinfo($stream, $sequence);
        if (!$header || empty($header->from[0]->mailbox) || empty($header->from[0]->host)) {
          $stats['ignored']++;
          $state->set($cursor_key, $uid);
          $cursor = $uid;
          continue;
        }
        $sender = strtolower($header->from[0]->mailbox . '@' . $header->from[0]->host);
        $to_addresses = ReplyRecipients::fromHeader($header->to ?? []);
        $cc_addresses = ReplyRecipients::fromHeader($header->cc ?? []);
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
          $stats['ignored']++;
          $state->set($cursor_key, $uid);
          $cursor = $uid;
          continue;
        }
        // Do not import messages originating from the support mailbox
        // itself. Portal replies are already recorded before notification.
        // SMTP relays may remove custom X-headers, so comparing only a
        // proprietary header is not a reliable duplicate safeguard.
        $own_from = strtolower((string) MailSettings::get('outbound_from_address'));
        $own_mailbox = strtolower((string) MailSettings::get('username'));
        if ($sender !== '' && ($sender === $own_from || $sender === $own_mailbox)) {
          $stats['ignored']++;
          $state->set($cursor_key, $uid);
          $cursor = $uid;
          continue;
        }
        $subject = trim(self::decodeHeader((string) ($header->subject ?? '')));
        $subject = mb_substr($subject ?: '(Uden emne)', 0, 255);
        $body = self::readText($stream, $sequence);
        $html_body = self::readHtml($stream, $sequence);
        $received = isset($header->udate) ? max(0, (int) $header->udate) : \Drupal::time()->getRequestTime();
        $message_id = mb_substr(trim((string) ($header->message_id ?? '')), 0, 255);

        // The sender must match a previous sender of the same case.
        $case_id = 0;
        $candidate = \Drupal\bc_support_case\CaseReference::caseIdFromSubject($subject);
        if (!$candidate) {
          $candidate = ReplyRecipients::caseFromReferences(
            (string) ($header->in_reply_to ?? '') . ' ' . (string) ($header->references ?? ''), $sender
          );
        }
        if ($candidate > 0) {
          $known_sender = ReplyRecipients::participantForCase($candidate, $sender);
          if ($known_sender) {
            $case_id = $candidate;
          }
          else {
            // A customer can create a case through the portal before its
            // first inbound email. Their reply to our outbound notification
            // must thread back to that case, not create a duplicate.
            // Never use this fallback if an inbound sender already owns it.
            $has_inbound = $db->select('bc_support_mail_message', 'm')
              ->condition('case_id', $candidate)
              ->countQuery()->execute()->fetchField();
            if (!$has_inbound) {
              $owner_uid = (int) $db->select('bc_support_case', 'c')
                ->fields('c', ['created_uid'])
                ->condition('id', $candidate)->execute()->fetchField();
              if ($owner_uid > 0) {
                $owner = \Drupal\user\Entity\User::load($owner_uid);
                if ($owner && $owner->isActive()
                  && strcasecmp((string) $owner->getEmail(), $sender) === 0) {
                  $case_id = $candidate;
                }
              }
            }
          }
        }

        $transaction = $db->startTransaction();
        try {
          // Mail sender addresses are unverified and must never authorize
          // access to any existing account or case.
          $new_customer_uid = self::ensurePendingCustomer($sender);
          $new_case = !$case_id;
          $auto_assignment = $new_case
            ? \Drupal\bc_support_case\CaseAutoAssignment::forSender($sender)
            : ['group' => '', 'uid' => 0];
          $reopened = 0;
          if ($case_id) {
            // Only a mail matched to an existing authorized participant may
            // reopen the case. Matching a ticket number alone is insufficient.
            $reopened = $db->update('bc_support_case')
              ->fields(['status' => 'open'])
              ->condition('id', $case_id)
              ->condition('status', CaseWorkflow::FINISHED, 'IN')
              ->execute();
            $db->update('bc_support_case')
              ->fields(['changed' => \Drupal::time()->getRequestTime()])
              ->condition('id', $case_id)->execute();
            $stats['replies']++;
          }
          else {
            $now = \Drupal::time()->getRequestTime();
            $case_id = (int) $db->insert('bc_support_case')->fields([
              'title' => $subject,
              'description' => $body,
              'status' => 'open',
              'priority' => 'normal',
              'support_group' => $auto_assignment['group'],
              'assigned_uid' => $auto_assignment['uid'],
              'created_uid' => 0,
              'created' => $received ?: $now,
              'changed' => $now,
            ])->execute();
            \Drupal\bc_support_case\CaseReference::forId($case_id);
            $stats['new']++;
          }
          $mail_id = (int) $db->insert('bc_support_mail_message')->fields([
            'case_id' => $case_id,
            'mailbox' => $username,
            'uidvalidity' => $validity,
            'imap_uid' => (int) $uid,
            'message_id' => $message_id,
            'sender' => $sender,
            'to_addresses' => $to_addresses,
            'cc_addresses' => $cc_addresses,
            'subject' => $subject,
            'body' => $body,
            'html_body' => $html_body,
            'received' => $received,
          ])->execute();
          // An invalid image must not suppress the PDF/text attachments in
          // the same email, or vice versa.
          try {
            MailImages::import($stream, $sequence, $mail_id, $case_id);
          }
          catch (\Throwable $e) {
            \Drupal::logger('bc_support_mail')->warning('Image import failed for mail ID @id (@type).', [
              '@id' => $mail_id, '@type' => get_class($e),
            ]);
          }
          try {
            MailFiles::import($stream, $sequence, $mail_id, $case_id);
          }
          catch (\Throwable $e) {
            \Drupal::logger('bc_support_mail')->warning('File import failed for mail ID @id (@type).', [
              '@id' => $mail_id, '@type' => get_class($e),
            ]);
          }
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
        unset($transaction);
        if ($reopened) {
          \Drupal\bc_support_case\CaseActivity::log($case_id, 'case_reopened', [
            'reason' => 'customer_email',
            'status' => 'open',
          ], 'imap');
        }
        \Drupal\bc_support_case\CaseActivity::log($case_id, 'mail_received', ['message_id' => $message_id], 'imap');
        // One assignment notification per new case; never on later replies.
        // The existing staff-mail service catches and logs transport failures.
        if ($new_case && $auto_assignment['uid'] > 0) {
          \Drupal\bc_support_case\CaseActivity::log($case_id, 'auto_assigned', [
            'group' => $auto_assignment['group'],
            'uid' => $auto_assignment['uid'],
          ], 'imap');
          \Drupal\bc_support_case\StaffNotifications::assigned($case_id, $auto_assignment['uid']);
        }
        \Drupal\bc_support_case\CaseFollowers::notify($case_id, 'mail_received', [$sender, (string) MailSettings::get('username')]);
        \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case_list', 'bc_support_case:' . $case_id]);

        // Never send inside the database transaction. Only newly created
        // identities are invited; existing accounts are never modified.
        // Never auto-reply to other automatic responses, lists or ourselves.
        $automated = strtolower(trim((string) ($header->auto_submitted ?? '')));
        $precedence = strtolower(trim((string) ($header->precedence ?? '')));
        $own = strtolower((string) MailSettings::get('username'));
        $valid_sender = filter_var((string) MailSettings::get('outbound_from_address'), FILTER_VALIDATE_EMAIL)
          && $sender !== $own
          && $sender !== strtolower((string) MailSettings::get('outbound_from_address'))
          && ($automated === '' || $automated === 'no')
          && !in_array($precedence, ['bulk', 'junk', 'list'], TRUE);
        $after_hours = NULL;
        if ($valid_sender && MailSettings::get('after_hours_auto_reply_enabled') === TRUE) {
          try {
            // Evaluate when the message was received, not when cron runs.
            $after_hours = SupportHours::status($received,
              (string) MailSettings::get('staffing_schedule'));
          }
          catch (\InvalidArgumentException | \LogicException $e) {
            \Drupal::logger('bc_support_mail')->error(
              'After-hours autoresponse disabled by invalid staffing schedule (@type).',
              ['@type' => get_class($e)]);
          }
        }
        // Do not send a second standard receipt alongside the after-hours
        // reply. Staffed-hours receipts still apply to newly created cases.
        if ($new_case && MailSettings::get('receipt_enabled') === TRUE
          && $valid_sender && ($after_hours === NULL || $after_hours['staffed'])) {
          try {
            $result = \Drupal::service('plugin.manager.mail')->mail(
              'bc_support_mail', 'case_received', $sender,
              \Drupal::languageManager()->getDefaultLanguage()->getId(),
              [
                'case_id' => $case_id,
                'subject' => $subject,
                'from_address' => (string) MailSettings::get('outbound_from_address'),
                'opening_hours' => (string) (MailSettings::get('receipt_opening_hours') ?? ''),
                'after_hours_notice' => '',
              ], NULL, TRUE
            );
            if (empty($result['result'])) {
              throw new \RuntimeException('Receipt transport rejected message.');
            }
            \Drupal\bc_support_case\CaseActivity::log($case_id, 'receipt_sent', [], 'system');
          }
          catch (\Throwable $e) {
            \Drupal::logger('bc_support_mail')->error(
              'Receipt failed for case @id (@type).',
              ['@id' => $case_id, '@type' => get_class($e)]
            );
            \Drupal\bc_support_case\CaseActivity::log($case_id, 'receipt_failed', [], 'system');
          }
        }
        // One out-of-hours acknowledgement per case, sender and next
        // staffed period. Prevent repeated notices when the customer sends
        // additional messages during the same evening/weekend.
        if ($valid_sender && is_array($after_hours) && !$after_hours['staffed']) {
          $next = (string) $after_hours['next'];
          $dedupe_key = 'bc_support_mail.after_hours.' . hash('sha256',
            $case_id . '|' . strtolower($sender) . '|' . $next);
          if (!\Drupal::state()->get($dedupe_key, FALSE)) {
            // Claim before dispatch to avoid duplicate replies if a transport
            // sends successfully but returns an error. On transport failure,
            // retain the claim; a staff member can inspect the log.
            \Drupal::state()->set($dedupe_key, TRUE);
            try {
              $result = \Drupal::service('plugin.manager.mail')->mail(
                'bc_support_mail', 'case_after_hours', $sender,
                \Drupal::languageManager()->getDefaultLanguage()->getId(),
                [
                  'case_id' => $case_id,
                  'from_address' => (string) MailSettings::get('outbound_from_address'),
                  'next_staffed' => $next,
                  'after_hours_notice' => (string) (MailSettings::get('receipt_after_hours_notice') ?? ''),
                ], NULL, TRUE
              );
              if (empty($result['result'])) {
                throw new \RuntimeException('After-hours mail transport returned failure.');
              }
              \Drupal\bc_support_case\CaseActivity::log($case_id, 'after_hours_reply_sent', [], 'system');
            }
            catch (\Throwable $e) {
              \Drupal::logger('bc_support_mail')->error(
                'After-hours reply for case @id failed (@type); retry suppressed to avoid duplicates.',
                ['@id' => $case_id, '@type' => get_class($e)]
              );
              \Drupal\bc_support_case\CaseActivity::log($case_id, 'after_hours_reply_failed', [], 'system');
            }
          }
        }
        if ($new_customer_uid && MailSettings::get('customer_invites_enabled') === TRUE) {
          try {
            $customer = \Drupal\user\Entity\User::load($new_customer_uid);
            if ($customer && CustomerIdentity::invite($customer)) {
              $stats['invited']++;
            }
            else {
              $stats['invite_failed']++;
              \Drupal::logger('bc_support_mail')->error('Activation email was not accepted for new support customer UID @uid.', ['@uid' => $new_customer_uid]);
            }
          }
          catch (\Throwable $e) {
            $stats['invite_failed']++;
            \Drupal::logger('bc_support_mail')->error('Activation email failed for customer UID @uid: @type', [
              '@uid' => $new_customer_uid,
              '@type' => get_class($e),
            ]);
          }
        }
        // Advance only after the message is persisted. An exception above
        // leaves this UID available for retry on the next cron run.
        $state->set($cursor_key, $uid);
        $cursor = $uid;
      }
    }
    finally {
      imap_close($stream);
    }
    return $stats;
  }

  /**
   * Backfill original To/CC for a previously imported case.
   *
   * Read-only IMAP lookup; does not re-import, modify the ticket or send mail.
   *
   * @return array{to: string, cc: string}
   */
  public static function repairRecipientHeaders(int $case_id): array {
    $db = \Drupal::database();
    foreach (['to_addresses', 'cc_addresses'] as $field) {
      if (!$db->schema()->fieldExists('bc_support_mail_message', $field)) {
        throw new \RuntimeException('Run database updates before repairing recipients.');
      }
    }
    $record = $db->select('bc_support_mail_message', 'm')
      ->fields('m', ['id', 'mailbox', 'uidvalidity', 'imap_uid'])
      ->condition('case_id', $case_id)
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()->fetchObject();
    if (!$record) {
      throw new \RuntimeException('No imported original email exists for this case.');
    }
    $host = (string) MailSettings::get('host');
    $port = (int) MailSettings::get('port');
    $folder = (string) MailSettings::get('folder');
    $username = (string) MailSettings::get('username');
    $password = (string) MailSettings::get('password');
    if (!preg_match('/^[a-z0-9.-]+$/iD', $host)
      || !preg_match('/^[A-Za-z0-9_\/-]+$/D', $folder)
      || $port < 1 || $port > 65535
      || !$username || !$password || $username !== (string) $record->mailbox) {
      throw new \RuntimeException('IMAP configuration is missing or mailbox changed.');
    }
    $mailbox = '{' . $host . ':' . $port . '/imap/ssl/readonly}' . $folder;
    $stream = @imap_open($mailbox, $username, $password, OP_READONLY, 1, [
      'DISABLE_AUTHENTICATOR' => 'GSSAPI',
    ]);
    if (!$stream) {
      imap_errors();
      throw new \RuntimeException('Could not open IMAP mailbox for header repair.');
    }
    try {
      $status = imap_status($stream, $mailbox, SA_UIDVALIDITY);
      if (!$status || (string) ($status->uidvalidity ?? '') !== (string) $record->uidvalidity) {
        throw new \RuntimeException('IMAP UIDVALIDITY differs; refusing header repair.');
      }
      $sequence = imap_msgno($stream, (int) $record->imap_uid);
      if (!$sequence) {
        throw new \RuntimeException('Original email no longer exists in IMAP.');
      }
      $header = imap_headerinfo($stream, $sequence);
      if (!$header) {
        throw new \RuntimeException('Could not read original email header.');
      }
      $addresses = [
        'to' => ReplyRecipients::fromHeader($header->to ?? []),
        'cc' => ReplyRecipients::fromHeader($header->cc ?? []),
      ];
    }
    finally {
      imap_close($stream);
    }
    $db->update('bc_support_mail_message')->fields([
      'to_addresses' => $addresses['to'],
      'cc_addresses' => $addresses['cc'],
    ])->condition('id', (int) $record->id)->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags([
      'bc_support_case:' . $case_id,
    ]);
    return $addresses;
  }

  /**
   * Provision a pending customer identity without trusting email sender headers.
   *
   * An unauthenticated incoming email never proves mailbox ownership.
   * Existing Drupal users are never modified or assigned permissions here.
   * Pending accounts cannot sign in before a separate verified activation.
   */
  public static function ensurePendingCustomer(string $email): int {
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $matches = $storage->loadByProperties(['mail' => $email]);
    if ($matches) {
      return 0;
    }
    $matches = $storage->loadByProperties(['name' => $email]);
    if ($matches) {
      return 0;
    }

    $role = \Drupal\user\Entity\Role::load('bc_support_customer');
    if (!$role) {
      $role = \Drupal\user\Entity\Role::create([
        'id' => 'bc_support_customer',
        'label' => 'BC Support – Kunde',
      ]);
      $role->grantPermission('create bc support cases');
      $role->grantPermission('access bc support own cases');
      $role->save();
    }

    $user = \Drupal\user\Entity\User::create([
      'name' => $email,
      'mail' => $email,
      'status' => 0,
    ]);
    $user->setPassword(bin2hex(random_bytes(32)));
    $user->addRole('bc_support_customer');
    $user->save();
    return (int) $user->id();
  }

  /**
   * Decode RFC 2047 header values.
   */
  private static function decodeHeader(string $value): string {
    $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    return is_string($decoded) ? $decoded : $value;
  }

  /**
   * Extract plain text from nested MIME bodies, falling back to HTML.
   *
   * Never fetch attachments or remote content. Text output is always escaped
   * by Drupal when displayed, even when sourced from HTML messages.
   */
  private static function readText($stream, int $sequence): string {
    $structure = imap_fetchstructure($stream, $sequence);
    if (!$structure) {
      return '(Mailens indhold kunne ikke læses.)';
    }
    $candidates = ['plain' => [], 'html' => []];
    $visited = 0;
    self::collectTextParts($stream, $sequence, $structure, '', $candidates, $visited, 0);

    foreach (['plain', 'html'] as $kind) {
      foreach ($candidates[$kind] as $candidate) {
        $text = trim($candidate);
        if ($text !== '') {
          return mb_substr($text, 0, 30000);
        }
      }
    }
    return '(Beskeden har ingen understøttet tekst/plain-del.)';
  }

  /**
   * Preserve MIME HTML from new messages; it remains untrusted until rendered.
   */
  private static function readHtml($stream, int $sequence): string {
    $structure = @imap_fetchstructure($stream, $sequence);
    if (!$structure) {
      return '';
    }
    $parts = ['plain' => [], 'html' => []];
    $visited = 0;
    self::collectTextParts($stream, $sequence, $structure, '', $parts, $visited, 0, TRUE);
    foreach ($parts['html'] as $html) {
      if (trim($html) !== '') {
        return mb_substr($html, 0, 100000);
      }
    }
    return '';
  }

  /**
   * Walk MIME parts including multipart/alternative and multipart/mixed.
   */
  private static function collectTextParts($stream, int $sequence, object $part, string $section, array &$candidates, int &$visited, int $depth, bool $preserve_html = FALSE): void {
    if ($depth > 8 || ++$visited > 80) {
      return;
    }

    // Even a text part is an attachment if it has a filename or attachment
    // disposition. Do not accidentally show attachment content as the email.
    $disposition = strtoupper((string) ($part->disposition ?? ''));
    if ($disposition === 'ATTACHMENT' || self::hasFilename($part)) {
      return;
    }

    if ((int) ($part->type ?? -1) === 1 && !empty($part->parts)) {
      foreach ($part->parts as $index => $child) {
        $child_section = $section === '' ? (string) ($index + 1) : $section . '.' . ($index + 1);
        self::collectTextParts($stream, $sequence, $child, $child_section, $candidates, $visited, $depth + 1, $preserve_html);
      }
      return;
    }

    if ((int) ($part->type ?? -1) !== 0) {
      return;
    }
    $subtype = strtoupper((string) ($part->subtype ?? ''));
    if (!in_array($subtype, ['PLAIN', 'HTML'], TRUE)) {
      return;
    }
    $data = $section === ''
      ? @imap_body($stream, $sequence, FT_PEEK)
      : @imap_fetchbody($stream, $sequence, $section, FT_PEEK);
    if (!is_string($data)) {
      return;
    }

    $encoding = (int) ($part->encoding ?? 0);
    if ($encoding === 3) {
      $decoded = base64_decode($data, TRUE);
      if ($decoded === FALSE) {
        return;
      }
      $data = $decoded;
    }
    elseif ($encoding === 4) {
      $data = quoted_printable_decode($data);
    }
    $charset = self::partCharset($part);
    if (strcasecmp($charset, 'UTF-8') !== 0 && !mb_check_encoding($data, 'UTF-8')) {
      // Keep genuine UTF-8 bytes even when a sender incorrectly labels
      // them ISO-8859-1, and never silently discard Nordic characters.
      $converted = @iconv($charset, 'UTF-8', $data);
      if (is_string($converted)) {
        $data = $converted;
      }
    }
    if (!mb_check_encoding($data, 'UTF-8')) {
      // Some legacy mail clients send Windows-1252 without declaring it.
      $converted = @iconv('Windows-1252', 'UTF-8', $data);
      if (is_string($converted)) {
        $data = $converted;
      }
    }

    if ($subtype === 'HTML') {
      $candidates['html'][] = $preserve_html ? $data : self::htmlToPlainText($data);
    }
    else {
      $candidates['plain'][] = $data;
    }
  }

  private static function hasFilename(object $part): bool {
    foreach (['parameters', 'dparameters'] as $property) {
      foreach (($part->$property ?? []) as $parameter) {
        if (in_array(strtolower((string) ($parameter->attribute ?? '')), ['filename', 'name'], TRUE)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Render HTML mail as inert plain text; no markup or scripts are retained.
   */
  private static function htmlToPlainText(string $html): string {
    $html = preg_replace('~<(script|style|head|svg|iframe|object)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? $html;
    $html = preg_replace('~<(br|/p|/div|/li|/tr|/h[1-6])\b[^>]*>~i', "\n", $html) ?? $html;
    $html = strip_tags($html);
    $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $html = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", " "], $html);
    $html = preg_replace('/[ \t]+/', ' ', $html) ?? $html;
    $html = preg_replace('/\n{3,}/', "\n\n", $html) ?? $html;
    return trim($html);
  }

  /**
   * Repair a specific previously imported case, only if its body is a
   * known import placeholder. Does not re-import or send invitations.
   */
  public static function repairMissingText(int $case_id): string {
    $db = \Drupal::database();
    $placeholder = '(Beskeden har ingen understøttet tekst/plain-del.)';
    $record = $db->select('bc_support_mail_message', 'm')
      ->fields('m', ['id', 'mailbox', 'uidvalidity', 'imap_uid', 'body'])
      ->condition('case_id', $case_id)
      ->condition('body', $placeholder)
      ->orderBy('id', 'ASC')
      ->range(0, 1)->execute()->fetchObject();
    if (!$record) {
      return 'Ingen mail med den gamle fejltekst på sag ' . $case_id;
    }

    $host = (string) MailSettings::get('host');
    $username = (string) MailSettings::get('username');
    $password = (string) MailSettings::get('password');
    $folder = (string) (MailSettings::get('folder') ?? 'INBOX');
    $port = (int) (MailSettings::get('port') ?? 993);
    if ($username !== $record->mailbox || !$host || !$password
      || !preg_match('/^[a-z0-9.-]+$/iD', $host)
      || !preg_match('/^[A-Za-z0-9_\/-]+$/D', $folder)
      || $port < 1 || $port > 65535) {
      throw new \RuntimeException('IMAP settings are incomplete or mailbox differs.');
    }
    $mailbox = '{' . $host . ':' . $port . '/imap/ssl/readonly}' . $folder;
    $stream = @imap_open($mailbox, $username, $password, OP_READONLY, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if ($stream === FALSE) {
      imap_errors();
      throw new \RuntimeException('Could not open IMAP mailbox.');
    }
    try {
      $status = imap_status($stream, $mailbox, SA_UIDVALIDITY);
      if (!$status || (string) ($status->uidvalidity ?? '') !== (string) $record->uidvalidity) {
        throw new \RuntimeException('IMAP UIDVALIDITY changed: repair aborted.');
      }
      $sequence = imap_msgno($stream, (int) $record->imap_uid);
      if (!$sequence) {
        throw new \RuntimeException('Original IMAP message is no longer available.');
      }
      $body = self::readText($stream, $sequence);
    }
    finally {
      imap_close($stream);
    }
    if ($body === '' || $body === $placeholder || str_starts_with($body, '(Mailens indhold')) {
      throw new \RuntimeException('Could not extract message text; database unchanged.');
    }

    $db->update('bc_support_mail_message')->fields(['body' => $body])
      ->condition('id', (int) $record->id)
      ->condition('body', $placeholder)->execute();
    $db->update('bc_support_case')->fields(['description' => $body])
      ->condition('id', $case_id)
      ->condition('description', $placeholder)->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['bc_support_case_list', 'bc_support_case:' . $case_id]);
    return 'Rettet mailtekst for sag ' . $case_id . ' (' . mb_strlen($body) . ' tegn).';
  }


  /**
   * Repair images for an already imported case without reimporting the mail.
   * Does not resend customer activation links or modify message text.
   */
  public static function repairImages(int $case_id): int {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_image')) {
      throw new \RuntimeException('Image table missing; run Drupal database updates.');
    }
    $mailbox_user = (string) MailSettings::get('username');
    $host = (string) MailSettings::get('host');
    $folder = (string) MailSettings::get('folder');
    $port = (int) MailSettings::get('port');
    $password = (string) MailSettings::get('password');
    if (!preg_match('/^[a-z0-9.-]+$/iD', $host)
      || !preg_match('/^[A-Za-z0-9_\/-]+$/D', $folder)
      || !$mailbox_user || !$password || $port < 1 || $port > 65535) {
      throw new \RuntimeException('Incomplete IMAP configuration.');
    }
    $mailbox = '{' . $host . ':' . $port . '/imap/ssl/readonly}' . $folder;
    $stream = @imap_open($mailbox, $mailbox_user, $password, OP_READONLY, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if (!$stream) {
      imap_errors();
      throw new \RuntimeException('IMAP connection failed.');
    }
    $added = 0;
    try {
      $status = imap_status($stream, $mailbox, SA_UIDVALIDITY);
      $validity = (string) ($status->uidvalidity ?? '');
      $messages = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['id', 'mailbox', 'uidvalidity', 'imap_uid'])
        ->condition('case_id', $case_id)->execute()->fetchAll();
      foreach ($messages as $message) {
        if ($message->mailbox !== $mailbox_user || $message->uidvalidity !== $validity) {
          continue;
        }
        $sequence = imap_msgno($stream, (int) $message->imap_uid);
        if ($sequence) {
          $added += MailImages::import($stream, $sequence, (int) $message->id, $case_id);
        }
      }
    }
    finally {
      imap_close($stream);
    }
    return $added;
  }

  /**
   * Import supported attachments for an already imported case by IMAP UID.
   *
   * Never re-imports cases or sends customer invitations.
   */
  public static function repairFiles(int $case_id): array {
    $db = \Drupal::database();
    if (!$db->schema()->tableExists('bc_support_mail_file')) {
      throw new \RuntimeException('Run database updates first.');
    }
    $host = (string) MailSettings::get('host');
    $port = (int) MailSettings::get('port');
    $folder = (string) MailSettings::get('folder');
    $username = (string) MailSettings::get('username');
    $password = (string) MailSettings::get('password');
    if (!preg_match('/^[a-z0-9.-]+$/iD', $host)
      || !preg_match('/^[A-Za-z0-9_\/-]+$/D', $folder)
      || !$username || !$password || $port < 1 || $port > 65535) {
      throw new \RuntimeException('Invalid IMAP settings.');
    }
    $mailbox = '{' . $host . ':' . $port . '/imap/ssl/readonly}' . $folder;
    $stream = @imap_open($mailbox, $username, $password, OP_READONLY, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if (!$stream) {
      imap_errors();
      throw new \RuntimeException('IMAP connection failed.');
    }
    $count = ['files' => 0, 'images' => 0, 'messages' => 0];
    try {
      $status = imap_status($stream, $mailbox, SA_UIDVALIDITY);
      $validity = (string) ($status->uidvalidity ?? '');
      $messages = $db->select('bc_support_mail_message', 'm')
        ->fields('m', ['id', 'mailbox', 'uidvalidity', 'imap_uid'])
        ->condition('case_id', $case_id)->execute()->fetchAll();
      foreach ($messages as $message) {
        if ($message->mailbox !== $username || (string) $message->uidvalidity !== $validity) {
          continue;
        }
        $sequence = imap_msgno($stream, (int) $message->imap_uid);
        if (!$sequence) {
          continue;
        }
        $count['messages']++;
        $count['files'] += MailFiles::import($stream, $sequence, (int) $message->id, $case_id);
        $count['images'] += MailImages::import($stream, $sequence, (int) $message->id, $case_id);
      }
    }
    finally {
      imap_close($stream);
    }
    return $count;
  }

  private static function partCharset(object $part): string {
    foreach (($part->parameters ?? []) as $parameter) {
      if (strcasecmp($parameter->attribute ?? '', 'charset') === 0) {
        return (string) $parameter->value;
      }
    }
    return 'UTF-8';
  }

}
