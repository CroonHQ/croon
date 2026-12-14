import type { PrivatePath } from './types'

/**
 * Returns the private paths that the web server serves. A path counts as
 * exposed only when the response carries the real file's content, so error
 * pages answered with HTTP 200 do not raise false alarms.
 */
export async function findExposedPaths(baseUrl: string, paths: PrivatePath[]): Promise<string[]> {
  const results = await Promise.all(
    paths.map(async ({ path, marker }) => {
      try {
        const response = await fetch(`${baseUrl}/${path}`, { cache: 'no-store' })
        return response.ok && (await response.text()).includes(marker) ? path : null
      } catch {
        return null
      }
    }),
  )

  return results.filter((path): path is string => path !== null)
}
