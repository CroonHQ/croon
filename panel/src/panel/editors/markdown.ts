import type { ToolbarOption } from '../schema/types'

/** A text with its selection, as a text area holds them. */
export interface TextSelection {
  text: string
  start: number
  end: number
}

/** Options that wrap the selection in markers, such as `**bold**`. */
const WRAPPERS: Partial<Record<ToolbarOption, string>> = {
  bold: '**',
  italic: '_',
  strikethrough: '~~',
}

/** Options that start each selected line, such as `- ` for a list. */
const LINE_PREFIXES: Partial<Record<ToolbarOption, (index: number) => string>> = {
  heading2: () => '## ',
  heading3: () => '### ',
  heading4: () => '#### ',
  bulletList: () => '- ',
  numberedList: (index) => `${index + 1}. `,
  blockquote: () => '> ',
}

/** What any prefix of the same kind looks like, to toggle or replace it. */
const PREFIX_PATTERNS: Partial<Record<ToolbarOption, RegExp>> = {
  heading2: /^#{1,6} /,
  heading3: /^#{1,6} /,
  heading4: /^#{1,6} /,
  bulletList: /^- /,
  numberedList: /^\d+\. /,
  blockquote: /^> /,
}

/** Placeholder address of a new link, selected so typing replaces it. */
export const LINK_PLACEHOLDER = 'https://'

/**
 * Applies a toolbar option to Markdown text and returns the new text and
 * selection: wraps the selection (`**`, `_`, `~~`, backticks, or a fenced
 * block for several lines), prefixes the selected lines (headings, lists,
 * quotes), makes a link with its address selected, or inserts a rule. A
 * wrapper or prefix that is already there is taken away instead, so the
 * buttons toggle.
 */
export function formatMarkdown(option: ToolbarOption, input: TextSelection): TextSelection {
  const wrapper = WRAPPERS[option]
  const prefix = LINE_PREFIXES[option]

  if (wrapper) return wrap(input, wrapper, wrapper)
  if (prefix) return prefixLines(input, prefix, PREFIX_PATTERNS[option] ?? /^$/)
  if (option === 'code') {
    return selected(input).includes('\n') ? wrap(input, '```\n', '\n```') : wrap(input, '`', '`')
  }
  if (option === 'link') return link(input)

  return rule(input)
}

function selected({ text, start, end }: TextSelection): string {
  return text.slice(start, end)
}

function wrap(input: TextSelection, before: string, after: string): TextSelection {
  const { text, start, end } = input
  const wrapped =
    text.slice(start - before.length, start) === before &&
    text.slice(end, end + after.length) === after

  if (wrapped) {
    return {
      text: text.slice(0, start - before.length) + selected(input) + text.slice(end + after.length),
      start: start - before.length,
      end: end - before.length,
    }
  }

  return {
    text: text.slice(0, start) + before + selected(input) + after + text.slice(end),
    start: start + before.length,
    end: end + before.length,
  }
}

function prefixLines(
  input: TextSelection,
  prefix: (index: number) => string,
  pattern: RegExp,
): TextSelection {
  const { text, start, end } = input
  const lineStart = text.lastIndexOf('\n', start - 1) + 1
  const nextBreak = text.indexOf('\n', end > start && text[end - 1] === '\n' ? end - 1 : end)
  const lineEnd = nextBreak === -1 ? text.length : nextBreak
  const lines = text.slice(lineStart, lineEnd).split('\n')
  const has = lines.every((line, index) => line.startsWith(prefix(index)))
  const changed = lines
    .map((line, index) =>
      has ? line.slice(prefix(index).length) : prefix(index) + line.replace(pattern, ''),
    )
    .join('\n')

  return {
    text: text.slice(0, lineStart) + changed + text.slice(lineEnd),
    start: lineStart,
    end: lineStart + changed.length,
  }
}

function link(input: TextSelection): TextSelection {
  const { text, start, end } = input
  const opening = `[${selected(input)}](`
  const address = start + opening.length

  return {
    text: text.slice(0, start) + opening + LINK_PLACEHOLDER + ')' + text.slice(end),
    start: address,
    end: address + LINK_PLACEHOLDER.length,
  }
}

/** A horizontal rule on its own line, after the selection, with the cursor after it. */
function rule(input: TextSelection): TextSelection {
  const { text, end } = input
  const before = text.slice(0, end)
  const gap = before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n'
  const inserted = `${gap}---\n\n`
  const cursor = end + inserted.length

  return { text: before + inserted + text.slice(end), start: cursor, end: cursor }
}
