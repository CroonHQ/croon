import type { ToolbarOption } from '../schema/types'

/** Heading levels each heading option enables. */
const HEADINGS: Partial<Record<ToolbarOption, 2 | 3 | 4>> = {
  heading2: 2,
  heading3: 3,
  heading4: 4,
}

/**
 * Which StarterKit extensions the WYSIWYG editor turns on for a toolbar:
 * only those of its options, so the editor never makes markup the server
 * would strip (see `Toolbar` on the server). Paragraphs, line breaks, undo,
 * and cursor helpers are always on; underline never is; links and code
 * blocks (without a language) come from their own extensions.
 */
export function starterKitOptions(toolbar: readonly ToolbarOption[]) {
  const has = (option: ToolbarOption): Record<string, never> | false =>
    toolbar.includes(option) ? {} : false
  const levels = toolbar.flatMap((option) => HEADINGS[option] ?? [])
  const lists: Record<string, never> | false =
    toolbar.includes('bulletList') || toolbar.includes('numberedList') ? {} : false

  return {
    bold: has('bold'),
    italic: has('italic'),
    strike: has('strikethrough'),
    code: has('code'),
    codeBlock: false,
    heading: levels.length > 0 ? { levels } : false,
    bulletList: has('bulletList'),
    orderedList: has('numberedList'),
    listItem: lists,
    listKeymap: lists,
    blockquote: has('blockquote'),
    horizontalRule: has('horizontalRule'),
    underline: false,
    link: false,
  } as const
}

/**
 * Whether a link address is one the server keeps: an absolute http or https
 * address, a mailto address, or a path on the same site (`/about`, `#top`),
 * never one that leaves it (`//host`, `/\host`), and without spaces or
 * control characters. Croon Pro's structured text keeps the same links on
 * the server; `linkCases.json` holds the cases both check.
 */
export function isAllowedHref(href: string): boolean {
  // eslint-disable-next-line no-control-regex -- control characters are what it refuses
  if (href === '' || href.length > 2000 || /[\u0000-\u0020\u007f]/.test(href)) return false
  if (href.startsWith('/') || href.startsWith('#')) return !/^\/[/\\]/.test(href)
  if (/^mailto:[^@]+@[^@]+$/i.test(href)) return true

  try {
    const url = new URL(href)

    return (url.protocol === 'http:' || url.protocol === 'https:') && url.hostname !== ''
  } catch {
    return false
  }
}
