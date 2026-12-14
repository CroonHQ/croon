import DOMPurify from 'dompurify'
import { marked } from 'marked'

/**
 * Renders the project's note from Markdown to HTML that is safe to insert:
 * `marked` follows CommonMark and GitHub's extensions, and DOMPurify keeps
 * only the elements and attributes Markdown produces for text (no scripts,
 * event handlers, styles, images, media, or embedded content, and no
 * URL-bearing attributes but a link's `href`), as a sanitizer must rather
 * than by hand. Links may only be http, https, mailto, `#anchors`, or paths
 * on this site, so the dashboard never loads anything from another server;
 * links to other sites open in a new tab without access to the panel.
 */
const ALLOWED_TAGS = [
  'p',
  'br',
  'hr',
  'h1',
  'h2',
  'h3',
  'h4',
  'h5',
  'h6',
  'strong',
  'em',
  'del',
  's',
  'code',
  'pre',
  'blockquote',
  'ul',
  'ol',
  'li',
  'a',
  'table',
  'thead',
  'tbody',
  'tr',
  'th',
  'td',
]
const ALLOWED_ATTR = ['href', 'title', 'start', 'align']
/** Defence in depth: attributes that load or send to a URL, refused even if a tag allowed them. */
const FORBID_ATTR = [
  'background',
  'poster',
  'srcset',
  'src',
  'xlink:href',
  'action',
  'formaction',
  'style',
]

const purifier = DOMPurify(window)

purifier.addHook('afterSanitizeAttributes', (node) => {
  if (node.tagName === 'A' && /^https?:/i.test(node.getAttribute('href') ?? '')) {
    node.setAttribute('target', '_blank')
    node.setAttribute('rel', 'noopener noreferrer')
  }
})

export function renderMarkdown(markdown: string): string {
  const html = marked.parse(markdown, { async: false, gfm: true, breaks: true })

  return purifier.sanitize(html, {
    ALLOWED_TAGS,
    ALLOWED_ATTR,
    FORBID_ATTR,
    ALLOWED_URI_REGEXP: /^(?:https?:|mailto:|#|\/(?!\/))/i,
  })
}
