/**
 * Content a spec sets up for itself through the admin API, quicker than
 * through the panel (which the specs that test it do), so that each spec
 * runs on a fresh installation (`test.ts`) without depending on another.
 */
import { deflateSync } from 'node:zlib'
import type { APIRequestContext } from '@playwright/test'
import { TEST_PASSWORD } from './installation.ts'

/** Signs Ada in on the request context, whose later requests carry her session. */
export async function signInAsAda(request: APIRequestContext): Promise<void> {
  const response = await request.post('/api/auth/login', {
    data: { email: 'ada@example.com', password: TEST_PASSWORD },
  })

  if (!response.ok()) {
    throw new Error(`Ada could not sign in: ${await response.text()}`)
  }
}

/** Runs an admin API operation with the request context's session. */
export async function operation<T>(
  request: APIRequestContext,
  name: string,
  input: object = {},
): Promise<T> {
  const response = await request.post(`/api/admin/${name}`, { data: input })

  if (!response.ok()) {
    throw new Error(`${name}: ${await response.text()}`)
  }

  return (await response.json()) as T
}

/**
 * The Books collection that the builder's tests build (`builder.spec.ts`):
 * Name, Pages, Isbn, and Year, listed by Name, Year, and Isbn, with Dune in it.
 */
export async function createBooks(request: APIRequestContext): Promise<void> {
  await signInAsAda(request)
  const { model } = await operation<{ model: { id: string } }>(request, 'models.create', {
    apiKey: 'books',
    kind: 'collection',
    label: 'Books',
  })
  const ids: Record<string, string> = {}

  for (const [apiKey, type, label] of [
    ['name', 'text', 'Name'],
    ['pages', 'number', 'Pages'],
    ['isbn', 'text', 'Isbn'],
    ['year', 'number', 'Year'],
  ] as const) {
    const { field } = await operation<{ field: { id: string } }>(request, 'fields.create', {
      modelId: model.id,
      apiKey,
      type,
      label,
    })
    ids[apiKey] = field.id
  }

  await operation(request, 'models.update', {
    id: model.id,
    listColumns: { fields: [ids.year, ids.isbn], status: false },
  })
  await operation(request, 'records.create', {
    modelId: model.id,
    values: { name: 'Dune', pages: 412, isbn: '978-0441013593', year: 1965 },
  })
}

/**
 * Adds Català as the primary public language, before the installation's
 * English, as the builder's tests leave those two (`builder.spec.ts`).
 */
export async function addCatalan(request: APIRequestContext): Promise<void> {
  await signInAsAda(request)
  const { locales } = await operation<{ locales: { code: string; name: string }[] }>(
    request,
    'schema.get',
  )
  await operation(request, 'locales.update', {
    locales: [{ code: 'ca', name: 'Català' }, ...locales].map((locale) => ({
      ...locale,
      status: 'public',
    })),
  })
}

/** CRC-32 of PNG chunks. */
function crc32(bytes: Buffer): number {
  let crc = ~0

  for (const byte of bytes) {
    crc ^= byte

    for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (0xedb88320 & -(crc & 1))
  }

  return ~crc >>> 0
}

/**
 * A PNG of `width` × `height` with a vertical gradient between two colours,
 * so each test image is a different file.
 */
export function png(width: number, height: number, top: number[], bottom: number[]): Buffer {
  const chunk = (type: string, data: Buffer): Buffer => {
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data])
    const length = Buffer.alloc(4)
    const crc = Buffer.alloc(4)
    length.writeUInt32BE(data.length)
    crc.writeUInt32BE(crc32(body))

    return Buffer.concat([length, body, crc])
  }
  const header = Buffer.alloc(13)
  header.writeUInt32BE(width, 0)
  header.writeUInt32BE(height, 4)
  header.set([8, 2, 0, 0, 0], 8)
  const rows = Buffer.alloc((width * 3 + 1) * height)

  for (let y = 0; y < height; y++) {
    const offset = y * (width * 3 + 1)
    const mix = (index: number) =>
      Math.round((top[index] ?? 0) + (((bottom[index] ?? 0) - (top[index] ?? 0)) * y) / height)

    for (let x = 0; x < width; x++) rows.set([mix(0), mix(1), mix(2)], offset + 1 + x * 3)
  }

  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', header),
    chunk('IDAT', deflateSync(rows)),
    chunk('IEND', Buffer.alloc(0)),
  ])
}

/** An 800 × 450 photo, large enough for the panel's derived sizes. */
const PHOTO = png(800, 450, [40, 120, 200], [10, 40, 90])

/** Uploads a photo to the media library, as the panel does, and returns its asset's ID. */
export async function uploadPhoto(request: APIRequestContext, name: string): Promise<string> {
  await signInAsAda(request)
  const started = await request.post('/api/admin/uploads', {
    data: { name, size: PHOTO.length },
  })

  if (!started.ok()) {
    throw new Error(`The upload did not start: ${await started.text()}`)
  }

  const { upload } = (await started.json()) as { upload: { id: string } }
  const chunk = await request.post(`/api/admin/uploads/${upload.id}`, {
    multipart: {
      offset: '0',
      chunk: { name: 'blob', mimeType: 'application/octet-stream', buffer: PHOTO },
    },
  })

  if (!chunk.ok()) {
    throw new Error(`The photo was refused: ${await chunk.text()}`)
  }

  const { asset } = await operation<{ asset: { id: string } }>(request, 'assets.create', {
    upload: upload.id,
  })

  return asset.id
}
