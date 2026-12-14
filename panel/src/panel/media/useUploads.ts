import { ref } from 'vue'
import { ApiError, operation } from '../../shared/api'
import { refusesExtension, refusesFile } from './assets'
import type { Asset } from './types'
import { abandonUpload, makeWorkingCopy, sendFile } from './upload'

/**
 * Where one file stands: waiting its turn, being sent, being added to the
 * library, the same as an asset the library has (a choice to make), refused
 * or interrupted (`error`), or added.
 */
export type UploadState = 'waiting' | 'sending' | 'adding' | 'duplicate' | 'failed' | 'done'

export interface UploadItem {
  key: number
  file: File
  /** Bytes the server has received, of the file and its working copy. */
  received: number
  /** Bytes to send: the file and its working copy, shown as one. */
  total: number
  state: UploadState
  /** An error code, translated by `panel.media.uploadErrors`. */
  error: string | null
  /** The server's upload, kept so a retry continues it. */
  uploadId: string | null
  /** The reduced copy of an image too large for the server to process. */
  copy: File | null
  /** Whether making the copy was tried, so a retry never makes it again. */
  copyPrepared: boolean
  /** The server's upload of the copy, kept so a retry continues it. */
  copyUploadId: string | null
  /** The asset a duplicate file already is. */
  duplicateOf: string | null
  /** The folder the file goes into (null for the root), as it was when the file was added. */
  folder: string | null
}

export interface UploadOptions {
  /** The largest file the project accepts, in bytes (null when unknown); checked before sending. */
  maxBytes(): Promise<number | null>
  /** The largest image the server can process, in pixels; null when it processes none or it is unknown. */
  maxImagePixels(): Promise<number | null>
  /** Called with each asset once added (or chosen instead of a duplicate). */
  added(asset: Asset): void
  /** Replaces this asset's file instead of adding a new asset. */
  replacing?: string
  /** The folder new files go into; the root when left out. */
  folder?: () => string | null
  /** Media types refused before sending, such as SVG for a field that takes none. */
  refusedTypes?: () => readonly string[]
  /** The only extensions accepted, refusing others before sending; any when left out or empty. */
  extensions?: () => readonly string[]
}

/** The code `panel.media.uploadErrors` translates for a failed upload's `error`. */
function uploadError(error: unknown): string {
  if (!(error instanceof ApiError)) return 'failed'
  // A replacement made from a revision someone else's change took first.
  if (error.status === 409 && error.reason === 'changed') return 'changed'

  return (
    error.errors.upload ??
    error.errors.size ??
    error.errors.chunk ??
    (error.status === 413 ? 'server_limit' : error.status === 403 ? 'forbidden' : 'failed')
  )
}

/**
 * Uploads files one after another, each in chunks, then adds it to the
 * library (`assets.create`), in the folder open when it was added, or
 * replaces an asset's file (`assets.replace`). A failed file keeps its
 * upload, so Retry continues where it stopped. A file the library already
 * has asks whether to use that asset or keep both. An image too large for
 * the server to process goes with a reduced working copy made here, so it
 * still has derived sizes; without one, for whatever reason, it goes alone.
 */
export function useUploads(options: UploadOptions) {
  const items = ref<UploadItem[]>([])
  let lastKey = 0
  let running = false
  const controllers = new Map<number, AbortController>()

  function update(key: number, changes: Partial<UploadItem>): void {
    items.value = items.value.map((item) => (item.key === key ? { ...item, ...changes } : item))
  }

  function find(key: number): UploadItem | undefined {
    return items.value.find((item) => item.key === key)
  }

  async function add(files: readonly File[]): Promise<void> {
    const folder = options.folder?.() ?? null
    const limit = await options.maxBytes()
    const refusedTypes = options.refusedTypes?.() ?? []
    const extensions = options.extensions?.() ?? []

    items.value = [
      ...items.value,
      ...files.map((file) => {
        const tooLarge = limit !== null && file.size > limit
        const empty = file.size === 0
        const refused = refusesFile(file, refusedTypes)
        const otherExtension = refusesExtension(file, extensions)
        const error = refused
          ? 'refused_type'
          : otherExtension
            ? 'extension_not_allowed'
            : tooLarge
              ? 'too_large'
              : empty
                ? 'empty'
                : null

        return {
          key: ++lastKey,
          file,
          received: 0,
          total: file.size,
          state: error ? ('failed' as const) : ('waiting' as const),
          error,
          uploadId: null,
          copy: null,
          copyPrepared: false,
          copyUploadId: null,
          duplicateOf: null,
          folder,
        }
      }),
    ]
    void run()
  }

  async function run(): Promise<void> {
    if (running) return

    running = true

    try {
      for (let next = nextWaiting(); next; next = nextWaiting()) await send(next)
    } finally {
      running = false
    }
  }

  function nextWaiting(): UploadItem | undefined {
    return items.value.find((item) => item.state === 'waiting')
  }

  async function send(item: UploadItem): Promise<void> {
    const controller = new AbortController()

    controllers.set(item.key, controller)
    update(item.key, { state: 'sending', error: null })

    try {
      await prepareCopy(item)

      if (controller.signal.aborted) return

      const uploadId = await sendFile(item.file, {
        uploadId: item.uploadId,
        signal: controller.signal,
        onStarted: (started) => update(item.key, { uploadId: started }),
        onProgress: (received) => update(item.key, { received }),
      })

      await sendCopy(item.key, controller.signal)
      await finish(item.key, uploadId, false)
    } catch (error) {
      if (controller.signal.aborted) return

      fail(item.key, error)
    } finally {
      controllers.delete(item.key)
    }
  }

  /** Makes the working copy an image needs, the first time it is sent. */
  async function prepareCopy(item: UploadItem): Promise<void> {
    if (item.copyPrepared) return

    const maxPixels = await options.maxImagePixels()
    const copy = maxPixels === null ? null : await makeWorkingCopy(item.file, maxPixels)

    update(item.key, {
      copy,
      copyPrepared: true,
      total: item.file.size + (copy?.size ?? 0),
    })
  }

  /** Sends the working copy after its file; one the server will not take is left out. */
  async function sendCopy(key: number, signal: AbortSignal): Promise<void> {
    const item = find(key)

    if (!item?.copy) return

    try {
      await sendFile(item.copy, {
        uploadId: item.copyUploadId,
        signal,
        onStarted: (started) => update(key, { copyUploadId: started }),
        onProgress: (received) => update(key, { received: item.file.size + received }),
      })
    } catch (error) {
      if (!(error instanceof ApiError) || ![404, 413, 422].includes(error.status)) throw error

      dropCopy(key)
    }
  }

  /** Goes on without the working copy: the file is uploaded as it would be alone. */
  function dropCopy(key: number): void {
    const item = find(key)

    if (!item) return

    if (item.copyUploadId) void abandonUpload(item.copyUploadId).catch(() => {})

    update(key, {
      copy: null,
      copyUploadId: null,
      total: item.file.size,
      received: Math.min(item.received, item.file.size),
    })
  }

  async function finish(key: number, uploadId: string, allowDuplicate: boolean): Promise<void> {
    update(key, { state: 'adding' })

    const copyUploadId = find(key)?.copyUploadId
    const copy = copyUploadId ? { copy: copyUploadId } : {}

    try {
      const { asset } = options.replacing
        ? await operation<{ asset: Asset }>('assets.replace', {
            id: options.replacing,
            upload: uploadId,
            ...copy,
          })
        : await operation<{ asset: Asset }>('assets.create', {
            upload: uploadId,
            allowDuplicate,
            folder: find(key)?.folder ?? null,
            ...copy,
          })

      update(key, { state: 'done', uploadId: null, copy: null, copyUploadId: null })
      options.added(asset)
    } catch (error) {
      if (error instanceof ApiError && error.errors.copy) {
        dropCopy(key)
        await finish(key, uploadId, allowDuplicate)

        return
      }

      if (error instanceof ApiError && error.status === 409 && error.reason === 'duplicate') {
        const assetId = error.details.assetId

        update(key, {
          state: 'duplicate',
          duplicateOf: typeof assetId === 'string' ? assetId : null,
        })

        return
      }

      fail(key, error)
    }
  }

  function fail(key: number, error: unknown): void {
    const code = uploadError(error)
    // A refused file cannot succeed by sending it again; its upload is used up or useless.
    const refused = [
      'unsupported_type',
      'invalid_file',
      'kind_mismatch',
      'extension_not_allowed',
      'too_large',
    ].includes(code)

    const copyUploadId = find(key)?.copyUploadId

    if (refused && copyUploadId) void abandonUpload(copyUploadId).catch(() => {})

    update(key, {
      state: 'failed',
      error: code,
      ...(refused ? { uploadId: null, copyUploadId: null } : {}),
    })
  }

  /** Sends a failed file again, continuing its upload when the server kept it. */
  function retry(key: number): void {
    const item = find(key)

    if (item?.state !== 'failed') return

    update(key, { state: 'waiting', error: null, received: item.uploadId ? item.received : 0 })
    void run()
  }

  /** Stops a file and forgets it; its chunks go from the server too. */
  function remove(key: number): void {
    const item = find(key)

    controllers.get(key)?.abort()
    items.value = items.value.filter((other) => other.key !== key)

    if (item?.uploadId && item.state !== 'done') void abandonUpload(item.uploadId).catch(() => {})
    if (item?.copyUploadId) void abandonUpload(item.copyUploadId).catch(() => {})
  }

  /** Uses the asset a duplicate file already is, and drops the file. */
  async function useExisting(key: number): Promise<void> {
    const item = find(key)

    if (!item?.duplicateOf) return

    try {
      const { asset } = await operation<{ asset: Asset }>('assets.get', { id: item.duplicateOf })

      remove(key)
      options.added(asset)
    } catch (error) {
      fail(key, error)
    }
  }

  /** Adds a duplicate file as an asset of its own. */
  async function keepBoth(key: number): Promise<void> {
    const item = find(key)

    if (item?.uploadId) await finish(key, item.uploadId, true)
  }

  /** Forgets the files that are done. */
  function clearDone(): void {
    items.value = items.value.filter((item) => item.state !== 'done')
  }

  return { items, add, retry, remove, useExisting, keepBoth, clearDone }
}
