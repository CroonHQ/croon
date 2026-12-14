import { afterEach, describe, expect, it } from 'vitest'
import { applyFavicon, initialIcon } from './favicon'

function icons(): HTMLLinkElement[] {
  return [...document.head.querySelectorAll<HTMLLinkElement>('link[rel="icon"]')]
}

describe('applyFavicon', () => {
  afterEach(() => {
    document.head.replaceChildren()
  })

  it('adds the tab icon once and points it at the latest image', () => {
    applyFavicon('/api/project/logo/first.png')
    applyFavicon('/api/project/logo/second.png')

    expect(icons().map((link) => link.getAttribute('href'))).toEqual([
      '/api/project/logo/second.png',
    ])
  })

  it('removes the tab icon when there is no image', () => {
    applyFavicon('/api/project/logo/first.png')
    applyFavicon(null)

    expect(icons()).toEqual([])
  })

  it("replaces Croon's icon with the image, and brings it back without one", () => {
    document.head.innerHTML = '<link id="croon-favicon" rel="icon" href="./favicon.svg">'

    applyFavicon('/api/project/logo/first.png')
    expect(icons().map((link) => link.getAttribute('href'))).toEqual([
      '/api/project/logo/first.png',
    ])

    applyFavicon(null)
    expect(icons().map((link) => link.getAttribute('href'))).toEqual(['./favicon.svg'])
  })
})

describe('initialIcon', () => {
  function svg(url: string): string {
    return decodeURIComponent(url.replace('data:image/svg+xml,', ''))
  }

  it('draws the letter on the colour as a square SVG', () => {
    const icon = initialIcon('A', '#0a7f5a', '#ffffff')

    expect(icon).toMatch(/^data:image\/svg\+xml,/)
    expect(svg(icon)).toContain('viewBox="0 0 32 32"')
    expect(svg(icon)).toContain('fill="#0a7f5a"')
    expect(svg(icon)).toContain('fill="#ffffff">A</text>')
  })

  it('keeps markup out of the letter', () => {
    expect(svg(initialIcon('<', '#000000', '#ffffff'))).toContain('fill="#ffffff"></text>')
  })
})
