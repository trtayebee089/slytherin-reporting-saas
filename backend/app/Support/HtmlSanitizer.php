<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allow-list sanitizer for review narratives, the server-side twin of
 * frontend/app/utils/sanitize.ts: same tags, same renames, links limited to http(s)/mailto.
 * Never trust the client to have sanitized; this runs on every write.
 */
final class HtmlSanitizer
{
    private const ALLOWED = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a', 'h3', 'blockquote'];

    private const RENAME = ['b' => 'strong', 'i' => 'em', 'div' => 'p'];

    /** Elements whose content is dropped entirely, not unwrapped */
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'svg', 'math'];

    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $out = new DOMDocument('1.0', 'UTF-8');
        $wrapper = $out->createElement('div');
        $out->appendChild($wrapper);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body) {
            self::copy($body, $wrapper, $out);
        }

        $html = '';
        foreach ($wrapper->childNodes as $child) {
            $html .= $out->saveHTML($child);
        }

        return $html;
    }

    private static function copy(DOMNode $from, DOMNode $into, DOMDocument $out): void
    {
        foreach (iterator_to_array($from->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $into->appendChild($out->createTextNode($child->textContent));

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) {
                continue;
            }
            if (! in_array($tag, self::ALLOWED, true) && ! isset(self::RENAME[$tag])) {
                // Unknown element: keep its text, drop the wrapper
                self::copy($child, $into, $out);

                continue;
            }
            $el = $out->createElement(self::RENAME[$tag] ?? $tag);
            if ($tag === 'a') {
                $href = trim($child->getAttribute('href'));
                if (preg_match('/^(https?:|mailto:)/i', $href)) {
                    $el->setAttribute('href', $href);
                    $el->setAttribute('target', '_blank');
                    $el->setAttribute('rel', 'noopener noreferrer');
                }
            }
            self::copy($child, $el, $out);
            $into->appendChild($el);
        }
    }
}
