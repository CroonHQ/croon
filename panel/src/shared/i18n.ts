import { createI18n } from 'vue-i18n'
import ca from '../locales/ca.json'
import de from '../locales/de.json'
import en from '../locales/en.json'
import es from '../locales/es.json'
import fr from '../locales/fr.json'
import it from '../locales/it.json'
import pt from '../locales/pt.json'

export type MessageSchema = typeof en

/** The interface languages, one per file in `locales/`; English is the source of every key. */
export const LOCALES = ['en', 'ca', 'es', 'fr', 'it', 'de', 'pt'] as const

export type Locale = (typeof LOCALES)[number]

const STORAGE_KEY = 'croon.language'

export function isLocale(value: unknown): value is Locale {
  return LOCALES.includes(value as Locale)
}

/** The first of the browser's languages the interface speaks, by its primary subtag ("ca-ES" is "ca"), or English. */
export function browserLocale(languages: readonly string[] = navigator.languages): Locale {
  for (const language of languages) {
    const primary = language.split('-')[0]?.toLowerCase()

    if (isLocale(primary)) return primary
  }

  return 'en'
}

/** The language this browser last showed: kept so the sign-in screen and a reload start in it. */
function storedLocale(): Locale | null {
  try {
    const value = localStorage.getItem(STORAGE_KEY)

    return isLocale(value) ? value : null
  } catch {
    return null
  }
}

/** Each language named in itself, as a language menu lists them: "English", "Català", "Español". */
export function localeName(code: Locale): string {
  const name = new Intl.DisplayNames([code], { type: 'language' }).of(code) ?? code

  return name.charAt(0).toLocaleUpperCase(code) + name.slice(1)
}

/**
 * Interface strings. Every locale is a sibling JSON file with the same keys
 * as English (a unit test checks it); a missing string falls back to English.
 */
export const i18n = createI18n<[MessageSchema], Locale, false>({
  legacy: false,
  locale: 'en',
  fallbackLocale: 'en',
  messages: { en, ca, es, fr, it, de, pt },
})

/**
 * Shows the interface in `locale` at once, marks the page's language for
 * assistive technology and spelling, and remembers it in this browser.
 */
export function setLocale(locale: Locale): void {
  i18n.global.locale.value = locale
  document.documentElement.lang = locale

  try {
    localStorage.setItem(STORAGE_KEY, locale)
  } catch {
    // No storage: the next visit starts from the browser's language.
  }
}

// Before anyone signs in: the language this browser chose last, or the browser's own.
i18n.global.locale.value = storedLocale() ?? browserLocale()
document.documentElement.lang = i18n.global.locale.value
