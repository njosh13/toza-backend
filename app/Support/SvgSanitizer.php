<?php

declare(strict_types=1);

namespace App\Support;

use DOMAttr;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Cleans an uploaded SVG logo before it is stored and served (api-contract
 * section 15: "SECURITY: sanitise SVG"). An allow-list, not a block-list:
 *  - no DOCTYPE or ENTITY (XXE and entity expansion), parsed with no network;
 *  - only drawing elements; scripts, foreignObject, animation and embedded
 *    documents are removed with everything inside them;
 *  - no event handlers, and no reference that leaves the document
 *    (href and url() may only point at a "#fragment").
 */
final class SvgSanitizer
{
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'text', 'tspan', 'lineargradient', 'radialgradient', 'stop', 'clippath',
        'mask', 'pattern', 'style',
    ];

    /** @throws InvalidArgumentException when the file is not a usable SVG */
    public function sanitize(string $svg): string
    {
        if (trim($svg) === '') {
            throw new InvalidArgumentException('The file is not a valid SVG image.');
        }

        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $svg) === 1) {
            throw new InvalidArgumentException('SVG files with a DOCTYPE or entities are not accepted.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument;
            $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $dom->documentElement;

        if (! $loaded || $root === null || strtolower($root->localName) !== 'svg') {
            throw new InvalidArgumentException('The file is not a valid SVG image.');
        }

        $this->clean($root);

        return (string) $dom->saveXML($root);
    }

    private function clean(DOMElement $element): void
    {
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if (! in_array(strtolower($child->localName), self::ELEMENTS, true) || ($child->localName === 'style' && ! $this->safeCss($child->textContent))) {
                    $element->removeChild($child);

                    continue;
                }

                $this->clean($child);
            } elseif ($child->nodeType !== XML_TEXT_NODE && $child->nodeType !== XML_CDATA_SECTION_NODE) {
                // Comments and processing instructions.
                $element->removeChild($child);
            }
        }

        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (! $this->safeAttribute($attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    private function safeAttribute(DOMAttr $attribute): bool
    {
        $name = strtolower($attribute->nodeName);
        $value = trim($attribute->value);

        if (str_starts_with($name, 'on')) {
            return false;
        }

        if ($name === 'href' || $name === 'xlink:href') {
            return str_starts_with($value, '#');
        }

        // Namespace declarations carry URLs by design; they are inert.
        if ($name === 'xmlns' || str_starts_with($name, 'xmlns:')) {
            return true;
        }

        return $this->safeCss($value);
    }

    /** No script, no import, and no url() that leaves the document. */
    private function safeCss(string $css): bool
    {
        if (preg_match('/javascript:|vbscript:|data:|expression\s*\(|@import|behavior\s*:|-moz-binding/i', $css) === 1) {
            return false;
        }

        return preg_match('/url\(\s*[\'"]?\s*(?!#)/i', $css) !== 1;
    }
}
