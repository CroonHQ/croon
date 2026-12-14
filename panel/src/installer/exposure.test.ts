import { afterEach, describe, expect, it, vi } from 'vitest'
import { findExposedPaths } from './exposure'

const paths = [
  { path: 'storage/probe.txt', marker: 'probe' },
  { path: 'src/App.php', marker: 'namespace' },
]

describe('findExposedPaths', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('reports paths served with their real content', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) =>
        url.endsWith('probe.txt')
          ? new Response('the probe file')
          : new Response('Forbidden', { status: 403 }),
      ),
    )

    await expect(findExposedPaths('/cms', paths)).resolves.toEqual(['storage/probe.txt'])
    expect(fetch).toHaveBeenCalledWith('/cms/storage/probe.txt', { cache: 'no-store' })
  })

  it('ignores error pages answered with HTTP 200', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<h1>Not found</h1>')),
    )

    await expect(findExposedPaths('', paths)).resolves.toEqual([])
  })

  it('treats network failures as not exposed', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        throw new TypeError('offline')
      }),
    )

    await expect(findExposedPaths('', paths)).resolves.toEqual([])
  })
})
