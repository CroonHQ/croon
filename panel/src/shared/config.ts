/**
 * Runtime URLs of the installation. The server injects the installation base
 * URL in a `croon-base` meta tag, so the apps work in any install folder,
 * and the panel code of the packages loaded in a `croon-modules` one.
 * The Vite dev server has no tags: the apps run at its root, call `/api`
 * through its proxy, and load no modules.
 */
export interface AppConfig {
  /** Installation URL without a trailing slash: `''` at the domain root. */
  baseUrl: string
  /** Base of the panel's client-side routes. */
  adminBase: string
  apiBase: string
  /** Addresses of the panel code to import when the panel starts. */
  modules: string[]
}

export function readAppConfig(document: Document): AppConfig {
  const meta = document.querySelector<HTMLMetaElement>('meta[name="croon-base"]')
  const baseUrl = meta?.content ?? ''

  const modules = document.querySelector<HTMLMetaElement>('meta[name="croon-modules"]')

  return {
    baseUrl,
    adminBase: meta ? `${baseUrl}/admin/` : '/',
    apiBase: `${baseUrl}/api`,
    modules: modules?.content.split(' ').filter((url) => url !== '') ?? [],
  }
}

export const config = readAppConfig(document)
