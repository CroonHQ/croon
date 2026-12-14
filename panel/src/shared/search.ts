/** Text as a search compares it: without case, accents, or surrounding spaces. */
export function foldForSearch(text: string): string {
  return text
    .normalize('NFD')
    .replace(/\p{Diacritic}/gu, '')
    .toLowerCase()
    .trim()
}

/**
 * Whether every word of `query` appears in one of `texts`, without case or
 * accents, so "data hora" finds "Data i hora". An empty query matches.
 */
export function matchesSearch(query: string, texts: readonly string[]): boolean {
  const haystack = texts.map(foldForSearch)

  return foldForSearch(query)
    .split(/\s+/)
    .filter((word) => word !== '')
    .every((word) => haystack.some((text) => text.includes(word)))
}
