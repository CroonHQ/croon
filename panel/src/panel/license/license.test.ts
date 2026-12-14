import { describe, expect, it } from 'vitest'
import { licenseState, type License } from './license'

const license: License = {
  key: '…1234',
  activated: true,
  domains: ['shop.example'],
  checkedAt: '2026-11-27T10:00:00Z',
  error: null,
}

describe('licenseState', () => {
  it('reads an activated key', () => {
    expect(licenseState(license)).toBe('activated')
  })

  it('reads a key the service activated with no domain yet', () => {
    expect(licenseState({ ...license, activated: false, domains: [] })).toBe('noDomain')
  })

  it('reads a key the service refused', () => {
    expect(licenseState({ ...license, activated: false, domains: [], error: 'invalid_key' })).toBe(
      'refused',
    )
  })

  it('keeps an activation while the service does not answer', () => {
    expect(licenseState({ ...license, error: 'unreachable' })).toBe('unanswered')
    expect(licenseState({ ...license, activated: false, error: 'unavailable' })).toBe('unanswered')
  })
})
