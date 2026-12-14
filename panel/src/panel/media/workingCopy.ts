import { fileStem } from './assets'

/** The widest working copy the server accepts, which is also its widest derived size. */
export const WORKING_COPY_MAX_WIDTH = 2560

/** The quality working copies are written in as JPEG. */
export const WORKING_COPY_QUALITY = 0.9

export type WorkingCopyType = 'image/jpeg' | 'image/png'

/** What each image type the browser can reduce becomes: JPEG only when it cannot be transparent. */
const OUTPUT_TYPES: Readonly<Record<string, WorkingCopyType>> = {
  'image/jpeg': 'image/jpeg',
  'image/png': 'image/png',
  'image/gif': 'image/png',
  'image/webp': 'image/png',
  'image/avif': 'image/png',
}

/** The type of the working copy of an image; null for one that has none, such as an SVG. */
export function workingCopyType(sourceType: string): WorkingCopyType | null {
  return OUTPUT_TYPES[sourceType] ?? null
}

/** Whether an image has more pixels than the server can process. */
export function needsWorkingCopy(width: number, height: number, maxPixels: number): boolean {
  return width * height > maxPixels
}

/**
 * The size of an image's working copy: its proportions, at most 2560 pixels
 * wide, and no more pixels than the server can process.
 */
export function workingCopySize(
  width: number,
  height: number,
  maxPixels: number,
): { width: number; height: number } {
  const scale = Math.min(1, WORKING_COPY_MAX_WIDTH / width, Math.sqrt(maxPixels / (width * height)))
  const copyWidth = Math.max(1, Math.floor(width * scale))
  const exactHeight = (height * copyWidth) / width
  const rounded = Math.max(1, Math.round(exactHeight))

  return {
    width: copyWidth,
    height: copyWidth * rounded > maxPixels ? Math.max(1, Math.floor(exactHeight)) : rounded,
  }
}

/** The file name of a working copy, with the extension of its type. */
export function workingCopyName(name: string, type: WorkingCopyType): string {
  return `${fileStem(name)}.${type === 'image/png' ? 'png' : 'jpg'}`
}
