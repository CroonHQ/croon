/** The smallest replacement that turns one text into another. */
export interface TextChange {
  start: number
  end: number
  text: string
}

/**
 * What changed between two texts: the range of `before` to replace and its
 * replacement, leaving out the common start and end. Replacing only that
 * range keeps the browser's undo history meaningful.
 */
export function textChange(before: string, after: string): TextChange {
  let start = 0

  while (start < before.length && start < after.length && before[start] === after[start]) start++

  let end = 0

  while (
    end < before.length - start &&
    end < after.length - start &&
    before[before.length - 1 - end] === after[after.length - 1 - end]
  )
    end++

  return { start, end: before.length - end, text: after.slice(start, after.length - end) }
}
