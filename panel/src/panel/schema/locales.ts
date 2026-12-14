import type { Locale } from './types'

/** The language codes the server accepts, as its `Locales::PATTERN`: `ca`, `pt-BR`, `zh-Hant`. */
export const LOCALE_PATTERN = /^[a-z]{2,3}(-[A-Z][a-z]{3})?(-[A-Z]{2})?$/

/** One `Intl.DisplayNames` per display language, made the first time it is asked for. */
const displayNames = new Map<string, Intl.DisplayNames>()

/**
 * The name of the language `code` in `displayLocale`, starting with a
 * capital (`ca` in `en` → `Catalan`); the code when the browser does not
 * know it.
 */
export function languageName(code: string, displayLocale: string): string {
  try {
    let names = displayNames.get(displayLocale)

    if (!names) {
      names = new Intl.DisplayNames([displayLocale], {
        type: 'language',
        languageDisplay: 'standard',
      })
      displayNames.set(displayLocale, names)
    }

    const name = names.of(code)

    if (!name || name === code) return code

    return name.charAt(0).toLocaleUpperCase(displayLocale) + name.slice(1)
  } catch {
    return code
  }
}

/**
 * Suggests the name of a language in that language, as language switchers
 * show it (`ca` → `Català`, `pt-BR` → `Português (Brasil)`). Falls back to
 * the code when the browser does not know it.
 */
export function localeName(code: string): string {
  return languageName(code, code)
}

/**
 * The list with its first language, the primary one, made public: the
 * primary language is the fallback of the others, so sites always read it.
 */
export function withPublicPrimary(locales: Locale[]): Locale[] {
  return locales.map((locale, index) => (index === 0 ? { ...locale, status: 'public' } : locale))
}

/**
 * The languages `next` makes public that were not public in `stored`:
 * hidden ones switched to public, and new ones added as public.
 */
export function newlyPublic(stored: readonly Readonly<Locale>[], next: Locale[]): Locale[] {
  return next.filter(
    (locale) =>
      locale.status === 'public' &&
      stored.find((item) => item.code === locale.code)?.status !== 'public',
  )
}
