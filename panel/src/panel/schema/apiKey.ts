/**
 * Suggests an API name from a label: camelCase ASCII, starting with a letter,
 * as the server requires (`Imatge principal` → `imatgePrincipal`).
 */
export function toApiKey(label: string): string {
  const words = label
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .replace(/[^A-Za-z0-9]+/g, ' ')
    .trim()
    .split(' ')
    .filter(Boolean)

  const camel = words
    .map((word, index) =>
      index === 0 ? word.toLowerCase() : word.charAt(0).toUpperCase() + word.slice(1).toLowerCase(),
    )
    .join('')
    .replace(/^[0-9]+/, '')

  return (camel.charAt(0).toLowerCase() + camel.slice(1)).slice(0, 63)
}
