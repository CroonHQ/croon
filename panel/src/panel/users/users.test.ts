import { describe, expect, it } from 'vitest'
import { actorName, displayName, userState } from './users'

describe('userState', () => {
  it('tells live invitations from expired ones', () => {
    const link = { purpose: 'invitation' as const, expiresAt: '2026-11-23 10:00:00' }

    expect(userState({ status: 'invited', suspended: false, link })).toBe('invited')
    expect(userState({ status: 'invited', suspended: false, link: null })).toBe('expired')
    expect(userState({ status: 'active', suspended: false, link: null })).toBe('active')
    expect(userState({ status: 'deactivated', suspended: false, link: null })).toBe('deactivated')
  })

  it('tells active people who may not sign in without a team', () => {
    expect(userState({ status: 'active', suspended: true, link: null })).toBe('suspended')
  })
})

describe('displayName', () => {
  it('falls back to the email until someone has a name', () => {
    expect(displayName({ name: 'Grace', email: 'grace@example.com' })).toBe('Grace')
    expect(displayName({ name: ' ', email: 'grace@example.com' })).toBe('grace@example.com')
  })
})

describe('actorName', () => {
  const t = (key: string) => `[${key}]`

  it('names people and tokens, hidden tokens, and deleted people', () => {
    expect(actorName({ name: 'Grace' }, t)).toBe('Grace')
    expect(actorName({ name: null }, t)).toBe('[panel.dashboard.apiToken]')
    expect(actorName({ name: '' }, t)).toBe('[panel.users.deletedPerson]')
  })
})
