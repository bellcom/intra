<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\Component\Utility\Html;
use Drupal\filter\Entity\FilterFormat;

/**
 * Permission-checked text formats for support descriptions and notes.
 */
final class SupportText {

  public static function preferredFormat(): string {
    $format = FilterFormat::load('bc_support_simple');
    if ($format && $format->status() && $format->access('use', \Drupal::currentUser())) {
      return 'bc_support_simple';
    }
    $format = FilterFormat::load('basic_html');
    if ($format && $format->status() && $format->access('use', \Drupal::currentUser())) {
      return 'basic_html';
    }
    return 'plain_text';
  }

  public static function editor(string $title, string $text = '', string $format = 'plain_text', int $rows = 8): array {
    // Existing records used plain_text and did not store HTML. When a
    // support editor is available, escape their content before presenting
    // it in CKEditor so old literal angle brackets stay literal.
    $preferred = self::preferredFormat();
    if ($format === 'plain_text' && $preferred === 'bc_support_simple') {
      $text = nl2br(Html::escape($text), FALSE);
      $format = $preferred;
    }
    elseif (!self::canUse($format)) {
      $format = $preferred;
    }
    return [
      '#type' => 'text_format',
      '#title' => $title,
      '#default_value' => $text,
      '#format' => $format,
      '#allowed_formats' => ['bc_support_simple', 'basic_html', 'plain_text'],
      '#attached' => ['library' => ['bc_support/simple_editor']],
      '#required' => TRUE,
      '#rows' => $rows,
    ];
  }

  public static function canUse(string $format): bool {
    if (!in_array($format, ['plain_text', 'basic_html', 'bc_support_simple'], TRUE)) {
      return FALSE;
    }
    $entity = FilterFormat::load($format);
    return $entity !== NULL && $entity->status()
      && $entity->access('use', \Drupal::currentUser());
  }

  public static function submitted(mixed $input): array {
    if (!is_array($input)) {
      throw new \InvalidArgumentException('Tekstfeltet er ugyldigt.');
    }
    $value = trim((string) ($input['value'] ?? ''));
    $format = (string) ($input['format'] ?? '');
    if ($value === '' || mb_strlen($value) > 30000) {
      throw new \InvalidArgumentException('Teksten er tom eller længere end 30.000 tegn.');
    }
    if (!self::canUse($format)) {
      throw new \InvalidArgumentException('Tekstformatet er ikke tilladt.');
    }
    return ['value' => $value, 'format' => $format];
  }

  public static function render(string $text, string $format = 'plain_text'): array {
    if (!in_array($format, ['basic_html', 'plain_text', 'bc_support_simple'], TRUE)
      || !($entity = FilterFormat::load($format)) || !$entity->status()) {
      return ['#plain_text' => $text];
    }
    return ['#type' => 'processed_text', '#text' => $text, '#format' => $format];
  }

  /**
   * Filter editor HTML before handing it to the configured MIME transport.
   */
  public static function mailHtml(string $body, string $format): string {
    if (!in_array($format, ['basic_html', 'bc_support_simple'], TRUE)) {
      return '<p>' . nl2br(Html::escape($body)) . '</p>';
    }
    $filter = FilterFormat::load($format);
    if (!$filter || !$filter->status()) {
      throw new \RuntimeException('Tekstformatet er ikke aktivt.');
    }
    // check_markup() removes dangerous elements and attributes according
    // to the site's own approved text format (including script and style).
    return (string) check_markup($body, $format);
  }

  /**
   * Text/plain fallback for clients that cannot display formatted HTML.
   */
  public static function mailBody(string $body, string $format): string {
    if (!in_array($format, ['basic_html', 'bc_support_simple'], TRUE)) {
      return $body;
    }
    $body = preg_replace('~<\\s*br\\s*/?\\s*>~i', "\n", $body) ?? $body;
    $body = preg_replace('~</\s*(p|div|li|ul|ol|h[1-6])\s*>~i', "\n\n", $body) ?? $body;
    return trim(Html::decodeEntities(strip_tags($body)));
  }

}
