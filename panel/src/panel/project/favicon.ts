/**
 * The browser tab's icon: the project's icon, or its initial drawn here, so
 * tabs of several projects can be told apart; or else Croon's own icon, the
 * one `index.html` links.
 */

const LINK_ID = 'croon-favicon'

/** Shows an image as the tab's icon, or goes back to Croon's icon. */
export function applyFavicon(href: string | null): void {
  const link = tabIcon()

  // The address `index.html` gave the link, kept the first time it changes.
  link.dataset.default ??= link.getAttribute('href') ?? ''

  if (href !== null) {
    link.href = href
  } else if (link.dataset.default !== '') {
    link.href = link.dataset.default
  } else {
    link.remove()
  }
}

/** The tab icon's link, created when the page has none. */
function tabIcon(): HTMLLinkElement {
  const existing = document.getElementById(LINK_ID)

  if (existing instanceof HTMLLinkElement) {
    return existing
  }

  const created = document.createElement('link')
  created.id = LINK_ID
  created.rel = 'icon'
  document.head.append(created)

  return created
}

/**
 * A square icon with `letter` on `background`, as an SVG data URL: the
 * tab's icon for a project without one of its own.
 */
export function initialIcon(letter: string, background: string, foreground: string): string {
  const text = letter.replace(/[<>&"']/g, '')
  const svg =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">' +
    `<rect width="32" height="32" rx="7" fill="${background}"/>` +
    `<text x="16" y="22.5" text-anchor="middle" font-family="system-ui, -apple-system, 'Segoe UI', sans-serif" font-size="19" font-weight="600" fill="${foreground}">${text}</text>` +
    '</svg>'

  return `data:image/svg+xml,${encodeURIComponent(svg)}`
}
