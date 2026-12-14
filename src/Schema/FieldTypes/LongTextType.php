<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;

/**
 * Text over several lines, in a `format`: plain text, Markdown, or HTML.
 * Markdown and HTML fields have a `toolbar` of formatting options. HTML is
 * sanitized on save to the elements of the toolbar; Markdown is stored as
 * written, and the site sanitizes it when it renders it. The format never
 * changes once the field exists. Limits are a `length` validation.
 */
final readonly class LongTextType implements FieldType, TypedForSites, MakesSamples, FitsForms
{
    public function name(): string
    {
        return 'longText';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return 'string';
    }

    /**
     * Two paragraphs. In HTML their markup counts towards the field's
     * maximum length, so the text is cut that much shorter.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $html = self::format($field->settings) === LongTextFormat::Html;
        $text = SampleLength::fit($source->paragraph() . "\n\n" . $source->paragraph(), $field, $html ? 12 : 0);

        return $html ? '<p>' . str_replace("\n\n", '</p><p>', $text) . '</p>' : $text;
    }

    /**
     * Fields written before formats existed have no `format`: they are plain.
     */
    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $format = LongTextFormat::from($reader->choice('format', array_column(LongTextFormat::cases(), 'value'), LongTextFormat::Plain->value));

        if (! $format->hasToolbar()) {
            if (array_key_exists('toolbar', $settings)) {
                $reader->fail('toolbar', 'unsupported');
            }

            $reader->validate(['format', 'toolbar']);

            return ['format' => $format->value];
        }

        $toolbar = $reader->subset('toolbar', Toolbar::OPTIONS, Toolbar::DEFAULT);
        $reader->validate(['format', 'toolbar']);

        return ['format' => $format->value, 'toolbar' => $toolbar];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return is_string($value) ? null : 'invalid';
    }

    /**
     * HTML keeps only the elements of the toolbar; a document left without
     * content is no value.
     */
    public function normalizeValue(mixed $value, array $settings): mixed
    {
        if (! is_string($value) || self::format($settings) !== LongTextFormat::Html) {
            return $value;
        }

        $toolbar = is_array($settings['toolbar'] ?? null) ? array_values(array_filter($settings['toolbar'], is_string(...))) : [];

        return (new HtmlCleaner($toolbar))->clean($value);
    }

    public function fixedSettings(): array
    {
        return ['format'];
    }

    public function acceptsDefault(): bool
    {
        return true;
    }

    public function validations(): array
    {
        return ['length'];
    }

    public function editors(array $settings): array
    {
        return [self::format($settings)->editor()];
    }

    public function canBeTitle(): bool
    {
        return false;
    }

    public function canBeListColumn(): bool
    {
        return false;
    }

    public function referencedModels(array $settings): array
    {
        return [];
    }

    public function canReference(ModelKind $kind): bool
    {
        return false;
    }

    public function referencedFields(array $settings): array
    {
        return [];
    }

    public function canReferenceField(string $type): bool
    {
        return false;
    }

    /**
     * Long text is not indexed: filtering and sorting by it is not offered.
     */
    public function indexKind(): IndexKind
    {
        return IndexKind::None;
    }

    public function index(mixed $value, array $settings): array
    {
        return [];
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return null;
    }

    /**
     * Only plain text: a visitor's text is never Markdown or HTML.
     */
    public function fitsForms(array $settings): bool
    {
        return self::format($settings) === LongTextFormat::Plain;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function format(array $settings): LongTextFormat
    {
        return LongTextFormat::tryFrom(is_string($settings['format'] ?? null) ? $settings['format'] : '') ?? LongTextFormat::Plain;
    }
}
