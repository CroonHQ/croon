/**
 * The panel's colours derived from a project's accent colour: hover and
 * soft variants, text that stays readable on it, accent text that stays
 * readable on its tint, and a lighter accent for the dark theme, so one
 * colour works in both. Contrast follows WCAG 2.
 */
type Rgb = [number, number, number]

export interface AccentColors {
  accent: string
  hover: string
  soft: string
  onAccent: string
  /** Accent-coloured text on the accent's tint, such as a chosen segment. */
  text: string
}

export interface AccentPalette {
  light: AccentColors
  dark: AccentColors
}

/** Text contrast WCAG asks for (AA, normal text). */
export const MIN_CONTRAST = 4.5

const WHITE: Rgb = [255, 255, 255]
const BLACK: Rgb = [0, 0, 0]
/** Text on the accent when white does not read well: the dark theme's own. */
const DARK_TEXT: Rgb = [13, 13, 20]
/** The dark theme's page, which the dark accent must stand out from. */
const DARK_BACKGROUND: Rgb = [20, 20, 22]
/** Each theme's input surface and text, as in `styles/main.scss`. */
const LIGHT_INPUT: Rgb = [255, 255, 255]
const LIGHT_TEXT: Rgb = [23, 24, 28]
const DARK_INPUT: Rgb = [17, 17, 19]
const DARK_TEXT_COLOR: Rgb = [236, 236, 238]
/** How much accent tints a surface behind accent text (`--color-accent-text`). */
export const ACCENT_TINT = 0.12

export function parseHex(hex: string): Rgb | null {
  const match = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex.trim())

  return match
    ? [
        Number.parseInt(match[1] ?? '', 16),
        Number.parseInt(match[2] ?? '', 16),
        Number.parseInt(match[3] ?? '', 16),
      ]
    : null
}

function toHex(rgb: Rgb): string {
  return `#${rgb.map((channel) => Math.round(channel).toString(16).padStart(2, '0')).join('')}`
}

function luminance(rgb: Rgb): number {
  const [r, g, b] = rgb.map((channel) => {
    const value = channel / 255

    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
  }) as Rgb

  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

function contrast(a: Rgb, b: Rgb): number {
  const [lighter, darker] = [luminance(a), luminance(b)].sort((x, y) => y - x) as [number, number]

  return (lighter + 0.05) / (darker + 0.05)
}

/** The contrast ratio of two hex colours, from 1 to 21. */
export function contrastRatio(a: string, b: string): number {
  const first = parseHex(a)
  const second = parseHex(b)

  return first && second ? contrast(first, second) : 1
}

/** `amount` of the way from `from` to `to`. */
function mix(from: Rgb, to: Rgb, amount: number): Rgb {
  return from.map((channel, index) => channel + ((to[index] ?? channel) - channel) * amount) as Rgb
}

/** White or dark text, whichever reads better on `rgb`. */
function readableOn(rgb: Rgb): string {
  return contrast(WHITE, rgb) >= contrast(DARK_TEXT, rgb) ? '#ffffff' : toHex(DARK_TEXT)
}

function soft(rgb: Rgb, opacity: number): string {
  return `rgb(${rgb.map(Math.round).join(' ')} / ${opacity}%)`
}

/**
 * The accent as text on its tint over `surface`: the accent itself when it
 * reads there, otherwise pulled towards the theme's `text` until it does.
 */
function textOnTint(accent: Rgb, surface: Rgb, text: Rgb): string {
  const tint = mix(surface, accent, ACCENT_TINT)
  let color = accent

  for (let step = 0; step < 10 && contrast(color, tint) < MIN_CONTRAST; step++) {
    color = mix(color, text, 0.2)
  }

  return toHex(color)
}

/** How far apart a colour's channels may be for it to count as a grey. */
const GREY_SPREAD = 12

/** Whether a colour is black, white, or a grey: it has no hue to keep. */
function isGrey(rgb: Rgb): boolean {
  return Math.max(...rgb) - Math.min(...rgb) <= GREY_SPREAD
}

/** The same grey at the other end of the scale: black becomes white. */
function inverted(rgb: Rgb): Rgb {
  return rgb.map((channel) => 255 - channel) as Rgb
}

/**
 * The accent's colours in both themes, or null for a value that is not
 * `#rrggbb`. A grey accent that does not read on a theme's page is
 * inverted there, so black in the light theme is white in the dark one,
 * and white the other way round. A coloured accent keeps its hue: in the
 * dark theme it is lightened until it reads on the dark page.
 */
export function accentPalette(hex: string): AccentPalette | null {
  const parsed = parseHex(hex)

  if (!parsed) return null

  const rgb =
    isGrey(parsed) && contrast(parsed, LIGHT_INPUT) < MIN_CONTRAST ? inverted(parsed) : parsed
  let dark =
    isGrey(parsed) && contrast(parsed, DARK_BACKGROUND) < MIN_CONTRAST ? inverted(parsed) : parsed

  for (let step = 0; step < 10 && contrast(dark, DARK_BACKGROUND) < MIN_CONTRAST; step++) {
    dark = mix(dark, WHITE, 0.15)
  }

  return {
    light: {
      accent: toHex(rgb),
      hover: toHex(mix(rgb, BLACK, 0.1)),
      soft: soft(rgb, 10),
      onAccent: readableOn(rgb),
      text: textOnTint(rgb, LIGHT_INPUT, LIGHT_TEXT),
    },
    dark: {
      accent: toHex(dark),
      hover: toHex(mix(dark, WHITE, 0.12)),
      soft: soft(dark, 14),
      onAccent: readableOn(dark),
      text: textOnTint(dark, DARK_INPUT, DARK_TEXT_COLOR),
    },
  }
}

/** Whether text in the accent colour is hard to read on white, the light theme's page. */
export function lowContrast(hex: string): boolean {
  return contrastRatio(hex, '#ffffff') < MIN_CONTRAST
}

function declarations(colors: AccentColors): string {
  return `--color-accent: ${colors.accent}; --color-accent-hover: ${colors.hover}; --color-accent-soft: ${colors.soft}; --color-on-accent: ${colors.onAccent}; --color-accent-text: ${colors.text};`
}

/**
 * A style sheet that overrides the accent tokens of `styles/main.scss`
 * with the same selectors, so it follows the theme the same way.
 */
export function accentStyleSheet(palette: AccentPalette): string {
  return [
    `:root { ${declarations(palette.light)} }`,
    `@media (prefers-color-scheme: dark) { :root:not([data-theme='light']) { ${declarations(palette.dark)} } }`,
    `:root[data-theme='dark'] { ${declarations(palette.dark)} }`,
  ].join('\n')
}
