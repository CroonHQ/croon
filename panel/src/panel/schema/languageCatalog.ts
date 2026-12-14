/**
 * The languages offered when adding one to the project: the main languages
 * and their common regional and script variants, as BCP 47 codes the server
 * accepts. Each is labelled with its name in the panel's language and in
 * itself ("Catalan — Català · ca"), and searchable by either name or code;
 * a valid code missing here can still be added as typed.
 */
import { foldForSearch } from '../../shared/search'
import { languageName, LOCALE_PATTERN, localeName } from './locales'

export const LANGUAGE_CODES = [
  'af',
  'am',
  'an',
  'ar',
  'ar-AE',
  'ar-EG',
  'ar-MA',
  'ar-SA',
  'as',
  'ast',
  'az',
  'be',
  'bg',
  'bn',
  'bn-IN',
  'br',
  'bs',
  'ca',
  'cs',
  'cy',
  'da',
  'de',
  'de-AT',
  'de-CH',
  'de-DE',
  'el',
  'en',
  'en-AU',
  'en-CA',
  'en-GB',
  'en-IE',
  'en-IN',
  'en-NZ',
  'en-US',
  'en-ZA',
  'eo',
  'es',
  'es-AR',
  'es-CL',
  'es-CO',
  'es-ES',
  'es-MX',
  'es-US',
  'et',
  'eu',
  'fa',
  'fi',
  'fil',
  'fo',
  'fr',
  'fr-BE',
  'fr-CA',
  'fr-CH',
  'fr-FR',
  'fy',
  'ga',
  'gd',
  'gl',
  'gu',
  'ha',
  'he',
  'hi',
  'hr',
  'ht',
  'hu',
  'hy',
  'id',
  'ig',
  'is',
  'it',
  'it-CH',
  'ja',
  'jv',
  'ka',
  'kk',
  'km',
  'kn',
  'ko',
  'ku',
  'ky',
  'la',
  'lb',
  'lo',
  'lt',
  'lv',
  'mg',
  'mi',
  'mk',
  'ml',
  'mn',
  'mr',
  'ms',
  'mt',
  'my',
  'nb',
  'ne',
  'nl',
  'nl-BE',
  'nn',
  'no',
  'oc',
  'or',
  'pa',
  'pl',
  'ps',
  'pt',
  'pt-AO',
  'pt-BR',
  'pt-PT',
  'qu',
  'rm',
  'ro',
  'ro-MD',
  'ru',
  'rw',
  'sa',
  'sc',
  'sd',
  'si',
  'sk',
  'sl',
  'so',
  'sq',
  'sr',
  'sr-Cyrl',
  'sr-Latn',
  'sv',
  'sv-FI',
  'sw',
  'ta',
  'te',
  'tg',
  'th',
  'ti',
  'tk',
  'tr',
  'tt',
  'ug',
  'uk',
  'ur',
  'uz',
  'uz-Cyrl',
  'uz-Latn',
  'vi',
  'xh',
  'yi',
  'yo',
  'zh',
  'zh-CN',
  'zh-HK',
  'zh-Hans',
  'zh-Hant',
  'zh-Hant-HK',
  'zh-SG',
  'zh-TW',
  'zu',
] as const

export interface LanguageOption {
  code: string
  /** The name in the panel's language: `Catalan`. */
  name: string
  /** The name in the language itself when it differs: `Català`; null for `English`. */
  endonym: string | null
  label: string
  /** What a search looks in, without case or accents: either name, the English one, and the code. */
  keywords: string[]
}

/** One language, named in `displayLocale` and in itself. */
export function languageOption(code: string, displayLocale: string): LanguageOption {
  const name = languageName(code, displayLocale)
  const ownName = localeName(code)
  const endonym =
    ownName.toLocaleLowerCase(code) === name.toLocaleLowerCase(displayLocale) ? null : ownName

  return {
    code,
    name,
    endonym,
    label: `${endonym ? `${name} — ${endonym}` : name} · ${code}`,
    keywords: [name, languageName(code, 'en'), endonym ?? '', code].map(foldForSearch),
  }
}

/** The whole catalogue in each display language, named and sorted once. */
const catalogues = new Map<string, LanguageOption[]>()

function catalogue(displayLocale: string): LanguageOption[] {
  let options = catalogues.get(displayLocale)

  if (!options) {
    options = LANGUAGE_CODES.map((code) => languageOption(code, displayLocale)).sort(
      (a, b) => a.name.localeCompare(b.name, displayLocale) || a.code.localeCompare(b.code),
    )
    catalogues.set(displayLocale, options)
  }

  return options
}

/** The catalogue's languages missing from `exclude`, by their name in `displayLocale`. */
export function languageOptions(
  exclude: readonly string[],
  displayLocale: string,
): LanguageOption[] {
  return catalogue(displayLocale).filter((option) => !exclude.includes(option.code))
}

/**
 * The options answering `query` by their name in the panel's language or in
 * English, their own name, or their code, ignoring case and accents. Best
 * first: the language with that very code (also a former one, such as `iw`
 * for Hebrew), then those whose name or code starts with it, then the rest,
 * each group in the order given (`fr` lists French before Afrikaans).
 */
export function searchLanguages(options: LanguageOption[], query: string): LanguageOption[] {
  const wanted = foldForSearch(query)

  if (wanted === '') return options

  const canonical = typedLanguageCode(query)
  const rank = (option: LanguageOption): number => {
    if (foldForSearch(option.code) === wanted || option.code === canonical) return 0
    if (option.keywords.some((text) => text.startsWith(wanted))) return 1

    return option.keywords.some((text) => text.includes(wanted)) ? 2 : 3
  }

  return options
    .map((option) => ({ option, rank: rank(option) }))
    .filter((item) => item.rank < 3)
    .sort((a, b) => a.rank - b.rank)
    .map((item) => item.option)
}

/**
 * The code to offer as typed: a valid one that is neither in the project
 * (`exclude`) nor in the catalogue, typed while no language of the
 * catalogue has a name or code starting with it (`cat` or `esp` are names
 * being typed, `tlh` is a code). Otherwise null.
 */
export function customLanguageCode(
  query: string,
  exclude: readonly string[],
  displayLocale: string,
): string | null {
  const code = typedLanguageCode(query)

  if (code === null || exclude.includes(code)) return null
  if ((LANGUAGE_CODES as readonly string[]).includes(code)) return null

  const wanted = foldForSearch(query)

  return catalogue(displayLocale).some((option) =>
    option.keywords.some((text) => text.startsWith(wanted)),
  )
    ? null
    : code
}

/**
 * The code `query` spells, in its canonical case (`pt-br` → `pt-BR`), when
 * the server would accept it; otherwise null.
 */
export function typedLanguageCode(query: string): string | null {
  const text = query.trim()

  if (text === '') return null

  try {
    const [code] = Intl.getCanonicalLocales(text)

    return code !== undefined && LOCALE_PATTERN.test(code) ? code : null
  } catch {
    return null
  }
}
