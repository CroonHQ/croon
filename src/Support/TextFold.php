<?php

declare(strict_types=1);

namespace Croon\Support;

use Normalizer;

/**
 * Text without case or accents (`École` becomes `ecole`), for comparisons
 * that should not depend on how a word was typed: slugs and searches.
 * Accents are dropped with `Normalizer` when the intl extension is there,
 * and with a map of common Latin letters otherwise, so the result does not
 * depend on the host's extensions for those letters. Letters that do not
 * decompose are spelled out as the panel's `editors/slugify.ts` does.
 */
final readonly class TextFold
{
    /**
     * Letters that do not decompose into a base letter and marks, in both
     * cases, replaced before lowercasing (`İ` lowercases to `i` and a dot).
     * The panel's `editors/slugify.ts` uses the same map.
     */
    private const array LETTERS = [
        'ß' => 'ss', 'ẞ' => 'ss', 'æ' => 'ae', 'Æ' => 'ae', 'œ' => 'oe', 'Œ' => 'oe', 'ø' => 'o', 'Ø' => 'o',
        'đ' => 'd', 'Đ' => 'd', 'ð' => 'd', 'Ð' => 'd', 'þ' => 'th', 'Þ' => 'th', 'ł' => 'l', 'Ł' => 'l',
        'ı' => 'i', 'İ' => 'i', 'ŀ' => 'l', 'Ŀ' => 'l', 'ħ' => 'h', 'Ħ' => 'h', 'ŧ' => 't', 'Ŧ' => 't',
        'ĳ' => 'ij', 'Ĳ' => 'ij',
    ];

    /** Letters with accents, for hosts without the intl extension. */
    private const array ACCENTED = [
        'a' => 'àáâãäåāăą', 'c' => 'çćĉċč', 'd' => 'ď', 'e' => 'èéêëēĕėęě', 'g' => 'ĝğġģ',
        'h' => 'ĥ', 'i' => 'ìíîïĩīĭį', 'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľ', 'n' => 'ñńņň',
        'o' => 'òóôõöōŏő', 'r' => 'ŕŗř', 's' => 'śŝşšș', 't' => 'ţťț', 'u' => 'ùúûüũūŭůűų',
        'w' => 'ŵ', 'y' => 'ýÿŷ', 'z' => 'źżž',
    ];

    private bool $normalizer;

    /**
     * @param  bool|null  $normalizer  whether to use `Normalizer`; by default, when it exists
     */
    public function __construct(?bool $normalizer = null)
    {
        $this->normalizer = $normalizer ?? class_exists(Normalizer::class);
    }

    public function fold(string $text): string
    {
        $text = mb_strtolower(strtr($text, self::LETTERS));

        return $this->normalizer ? self::withoutMarks($text) : self::withoutAccents($text);
    }

    /**
     * A `LIKE` pattern that finds `$text` anywhere in folded text, with `!`
     * as the escape character (`ESCAPE '!'`), so `%`, `_`, and `!` match
     * themselves.
     */
    public function containsPattern(string $text): string
    {
        return '%' . strtr($this->fold($text), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /**
     * Decomposes letters into a base letter and combining marks, then drops the marks.
     */
    private static function withoutMarks(string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);

        return (string) preg_replace('/\p{Mn}+/u', '', is_string($decomposed) ? $decomposed : $text);
    }

    private static function withoutAccents(string $text): string
    {
        $map = [];

        foreach (self::ACCENTED as $base => $letters) {
            foreach (mb_str_split($letters) as $letter) {
                $map[$letter] = $base;
            }
        }

        return (string) preg_replace('/\p{Mn}+/u', '', strtr($text, $map));
    }
}
