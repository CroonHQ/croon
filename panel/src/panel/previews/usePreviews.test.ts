import { beforeEach, describe, expect, it, vi } from 'vitest'
import { operation } from '../../shared/api'
import { forgetPreviewSettings, usePreviews } from './usePreviews'

vi.mock('../../shared/api', () => ({ operation: vi.fn() }))

describe('usePreviews', () => {
  beforeEach(() => {
    forgetPreviewSettings()
    vi.mocked(operation).mockReset()
  })

  it('reads the address once for every editor', async () => {
    vi.mocked(operation).mockResolvedValue({ entryUrl: 'https://example.com/api/preview' })

    await usePreviews().load()
    await usePreviews().load()

    expect(operation).toHaveBeenCalledTimes(1)
    expect(usePreviews().entryUrl.value).toBe('https://example.com/api/preview')
  })

  it('stays off when the role cannot read the setting', async () => {
    vi.mocked(operation).mockRejectedValue(new Error('forbidden'))

    await usePreviews().load()

    expect(usePreviews().entryUrl.value).toBeNull()
  })

  it('follows the address saved in the Previews tab, and is forgotten on sign-out', async () => {
    usePreviews().set('https://example.com/api/preview')
    await usePreviews().load()

    expect(operation).not.toHaveBeenCalled()
    expect(usePreviews().entryUrl.value).toBe('https://example.com/api/preview')

    forgetPreviewSettings()

    expect(usePreviews().entryUrl.value).toBeNull()
  })
})
