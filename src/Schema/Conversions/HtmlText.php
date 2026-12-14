<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use DOMElement;
use DOMNode;
use DOMText;
use Masterminds\HTML5;

/**
 * Turns plain text into HTML paragraphs and HTML back into plain text, for
 * conversions between long text formats. The HTML made here is cleaned by
 * the target field's `HtmlCleaner` afterwards, like any stored HTML.
 */
final class HtmlText
{
    /** Blocks followed by an empty line in plain text. */
    private const array PARAGRAPHS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'blockquote', 'ul', 'ol', 'hr', 'div', 'table'];

    /** Blocks followed by a line break in plain text. */
    private const array LINES = ['li', 'tr', 'dt', 'dd'];

    /**
     * Paragraphs separated by empty lines become `p` elements; single line
     * breaks inside them become `br`. Special characters are escaped.
     */
    public static function fromPlain(string $text): string
    {
        $paragraphs = preg_split('/\n[ \t]*\n\s*/', trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [];
        $html = '';

        foreach ($paragraphs as $paragraph) {
            $lines = array_map(static fn(string $line): string => htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5), explode("\n", $paragraph));
            $html .= '<p>' . implode('<br>', $lines) . '</p>';
        }

        return $html;
    }

    /**
     * One line of text in a paragraph, escaped.
     */
    public static function paragraph(string $line): string
    {
        return '<p>' . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) . '</p>';
    }

    /**
     * The text of an HTML document: tags removed and entities decoded;
     * paragraphs, headings, and lists end with an empty line, list items and
     * `br` with a line break.
     */
    public static function toPlain(string $html): string
    {
        $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($html);
        $text = self::text($fragment, preformatted: false);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);
        $text = (string) preg_replace('/\n[ \t]+/', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    private static function text(DOMNode $node, bool $preformatted): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $preformatted ? $child->data : (string) preg_replace('/\s+/', ' ', $child->data);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $name = strtolower($child->nodeName);

            if ($name === 'br') {
                $text .= "\n";

                continue;
            }

            $text .= self::text($child, $preformatted || $name === 'pre');

            if (in_array($name, self::PARAGRAPHS, true)) {
                $text .= "\n\n";
            } elseif (in_array($name, self::LINES, true)) {
                $text .= "\n";
            }
        }

        return $text;
    }
}
