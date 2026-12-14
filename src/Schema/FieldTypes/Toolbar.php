<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * The formatting options a Markdown or HTML long text offers its editors, in
 * the order the toolbar shows them, and the HTML elements each one allows.
 * An HTML value keeps only the elements of its field's toolbar, so editors
 * and agents cannot store markup the field was not meant to hold.
 */
final readonly class Toolbar
{
    /** Every option, in canonical order. */
    public const array OPTIONS = [
        'bold', 'italic', 'strikethrough', 'code', 'link',
        'heading2', 'heading3', 'heading4',
        'bulletList', 'numberedList', 'blockquote', 'horizontalRule',
    ];

    /** The options of a field whose settings do not list any. */
    public const array DEFAULT = ['bold', 'italic', 'link', 'heading2', 'heading3', 'bulletList', 'numberedList'];

    /** Elements every HTML value may hold: paragraphs and line breaks. */
    private const array BASE_ELEMENTS = ['p' => [], 'br' => []];

    /** Elements, with their allowed attributes, that each option adds. */
    private const array ELEMENTS = [
        'bold' => ['strong' => []],
        'italic' => ['em' => []],
        'strikethrough' => ['s' => []],
        'code' => ['code' => [], 'pre' => []],
        'link' => ['a' => ['href']],
        'heading2' => ['h2' => []],
        'heading3' => ['h3' => []],
        'heading4' => ['h4' => []],
        'bulletList' => ['ul' => [], 'li' => []],
        'numberedList' => ['ol' => ['start', 'type'], 'li' => []],
        'blockquote' => ['blockquote' => []],
        'horizontalRule' => ['hr' => []],
    ];

    /**
     * Values the allowed attributes must have, by element; an attribute with
     * another value is removed.
     */
    public const array ATTRIBUTE_VALUES = [
        'ol' => ['start' => '/^-?\d{1,9}$/', 'type' => '/^[1aAiI]$/'],
    ];

    /**
     * The HTML elements a toolbar allows, with their allowed attributes.
     *
     * @param  list<string>  $options
     * @return array<string, list<string>>
     */
    public static function elements(array $options): array
    {
        $elements = self::BASE_ELEMENTS;

        foreach ($options as $option) {
            $elements += self::ELEMENTS[$option] ?? [];
        }

        return $elements;
    }
}
