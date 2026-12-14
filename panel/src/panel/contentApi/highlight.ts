import { highlightCode, tagHighlighter, tags } from '@lezer/highlight'
import { configureNesting, parser as htmlParser } from '@lezer/html'
import { parser as javascriptParser } from '@lezer/javascript'
import { parser as jsonParser } from '@lezer/json'
import type { CodeLanguage } from './codeLanguage'

/**
 * Syntax highlighting for the panel's read-only code blocks: the Lezer
 * parsers CodeMirror is built on, without an editor, turned into lines of
 * coloured pieces the block renders as text. Shell has no Lezer parser,
 * so a small scanner reads the commands and `.env` lines the panel writes.
 * The panel loads this module only when it shows code.
 */

/** What a piece of code is, which picks its colour (`--color-code-*`). */
export type TokenKind =
  | 'keyword'
  | 'atom'
  | 'number'
  | 'string'
  | 'regexp'
  | 'comment'
  | 'variable'
  | 'definition'
  | 'function'
  | 'property'
  | 'type'
  | 'tag'
  | 'attribute'

export interface CodeToken {
  text: string
  /** Null for text with no colour of its own. */
  kind: TokenKind | null
}

export type CodeLine = CodeToken[]

/** Lezer's tags grouped as CodeMirror's default highlight style colours them. */
const HIGHLIGHTER = tagHighlighter([
  { tag: [tags.keyword, tags.modifier, tags.self], class: 'keyword' },
  { tag: [tags.atom, tags.bool, tags.null, tags.url, tags.labelName], class: 'atom' },
  { tag: tags.number, class: 'number' },
  { tag: tags.string, class: 'string' },
  { tag: [tags.regexp, tags.escape, tags.special(tags.string)], class: 'regexp' },
  { tag: tags.comment, class: 'comment' },
  { tag: tags.variableName, class: 'variable' },
  {
    tag: [tags.definition(tags.variableName), tags.function(tags.definition(tags.variableName))],
    class: 'definition',
  },
  { tag: tags.function(tags.variableName), class: 'function' },
  { tag: tags.propertyName, class: 'property' },
  { tag: [tags.typeName, tags.className, tags.namespace], class: 'type' },
  { tag: tags.tagName, class: 'tag' },
  { tag: tags.attributeName, class: 'attribute' },
])

const typescript = javascriptParser.configure({ dialect: 'ts' })
const tsx = javascriptParser.configure({ dialect: 'jsx ts' })

/** HTML with its scripts read as JavaScript, or as TypeScript when they say `lang="ts"`. */
const component = htmlParser.configure({
  wrap: configureNesting([
    { tag: 'script', attrs: (attributes) => attributes.lang === 'ts', parser: typescript },
    { tag: 'script', parser: javascriptParser },
  ]),
})

const PARSERS = {
  javascript: javascriptParser,
  typescript,
  tsx,
  json: jsonParser,
  vue: component,
  svelte: component,
} as const

/** Splits `code` into lines of coloured pieces in `language`. */
export function highlight(code: string, language: CodeLanguage): CodeLine[] {
  if (language === 'shell') return shellLines(code)
  if (language === 'astro') return astroLines(code)

  const lines: CodeLine[] = [[]]

  highlightCode(
    code,
    PARSERS[language].parse(code),
    HIGHLIGHTER,
    (text, classes) => lines.at(-1)?.push({ text, kind: kindOf(classes) }),
    () => lines.push([]),
  )

  return lines
}

function kindOf(classes: string): TokenKind | null {
  return (classes.split(' ')[0] as TokenKind | undefined) || null
}

/** An Astro component: its frontmatter between `---` lines is TypeScript, the rest HTML. */
function astroLines(code: string): CodeLine[] {
  const match = /^---\n(?:([\s\S]*?)\n)?---(?:\n|$)/.exec(code)

  if (!match) return highlight(code, 'vue')

  const fence: CodeLine = [{ text: '---', kind: null }]
  const frontmatter = match[1] ? highlight(match[1], 'typescript') : []
  const rest = code.slice(match[0].length)

  return [
    fence,
    ...frontmatter,
    fence,
    ...(rest || match[0].endsWith('\n') ? highlight(rest, 'vue') : []),
  ]
}

/**
 * Commands and `.env` lines: comments, quoted strings, `$VARIABLES`,
 * options, the command each line starts with, and the names it assigns.
 */
const SHELL_TOKEN =
  /(?<=^|\s)(#.*$)|('[^']*'?|"(?:\\.|[^"\\])*"?)|(\$\{[^}]*\}?|\$\w+)|(?<=^|\s)(--?[\w-]+)|([^\s'"$#]+)|\s+|[\s\S]/y

function shellLines(code: string): CodeLine[] {
  let continued = false

  return code.split('\n').map((line) => {
    const tokens: CodeLine = []
    let commandDue = !continued

    SHELL_TOKEN.lastIndex = 0

    for (let match = SHELL_TOKEN.exec(line); match; match = SHELL_TOKEN.exec(line)) {
      const [text, comment, string, variable, option, word] = match
      const assignment = word && commandDue ? /^(\w+)=/.exec(word) : null

      // A command's own assignments come before it, so the command is still due after one.
      if (assignment?.[1]) {
        tokens.push({ text: assignment[1], kind: 'definition' })
        tokens.push({ text: word?.slice(assignment[1].length) ?? '', kind: null })
        continue
      }

      let kind: TokenKind | null = null

      if (comment) kind = 'comment'
      else if (string) kind = 'string'
      else if (variable) kind = 'variable'
      else if (option) kind = 'attribute'
      else if (word && commandDue) kind = 'function'

      if (text.trim()) commandDue = false

      tokens.push({ text, kind })
    }

    continued = line.endsWith('\\')

    return tokens
  })
}
