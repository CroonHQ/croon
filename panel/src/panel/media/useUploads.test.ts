import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, operation } from '../../shared/api'
import { abandonUpload, makeWorkingCopy, sendFile } from './upload'
import { useUploads } from './useUploads'

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation: vi.fn(),
}))
vi.mock('./upload', () => ({
  abandonUpload: vi.fn(() => Promise.resolve()),
  makeWorkingCopy: vi.fn(),
  sendFile: vi.fn(),
}))

const photo = new File(['original bytes'], 'photo.jpg', { type: 'image/jpeg' })
const copy = new File(['copy'], 'photo.jpg', { type: 'image/jpeg' })
const asset = { id: 'asset' }

/** Lets everything the queue has started finish. */
function flushPromises(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve))
}

function uploads() {
  return useUploads({
    maxBytes: () => Promise.resolve(null),
    maxImagePixels: () => Promise.resolve(1000),
    added: vi.fn(),
  })
}

describe('uploads with a working copy', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(abandonUpload).mockResolvedValue()
    vi.mocked(makeWorkingCopy).mockResolvedValue(copy)
    vi.mocked(sendFile).mockImplementation((file, sending) => {
      const id = file === copy ? 'copy-upload' : 'file-upload'

      sending?.onStarted?.(id)

      return Promise.resolve(id)
    })
    vi.mocked(operation).mockResolvedValue({ asset })
  })

  it('sends the copy with the file, as one file', async () => {
    const { items, add } = uploads()

    await add([photo])
    await flushPromises()

    expect(operation).toHaveBeenCalledWith('assets.create', {
      upload: 'file-upload',
      allowDuplicate: false,
      folder: null,
      copy: 'copy-upload',
    })
    expect(items.value[0]?.total).toBe(photo.size + copy.size)
    expect(items.value[0]?.state).toBe('done')
  })

  it('uploads the file alone when the browser cannot make a copy', async () => {
    vi.mocked(makeWorkingCopy).mockResolvedValue(null)
    const { items, add } = uploads()

    await add([photo])
    await flushPromises()

    expect(sendFile).toHaveBeenCalledTimes(1)
    expect(operation).toHaveBeenCalledWith('assets.create', {
      upload: 'file-upload',
      allowDuplicate: false,
      folder: null,
    })
    expect(items.value[0]?.state).toBe('done')
  })

  it('makes the copy once and continues its upload on a retry', async () => {
    vi.mocked(operation).mockRejectedValueOnce(new ApiError(500))
    const { items, add, retry } = uploads()

    await add([photo])
    await flushPromises()
    expect(items.value[0]?.state).toBe('failed')

    retry(items.value[0]?.key ?? 0)
    await flushPromises()

    expect(makeWorkingCopy).toHaveBeenCalledTimes(1)
    expect(vi.mocked(sendFile).mock.calls.at(-1)?.[1]?.uploadId).toBe('copy-upload')
    expect(items.value[0]?.state).toBe('done')
  })

  it('adds the file alone when the server refuses the copy', async () => {
    vi.mocked(operation).mockRejectedValueOnce(new ApiError(422, { copy: 'proportions' }))
    const { items, add } = uploads()

    await add([photo])
    await flushPromises()

    expect(abandonUpload).toHaveBeenCalledWith('copy-upload')
    expect(operation).toHaveBeenLastCalledWith('assets.create', {
      upload: 'file-upload',
      allowDuplicate: false,
      folder: null,
    })
    expect(items.value[0]?.state).toBe('done')
  })

  it('adds the file alone when the server takes no upload of the copy', async () => {
    vi.mocked(sendFile).mockImplementation((file) =>
      file === copy
        ? Promise.reject(new ApiError(422, { size: 'too_large' }))
        : Promise.resolve('file-upload'),
    )
    const { items, add } = uploads()

    await add([photo])
    await flushPromises()

    expect(items.value[0]?.state).toBe('done')
    expect(items.value[0]?.total).toBe(photo.size)
  })

  it('keeps a replacement someone else changed first, to retry', async () => {
    vi.mocked(operation).mockRejectedValueOnce(new ApiError(409, {}, 'changed'))
    const { items, add } = useUploads({
      maxBytes: () => Promise.resolve(null),
      maxImagePixels: () => Promise.resolve(1000),
      replacing: 'asset',
      added: vi.fn(),
    })

    await add([photo])
    await flushPromises()

    expect(items.value[0]?.state).toBe('failed')
    expect(items.value[0]?.error).toBe('changed')
    expect(items.value[0]?.uploadId).toBe('file-upload')
    expect(abandonUpload).not.toHaveBeenCalled()
  })

  it('gives up the copy too when the file is removed', async () => {
    vi.mocked(operation).mockRejectedValueOnce(
      new ApiError(409, {}, 'duplicate', { assetId: 'other' }),
    )
    const { items, add, remove } = uploads()

    await add([photo])
    await flushPromises()
    expect(items.value[0]?.state).toBe('duplicate')

    remove(items.value[0]?.key ?? 0)

    expect(abandonUpload).toHaveBeenCalledWith('file-upload')
    expect(abandonUpload).toHaveBeenCalledWith('copy-upload')
  })
})
