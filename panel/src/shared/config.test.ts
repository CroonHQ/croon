import { afterEach, describe, expect, it } from 'vitest'
import { readAppConfig } from './config'

function setBaseMeta(content: string): void {
  const meta = document.createElement('meta')
  meta.name = 'croon-base'
  meta.content = content
  document.head.append(meta)
}

describe('readAppConfig', () => {
  afterEach(() => {
    document.head.replaceChildren()
  })

  it('derives the panel and API URLs from an install subfolder', () => {
    setBaseMeta('/cms')

    expect(readAppConfig(document)).toEqual({
      baseUrl: '/cms',
      adminBase: '/cms/admin/',
      apiBase: '/cms/api',
      modules: [],
    })
  })

  it('works at the domain root', () => {
    setBaseMeta('')

    expect(readAppConfig(document)).toEqual({
      baseUrl: '',
      adminBase: '/admin/',
      apiBase: '/api',
      modules: [],
    })
  })

  it('falls back to the dev server root without the meta tag', () => {
    expect(readAppConfig(document)).toEqual({
      baseUrl: '',
      adminBase: '/',
      apiBase: '/api',
      modules: [],
    })
  })

  it('lists the panel code the server names', () => {
    setBaseMeta('/cms')
    const meta = document.createElement('meta')
    meta.name = 'croon-modules'
    meta.content = '/cms/pro/panel/main.js /cms/extensions/acme/panel/main.js'
    document.head.append(meta)

    expect(readAppConfig(document).modules).toEqual([
      '/cms/pro/panel/main.js',
      '/cms/extensions/acme/panel/main.js',
    ])
  })
})
