import { ApiError, api, sendForm } from '../../shared/api'
import { chunkRanges } from './assets'
import {
  needsWorkingCopy,
  WORKING_COPY_QUALITY,
  workingCopyName,
  workingCopySize,
  workingCopyType,
} from './workingCopy'

/** An upload as the server reports it: how much of the file arrived. */
export interface UploadStatus {
  id: string
  name: string
  size: number
  received: number
}

interface UploadAnswer {
  upload: UploadStatus
  chunkBytes: number
}

/**
 * Sends a file in chunks of the size the server asks for, each one request
 * (`POST /api/admin/uploads/{id}`), and returns the upload's ID for
 * `assets.create` or `assets.replace`. With `uploadId`, it asks how much
 * arrived and continues from there, so a retry after a lost connection
 * sends only the rest; an upload the server no longer has starts again.
 * `onStarted` gets the upload's ID as soon as it exists, so a file
 * interrupted halfway can continue; `onProgress` gets the bytes received so
 * far. `purpose` uploads an export package (`package`, for those who manage
 * the schema) or a backup (`backup`, for those who manage the project),
 * which may be larger than the media library's limit, and which only
 * `packages.upload` and `backups.upload` take.
 */
export async function sendFile(
  file: File,
  options: {
    uploadId?: string | null
    onStarted?: (uploadId: string) => void
    onProgress?: (received: number) => void
    signal?: AbortSignal
    purpose?: 'package' | 'backup'
  } = {},
): Promise<string> {
  const { signal, onStarted, onProgress } = options
  const started =
    (options.uploadId ? await resumedUpload(options.uploadId, signal) : null) ??
    (await api<UploadAnswer>('/admin/uploads', {
      method: 'POST',
      body: JSON.stringify({
        name: file.name,
        size: file.size,
        ...(options.purpose ? { purpose: options.purpose } : {}),
      }),
      signal,
    }))
  const id = started.upload.id

  onStarted?.(id)
  onProgress?.(started.upload.received)

  for (const range of chunkRanges(file.size, started.chunkBytes, started.upload.received)) {
    const form = new FormData()

    form.append('offset', String(range.start))
    form.append('chunk', file.slice(range.start, range.end), 'chunk')

    const answer = await sendForm<UploadAnswer>(`/admin/uploads/${id}`, form, signal)

    onProgress?.(answer.upload.received)
  }

  return id
}

/** How far an upload got; null when the server no longer has it, as after a day unfinished. */
async function resumedUpload(id: string, signal?: AbortSignal): Promise<UploadAnswer | null> {
  try {
    return await api<UploadAnswer>(`/admin/uploads/${id}`, { signal })
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) return null

    throw error
  }
}

/** An image's width and height as it shows, read without keeping its pixels. */
function imageSize(file: File): Promise<{ width: number; height: number }> {
  const url = URL.createObjectURL(file)
  const image = new Image()

  return new Promise<{ width: number; height: number }>((resolve, reject) => {
    image.onload = () => resolve({ width: image.naturalWidth, height: image.naturalHeight })
    image.onerror = () => reject(new Error('The image could not be read.'))
    image.src = url
  }).finally(() => URL.revokeObjectURL(url))
}

/**
 * A reduced copy of an image with more pixels than the server can process,
 * the right way up, from which the server makes its derived sizes. Null when
 * it needs none, or when this browser cannot make one (out of memory, or a
 * format it does not read): the image is then uploaded by itself.
 */
export async function makeWorkingCopy(file: File, maxPixels: number): Promise<File | null> {
  const type = workingCopyType(file.type)

  if (type === null) return null

  try {
    const { width, height } = await imageSize(file)

    if (!needsWorkingCopy(width, height, maxPixels)) return null

    const size = workingCopySize(width, height, maxPixels)
    const canvas = document.createElement('canvas')

    canvas.width = size.width
    canvas.height = size.height

    const context = canvas.getContext('2d')

    if (context === null) return null

    const bitmap = await createImageBitmap(file, {
      imageOrientation: 'from-image',
      resizeWidth: size.width,
      resizeHeight: size.height,
      resizeQuality: 'high',
    })

    context.drawImage(bitmap, 0, 0, size.width, size.height)
    bitmap.close()

    const blob = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob(resolve, type, WORKING_COPY_QUALITY)
    })

    return blob?.type === type ? new File([blob], workingCopyName(file.name, type), { type }) : null
  } catch {
    return null
  }
}

/** Gives up an upload, so its chunks do not wait a day to be removed. */
export async function abandonUpload(id: string): Promise<void> {
  await api<undefined>(`/admin/uploads/${id}`, { method: 'DELETE' })
}
