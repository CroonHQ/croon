/**
 * Webhooks as the admin API returns them (`webhooks.list`), their
 * deliveries (`webhooks.deliveries`), and the form that edits one.
 */
export type WebhookEvent =
  | 'record.created'
  | 'record.published'
  | 'record.unpublished'
  | 'record.deleted'
  | 'record.rewritten'
  | 'record.moved'
  | 'schema.changed'
  | 'deploy.started'
  | 'deploy.succeeded'
  | 'deploy.failed'

export interface Webhook {
  id: string
  name: string
  /** Masked (scheme, host, and `/…`): the full URL is never sent back. */
  url: string
  events: WebhookEvent[]
  /** Model IDs; empty for every model. */
  models: string[]
  payload: 'json' | 'empty'
  /** Whether a signing secret is set; its value is never sent back. */
  secret: boolean
  /** Names of the custom headers; their values are never sent back. */
  headers: string[]
  allowPrivateNetwork: boolean
  enabled: boolean
  debounceSeconds: number
  /** What another installation encrypted, to enter again all together. */
  unreadable: ('url' | 'secret' | 'headers')[]
  createdAt: string
  updatedAt: string
}

export type DeliveryStatus = 'pending' | 'sending' | 'succeeded' | 'failed'

export interface Delivery {
  id: string
  webhookId: string
  events: string[]
  eventCount: number
  test: boolean
  redeliveryOf: string | null
  status: DeliveryStatus
  attempts: number
  nextAttemptAt: string | null
  statusCode: number | null
  durationMs: number | null
  responseExcerpt: string | null
  error: string | null
  createdAt: string
  lastAttemptAt: string | null
}

export interface HeaderRow {
  name: string
  value: string
}

export interface WebhookForm {
  name: string
  /** A new URL; empty keeps the saved one when editing. */
  url: string
  events: WebhookEvent[]
  models: string[]
  payload: 'json' | 'empty'
  /** A new secret; empty keeps the current one (or sets none). */
  secret: string
  removeSecret: boolean
  /** Whether `headers` replaces the stored ones; their values are never shown. */
  replaceHeaders: boolean
  headers: HeaderRow[]
  allowPrivateNetwork: boolean
  enabled: boolean
  debounceSeconds: number
}

/** The form for a new webhook, or for changing `webhook`. */
export function webhookForm(webhook?: Webhook): WebhookForm {
  return {
    name: webhook?.name ?? '',
    url: '',
    events: webhook
      ? [...webhook.events]
      : [
          'record.published',
          'record.unpublished',
          'record.deleted',
          'record.rewritten',
          'record.moved',
        ],
    models: webhook ? [...webhook.models] : [],
    payload: webhook?.payload ?? 'json',
    secret: '',
    removeSecret: false,
    replaceHeaders: webhook === undefined,
    headers: [],
    allowPrivateNetwork: webhook?.allowPrivateNetwork ?? false,
    enabled: webhook?.enabled ?? true,
    debounceSeconds: webhook?.debounceSeconds ?? 10,
  }
}

/**
 * The input of `webhooks.create`, or of `webhooks.update` for `webhook`:
 * the URL and secret only when typed (or the secret removed), and the
 * headers only when they are replaced, so values the panel never saw are
 * kept.
 */
export function webhookInput(form: WebhookForm, webhook?: Webhook): Record<string, unknown> {
  const input: Record<string, unknown> = {
    name: form.name.trim(),
    events: form.events,
    models: form.models,
    payload: form.payload,
    allowPrivateNetwork: form.allowPrivateNetwork,
    enabled: form.enabled,
    debounceSeconds: form.debounceSeconds,
  }

  if (form.url.trim() !== '' || !webhook) {
    input.url = form.url.trim()
  }

  if (form.secret !== '') {
    input.secret = form.secret
  } else if (form.removeSecret && webhook?.secret) {
    input.secret = null
  }

  if (form.replaceHeaders) {
    input.headers = form.headers
      .filter((header) => header.name.trim() !== '' || header.value !== '')
      .map((header) => ({ name: header.name.trim(), value: header.value }))
  }

  return webhook ? { id: webhook.id, ...input } : input
}

/**
 * The events a webhook may choose, in the groups the picker shows: what
 * sites see and the structure (`content`), and what sites' builds report
 * to their deploys (`deploys`).
 */
export function eventGroups(
  events: readonly WebhookEvent[],
): { key: 'content' | 'deploys'; events: WebhookEvent[] }[] {
  const deploys = events.filter((event) => event.startsWith('deploy.'))

  return [
    { key: 'content' as const, events: events.filter((event) => !deploys.includes(event)) },
    { key: 'deploys' as const, events: deploys },
  ].filter((group) => group.events.length > 0)
}

/**
 * The models a webhook with `events` may name: the content models, and
 * the form models (offered only while a package offers forms) once it
 * calls on `record.created`, the one event a form's records have, as the
 * server requires.
 */
export function choosableModels<T>(
  events: readonly WebhookEvent[],
  contentModels: readonly T[],
  formModels: readonly T[],
): T[] {
  return events.includes('record.created') ? [...contentModels, ...formModels] : [...contentModels]
}

/**
 * The models a webhook names after its events change: without
 * `record.created`, the forms among `formIds` drop out; others stay.
 */
export function modelsForEvents(
  models: readonly string[],
  events: readonly WebhookEvent[],
  formIds: readonly string[],
): string[] {
  return events.includes('record.created')
    ? [...models]
    : models.filter((id) => !formIds.includes(id))
}

/**
 * Whether an enabled webhook is used as a build hook, the old way to
 * rebuild a site on every change: an empty body and no custom headers.
 * The Webhooks tab offers to move it to Deploys, once its URL is readable.
 */
export function looksLikeBuildHook(webhook: Webhook): boolean {
  return (
    webhook.enabled &&
    webhook.payload === 'empty' &&
    webhook.headers.length === 0 &&
    webhook.unreadable.length === 0
  )
}

/** The host a URL calls, for lists; the URL itself when it cannot be read. */
export function hostOf(url: string): string {
  try {
    return new URL(url).host
  } catch {
    return url
  }
}

/** Whether a delivery is still waiting or being sent. */
export function isUnderWay(delivery: Delivery): boolean {
  return delivery.status === 'pending' || delivery.status === 'sending'
}
