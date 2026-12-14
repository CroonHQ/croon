<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Locales;

/**
 * How stored values move when a field with records starts or stops being
 * translated. Turning translation off keeps the value of one language
 * (`fromLocale`) as the shared value and drops the others; turning it on
 * stores the shared value under the languages in `toLocales`: the primary
 * one, or every language when the value is copied to all.
 *
 * Each record keeps its languages: a value moves only into languages of
 * the record (into its first language when it is not written in the
 * primary one), and turning translation off clears the value of a record
 * not written in `fromLocale`.
 *
 * Reshaping is idempotent, so a batch that runs again never reshapes a
 * value twice: a value already shared stays when translation is turned
 * off, and a value already held by language (see `byLocale`) stays when
 * it is turned on.
 */
final readonly class TranslationChange
{
    /**
     * @param  list<string>  $toLocales
     * @param  non-empty-list<string>  $locales  every content language
     */
    private function __construct(
        public bool $localized,
        public ?string $fromLocale,
        public array $toLocales,
        private array $locales,
    ) {}

    /**
     * Stop translating: the value of `$fromLocale` becomes the shared value.
     *
     * @param  non-empty-list<string>  $locales  every content language
     */
    public static function off(string $fromLocale, array $locales): self
    {
        return new self(false, $fromLocale, [], $locales);
    }

    /**
     * Start translating: the shared value goes to each of `$toLocales`.
     *
     * @param  non-empty-list<string>  $toLocales
     * @param  non-empty-list<string>  $locales  every content language
     */
    public static function on(array $toLocales, array $locales): self
    {
        return new self(true, null, $toLocales, $locales);
    }

    /**
     * The stored value of one version of a record, written in
     * `$recordLocales`, in its new shape. Turning translation off, a value
     * that loses other languages is changed, and one without a value in the
     * chosen language is cleared; every other value, and every value when
     * turning it on, is kept.
     *
     * @param  non-empty-list<string>  $recordLocales
     */
    public function reshape(mixed $stored, array $recordLocales): ConvertedField
    {
        if ($stored === null) {
            return new ConvertedField(null, null, []);
        }

        $byLocale = $this->byLocale($stored);

        if ($byLocale === []) {
            return new ConvertedField(null, null, []);
        }

        if ($this->localized) {
            $targets = array_values(array_intersect($this->toLocales, $recordLocales));
            $translated = $byLocale ?? array_fill_keys($targets === [] ? [$recordLocales[0]] : $targets, $stored);

            return new ConvertedField($translated, ValueOutcome::Kept, $translated);
        }

        if ($byLocale === null) {
            return new ConvertedField($stored, ValueOutcome::Kept, ['' => $stored]);
        }

        $kept = in_array($this->fromLocale, $recordLocales, true) ? $byLocale[(string) $this->fromLocale] ?? null : null;

        if ($kept === null) {
            return new ConvertedField(null, ValueOutcome::Cleared, []);
        }

        return new ConvertedField($kept, count($byLocale) > 1 ? ValueOutcome::Changed : ValueOutcome::Kept, ['' => $kept]);
    }

    /**
     * The values of a stored value held by language, without empty ones, or
     * null when it is a single value. An object is held by language when one
     * of its keys is a content language, or when every key is a language
     * code (`fr`, `pt-BR`, `zh-Hant`), since values in a language removed
     * since stay until the record is saved again. Scalars, lists, and other
     * objects (a location, most JSON) are single values.
     *
     * @return array<string, mixed>|null
     */
    private function byLocale(mixed $stored): ?array
    {
        if (! is_array($stored) || $stored === [] || array_is_list($stored)) {
            return null;
        }

        $keys = array_map(strval(...), array_keys($stored));
        $current = array_intersect($keys, $this->locales) !== [];
        $codes = array_filter($keys, static fn(string $key): bool => preg_match(Locales::PATTERN, $key) === 1);

        if (! $current && count($codes) !== count($keys)) {
            return null;
        }

        $values = [];

        foreach ($stored as $locale => $value) {
            if ($value !== null) {
                $values[(string) $locale] = $value;
            }
        }

        return $values;
    }
}
