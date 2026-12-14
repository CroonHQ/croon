/** The documentation on croon.dev that a panel screen links to from its header. */
export const DOCS_BASE = 'https://croon.dev/docs'

/**
 * The page (and heading, as `#anchor`) of the documentation that explains
 * each screen. The site gives every heading an id, so an anchor is the
 * heading in lowercase with anything but letters and digits as `-`. Every
 * slug lives here, so a page that moves on the site changes in one place.
 */
export const DOCS_TOPICS = {
  models: '/models',
  menu: '/models#the-editorial-menu',
  languages: '/languages',
  schemaChanges: '/environments#moving-schema-changes-between-environments',
  connect: '/connect-a-site',
  previews: '/connect-a-site#draft-previews',
  deploys: '/webhooks-and-sync#deploys',
  webhooks: '/webhooks-and-sync#webhooks',
  sync: '/webhooks-and-sync#sync-api',
  tokens: '/roles#api-tokens',
  agents: '/agents',
  team: '/roles',
  role: '/roles#custom-roles',
  media: '/media',
  records: '/publishing',
  pending: '/publishing#pending-changes',
  history: '/publishing#revision-history',
  scheduler: '/publishing#scheduled-publishing',
  seo: '/images-and-seo#seo',
  backups: '/updates-and-backups',
  packages: '/packages',
  updates: '/updates-and-backups#update-from-the-panel',
  ai: '/ai',
} as const

export type DocsTopic = keyof typeof DOCS_TOPICS

/** Whether `value` names a topic, as a tab a package adds may not. */
export function isDocsTopic(value: string): value is DocsTopic {
  return Object.hasOwn(DOCS_TOPICS, value)
}

/** The full address of the documentation for `topic`. */
export function docsUrl(topic: DocsTopic): string {
  return `${DOCS_BASE}${DOCS_TOPICS[topic]}`
}
