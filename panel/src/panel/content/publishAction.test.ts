import { describe, expect, it } from 'vitest'

import { publishAction } from './publishAction'

describe('publishAction', () => {
  it('publishes a record the site does not show yet', () => {
    expect(publishAction(null, true)).toBe('publish')
    expect(publishAction('draft', false)).toBe('publish')
    expect(publishAction('draft', true)).toBe('publish')
  })

  it('publishes the changes of a published record', () => {
    expect(publishAction('changed', false)).toBe('publishChanges')
    expect(publishAction('published', true)).toBe('publishChanges')
  })

  it('has nothing to publish when the site shows the record as it is', () => {
    expect(publishAction('published', false)).toBe('published')
  })
})
