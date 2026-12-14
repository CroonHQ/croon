/**
 * The admin operations that can change which records have unpublished
 * changes or what the site shows: the top bar's pending counts read
 * themselves again after each one, wherever in the panel it ran.
 */
const contentWrites: ReadonlySet<string> = new Set([
  'records.create',
  'records.duplicate',
  'records.update',
  'records.delete',
  'records.publish',
  'records.publishMany',
  'records.unpublish',
  'records.addLocale',
  'records.removeLocale',
  'locales.update',
])

/** Whether the operation named `name` may have changed content. */
export function isContentWrite(name: string): boolean {
  return contentWrites.has(name)
}
