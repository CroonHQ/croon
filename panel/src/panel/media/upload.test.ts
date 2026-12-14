import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, api } from '../../shared/api'
import { sendFile } from './upload'

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  api: vi.fn(),
  sendForm: vi.fn(),
}))

const empty = new File([], 'photo.jpg', { type: 'image/jpeg' })

describe('sendFile', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('starts again when the server no longer has the upload it resumes', async () => {
    vi.mocked(api)
      .mockRejectedValueOnce(new ApiError(404))
      .mockResolvedValueOnce({ upload: { id: 'fresh', received: 0 }, chunkBytes: 1024 })
    const onStarted = vi.fn()

    await expect(sendFile(empty, { uploadId: 'expired', onStarted })).resolves.toBe('fresh')
    expect(vi.mocked(api).mock.calls[1]?.[0]).toBe('/admin/uploads')
    expect(onStarted).toHaveBeenCalledWith('fresh')
  })

  it('keeps the upload when asking about it fails for another reason', async () => {
    vi.mocked(api).mockRejectedValueOnce(new ApiError(500))

    await expect(sendFile(empty, { uploadId: 'kept' })).rejects.toMatchObject({ status: 500 })
    expect(api).toHaveBeenCalledTimes(1)
  })
})
