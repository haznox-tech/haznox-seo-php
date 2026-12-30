<?php

declare(strict_types=1);

namespace Haznox\Seo;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Allow-list HTML sanitizer (HAZNOX_SITE_INTEGRATION.md B4). The output is
 * rebuilt from the parsed DOM: unknown tags are unwrapped, unknown attributes
 * dropped, script-like elements removed with their content, text escaped.
 */
final class Sanitizer
{
    private const ALLOWED = [
        'p' => [], 'br' => [], 'h2' => ['id'], 'h3' => ['id'], 'h4' => ['id'], 'ul' => [], 'ol' => [], 'li' => [],
        'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'blockquote' => [], 'code' => [], 'pre' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => [], 'td' => [],
        'a' => ['href', 'title', 'rel'], 'img' => ['src', 'alt', 'width', 'height'],
    ];
    private const VOID = ['br', 'img'];
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'noscript', 'template', 'svg', 'math', 'head', 'title'];
    private const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    public static function html(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="haznox-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('haznox-root');
        return $root === null ? self::escape(strip_tags($html)) : self::children($root);
    }

    /**
     * Plain text: strips all markup, including markup that only appears once
     * entities are decoded (&lt;script&gt;). A "<" that could start a tag is
     * dropped; "a < b" survives. Still escape on output: this is text, not HTML.
     */
    public static function text(string $value): string
    {
        $text = $value;
        for ($i = 0; $i < 5; $i++) {
            $next = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($next === $text) {
                break;
            }
            $text = $next;
        }
        return preg_replace('/<+(?=[a-zA-Z!\/?])/', '', $text) ?? '';
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public static function safeUrl(string $url): bool
    {
        $clean = preg_replace('/[\s\x00-\x1f]/', '', $url) ?? '';
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $clean, $m) !== 1) {
            return true;
        }
        return in_array(strtolower($m[1]), self::SAFE_SCHEMES, true);
    }

    private static function children(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child);
        }
        return $out;
    }

    private static function node(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->data, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $name = strtolower($node->tagName);
        if (in_array($name, self::DROP, true)) {
            return '';
        }
        if (!array_key_exists($name, self::ALLOWED)) {
            return self::children($node);
        }
        $attrs = '';
        foreach (self::ALLOWED[$name] as $attr) {
            if (!$node->hasAttribute($attr)) {
                continue;
            }
            $value = $node->getAttribute($attr);
            if (($attr === 'href' || $attr === 'src') && !self::safeUrl($value)) {
                continue;
            }
            $attrs .= ' ' . $attr . '="' . self::escape($value) . '"';
        }
        if (in_array($name, self::VOID, true)) {
            return '<' . $name . $attrs . '>';
        }
        return '<' . $name . $attrs . '>' . self::children($node) . '</' . $name . '>';
    }
}
