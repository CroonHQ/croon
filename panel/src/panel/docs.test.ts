import { describe, expect, it } from 'vitest'
import { DOCS_BASE, DOCS_TOPICS, docsUrl, type DocsTopic } from './docs'

describe('docs', () => {
  it('joins the base and the page of a topic', () => {
    expect(docsUrl('models')).toBe('https://croon.dev/docs/models')
    expect(docsUrl('pending')).toBe('https://croon.dev/docs/publishing#pending-changes')
  })

  it('resolves every topic to an address under the base', () => {
    for (const topic of Object.keys(DOCS_TOPICS) as DocsTopic[]) {
      const url = new URL(docsUrl(topic))

      expect(url.href.startsWith(`${DOCS_BASE}/`)).toBe(true)
      expect(DOCS_TOPICS[topic]).toMatch(/^\/[a-z-]+(#[a-z0-9-]+)?$/)
    }
  })
})
