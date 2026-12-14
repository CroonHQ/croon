import { describe, expect, it } from 'vitest'
import { brandInitial, tabIcon, type ProjectBrand } from './useProject'

const brand: ProjectBrand = {
  name: 'Croon',
  logo: null,
  logoDark: null,
  icon: null,
  accentColor: null,
}
const image = { file: 'a'.repeat(32) + '.png', width: 512, height: 512 }

function svg(url: string | null): string {
  return decodeURIComponent((url ?? '').replace('data:image/svg+xml,', ''))
}

describe('tabIcon', () => {
  it("keeps Croon's icon for a project not branded yet", () => {
    expect(tabIcon(brand)).toBeNull()
    expect(tabIcon({ ...brand, accentColor: '#0a7f5a' })).toBeNull()
  })

  it('shows the project’s icon when it has one, whatever else it has', () => {
    expect(tabIcon({ ...brand, name: 'Acme', logo: image, icon: image })).toMatch(
      /\/project\/logo\/a{32}\.png$/,
    )
  })

  it('draws the initial on the accent colour for a project with a name or a logo of its own', () => {
    expect(svg(tabIcon({ ...brand, name: 'Acme', accentColor: '#0a7f5a' }))).toContain('>A</text>')
    expect(svg(tabIcon({ ...brand, name: 'Acme', accentColor: '#0a7f5a' }))).toContain(
      'fill="#0a7f5a"',
    )
    expect(svg(tabIcon({ ...brand, logo: image }))).toContain('fill="#5b5bd6"')
  })
})

describe('brandInitial', () => {
  it('takes the first letter of the name, or C without one', () => {
    expect(brandInitial('agència web')).toBe('A')
    expect(brandInitial('  ')).toBe('C')
  })
})
