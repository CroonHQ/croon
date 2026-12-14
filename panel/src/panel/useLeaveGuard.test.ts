import { describe, expect, it } from 'vitest'
import { onlyQueryChanged } from './useLeaveGuard'

describe('leave guard', () => {
  it('lets a change of the query alone through, but not another screen', () => {
    expect(onlyQueryChanged({ path: '/seo' }, { path: '/seo' })).toBe(true)
    expect(onlyQueryChanged({ path: '/roles/b' }, { path: '/roles/a' })).toBe(false)
  })
})
