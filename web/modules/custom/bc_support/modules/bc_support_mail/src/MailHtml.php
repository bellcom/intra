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
      self::removeQuotedReplyBlocks($body);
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

  /**
   * Remove mail-client quoted history while retaining formatting in the new
   * reply. Work on the DOM only; the original MIME HTML remains in storage.
   */
  private static function removeQuotedReplyBlocks(\DOMNode $body): void {
    $xpath = new \DOMXPath($body->ownerDocument);
    // Common reply wrappers in Gmail, Thunderbird, Yahoo and Outlook.
    $quoted = $xpath->query(
      '//*[contains(concat(" ", normalize-space(@class), " "), " gmail_quote ")
        or contains(concat(" ", normalize-space(@class), " "), " yahoo_quoted ")
        or contains(concat(" ", normalize-space(@class), " "), " moz-cite-prefix ")
        or @id="divRplyFwdMsg"
        or @type="cite" and self::blockquote]'
    );
    if ($quoted) {
      // Snapshot first: live DOMNodeLists change as nodes are removed.
      $nodes = iterator_to_array($quoted);
      foreach ($nodes as $node) {
        if ($node->parentNode) {
          $node->parentNode->removeChild($node);
        }
      }
    }
    // Other clients emit a separate "On ... wrote:" paragraph immediately
    // ahead of a blockquote; remove only that quoted tail, never prior text.
    $paragraphs = $xpath->query('//p|//div');
    if ($paragraphs) {
      foreach (iterator_to_array($paragraphs) as $node) {
        if (!$node->parentNode) {
          continue;
        }
        $text = trim((string) $node->textContent);
        if (mb_strlen($text) > 250
          || !preg_match('/^On .{8,210} wrote:$/ui', $text)) {
          continue;
        }
        $parent = $node->parentNode;
        while ($node->nextSibling) {
          $parent->removeChild($node->nextSibling);
        }
        $parent->removeChild($node);
      }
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
      // Preserve a small, validated subset of email formatting. Arbitrary
      // style declarations, CSS functions, URLs and event handlers are never
      // emitted from imported HTML.
      if (in_array($tag, ['span', 'p', 'div', 'td', 'strong', 'b', 'em', 'i'], TRUE)) {
        $styles = [];
        $raw_style = (string) $child->getAttribute('style');
        if (preg_match('/(?:^|;)\\s*color\\s*:\\s*(#[0-9a-f]{3}(?:[0-9a-f]{3})?|rgb\\(\\s*[0-9]{1,3}\\s*,\\s*[0-9]{1,3}\\s*,\\s*[0-9]{1,3}\\s*\\)|(?:red|blue|green|black|white|gray|grey|orange|purple|navy|maroon|teal))\\s*(?:;|$)/i', $raw_style, $match)) {
          $styles[] = 'color:' . strtolower($match[1]);
        }
        if (preg_match('/(?:^|;)\\s*font-weight\\s*:\\s*(bold|[6-9]00)\\s*(?:;|$)/i', $raw_style)) {
          $styles[] = 'font-weight:bold';
        }
        if (preg_match('/(?:^|;)\\s*font-style\\s*:\\s*italic\\s*(?:;|$)/i', $raw_style)) {
          $styles[] = 'font-style:italic';
        }
        if ($styles) {
          $attr .= ' style="' . Html::escape(implode(';', $styles)) . '"';
        }
      }
      $output .= '<' . $tag . $attr . '>' . $children . '</' . $tag . '>';
    }
    return $output;
  }

}
