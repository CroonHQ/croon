import { describe, expect, it } from 'vitest'
import cases from './linkCases.json'
import { isAllowedHref, starterKitOptions } from './richText'

describe('starterKitOptions', () => {
  it('turns on only the extensions of the toolbar', () => {
    expect(starterKitOptions(['bold', 'heading2', 'heading4', 'numberedList'])).toEqual({
      bold: {},
      italic: false,
      strike: false,
      code: false,
      codeBlock: false,
      heading: { levels: [2, 4] },
      bulletList: false,
      orderedList: {},
      listItem: {},
      listKeymap: {},
      blockquote: false,
      horizontalRule: false,
      underline: false,
      link: false,
    })
  })

  it('leaves plain paragraphs for an empty toolbar', () => {
    const options = starterKitOptions([])

    expect(options.heading).toBe(false)
    expect(options.listItem).toBe(false)
    expect(options.code).toBe(false)
  })
})

describe('isAllowedHref', () => {
  // Shared with the server's check of Croon Pro's structured text, so both keep the same links.
  it.each([...(cases as [string, boolean][]), ['example.com', false]])(
    '%j → %s',
    (href, allowed) => {
      expect(isAllowedHref(href)).toBe(allowed)
    },
  )
})
