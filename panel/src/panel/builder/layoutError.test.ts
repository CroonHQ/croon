import { describe, expect, it } from 'vitest'
import { ApiError } from '../../shared/api'
import { layoutError } from './layoutError'

describe('layoutError', () => {
  it('explains the code the server gave', () => {
    expect(layoutError(new ApiError(422, { 'layout.1': 'tab_position' }))).toBe(
      'Tabs come last: keep fields and groups above the tabs.',
    )
    expect(layoutError(new ApiError(422, { layout: 'missing_field' }))).toBe(
      'The layout must list every field of the model.',
    )
  })

  it('falls back to a general message', () => {
    expect(layoutError(new TypeError('offline'))).toBe('The new layout could not be saved.')
    expect(layoutError(new ApiError(422, { layout: 'made_up' }))).toBe(
      'The new layout could not be saved.',
    )
  })
})
