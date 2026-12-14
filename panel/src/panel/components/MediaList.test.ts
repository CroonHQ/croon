import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import type { Asset } from '../media/types'
import MediaList from './MediaList.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

function asset(changes: Partial<Asset>): Asset {
  return {
    id: 'a',
    kind: 'image',
    mime: 'image/webp',
    size: 2_200_000,
    name: 'hero.webp',
    file: 'hero.webp',
    url: 'media/hero.webp',
    thumbnail: null,
    width: 1920,
    height: 1200,
    focalPoint: null,
    alt: {},
    title: {},
    formats: [],
    maxDerivedWidth: null,
    folder: null,
    sample: false,
    createdAt: '2026-12-01T10:00:00Z',
    updatedAt: '2026-12-01T10:00:00Z',
    ...changes,
  }
}

function mount(assets: Asset[], props: Record<string, unknown> = {}) {
  const root = document.createElement('div')
  app = createApp({
    render: () => h(MediaList, { assets, primaryLocale: 'en', ...props }),
  })
  app.use(i18n).mount(root)

  return root
}

/** The text of each cell of a row, by column header. */
function row(root: Element, index: number): Record<string, string> {
  const headers = [...root.querySelectorAll('thead th')].map((th) => th.textContent?.trim() ?? '')
  const cells = [...root.querySelectorAll(`tbody tr:nth-child(${index + 1}) td`)].slice(
    -headers.length,
  )

  return Object.fromEntries(
    headers.map((header, at) => [header, cells[at]?.textContent?.trim() ?? '']),
  )
}

describe('the media list', () => {
  it('shows each file’s type, dimensions, weight, and alt text', () => {
    const root = mount([
      asset({ id: 'a', alt: { en: 'The panel', ca: 'El panell' } }),
      asset({ id: 'b', name: 'missing.png', file: 'missing.png', alt: { ca: 'Només en català' } }),
      asset({
        id: 'c',
        kind: 'video',
        name: 'loop.mp4',
        file: 'loop.mp4',
        size: 3_100_000,
        width: null,
        height: null,
      }),
    ])

    expect(row(root, 0)).toMatchObject({
      Name: 'hero.webp',
      Type: 'WEBP',
      Dimensions: '1920 × 1200',
      'Alt text': 'The panel',
    })
    expect(row(root, 0).Size).toMatch(/2[.,]1 MB/)
    expect(row(root, 1)['Alt text']).toBe('No alt text')
    expect(row(root, 2)).toMatchObject({
      Type: 'MP4',
      Dimensions: '–No value',
      'Alt text': '–No value',
    })
    expect(root.querySelector('thead')?.textContent).not.toContain('Folder')
  })

  it('names each file’s folder while a search covers the library', () => {
    const root = mount([asset({ folder: 'f1' })], {
      folderName: (id: string | null) => (id === 'f1' ? 'Screens' : 'Media library'),
    })

    expect(row(root, 0).Folder).toBe('Screens')
  })

  it('opens a file from its name, and ticks and drags files to manage them', () => {
    const onOpen = vi.fn()
    const onDrag = vi.fn()
    const root = mount([asset({})], { manage: true, onOpen, onDrag })
    const line = root.querySelector('tbody tr')

    root.querySelector<HTMLButtonElement>('tbody button')?.click()
    line?.dispatchEvent(new Event('dragstart'))

    expect(onOpen).toHaveBeenCalledOnce()
    expect(onDrag).toHaveBeenCalledOnce()
    expect(root.querySelector('tbody input[type="checkbox"]')).not.toBeNull()
  })

  it('sorts by the name, type, size, alt text, and upload date headers', () => {
    const onSort = vi.fn()
    const root = mount([asset({})], { 'onUpdate:sort': onSort })
    const sortable = [...root.querySelectorAll('thead th')]
      .filter((th) => th.querySelector('button'))
      .map((th) => th.textContent?.trim())

    expect(sortable).toEqual(['Name', 'Type', 'Size', 'Alt text', 'Uploaded'])

    root.querySelectorAll<HTMLButtonElement>('thead th button')[2]?.click()

    expect(onSort).toHaveBeenCalledWith({ key: 'size', descending: false })
  })
})
