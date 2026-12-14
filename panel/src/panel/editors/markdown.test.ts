import { describe, expect, it } from 'vitest'
import type { ToolbarOption } from '../schema/types'
import { formatMarkdown, type TextSelection } from './markdown'

/** A text with its selection written as `[` and `]`, or `|` for a cursor. */
function parse(marked: string): TextSelection {
  const cursor = marked.indexOf('|')

  if (cursor !== -1) return { text: marked.replace('|', ''), start: cursor, end: cursor }

  const start = marked.indexOf('[')
  const end = marked.indexOf(']') - 1

  return { text: marked.replace('[', '').replace(']', ''), start, end }
}

function show({ text, start, end }: TextSelection): string {
  return start === end
    ? `${text.slice(0, start)}|${text.slice(start)}`
    : `${text.slice(0, start)}[${text.slice(start, end)}]${text.slice(end)}`
}

describe('formatMarkdown', () => {
  it.each<[ToolbarOption, string, string]>([
    ['bold', 'a [word] here', 'a **[word]** here'],
    ['bold', 'a **[word]** here', 'a [word] here'],
    ['bold', 'empty |', 'empty **|**'],
    ['italic', '[word]', '_[word]_'],
    ['strikethrough', '[gone]', '~~[gone]~~'],
    ['code', 'run [npm]', 'run `[npm]`'],
    ['code', '[one\ntwo]', '```\n[one\ntwo]\n```'],
    ['link', 'see [docs]', 'see [docs]([https://])'],
    ['heading2', 'Ti|tle', '[## Title]'],
    ['heading3', '## [Title]', '[### Title]'],
    ['heading2', '## Ti|tle', '[Title]'],
    ['bulletList', '[one\ntwo]', '[- one\n- two]'],
    ['bulletList', '[- one\n- two]', '[one\ntwo]'],
    ['numberedList', 'intro\n[one\ntwo]\nend', 'intro\n[1. one\n2. two]\nend'],
    ['blockquote', 'said|', '[> said]'],
    ['horizontalRule', 'Above|', 'Above\n\n---\n\n|'],
    ['horizontalRule', '|', '---\n\n|'],
  ])('%s turns %j into %j', (option, before, after) => {
    expect(show(formatMarkdown(option, parse(before)))).toBe(after)
  })
})
