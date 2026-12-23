<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allow-list HTML sanitiser for rich text written in the app (meeting
 * agendas). Only simple formatting survives:
 *
 *   p br h1 h2 h3 h4 strong b em i u s strike ul ol li blockquote a div span
 *
 * Attributes: `dir` (rtl/ltr/auto) on block tags, and `href` on links
 * (http, https, mailto, tel only). Everything else — scripts, styles,
 * event handlers, iframes, images, classes — is removed. Unknown tags are
 * unwrapped (their text is kept); dangerous ones are dropped with content.
 */
final class RichText
{
    private const ALLOWED = ['p', 'br', 'h1', 'h2', 'h3', 'h4', 'strong', 'b', 'em', 'i', 'u', 's', 'strike',
        'ul', 'ol', 'li', 'blockquote', 'a', 'div', 'span'];

    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea',
        'select', 'img', 'svg', 'math', 'video', 'audio', 'link', 'meta', 'base', 'head', 'title', 'template', 'noscript'];

    private const BLOCK = ['p', 'h1', 'h2', 'h3', 'h4', 'li', 'blockquote', 'div', 'ul', 'ol'];

    public const MAX_LENGTH = 100_000;

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        $html = mb_substr($html, 0, self::MAX_LENGTH);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        // The XML prolog makes libxml treat the input as UTF-8 (Urdu stays intact).
        $doc->loadHTML('<?xml encoding="UTF-8"?><div id="__rt">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__rt');
        if (! $root) {
            return '';
        }

        self::walk($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    /** Plain text, for previews and search. */
    public static function text(?string $html, int $limit = 160): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/h\d)>/i', ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)).'…' : $text;
    }

    private static function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $node->removeChild($child);
                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);
                continue;
            }

            self::walk($child);

            if (! in_array($tag, self::ALLOWED, true)) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            self::scrubAttributes($child, $tag);
        }
    }

    private static function scrubAttributes(DOMElement $el, string $tag): void
    {
        $keep = [];

        if ($tag === 'a') {
            $href = trim((string) $el->getAttribute('href'));
            if (preg_match('#^(https?://|mailto:|tel:)#i', $href)) {
                $keep['href'] = $href;
                $keep['rel'] = 'noopener noreferrer nofollow';
            }
        }

        if (in_array($tag, self::BLOCK, true)) {
            $dir = strtolower(trim((string) $el->getAttribute('dir')));
            if (in_array($dir, ['rtl', 'ltr', 'auto'], true)) {
                $keep['dir'] = $dir;
            }
        }

        foreach (iterator_to_array($el->attributes) as $attr) {
            $el->removeAttribute($attr->nodeName);
        }

        foreach ($keep as $name => $value) {
            $el->setAttribute($name, $value);
        }
    }
}
