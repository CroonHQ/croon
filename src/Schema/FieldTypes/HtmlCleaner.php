<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use Masterminds\HTML5;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Sanitizes the HTML of a long text with Symfony's HTML sanitizer, keeping
 * only the elements of the field's toolbar (see `Toolbar`).
 *
 * First, blocks the toolbar does not allow become paragraphs, so their text
 * never runs into the next block: a `div` or a heading without its option
 * becomes a `p`, a list without its option one `p` per item, and a table
 * one `p` per cell; paragraphs are never nested. Then the sanitizer removes
 * other elements and keeps their text, except elements whose content is
 * never text to show (scripts, styles, embedded documents), which go with
 * it. Attributes other than a link's `href` and a numbered list's `start`
 * are removed; links may point at http, https, mailto, or addresses on the
 * same site (never `//host`, which leaves it), and always carry
 * `rel="noopener noreferrer"`.
 */
final readonly class HtmlCleaner
{
    /** Elements removed together with their content. */
    private const array DROPPED = [
        'script', 'style', 'template', 'noscript', 'iframe', 'object', 'embed', 'svg', 'math',
        'textarea', 'select', 'title', 'xmp', 'noembed', 'noframes', 'plaintext',
    ];

    /** Elements that start a block of their own, whether the toolbar allows them or not. */
    private const array BLOCKS = [
        'address', 'article', 'aside', 'blockquote', 'caption', 'dd', 'details', 'dialog', 'div', 'dl', 'dt',
        'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hgroup', 'hr', 'li', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody',
        'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
    ];

    /** Allowed blocks that hold text and inline elements only. */
    private const array TEXT_BLOCKS = ['p', 'h2', 'h3', 'h4', 'pre'];

    /** @var array<string, list<string>> */
    private array $elements;

    private HtmlSanitizer $sanitizer;

    /**
     * @param  list<string>  $toolbar  options of the field's toolbar
     */
    public function __construct(array $toolbar)
    {
        $this->elements = Toolbar::elements($toolbar);
        $config = (new HtmlSanitizerConfig())
            ->defaultAction(HtmlSanitizerAction::Block)
            // Long texts have no size limit of their own: never cut them.
            ->withMaxInputLength(-1);

        foreach ($this->elements as $element => $attributes) {
            $config = $config->allowElement($element, $attributes);
        }

        foreach (self::DROPPED as $element) {
            $config = $config->dropElement($element);
        }

        if (isset($this->elements['a'])) {
            $config = $config
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowRelativeLinks()
                ->forceAttribute('a', 'rel', 'noopener noreferrer');
        }

        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * The sanitized document, or null when nothing but empty paragraphs,
     * line breaks, and white space is left.
     */
    public function clean(string $html): ?string
    {
        $clean = trim($this->sanitizer->sanitize($this->restructure($html)));
        $content = preg_replace('~</?(?:p|br)\b[^>]*>|&nbsp;|[\s\x{00A0}]~u', '', $clean);

        return $content === '' ? null : $clean;
    }

    /**
     * The document with every block the toolbar does not allow turned into
     * paragraphs, and protocol-relative link addresses removed.
     */
    private function restructure(string $html): string
    {
        $html5 = new HTML5(['disable_html_ns' => true]);
        $input = $html5->loadHTMLFragment($html);
        $document = $input->ownerDocument;

        if (! $document instanceof DOMDocument) {
            return '';
        }

        // Removed here too: the sanitizer ignores elements that belong in a
        // document's head, such as `title`, and would keep their text.
        foreach (iterator_to_array(self::descendants($input), false) as $element) {
            if (in_array(strtolower($element->nodeName), self::DROPPED, true)) {
                $element->parentNode?->removeChild($element);
            }
        }

        $output = $document->createDocumentFragment();
        $this->blocks($document, $input, $output, 'p');

        foreach (self::descendants($output) as $element) {
            // `//host` and `/\host` leave the site, whatever the sanitizer thinks of them.
            if ($element->nodeName === 'a' && preg_match('~^\s*[/\\\\]{2}~', $element->getAttribute('href')) === 1) {
                $element->removeAttribute('href');
            }

            // The sanitizer checks which attributes an element keeps, not their values.
            foreach (Toolbar::ATTRIBUTE_VALUES[$element->nodeName] ?? [] as $attribute => $pattern) {
                if ($element->hasAttribute($attribute) && preg_match($pattern, $element->getAttribute($attribute)) !== 1) {
                    $element->removeAttribute($attribute);
                }
            }
        }

        return $html5->saveHTML($output);
    }

    /**
     * Copies the children of `$source` into `$target` as blocks. Text and
     * inline elements between blocks go into a new `$wrapper` element (a
     * paragraph, or a list item inside a list), or straight into `$target`
     * when `$wrapper` is null (inside a list item).
     */
    private function blocks(DOMDocument $document, DOMNode $source, DOMNode $target, ?string $wrapper): void
    {
        $run = null;

        foreach (iterator_to_array($source->childNodes) as $child) {
            $name = strtolower($child->nodeName);

            if ($child instanceof DOMComment) {
                continue;
            }

            if ($child instanceof DOMElement && ! in_array($name, self::BLOCKS, true) && self::holdsBlocks($child)) {
                // An inline element around blocks, such as a link around headings,
                // is repeated around the inline content of each block it holds.
                $run = null;
                $blocks = $document->createDocumentFragment();
                $this->blocks($document, $child, $blocks, $wrapper);
                $this->wrapInline($blocks, $child);
                $target->appendChild($blocks);

                continue;
            }

            if (! $child instanceof DOMElement || ! in_array($name, self::BLOCKS, true)) {
                if ($wrapper === null) {
                    $target->appendChild($child->cloneNode(true));
                } elseif ($run !== null || trim($child->textContent) !== '' || $child instanceof DOMElement) {
                    $run ??= $target->appendChild($document->createElement($wrapper));
                    $run->appendChild($child->cloneNode(true));
                }

                continue;
            }

            $run = null;
            $allowed = isset($this->elements[$name]) && ($name !== 'li' || $wrapper === 'li');

            if ($wrapper === 'li' && $name !== 'li' && $allowed) {
                // A block straight inside a list belongs to an item of its own.
                $item = $target->appendChild($document->createElement('li'));
                $copy = $document->createDocumentFragment();
                $copy->appendChild($child->cloneNode(true));
                $this->blocks($document, $copy, $item, null);
            } elseif (! $allowed) {
                // A block the toolbar does not allow keeps its content, in paragraphs (or list items).
                $this->blocks($document, $child, $target, $wrapper ?? 'p');
            } elseif ($name === 'hr') {
                $target->appendChild($child->cloneNode());
            } elseif (in_array($name, self::TEXT_BLOCKS, true)) {
                $this->inline($document, $child, $target->appendChild($child->cloneNode()));
            } else {
                $this->blocks($document, $child, $target->appendChild($child->cloneNode()), match ($name) {
                    'ul', 'ol' => 'li',
                    'li' => null,
                    default => 'p',
                });
            }
        }
    }

    /**
     * Copies the content of `$source` into a block that holds text only
     * (a paragraph, a heading): nested blocks are flattened, each starting
     * on a new line, so paragraphs never nest.
     */
    private function inline(DOMDocument $document, DOMNode $source, DOMNode $target): void
    {
        foreach (iterator_to_array($source->childNodes) as $child) {
            if ($child instanceof DOMComment) {
                continue;
            }

            if (! $child instanceof DOMElement || ! in_array(strtolower($child->nodeName), self::BLOCKS, true)) {
                if ($child instanceof DOMElement && self::holdsBlocks($child)) {
                    $this->inline($document, $child, $target->appendChild($child->cloneNode()));
                } else {
                    $target->appendChild($child->cloneNode(true));
                }

                continue;
            }

            if (trim($target->textContent) !== '' && $target->lastChild?->nodeName !== 'br') {
                $target->appendChild($document->createElement('br'));
            }

            $this->inline($document, $child, $target);
        }
    }

    /**
     * Puts a copy of `$element` (without its children) around each run of
     * inline content in `$container` and in the blocks below it.
     */
    private function wrapInline(DOMNode $container, DOMElement $element): void
    {
        $run = null;

        foreach (iterator_to_array($container->childNodes) as $child) {
            $name = strtolower($child->nodeName);

            if (! $child instanceof DOMElement || ! in_array($name, self::BLOCKS, true)) {
                $run ??= $container->insertBefore($element->cloneNode(), $child);
                $run->appendChild($child);

                continue;
            }

            $run = null;

            if ($name !== 'hr') {
                $this->wrapInline($child, $element);
            }
        }
    }

    private static function holdsBlocks(DOMElement $element): bool
    {
        foreach (self::descendants($element) as $descendant) {
            if (in_array(strtolower($descendant->nodeName), self::BLOCKS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return iterable<DOMElement>
     */
    private static function descendants(DOMNode $node): iterable
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                yield $child;
                yield from self::descendants($child);
            }
        }
    }
}
