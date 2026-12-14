import { describe, expect, it } from 'vitest'
import {
  ACCENT_TINT,
  accentPalette,
  accentStyleSheet,
  contrastRatio,
  lowContrast,
  MIN_CONTRAST,
} from './accent'

describe('accent colours', () => {
  it('measures contrast as WCAG does', () => {
    expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5)
    expect(contrastRatio('#777777', '#ffffff')).toBeCloseTo(4.48, 2)
    expect(contrastRatio('#5b5bd6', '#5b5bd6')).toBe(1)
  })

  it('keeps a dark accent and lightens it for the dark theme', () => {
    const palette = accentPalette('#1D4ED8')

    expect(palette?.light).toMatchObject({ accent: '#1d4ed8', onAccent: '#ffffff' })
    expect(palette?.light.soft).toBe('rgb(29 78 216 / 10%)')
    expect(contrastRatio(palette?.dark.accent ?? '', '#141416')).toBeGreaterThanOrEqual(
      MIN_CONTRAST,
    )
    expect(palette?.dark.accent).not.toBe('#1d4ed8')
  })

  it('inverts a grey accent in the theme where it would not show', () => {
    expect(accentPalette('#000000')?.light.accent).toBe('#000000')
    expect(accentPalette('#000000')?.dark).toMatchObject({ accent: '#ffffff', onAccent: '#0d0d14' })
    expect(accentPalette('#ffffff')?.light).toMatchObject({
      accent: '#000000',
      onAccent: '#ffffff',
    })
    expect(accentPalette('#ffffff')?.dark.accent).toBe('#ffffff')
    expect(accentPalette('#1a1a1a')?.dark.accent).toBe('#e5e5e5')
    // A coloured accent keeps its hue: it is lightened, not inverted.
    expect(accentPalette('#1d4ed8')?.dark.accent).not.toBe('#e2b127')
  })

  it('puts dark text on a light accent', () => {
    expect(accentPalette('#facc15')?.light.onAccent).toBe('#0d0d14')
  })

  it('keeps accent text readable on its tint, in both themes', () => {
    const tint = (surface: string, accent: string): string => {
      const [s, c] = [surface, accent].map((hex) =>
        [1, 3, 5].map((index) => Number.parseInt(hex.slice(index, index + 2), 16)),
      ) as [number[], number[]]

      return `#${s
        .map((channel, index) =>
          Math.round(channel + ((c[index] ?? 0) - channel) * ACCENT_TINT)
            .toString(16)
            .padStart(2, '0'),
        )
        .join('')}`
    }

    for (const hex of ['#facc15', '#5b5bd6', '#22d3ee']) {
      const palette = accentPalette(hex)

      expect(
        contrastRatio(palette?.light.text ?? '', tint('#ffffff', palette?.light.accent ?? '')),
      ).toBeGreaterThanOrEqual(MIN_CONTRAST)
      expect(
        contrastRatio(palette?.dark.text ?? '', tint('#111113', palette?.dark.accent ?? '')),
      ).toBeGreaterThanOrEqual(MIN_CONTRAST)
    }

    expect(accentPalette('#facc15')?.light.text).not.toBe('#facc15')
  })

  it('warns when text in the accent is hard to read on white', () => {
    expect(lowContrast('#facc15')).toBe(true)
    expect(lowContrast('#1d4ed8')).toBe(false)
  })

  it('refuses values that are not six-digit hex colours', () => {
    expect(accentPalette('red')).toBeNull()
    expect(accentPalette('#fff')).toBeNull()
  })

  it('overrides the accent tokens in both themes', () => {
    const css = accentStyleSheet(accentPalette('#0a7f5a') ?? ({} as never))

    expect(css).toContain(':root { --color-accent: #0a7f5a;')
    expect(css).toContain(":root[data-theme='dark'] { --color-accent:")
    expect(css).toContain('prefers-color-scheme: dark')
  })
})
