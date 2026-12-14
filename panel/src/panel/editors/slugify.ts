/** The text field a slug is made from, in the language being edited. */
export interface SlugSource {
  label: string
  value: string | null
  /** The language shown; a change of language is not an edit of the source. */
  locale: string
  /** Whether the slug follows the source as it changes: only before the record is published. */
  follows: boolean
}

/** Longest slug the server accepts. */
export const SLUG_MAXIMUM_LENGTH = 255

/**
 * Letters that do not decompose into a base letter and marks, in both
 * cases, replaced before lowercasing. The server's `Support\Slugifier`
 * uses the same map, so a slug made while converting a field equals the
 * one made here.
 */
const LETTERS: Record<string, string> = {
  ß: 'ss',
  ẞ: 'ss',
  æ: 'ae',
  Æ: 'ae',
  œ: 'oe',
  Œ: 'oe',
  ø: 'o',
  Ø: 'o',
  đ: 'd',
  Đ: 'd',
  ð: 'd',
  Ð: 'd',
  þ: 'th',
  Þ: 'th',
  ł: 'l',
  Ł: 'l',
  ı: 'i',
  İ: 'i',
  ŀ: 'l',
  Ŀ: 'l',
  ħ: 'h',
  Ħ: 'h',
  ŧ: 't',
  Ŧ: 't',
  ĳ: 'ij',
  Ĳ: 'ij',
}

const LETTER = new RegExp(`[${Object.keys(LETTERS).join('')}]`, 'gu')

/**
 * A slug made from text, as the slug field expects it: lowercase ASCII
 * letters and digits in words joined by single hyphens, at most 255
 * characters ("Què és això?" → "que-es-aixo"). Accents are dropped, a few
 * letters are spelled out ("Straße" → "strasse"); other characters
 * separate words.
 */
export function slugify(text: string): string {
  return text
    .replace(LETTER, (letter) => LETTERS[letter] ?? letter)
    .toLowerCase()
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, SLUG_MAXIMUM_LENGTH)
    .replace(/-+$/, '')
}
