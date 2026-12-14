/**
 * The languages the panel's code blocks highlight, kept apart from the
 * highlighter so that naming one never loads its parsers.
 */

export const CODE_LANGUAGES = [
  'shell',
  'javascript',
  'typescript',
  'tsx',
  'json',
  'vue',
  'svelte',
  'astro',
] as const

export type CodeLanguage = (typeof CODE_LANGUAGES)[number]

/** File extensions by the language they hold; `.env` files read as shell assignments. */
const EXTENSIONS: Record<string, CodeLanguage> = {
  sh: 'shell',
  env: 'shell',
  js: 'javascript',
  mjs: 'javascript',
  ts: 'typescript',
  mts: 'typescript',
  tsx: 'tsx',
  jsx: 'tsx',
  json: 'json',
  vue: 'vue',
  svelte: 'svelte',
  astro: 'astro',
}

/** The language of the file at `path`, or null for one shown as plain text. */
export function languageOfFile(path: string): CodeLanguage | null {
  const name = path.split('/').pop() ?? ''
  const extension = name.includes('.') ? name.slice(name.lastIndexOf('.') + 1) : ''

  return EXTENSIONS[extension.toLowerCase()] ?? null
}
