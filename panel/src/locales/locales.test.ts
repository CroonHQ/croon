import { describe, expect, it } from 'vitest'
import { i18n, LOCALES, type Locale } from '../shared/i18n'
import ca from './ca.json'
import de from './de.json'
import en from './en.json'
import es from './es.json'
import fr from './fr.json'
import italian from './it.json' // `it` is Vitest's
import pt from './pt.json'

type Messages = { [key: string]: string | Messages }

/** Every message by its dotted key, such as `panel.nav.content`. */
function flatten(messages: Messages, prefix = ''): Map<string, string> {
  const flat = new Map<string, string>()

  for (const [key, value] of Object.entries(messages)) {
    if (typeof value === 'string') {
      flat.set(prefix + key, value)
    } else {
      for (const [nested, text] of flatten(value, `${prefix}${key}.`)) flat.set(nested, text)
    }
  }

  return flat
}

/** Named placeholders (`{name}`) and literal ones (`{'{locale}'}`), each once, sorted. */
function placeholders(text: string): string[] {
  return [...new Set(text.match(/\{'[^']*'\}|\{[^{}]+\}/g) ?? [])].sort()
}

/** Plural forms are separated by `|`, as vue-i18n reads them. */
const pluralForms = (text: string): number => text.split('|').length

/**
 * Words that are the same in English and in the translations: technical
 * terms and product names, and words the translations share with
 * English. Anything else equal to English was most likely not translated.
 */
const SAME_AS_ENGLISH = new Set([
  'Account',
  'Actions',
  'Admin',
  'Agents',
  'Angular',
  'API',
  'Application',
  'Astro',
  'Audio',
  'Backup',
  'Backups',
  'Block',
  'ChatGPT',
  'Claude',
  'Claude Code',
  'Code',
  'Codex',
  'Collection',
  'Condition',
  'Croon',
  'Croon Pro',
  'curl',
  'Cursor',
  'Dashboard',
  'Database',
  'Date',
  'Decimal',
  'Deploys',
  'Description',
  'dev',
  'Dimensions',
  'Documentation',
  'Documents',
  'Domains',
  'Editor',
  'Email',
  'Error',
  'Events',
  'Favicon',
  'fetch',
  'File',
  'format',
  'General',
  'Host',
  'HTML',
  'HTTP',
  'ID',
  'image | images',
  'Images',
  'JSON',
  'Latitude',
  'Limits',
  'Link',
  'Links',
  'Logo',
  'Longitude',
  'Markdown',
  'Maximum',
  'MB',
  'Media',
  'Menu',
  'Migration',
  'Migrations',
  'Minimum',
  'Model',
  'model | models',
  'Models',
  'ms',
  'MySQL',
  'Name',
  'Name A–Z',
  'Name Z–A',
  'Netlify',
  'Next.js',
  'no',
  'No',
  'Nuxt',
  'OK',
  'Option',
  'Options',
  'Password',
  'Payload',
  'Port',
  'Prefix',
  'Pro',
  'prod',
  'Production',
  'React',
  'Record',
  'Roles',
  'Scheduler',
  'Schema',
  'Secrets',
  'SEO',
  'SEO · Favicon',
  'Server',
  'Site',
  'Slug',
  'SQLite',
  'stage',
  'Staging',
  'Status',
  'Structure',
  'structure',
  'Svelte',
  'SvelteKit',
  'System',
  'Tab',
  'Team',
  'Test',
  'Text',
  'token | tokens',
  'Type',
  'Unique',
  'unique',
  'Updates',
  'Uploads',
  'URL',
  'Validations',
  'Vercel',
  'Videos',
  'Vue',
  'Webhook',
  'Webhooks',
  'X-Header',
  'https://',
  'https://example.com',
  'https://www.instagram.com/northwind',
])

const english = flatten(en)
const translations: [Locale, Map<string, string>][] = [
  ['ca', flatten(ca)],
  ['es', flatten(es)],
  ['fr', flatten(fr)],
  ['it', flatten(italian)],
  ['de', flatten(de)],
  ['pt', flatten(pt)],
]

describe('locales', () => {
  it('ships a file for every interface language', () => {
    expect([...LOCALES].sort()).toEqual(['ca', 'de', 'en', 'es', 'fr', 'it', 'pt'])
  })

  describe.each(translations)('%s', (locale, messages) => {
    it('has exactly the keys of English', () => {
      expect([...messages.keys()].sort()).toEqual([...english.keys()].sort())
    })

    it('keeps the placeholders and plural forms of every message', () => {
      for (const [key, source] of english) {
        const text = messages.get(key) ?? ''

        expect({ key, placeholders: placeholders(text) }).toEqual({
          key,
          placeholders: placeholders(source),
        })
        expect({ key, forms: pluralForms(text) }).toEqual({ key, forms: pluralForms(source) })
      }
    })

    it('leaves no message empty', () => {
      for (const [key, text] of messages)
        expect({ key, empty: text.trim() === '' }).toEqual({ key, empty: false })
    })

    it('translates every message that is not a technical term', () => {
      const untranslated = [...english]
        .filter(([key, source]) => messages.get(key) === source)
        .filter(([, source]) => {
          const words = source
            .replace(/\{[^{}]*\}/g, '')
            .replace(/\s+/g, ' ')
            .trim()

          return /\p{L}/u.test(words) && !SAME_AS_ENGLISH.has(words)
        })
        .map(([key]) => key)

      expect(untranslated).toEqual([])
    })

    it('compiles every message', () => {
      for (const [key, text] of messages) {
        const named = Object.fromEntries(
          placeholders(text).map((placeholder) => [placeholder.slice(1, -1), 'x']),
        )

        expect(() => i18n.global.t(key, named, { locale })).not.toThrow()
      }
    })
  })
})
