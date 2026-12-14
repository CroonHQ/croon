import { describe, expect, it } from 'vitest'
import {
  acceptFor,
  chunkRanges,
  differsFromRatio,
  fieldExtensions,
  fieldKinds,
  fileStem,
  focalPointAt,
  formatBytes,
  hasDerivedSizes,
  nudgeFocalPoint,
  previewPath,
  parseExtensions,
  previewSrcset,
  refusedTypesFor,
  refusesExtension,
  refusesFile,
  usageCount,
  variantPath,
} from './assets'

const photo = {
  id: '019a8b7c-0000-7000-8000-000000000000',
  file: 'sunset-mon.jpg',
  url: 'media/019a8b7c-0000-7000-8000-000000000000/r3/sunset-mon.jpg',
  maxDerivedWidth: 640,
  formats: ['webp', 'jpg'],
}

describe('fields that refuse SVG', () => {
  it('refuses SVG images only when the field says so and takes images', () => {
    expect(refusedTypesFor({ settings: { kinds: ['image'], svg: false } })).toEqual([
      'image/svg+xml',
    ])
    expect(refusedTypesFor({ settings: { svg: false } })).toEqual(['image/svg+xml'])
    expect(refusedTypesFor({ settings: { kinds: ['image'] } })).toEqual([])
    expect(refusedTypesFor({ settings: { kinds: ['document'], svg: false } })).toEqual([])
  })

  it('judges a chosen file by its type, or by its extension without one', () => {
    const refused = ['image/svg+xml']

    expect(refusesFile({ name: 'logo.svg', type: 'image/svg+xml' }, refused)).toBe(true)
    expect(refusesFile({ name: 'LOGO.SVG', type: '' }, refused)).toBe(true)
    expect(refusesFile({ name: 'photo.jpg', type: 'image/jpeg' }, refused)).toBe(false)
    expect(refusesFile({ name: 'logo.svg', type: 'image/svg+xml' }, [])).toBe(false)
  })
})

describe('fields that take only some extensions', () => {
  it('reads a typed list, without dots, each once', () => {
    expect(parseExtensions(' .VTT, srt;vtt  glb ')).toEqual(['vtt', 'srt', 'glb'])
    expect(parseExtensions(' , ')).toEqual([])
    expect(fieldExtensions({ settings: { extensions: ['vtt'] } })).toEqual(['vtt'])
    expect(fieldExtensions({ settings: {} })).toEqual([])
  })

  it('judges a chosen file by its extension, however it is written', () => {
    expect(refusesExtension({ name: 'Talk.VTT' }, ['vtt'])).toBe(false)
    expect(refusesExtension({ name: 'photo.jpeg' }, ['jpg'])).toBe(false)
    expect(refusesExtension({ name: 'photo.png' }, ['jpg'])).toBe(true)
    expect(refusesExtension({ name: 'README' }, ['vtt'])).toBe(true)
    expect(refusesExtension({ name: 'photo.png' }, [])).toBe(false)
  })

  it('offers those files in the chooser, and any file where files of any type are taken', () => {
    expect(acceptFor(['document'], [], ['vtt', 'srt'])).toBe('.vtt,.srt')
    expect(acceptFor(['image'], [], ['jpg'])).toBe('.jpg,.jpeg')
    expect(acceptFor(['image', 'file'])).toBe('')
  })
})

describe('focal points and usage', () => {
  it('offers a focal point only for images the server makes sizes of', () => {
    expect(hasDerivedSizes({ kind: 'image', formats: ['webp', 'jpeg'] })).toBe(true)
    // An SVG, or an image the server cannot process, is served as uploaded.
    expect(hasDerivedSizes({ kind: 'image', formats: [] })).toBe(false)
    expect(hasDerivedSizes({ kind: 'document', formats: [] })).toBe(false)
  })

  it('counts the records and the settings that use an asset', () => {
    expect(usageCount({ total: 0, settings: ['seo.favicon'] })).toBe(1)
    expect(usageCount({ total: 60, settings: [] })).toBe(60)
    expect(usageCount({ total: 2, settings: ['seo.favicon', 'seo.locales.ca.image'] })).toBe(4)
    expect(usageCount({ total: 0, settings: [] })).toBe(0)
  })
})

describe('media helpers', () => {
  it('splits a file into chunks, resuming after what arrived', () => {
    expect(chunkRanges(5, 2)).toEqual([
      { start: 0, end: 2 },
      { start: 2, end: 4 },
      { start: 4, end: 5 },
    ])
    expect(chunkRanges(5, 2, 4)).toEqual([{ start: 4, end: 5 }])
    expect(chunkRanges(5, 2, 5)).toEqual([])
    expect(chunkRanges(0, 2)).toEqual([])
  })

  it('names derived sizes as the server makes them, with the revision', () => {
    expect(fileStem('sunset-mon.jpg')).toBe('sunset-mon')
    expect(fileStem('README')).toBe('README')
    expect(variantPath(photo, 320, 'webp')).toBe(
      'media/019a8b7c-0000-7000-8000-000000000000/r3/w320/sunset-mon.webp',
    )
  })

  it('offers the derived widths in its first format', () => {
    expect(previewSrcset(photo)).toBe(
      [160, 320, 640]
        .map(
          (width) =>
            `/media/019a8b7c-0000-7000-8000-000000000000/r3/w${width}/sunset-mon.webp ${width}w`,
        )
        .join(', '),
    )
    expect(previewSrcset(photo, 320)?.split(', ')).toHaveLength(2)
    expect(previewSrcset({ ...photo, formats: [] })).toBeNull()
    expect(previewSrcset({ ...photo, maxDerivedWidth: null })).toBeNull()
  })

  it('places the focal point where the image was clicked, inside it', () => {
    const rect = { left: 10, top: 20, width: 200, height: 100 }

    expect(focalPointAt(rect, 60, 45)).toEqual({ x: 0.25, y: 0.25 })
    expect(focalPointAt(rect, 500, -5)).toEqual({ x: 1, y: 0 })
  })

  it('nudges the focal point with the arrow keys, from the centre at first', () => {
    expect(nudgeFocalPoint(null, 'ArrowRight')).toEqual({ x: 0.55, y: 0.5 })
    expect(nudgeFocalPoint({ x: 0.2, y: 0.98 }, 'ArrowDown')).toEqual({ x: 0.2, y: 1 })
    expect(nudgeFocalPoint({ x: 0.2, y: 0.5 }, 'ArrowLeft', true)).toEqual({ x: 0.19, y: 0.5 })
    expect(nudgeFocalPoint({ x: 0.2, y: 0.5 }, 'Enter')).toBeNull()
  })

  it('reads the kinds a field accepts, images by default', () => {
    expect(fieldKinds({ settings: {} })).toEqual(['image'])
    expect(fieldKinds({ settings: { kinds: ['document', 'image'] } })).toEqual([
      'image',
      'document',
    ])
    expect(acceptFor(['video'])).toBe('video/mp4,video/webm')
    expect(acceptFor(['image'])).toContain('image/svg+xml')
    expect(acceptFor(['image'], ['image/svg+xml'])).toBe(
      'image/jpeg,image/png,image/gif,image/webp,image/avif',
    )
  })

  it('writes sizes for people', () => {
    expect(formatBytes(850, 'en')).toBe('850 B')
    expect(formatBytes(3_565_158, 'en')).toBe('3.4 MB')
    expect(formatBytes(12_582_912, 'en')).toBe('12 MB')
    expect(formatBytes(3_565_158, 'fr')).toBe('3,4 Mo')
    expect(formatBytes(850, 'fr-CA')).toBe('850 o')
  })

  it('tells images of other proportions apart, within 2 %', () => {
    expect(differsFromRatio({ width: 1600, height: 900 }, '16:9')).toBe(false)
    expect(differsFromRatio({ width: 1600, height: 910 }, '16:9')).toBe(false)
    expect(differsFromRatio({ width: 1000, height: 1000 }, '16:9')).toBe(true)
    expect(differsFromRatio({ width: 1000, height: 1000 }, undefined)).toBe(false)
    expect(differsFromRatio({ width: null, height: null }, '1:1')).toBe(false)
  })

  it('previews a record with a square crop, or its thumbnail when none is made', () => {
    expect(previewPath({ ...photo, thumbnail: 'thumb.webp' })).toBe(
      'media/019a8b7c-0000-7000-8000-000000000000/r3/w160-1x1/sunset-mon.webp',
    )
    expect(previewPath({ ...photo, maxDerivedWidth: null, thumbnail: 'small.jpg' })).toBe(
      'small.jpg',
    )
    expect(previewPath({ ...photo, formats: [], thumbnail: null })).toBeNull()
  })
})
