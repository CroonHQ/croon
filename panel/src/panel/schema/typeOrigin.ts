/** Croon Pro, as `schema.get` › `typeOrigins` names the package. */
export const PRO_ORIGIN = 'pro'

/**
 * How the model builder labels the package a field type comes from:
 * `Pro` for Croon Pro (a product name, never translated), an extension by
 * its own name.
 */
export function originLabel(origin: string): string {
  return origin === PRO_ORIGIN ? 'Pro' : origin
}
