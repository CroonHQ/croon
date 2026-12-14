<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\HtmlCleaner;
use Croon\Schema\FieldTypes\LongTextFormat;
use Croon\Schema\FieldTypes\TextType;

/**
 * Between a single line of text and long text, and between the formats of
 * long text:
 *
 * - Text becomes long text as it is; in HTML, escaped in one paragraph.
 * - Long text becomes one line: line breaks become single spaces, and text
 *   over 10,000 characters is cut. HTML loses its markup first.
 * - Plain text and Markdown become each other as they are (Markdown is
 *   only text with conventions).
 * - Plain text becomes HTML paragraphs (an empty line between paragraphs,
 *   `br` for single line breaks); HTML becomes plain text without markup.
 * - HTML becomes HTML with another toolbar, sanitized again.
 *
 * Markdown and HTML do not become each other: that needs a renderer or a
 * converter of markup, which the core does not ship.
 *
 * Each conversion gives back a value already in its target's form as it is,
 * so converting a value twice changes it once: HTML that the target's
 * cleaner leaves unchanged is not escaped again, and text without markup is
 * not parsed as HTML.
 */
final readonly class LongTextConverter implements Converter
{
    public function targets(Field $field): array
    {
        if ($field->type === 'text') {
            return array_map(static fn(LongTextFormat $format): ConversionTarget => self::longText($format), LongTextFormat::cases());
        }

        if ($field->type !== 'longText') {
            return [];
        }

        $others = match (self::format($field)) {
            LongTextFormat::Plain => [LongTextFormat::Markdown, LongTextFormat::Html],
            LongTextFormat::Markdown => [LongTextFormat::Plain],
            LongTextFormat::Html => [LongTextFormat::Plain, LongTextFormat::Html],
        };

        return [new ConversionTarget('text'), ...array_map(self::longText(...), $others)];
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        if (! is_string($value)) {
            return ConvertedValue::cleared();
        }

        if (self::format($to) === LongTextFormat::Html && $to->type === 'longText' && self::isHtmlFor($value, $to)) {
            return ConvertedValue::kept($value);
        }

        if ($from->type === 'text') {
            return self::format($to) === LongTextFormat::Html
                ? self::kept(self::cleaner($to)->clean(HtmlText::paragraph($value)))
                : ConvertedValue::kept($value);
        }

        $format = self::format($from);

        // Text without markup has no HTML to remove.
        if ($format === LongTextFormat::Html && ! str_contains($value, '<')) {
            return $to->type === 'text' ? self::line($value) : ConvertedValue::kept($value);
        }

        if ($to->type === 'text') {
            return $format === LongTextFormat::Html ? self::htmlToLine($value, $from) : self::line($value);
        }

        return match ([$format, self::format($to)]) {
            [LongTextFormat::Plain, LongTextFormat::Html] => self::kept(self::cleaner($to)->clean(HtmlText::fromPlain($value))),
            [LongTextFormat::Html, LongTextFormat::Plain] => self::htmlToPlain($value, $from),
            [LongTextFormat::Html, LongTextFormat::Html] => ConvertedValue::compared($value, self::cleaner($to)->clean($value)),
            default => ConvertedValue::kept($value),
        };
    }

    /**
     * Text over several lines as one line: runs of white space holding line
     * breaks become one space; kept only when nothing else changes.
     */
    private static function line(string $text): ConvertedValue
    {
        $line = trim((string) preg_replace('/\s*\R\s*/u', ' ', $text));

        if (mb_strlen($line) > TextType::MAXIMUM_LENGTH) {
            $line = rtrim(mb_substr($line, 0, TextType::MAXIMUM_LENGTH));
        }

        return ConvertedValue::compared(trim($text), $line);
    }

    /**
     * Kept when the text, made into HTML again, gives back the same
     * document: only markup that plain text can say (paragraphs, line
     * breaks) was there.
     */
    private static function htmlToPlain(string $html, Field $from): ConvertedValue
    {
        $text = HtmlText::toPlain($html);

        if ($text === '') {
            return ConvertedValue::cleared();
        }

        return self::cleaner($from)->clean(HtmlText::fromPlain($text)) === $html ? ConvertedValue::kept($text) : ConvertedValue::changed($text);
    }

    private static function htmlToLine(string $html, Field $from): ConvertedValue
    {
        $converted = self::line(HtmlText::toPlain($html));

        if ($converted->value === null || $converted->outcome !== ValueOutcome::Kept) {
            return $converted;
        }

        $line = is_string($converted->value) ? $converted->value : '';

        return self::cleaner($from)->clean(HtmlText::paragraph($line)) === $html ? $converted : ConvertedValue::changed($line);
    }

    /**
     * A value made for the target that means the same, or none when
     * cleaning left nothing.
     */
    private static function kept(?string $value): ConvertedValue
    {
        return $value === null || $value === '' ? ConvertedValue::cleared() : ConvertedValue::kept($value);
    }

    /**
     * Whether the value is already a document the target stores as it is.
     */
    private static function isHtmlFor(string $value, Field $to): bool
    {
        return str_starts_with($value, '<') && self::cleaner($to)->clean($value) === $value;
    }

    private static function longText(LongTextFormat $format): ConversionTarget
    {
        return new ConversionTarget('longText', ['format' => $format->value]);
    }

    private static function format(Field $field): LongTextFormat
    {
        return LongTextFormat::tryFrom(is_string($field->settings['format'] ?? null) ? $field->settings['format'] : '') ?? LongTextFormat::Plain;
    }

    private static function cleaner(Field $field): HtmlCleaner
    {
        $toolbar = $field->settings['toolbar'] ?? [];

        return new HtmlCleaner(is_array($toolbar) ? array_values(array_filter($toolbar, is_string(...))) : []);
    }
}
