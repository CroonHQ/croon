import { describe, expect, it } from 'vitest'
import { languageOfFile } from './codeLanguage'
import { highlight, type CodeLine, type TokenKind } from './highlight'

/** The pieces of `lines` that have `kind`. */
function pieces(lines: CodeLine[], kind: TokenKind): string[] {
  return lines.flat().flatMap((token) => (token.kind === kind ? [token.text] : []))
}

/** The text `lines` hold, which must be the code as it was. */
function text(lines: CodeLine[]): string {
  return lines.map((line) => line.map((token) => token.text).join('')).join('\n')
}

describe('highlight', () => {
  it('colours TypeScript and keeps every character', () => {
    const code = "const page: Page = await fetch('/api') // first\nreturn 10"
    const lines = highlight(code, 'typescript')

    expect(text(lines)).toBe(code)
    expect(lines).toHaveLength(2)
    expect(pieces(lines, 'keyword')).toEqual(['const', 'await', 'return'])
    expect(pieces(lines, 'string')).toEqual(["'/api'"])
    expect(pieces(lines, 'type')).toEqual(['Page'])
    expect(pieces(lines, 'comment')).toEqual(['// first'])
    expect(pieces(lines, 'number')).toEqual(['10'])
    expect(pieces(lines, 'definition')).toEqual(['page'])
    expect(pieces(lines, 'function')).toEqual(['fetch'])
  })

  it('reads a Vue component with its TypeScript script', () => {
    const code =
      '<script setup lang="ts">\nconst count: number = 1\n</script>\n<template>\n  <p>Hi</p>\n</template>'
    const lines = highlight(code, 'vue')

    expect(text(lines)).toBe(code)
    expect(pieces(lines, 'tag')).toEqual(['script', 'script', 'template', 'p', 'p', 'template'])
    expect(pieces(lines, 'attribute')).toEqual(['setup', 'lang'])
    expect(pieces(lines, 'keyword')).toContain('const')
    expect(pieces(lines, 'type')).toContain('number')
  })

  it('reads an Astro component’s frontmatter as TypeScript', () => {
    const code = "---\nconst title = 'Hi'\n---\n<h1>{title}</h1>"
    const lines = highlight(code, 'astro')

    expect(text(lines)).toBe(code)
    expect(pieces(lines, 'string')).toEqual(["'Hi'"])
    expect(pieces(lines, 'tag')).toEqual(['h1', 'h1'])
  })

  it('ends Astro frontmatter only at a fence of its own', () => {
    const code = '---\n// -----\nconst a = 1\n---\n<p>{a}</p>'
    const empty = '---\n---\n<p>Hi</p>'

    expect(text(highlight(code, 'astro'))).toBe(code)
    expect(pieces(highlight(code, 'astro'), 'comment')).toEqual(['// -----'])
    expect(text(highlight(empty, 'astro'))).toBe(empty)
  })

  it('colours TSX and Svelte', () => {
    expect(pieces(highlight('const a = <p>{b}</p>', 'tsx'), 'tag')).toEqual(['p', 'p'])
    expect(
      pieces(highlight('<script>\nlet a = 1\n</script>\n<p>{a}</p>', 'svelte'), 'keyword'),
    ).toEqual(['let'])
  })

  it('colours JSON', () => {
    const lines = highlight('{\n  "url": "https://x.test",\n  "on": true\n}', 'json')

    expect(pieces(lines, 'property')).toEqual(['"url"', '"on"'])
    expect(pieces(lines, 'string')).toEqual(['"https://x.test"'])
    expect(pieces(lines, 'atom')).toEqual(['true'])
  })

  it('reads curl commands across continued lines', () => {
    const code =
      "curl -G 'https://x.test/api' \\\n  --data-urlencode 'limit=10' \\\n  -H \"Authorization: Bearer $TOKEN\" # read"
    const lines = highlight(code, 'shell')

    expect(text(lines)).toBe(code)
    expect(pieces(lines, 'function')).toEqual(['curl'])
    expect(pieces(lines, 'attribute')).toEqual(['-G', '--data-urlencode', '-H'])
    expect(pieces(lines, 'string')).toEqual([
      "'https://x.test/api'",
      "'limit=10'",
      '"Authorization: Bearer $TOKEN"',
    ])
    expect(pieces(lines, 'comment')).toEqual(['# read'])
  })

  it('reads .env assignments and keeps stray characters', () => {
    const code = 'CROON_URL=https://x.test/#top\nCROON_TOKEN=$ \n# secret'
    const lines = highlight(code, 'shell')

    expect(text(lines)).toBe(code)
    expect(pieces(lines, 'definition')).toEqual(['CROON_URL', 'CROON_TOKEN'])
    expect(pieces(lines, 'comment')).toEqual(['# secret'])
    expect(pieces(lines, 'function')).toEqual([])
  })
})

describe('languageOfFile', () => {
  it('reads the language from the extension', () => {
    expect(languageOfFile('server/api/article/index.get.ts')).toBe('typescript')
    expect(languageOfFile('src/app/article/page.tsx')).toBe('tsx')
    expect(languageOfFile('src/routes/+page.svelte')).toBe('svelte')
    expect(languageOfFile('.cursor/mcp.json')).toBe('json')
    expect(languageOfFile('.env')).toBe('shell')
  })

  it('leaves files it does not know as plain text', () => {
    expect(languageOfFile('~/.codex/config.toml')).toBeNull()
    expect(languageOfFile('Dockerfile')).toBeNull()
  })
})
