import { describe, expect, it } from 'vitest'
import { queryForTab, tabFromQuery } from './useRouteTab'

const TABS = ['defaults', 'site'] as const

describe('route tabs', () => {
  it('opens the tab the address names, else the first', () => {
    expect(tabFromQuery({ tab: 'site' }, TABS)).toBe('site')
    expect(tabFromQuery({}, TABS)).toBe('defaults')
    expect(tabFromQuery({ tab: 'unknown' }, TABS)).toBe('defaults')
    expect(tabFromQuery({ tab: ['site'] }, TABS)).toBe('defaults')
  })

  it('names every tab but the first in the address, keeping the rest of the query', () => {
    expect(queryForTab({ page: '2' }, TABS, 'site')).toEqual({ page: '2', tab: 'site' })
    expect(queryForTab({ page: '2', tab: 'site' }, TABS, 'defaults')).toEqual({ page: '2' })
  })
})
