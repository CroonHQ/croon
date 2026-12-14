import { config } from '../../shared/config'
import type { Field } from '../schema/types'
import { ASSET_KINDS, type Asset, type AssetKind, type AssetUsage, type FocalPoint } from './types'

/** Widths of derived images, as the server allows them (`Variant::WIDTHS`). */
export const VARIANT_WIDTHS = [160, 320, 640, 960, 1280, 1920, 2560] as const

/** The URL of a path from the installation's root, such as an asset's `url`. */
export function mediaUrl(path: string): string {
  return `${config.baseUrl}/${path}`
}

/** A file name without its extension, as derived images keep it. */
export function fileStem(file: string): string {
  const dot = file.lastIndexOf('.')

  return dot > 0 ? file.slice(0, dot) : file
}

/** The revision an asset's URL carries in its path (`r3/`), which derived paths repeat. */
function revision(url: string): string {
  return /\/r(\d+)\//.exec(url)?.[1] ?? '1'
}

/** The path of a derived width of an image, in a format it is made in. */
export function variantPath(
  asset: Pick<Asset, 'id' | 'file' | 'url'>,
  width: number,
  format: string,
): string {
  return `media/${asset.id}/r${revision(asset.url)}/w${width}/${fileStem(asset.file)}.${format}`
}

/**
 * A `srcset` of an image's derived widths (up to `maxWidth`), in its first
 * format, so the browser picks the size the screen needs;
 * null when the server makes none for it.
 */
export function previewSrcset(
  asset: Pick<Asset, 'id' | 'file' | 'url' | 'maxDerivedWidth' | 'formats'>,
  maxWidth = Infinity,
): string | null {
  const format = asset.formats[0]
  const widths = VARIANT_WIDTHS.filter(
    (width) => width <= (asset.maxDerivedWidth ?? 0) && width <= maxWidth,
  )

  if (format === undefined || widths.length === 0) return null

  return widths
    .map((width) => `${mediaUrl(variantPath(asset, width, format))} ${width}w`)
    .join(', ')
}

/** The width of the square crops shown next to records, the smallest derived size. */
export const PREVIEW_WIDTH = VARIANT_WIDTHS[0]

/**
 * A small square crop of an image around its focal point, as records show
 * it in lists and pickers (`w160-1x1`); its thumbnail or file when the
 * server makes no such size for it (too small, or a type it cannot
 * process), framed by the page instead; null for an asset without one.
 */
export function previewPath(
  asset: Pick<Asset, 'id' | 'file' | 'url' | 'maxDerivedWidth' | 'formats' | 'thumbnail'>,
): string | null {
  const format = asset.formats[0]

  if (format !== undefined && (asset.maxDerivedWidth ?? 0) >= PREVIEW_WIDTH) {
    return `media/${asset.id}/r${revision(asset.url)}/w${PREVIEW_WIDTH}-1x1/${fileStem(asset.file)}.${format}`
  }

  return asset.thumbnail
}

/** Byte ranges to send a file in, from `from` (bytes already received) to its end. */
export function chunkRanges(
  size: number,
  chunkBytes: number,
  from = 0,
): { start: number; end: number }[] {
  const ranges: { start: number; end: number }[] = []

  for (let start = Math.max(0, from); start < size; start += chunkBytes) {
    ranges.push({ start, end: Math.min(size, start + chunkBytes) })
  }

  return ranges
}

const BYTE_UNITS = ['B', 'KB', 'MB', 'GB'] as const
const OCTET_UNITS = ['o', 'ko', 'Mo', 'Go'] as const

/**
 * A file size for people: `850 B`, `12 KB`, `3.4 MB`, `1.2 GB`. French
 * counts in octets: `850 o`, `12 ko`, `3,4 Mo`, `1,2 Go`.
 */
export function formatBytes(bytes: number, locale?: string): string {
  const units = locale?.split('-')[0] === 'fr' ? OCTET_UNITS : BYTE_UNITS
  let value = bytes
  let unit = 0

  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit++
  }

  const digits = unit === 0 || value >= 10 ? 0 : 1

  return `${value.toLocaleString(locale, { maximumFractionDigits: digits })} ${units[unit]}`
}

function clamp(value: number): number {
  return Math.round(Math.min(1, Math.max(0, value)) * 10000) / 10000
}

/**
 * Whether the server makes cropped sizes of an asset, the only place its
 * focal point matters: images it can process have `formats`, while SVGs
 * and images it cannot process are served only as uploaded.
 */
export function hasDerivedSizes(asset: Pick<Asset, 'kind' | 'formats'>): boolean {
  return asset.kind === 'image' && asset.formats.length > 0
}

/**
 * How many places use an asset, as the drawer counts them: the records
 * that hold it (all of them, also those not listed) and the project
 * settings, such as the SEO favicon.
 */
export function usageCount(usage: Pick<AssetUsage, 'total' | 'settings'>): number {
  return usage.total + usage.settings.length
}

/** The focal point where an image drawn in `rect` was clicked. */
export function focalPointAt(
  rect: { left: number; top: number; width: number; height: number },
  clientX: number,
  clientY: number,
): FocalPoint {
  return {
    x: clamp(rect.width > 0 ? (clientX - rect.left) / rect.width : 0.5),
    y: clamp(rect.height > 0 ? (clientY - rect.top) / rect.height : 0.5),
  }
}

/**
 * The focal point moved by an arrow key (a step of 5 %, or 1 % with
 * `fine`); null for any other key. Without one yet, it starts at the centre.
 */
export function nudgeFocalPoint(
  point: FocalPoint | null,
  key: string,
  fine = false,
): FocalPoint | null {
  const step = fine ? 0.01 : 0.05
  const { x, y } = point ?? { x: 0.5, y: 0.5 }
  const moves: Record<string, [number, number]> = {
    ArrowLeft: [-step, 0],
    ArrowRight: [step, 0],
    ArrowUp: [0, -step],
    ArrowDown: [0, step],
  }
  const move = moves[key]

  return move ? { x: clamp(x + move[0]), y: clamp(y + move[1]) } : null
}

/** The kinds of asset a media field accepts; images when its settings name none. */
export function fieldKinds(field: Pick<Field, 'settings'>): AssetKind[] {
  const kinds = field.settings.kinds

  return Array.isArray(kinds) && kinds.length > 0
    ? ASSET_KINDS.filter((kind) => kinds.includes(kind))
    : ['image']
}

/** The media type of SVG images, which some fields refuse. */
export const SVG_TYPE = 'image/svg+xml'

/**
 * The media types a media field refuses within its kinds: SVG images when
 * its settings say `svg: false` and it takes images, as the server's rules
 * for it do; none otherwise.
 */
export function refusedTypesFor(field: Pick<Field, 'settings'>): string[] {
  return field.settings.svg === false && fieldKinds(field).includes('image') ? [SVG_TYPE] : []
}

/**
 * Whether a file chosen for a field is of a type it refuses, judged by its
 * media type, or by its extension where the browser gives none, before it
 * is sent; the server judges it again by its content.
 */
export function refusesFile(
  file: Pick<File, 'name' | 'type'>,
  refusedTypes: readonly string[],
): boolean {
  const type = file.type || (/\.svgz?$/i.test(file.name) ? SVG_TYPE : '')

  return refusedTypes.includes(type)
}

/** Extensions written in more than one way, as the server keeps them (`FileTypes::ALIASES`). */
const EXTENSION_ALIASES: Record<string, string> = {
  jpeg: 'jpg',
  m4v: 'mp4',
  m4b: 'm4a',
  oga: 'ogg',
}

/** A file name's extension, in lower case and without its dot; empty when it has none. */
export function fileExtension(name: string): string {
  return /\.([a-z0-9]+)$/i.exec(name)?.[1]?.toLowerCase() ?? ''
}

/** Extensions typed as a list (`.vtt, SRT`), without dots, each once. */
export function parseExtensions(text: string): string[] {
  const extensions = text
    .toLowerCase()
    .split(/[\s,;]+/)
    .map((item) => item.replace(/^\.+/, ''))
    .filter((item) => item !== '')

  return [...new Set(extensions)]
}

/** The only extensions a media field accepts; empty when it accepts any. */
export function fieldExtensions(field: Pick<Field, 'settings'>): string[] {
  const extensions = field.settings.extensions

  return Array.isArray(extensions)
    ? extensions.filter((item): item is string => typeof item === 'string')
    : []
}

/**
 * Whether a file chosen for a field has an extension it does not take
 * (any when `extensions` is empty), before it is sent; the server judges
 * the extension it is stored with.
 */
export function refusesExtension(file: Pick<File, 'name'>, extensions: readonly string[]): boolean {
  const extension = fileExtension(file.name)

  return extensions.length > 0 && !extensions.includes(EXTENSION_ALIASES[extension] ?? extension)
}

const ACCEPT: Record<Exclude<AssetKind, 'file'>, string> = {
  image: 'image/jpeg,image/png,image/gif,image/webp,image/avif,image/svg+xml',
  video: 'video/mp4,video/webm',
  audio: 'audio/mpeg,audio/mp4,audio/ogg,.m4a',
  document:
    '.pdf,.txt,.csv,.docx,.xlsx,.pptx,.docm,.xlsm,.pptm,.odt,.ods,.odp,.zip,.vtt,.srt,application/pdf,text/plain,text/csv,application/zip',
}

/**
 * What a file input offers: files with the extensions a field takes, or
 * of these kinds, without the media types it refuses (an SEO image is
 * never an SVG); anything (an empty text) when files of any type do. Only a hint for the
 * browser's chooser: the server judges each file by its content.
 */
export function acceptFor(
  kinds: readonly AssetKind[],
  refusedTypes: readonly string[] = [],
  extensions: readonly string[] = [],
): string {
  if (extensions.length > 0) {
    const aliases = Object.entries(EXTENSION_ALIASES)
      .filter(([, extension]) => extensions.includes(extension))
      .map(([alias]) => alias)

    return [...extensions, ...aliases].map((extension) => `.${extension}`).join(',')
  }

  if (kinds.includes('file')) return ''

  return kinds
    .flatMap((kind) => (kind === 'file' ? [] : ACCEPT[kind].split(',')))
    .filter((type) => !refusedTypes.includes(type))
    .join(',')
}

/**
 * Whether an image's proportions differ from a ratio such as `16:9` by more
 * than 2 %; false for anything that is not a sized image or without a ratio.
 */
export function differsFromRatio(
  asset: Pick<Asset, 'width' | 'height'>,
  ratio: string | undefined,
): boolean {
  const match = ratio ? /^(\d+):(\d+)$/.exec(ratio) : null

  if (!match || !asset.width || !asset.height) return false

  const expected = Number(match[1]) / Number(match[2])

  return Math.abs(asset.width / asset.height - expected) / expected > 0.02
}
