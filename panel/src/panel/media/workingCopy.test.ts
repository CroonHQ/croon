import { describe, expect, it } from 'vitest'
import {
  needsWorkingCopy,
  WORKING_COPY_MAX_WIDTH,
  workingCopyName,
  workingCopySize,
  workingCopyType,
} from './workingCopy'

describe('working copies', () => {
  it('asks for a copy only above the pixels the server can process', () => {
    expect(needsWorkingCopy(4000, 3000, 12_000_000)).toBe(false)
    expect(needsWorkingCopy(4001, 3000, 12_000_000)).toBe(true)
  })

  it('keeps JPEG for opaque sources and PNG for types that can be transparent', () => {
    expect(workingCopyType('image/jpeg')).toBe('image/jpeg')

    for (const type of ['image/png', 'image/gif', 'image/webp', 'image/avif']) {
      expect(workingCopyType(type)).toBe('image/png')
    }
  })

  it('makes no copy of what has no pixels to reduce', () => {
    expect(workingCopyType('image/svg+xml')).toBeNull()
    expect(workingCopyType('')).toBeNull()
  })

  it('reduces an image to the widest copy, keeping its proportions', () => {
    expect(workingCopySize(10_000, 6000, 50_000_000)).toEqual({ width: 2560, height: 1536 })
  })

  it('reduces a tall image further, to what the server can process', () => {
    const size = workingCopySize(3000, 30_000, 12_000_000)

    expect(size.width).toBeLessThan(WORKING_COPY_MAX_WIDTH)
    expect(size.width * size.height).toBeLessThanOrEqual(12_000_000)
    expect(size.height / size.width).toBeCloseTo(10, 1)
  })

  it('always makes a copy narrower than an image over the limit', () => {
    const size = workingCopySize(2000, 30_000, 50_000_000)

    expect(size.width).toBeLessThan(2000)
    expect(size.width * size.height).toBeLessThanOrEqual(50_000_000)
  })

  it('names a copy after the file, with the extension of its type', () => {
    expect(workingCopyName('Sunset.final.webp', 'image/png')).toBe('Sunset.final.png')
    expect(workingCopyName('photo.jpeg', 'image/jpeg')).toBe('photo.jpg')
  })
})
