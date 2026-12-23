<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail;

use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;

/**
 * Render untrusted MIME HTML with a strict allowlist and private CID images.
 */
final class MailHtml {

  public static function render(string $html, array $cid_images): array {
    if (!class_exists(\DOMDocument::class)) {
      return ['#plain_text' => strip_tags($html)];
    }
    $dom = new \DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(TRUE);
    try {
      $loaded = $dom->loadHTML('<?xml encoding="UTF-8"?>' . $html,
        LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    }
    finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }
    if (!$loaded) {
      return ['#plain_text' => strip_tags($html)];
    }
    $body = $dom->getElementsByTagName('body')->item(0);
    if ($body) {
      // Generated support history can return inside a customer's reply.
      // Show only the fresh message; older entries are rendered separately
      // by CaseCorrespondence::build().
      self::removeQuotedSupportHistory($body);
    }
    $output = $body ? self::children($body, $cid_images, 0) : '';
    return ['#markup' => Markup::create($output)];
  }

  /**
   * Remove the known generated history block from a returned support email.
   * Keep the original stored HTML unchanged for audit and retrieval.
   */
  private static function removeQuotedSupportHistory(\DOMNode $body): void {
    $xpath = new \DOMXPath($body->ownerDocument);
    // Only the explicit heading produced by our own mail template qualifies.
    foreach ($xpath->query('//p[normalize-space(.)="Tidligere korrespondance"]') ?: [] as $heading) {
      $parent = $heading->parentNode;
      if (!$parent || $parent === $body->ownerDocument) {
        continue;
      }
      while ($heading->nextSibling) {
        $parent->removeChild($heading->nextSibling);
      }
      if ($heading->previousSibling instanceof \DOMElement
        && strtolower($heading->previousSibling->tagName) === 'hr') {
        $parent->removeChild($heading->previousSibling);
      }
      $parent->removeChild($heading);
    }
  }

  private static function children(\DOMNode $parent, array $images, int $depth): string {
    if ($depth > 40) {
      return '';
    }
    $output = '';
    foreach ($parent->childNodes as $child) {
      if ($child instanceof \DOMText) {
        $output .= Html::escape($child->nodeValue ?? '');
        continue;
      }
      if (!($child instanceof \DOMElement)) {
        continue;
      }
      $tag = strtolower($child->tagName);
      if (in_array($tag, ['script', 'style', 'head', 'iframe', 'svg', 'object',
        'embed', 'form', 'input', 'textarea', 'button', 'video', 'audio'], TRUE)) {
        continue;
      }
      if ($tag === 'img') {
        $src = trim($child->getAttribute('src'));
        if (strncasecmp($src, 'cid:', 4) === 0) {
          $cid = mb_strtolower(trim(rawurldecode(substr($src, 4)), " \t\r\n<>"));
          if (isset($images[$cid])) {
            $alt = Html::escape(mb_substr($child->getAttribute('alt'), 0, 160));
            $src = Html::escape($images[$cid]['src']);
            $href = Html::escape($images[$cid]['href']);
            $output .= '<a class="bc-support-image-link" href="' . $href . '">'
              . '<img class="bc-support-scaled-image" src="' . $src . '" alt="' . $alt . '" loading="lazy" />'
              . '</a>';
          }
        }
        continue;
      }
      $children = self::children($child, $images, $depth + 1);
      if (!in_array($tag, ['p', 'div', 'span', 'strong', 'b', 'em', 'i',
        'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3', 'table', 'thead',
        'tbody', 'tr', 'td', 'th', 'br', 'hr', 'a'], TRUE)) {
        $output .= $children;
        continue;
      }
      if ($tag === 'br' || $tag === 'hr') {
        $output .= '<' . $tag . ' />';
        continue;
      }
      $attr = '';
      if ($tag === 'a') {
        $href = trim($child->getAttribute('href'));
        if (preg_match('~^(https?://|mailto:)~i', $href)) {
          $attr = ' href="' . Html::escape($href) . '" rel="noopener noreferrer"';
        }
      }
      $output .= '<' . $tag . $attr . '>' . $children . '</' . $tag . '>';
    }
    return $output;
  }

}
