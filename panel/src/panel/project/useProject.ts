import { readonly, ref, shallowRef, watch } from 'vue'
import { api, operation } from '../../shared/api'
import { config } from '../../shared/config'
import { initials } from '../../shared/format'
import { accentPalette, accentStyleSheet } from './accent'
import { applyFavicon, initialIcon } from './favicon'

/** An uploaded image of the project: a logo or its icon. */
export interface ProjectLogo {
  file: string
  width: number
  height: number
}

/** The images that brand the panel, as the admin API names them. */
export type ProjectImage = 'logo' | 'logoDark' | 'icon'

/** What the sign-in screen, the sidebar, and the tab show of the project. */
export interface ProjectBrand {
  name: string
  logo: ProjectLogo | null
  /** Shown instead of the logo in the dark theme; null shows the logo in both. */
  logoDark: ProjectLogo | null
  /** The tab's icon; null draws the project's initial. */
  icon: ProjectLogo | null
  /** `#rrggbb`, or null for the panel's own. */
  accentColor: string | null
}

export interface ProjectSettings extends ProjectBrand {
  dashboardNote: string
  /** The largest file the media library accepts, in megabytes. */
  maxUploadMb: number
  /** How many revisions each record's history keeps. */
  keepRevisions: number
}

/**
 * How this server takes uploads: chunk size, PHP's limit on one request (0
 * for none), and the largest image it can process, in pixels (null when it
 * processes none).
 */
export interface UploadLimits {
  chunkBytes: number
  requestBytes: number
  maxImagePixels: number | null
}

const STORAGE_KEY = 'croon.project'
const STYLE_ID = 'croon-accent'
/** The project's name until it is given one of its own. */
export const DEFAULT_PROJECT_NAME = 'Croon'
const DEFAULT_BRAND: ProjectBrand = {
  name: DEFAULT_PROJECT_NAME,
  logo: null,
  logoDark: null,
  icon: null,
  accentColor: null,
}
/** The panel's own accent and the text on it, in the light theme (`main.scss`). */
const DEFAULT_ACCENT = { accent: '#5b5bd6', onAccent: '#ffffff' }

function cached(): ProjectBrand {
  try {
    const value: unknown = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null')

    return typeof value === 'object' && value !== null && 'name' in value
      ? { ...DEFAULT_BRAND, ...(value as Partial<ProjectBrand>) }
      : DEFAULT_BRAND
  } catch {
    return DEFAULT_BRAND
  }
}

/** Overrides the accent tokens, or goes back to the panel's own. */
function applyAccent(color: string | null): void {
  const palette = color ? accentPalette(color) : null
  let style = document.getElementById(STYLE_ID)

  if (!palette) {
    style?.remove()

    return
  }

  if (!style) {
    style = document.createElement('style')
    style.id = STYLE_ID
    document.head.append(style)
  }

  style.textContent = accentStyleSheet(palette)
}

const brand = shallowRef<ProjectBrand>(cached())
/** The note to the team; null until signed-in settings load. */
const note = ref<string | null>(null)
/** The largest upload, in megabytes; null until signed-in settings load. */
const maxUploadMb = ref<number | null>(null)
/** How many revisions each record keeps; null until signed-in settings load. */
const keepRevisions = ref<number | null>(null)
const uploadLimits = ref<UploadLimits | null>(null)
/** Whether people can ask for a password reset email; null until the sign-in screen's settings load. */
const passwordReset = ref<boolean | null>(null)

watch(
  brand,
  (value) => {
    applyAccent(value.accentColor)
    applyFavicon(tabIcon(value))
    document.title = value.name

    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(value))
    } catch {
      // Private browsing: the next visit paints the default brand until it loads.
    }
  },
  { immediate: true },
)

export function logoUrl(logo: ProjectLogo): string {
  return `${config.apiBase}/project/logo/${logo.file}`
}

/** The letter that stands for the project where it has no image. */
export function brandInitial(name: string): string {
  return initials(name).charAt(0) || 'C'
}

/**
 * The tab's icon: the project's icon, or its initial on the accent colour
 * once the project is branded (a name or a logo of its own); null keeps
 * Croon's icon.
 */
export function tabIcon(brand: ProjectBrand): string | null {
  if (brand.icon) return logoUrl(brand.icon)

  if (!brand.logo && brand.name === DEFAULT_PROJECT_NAME) return null

  const colors = (brand.accentColor && accentPalette(brand.accentColor)?.light) || DEFAULT_ACCENT

  return initialIcon(brandInitial(brand.name), colors.accent, colors.onAccent)
}

/** The brand as the settings give it. */
function brandOf(settings: ProjectBrand): ProjectBrand {
  return {
    name: settings.name,
    logo: settings.logo,
    logoDark: settings.logoDark,
    icon: settings.icon,
    accentColor: settings.accentColor,
  }
}

/**
 * The project's settings, shared by the panel: name, logos, icon, and
 * accent colour (read before signing in from `GET /api/project`, and kept
 * by this browser to paint them before they load; the name is the tab's
 * title, see `tabIcon` for its icon), whether people can ask for a password
 * reset email (read with them), the dashboard note, the largest upload
 * with how this server takes uploads, and how many revisions each record
 * keeps.
 */
export function useProject() {
  function set(settings: ProjectSettings, uploads?: UploadLimits): void {
    brand.value = brandOf(settings)
    note.value = settings.dashboardNote
    maxUploadMb.value = settings.maxUploadMb
    keepRevisions.value = settings.keepRevisions
    uploadLimits.value = uploads ?? uploadLimits.value
  }

  async function change(name: string, input: object = {}): Promise<void> {
    const answer = await operation<{ settings: ProjectSettings; uploads?: UploadLimits }>(
      name,
      input,
    )

    set(answer.settings, answer.uploads)
  }

  /** The largest upload in bytes, reading the settings the first time; null if they cannot be read. */
  async function maxUploadBytes(): Promise<number | null> {
    if (maxUploadMb.value === null) await change('project.settings.get').catch(() => undefined)

    return maxUploadMb.value === null ? null : maxUploadMb.value * 1_048_576
  }

  /** The largest image the server can process, reading the settings the first time. */
  async function maxImagePixels(): Promise<number | null> {
    if (uploadLimits.value === null) await change('project.settings.get').catch(() => undefined)

    return uploadLimits.value?.maxImagePixels ?? null
  }

  async function loadBrand(): Promise<void> {
    const loaded = await api<ProjectBrand & { passwordReset: boolean }>('/project')

    brand.value = brandOf(loaded)
    passwordReset.value = loaded.passwordReset
  }

  return {
    brand: readonly(brand),
    note: readonly(note),
    maxUploadMb: readonly(maxUploadMb),
    keepRevisions: readonly(keepRevisions),
    uploadLimits: readonly(uploadLimits),
    passwordReset: readonly(passwordReset),
    maxUploadBytes,
    maxImagePixels,
    loadBrand,
    load: () => change('project.settings.get'),
    update: (input: {
      name?: string
      accentColor?: string | null
      maxUploadMb?: number
      keepRevisions?: number
    }) => change('project.settings.update', input),
    uploadImage: async (image: ProjectImage, file: File) =>
      change('project.logo.upload', { image, data: await toBase64(file), type: file.type }),
    removeImage: (image: ProjectImage) => change('project.logo.delete', { image }),
    updateNote: (value: string) => change('project.note.update', { note: value }),
  }
}

/** A file's content as base64, as the admin API takes uploads. */
async function toBase64(file: File): Promise<string> {
  const bytes = new Uint8Array(await file.arrayBuffer())
  let binary = ''

  for (let index = 0; index < bytes.length; index += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(index, index + 0x8000))
  }

  return btoa(binary)
}
