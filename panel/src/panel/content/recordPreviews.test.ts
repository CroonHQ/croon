import { describe, expect, it, vi } from 'vitest'
import type { Asset } from '../media/types'
import { forgetPreviews, previewOf, refreshPreview, rememberPreviews } from './recordPreviews'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', () => ({ operation }))

const PHOTO = { id: 'a-photo', kind: 'image' } as Asset

describe('record previews', () => {
  it('keeps the previews lists send, and forgets nothing an answer leaves out', () => {
    rememberPreviews({ 'r-1': PHOTO, 'r-2': null })
    rememberPreviews(undefined)
    rememberPreviews({ 'r-3': null })

    expect(previewOf('r-1')).toBe(PHOTO)
    expect(previewOf('r-2')).toBeNull()
    expect(previewOf('r-unknown')).toBeNull()

    rememberPreviews({ 'r-1': null })

    expect(previewOf('r-1')).toBeNull()
  })

  it('reads a saved record again, and forgets everything on sign-out', async () => {
    const replaced = { id: 'a-new', kind: 'image' } as Asset
    rememberPreviews({ 'r-4': PHOTO, 'r-5': PHOTO })
    operation.mockResolvedValueOnce({ previews: { 'r-4': replaced } })

    await refreshPreview({ id: 'm_news', previewImageField: 'f_cover' }, 'r-4')
    await refreshPreview({ id: 'm_plain' }, 'r-5')

    expect(operation).toHaveBeenCalledWith('records.list', {
      modelId: 'm_news',
      ids: ['r-4'],
      limit: 1,
    })
    expect(operation).toHaveBeenCalledTimes(1)
    expect(previewOf('r-4')).toBe(replaced)

    forgetPreviews()

    expect(previewOf('r-4')).toBeNull()
    expect(previewOf('r-5')).toBeNull()
  })
})
