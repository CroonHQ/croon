import { describe, expect, it } from 'vitest'
import { changesTeam, showsTeam } from './teamPresence'

describe('showsTeam', () => {
  it('shows Team with a team, or with anyone besides the administrator', () => {
    expect(showsTeam(true, 1)).toBe(true)
    expect(showsTeam(false, 2)).toBe(true)
  })

  it('leaves it out for the one administrator of Croon Community', () => {
    expect(showsTeam(false, 1)).toBe(false)
    expect(showsTeam(false, 0)).toBe(false)
  })
})

describe('changesTeam', () => {
  it('counts again after a change to people or to the activation of Pro', () => {
    expect(changesTeam('users.delete')).toBe(true)
    expect(changesTeam('license.activate')).toBe(true)
    expect(changesTeam('license.remove')).toBe(true)
    expect(changesTeam('pro.check')).toBe(true)
    expect(changesTeam('updates.check')).toBe(true)
  })

  it('ignores its own listing and everything else', () => {
    expect(changesTeam('users.list')).toBe(false)
    expect(changesTeam('license.get')).toBe(false)
    expect(changesTeam('records.update')).toBe(false)
  })
})
