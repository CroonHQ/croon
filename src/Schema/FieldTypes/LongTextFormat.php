<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * What the text of a long text field is written in. It decides the editor
 * and how values are cleaned; the Content API returns every format as the
 * stored text.
 */
enum LongTextFormat: string
{
    case Plain = 'plain';
    case Markdown = 'markdown';
    case Html = 'html';

    /**
     * The control the record editor shows for this format.
     */
    public function editor(): string
    {
        return match ($this) {
            self::Plain => 'textarea',
            self::Markdown => 'markdown',
            self::Html => 'wysiwyg',
        };
    }

    /**
     * Whether editors format the text with a toolbar.
     */
    public function hasToolbar(): bool
    {
        return $this !== self::Plain;
    }
}
