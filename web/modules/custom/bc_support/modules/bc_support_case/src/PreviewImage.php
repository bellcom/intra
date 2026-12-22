<?php

declare(strict_types=1);

namespace Drupal\bc_support_case;

use Drupal\image\Entity\ImageStyle;

/**
 * Consistent Drupal image-style previews while retaining original bytes.
 *
 * Private attachments stay in the database; derivatives are generated only
 * after the caller has checked access, and all temporary files are removed.
 */
final class PreviewImage {

  public const STYLE = 'bc_support_preview';

  public static function ensureStyle(): void {
    if (!\Drupal::moduleHandler()->moduleExists('image')) {
      throw new \RuntimeException('Drupal image module must be enabled for BC Support previews.');
    }
    if (ImageStyle::load(self::STYLE)) {
      return;
    }
    $style = ImageStyle::create([
      'name' => self::STYLE,
      'label' => 'BC Support – forhåndsvisning',
    ]);
    $style->addImageEffect([
      'id' => 'image_scale',
      'weight' => 0,
      'data' => ['width' => 720, 'height' => 480, 'upscale' => FALSE],
    ]);
    $style->save();
  }

  /**
   * Produce a scaled image derivative with Drupal's configured toolkit.
   *
   * @return string|null
   *   A scaled image with the same MIME type, or NULL if decoding fails.
   */
  public static function scale(string $bytes, string $mime): ?string {
    $extensions = [
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/webp' => 'webp',
      'image/gif' => 'gif',
    ];
    if (!isset($extensions[$mime]) || strlen($bytes) > 5 * 1024 * 1024) {
      return NULL;
    }
    $info = @getimagesizefromstring($bytes);
    if (!$info || ($info['mime'] ?? '') !== $mime
      || $info[0] > 8000 || $info[1] > 8000
      || $info[0] * $info[1] > 24000000) {
      return NULL;
    }
    $style = ImageStyle::load(self::STYLE);
    if (!$style) {
      return NULL;
    }

    $tmp = tempnam(\Drupal::service('file_system')->getTempDirectory(), 'bc-support-');
    if ($tmp === FALSE) {
      return NULL;
    }
    $extension = $extensions[$mime];
    $source = $tmp . '.' . $extension;
    $dest = $tmp . '.preview.' . $extension;
    try {
      if (!rename($tmp, $source) || file_put_contents($source, $bytes) !== strlen($bytes)) {
        return NULL;
      }
      if (!$style->createDerivative($source, $dest)) {
        return NULL;
      }
      $scaled = file_get_contents($dest);
      return is_string($scaled) && $scaled !== '' ? $scaled : NULL;
    }
    finally {
      foreach ([$tmp, $source, $dest] as $path) {
        if (is_file($path)) {
          @unlink($path);
        }
      }
    }
  }

}
