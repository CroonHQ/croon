import { config } from './config'

/**
 * An API error response (RFC 9457 problem details). `errors` maps invalid
 * field paths, such as `admin.email`, to error codes; `reason` says why an
 * operation was denied or conflicts; `details` holds every member of the
 * problem, such as the asset a duplicate upload already is. `answered` is
 * false when the body was not a problem at all: a server error without one
 * means PHP stopped before Croon could answer.
 */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly errors: Record<string, string> = {},
    public readonly reason: string | null = null,
    public readonly details: Record<string, unknown> = {},
    public readonly answered = true,
  ) {
    super(`API request failed with HTTP ${status}`)
    this.name = 'ApiError'
  }
}

/**
 * Whether the server's PHP stopped before Croon answered, as when it
 * crashes, runs out of memory, or hits its time limit: the web server then
 * sends an error page of its own. Croon's own errors are always problems.
 */
export function serverStopped(error: unknown): boolean {
  return error instanceof ApiError && !error.answered && error.status >= 500
}

let unauthorizedHandler: (() => void) | null = null

/**
 * Registers what to do when the server stops recognizing the session, for
 * example to send the person back to the sign-in screen.
 */
export function onUnauthorized(handler: () => void): void {
  unauthorizedHandler = handler
}

const operationListeners = new Set<(name: string) => void>()

/**
 * Calls `listener` with the name of each admin operation that succeeds,
 * so state shown elsewhere on the page, such as a count in the top bar,
 * can follow a change made anywhere. Returns a function that stops it.
 */
export function onOperation(listener: (name: string) => void): () => void {
  operationListeners.add(listener)

  return () => {
    operationListeners.delete(listener)
  }
}

const runningListeners = new Set<(name: string, running: boolean) => void>()

/**
 * Calls `listener` when each admin operation starts (`running` true) and
 * when it ends, whether it succeeded or not (false), before the listeners
 * of `onOperation` hear of a success. A read can then tell that a write
 * started after it was sent, so its answer may already be out of date.
 * Returns a function that stops it.
 */
export function onOperationRunning(listener: (name: string, running: boolean) => void): () => void {
  runningListeners.add(listener)

  return () => {
    runningListeners.delete(listener)
  }
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')

  if (init.body !== undefined) {
    headers.set('Content-Type', 'application/json')
  }

  const response = await fetch(`${config.apiBase}${path}`, { ...init, headers })

  if (!response.ok) {
    if (response.status === 401 && !path.startsWith('/auth/')) {
      unauthorizedHandler?.()
    }

    throw await toApiError(response)
  }

  return response.status === 204 ? (undefined as T) : ((await response.json()) as T)
}

/**
 * Sends a multipart form, such as a chunk of a file: the browser sets its
 * content type, with the boundary between parts.
 */
export async function sendForm<T>(path: string, form: FormData, signal?: AbortSignal): Promise<T> {
  const response = await fetch(`${config.apiBase}${path}`, {
    method: 'POST',
    body: form,
    headers: { Accept: 'application/json' },
    signal,
  })

  if (!response.ok) {
    if (response.status === 401) unauthorizedHandler?.()

    throw await toApiError(response)
  }

  return (await response.json()) as T
}

/**
 * Runs an operation of the admin API. `keepalive` lets a request sent as
 * the page closes still reach the server, and `signal` lets the caller
 * give up on one that takes too long.
 */
export async function operation<T>(
  name: string,
  input: object = {},
  options: Pick<RequestInit, 'keepalive' | 'signal'> = {},
): Promise<T> {
  for (const listener of runningListeners) listener(name, true)

  let result: T

  try {
    result = await api<T>(`/admin/${name}`, {
      ...options,
      method: 'POST',
      body: JSON.stringify(input),
    })
  } finally {
    for (const listener of runningListeners) listener(name, false)
  }

  for (const listener of operationListeners) listener(name)

  return result
}

async function toApiError(response: Response): Promise<ApiError> {
  let problem: unknown = null

  try {
    problem = await response.json()
  } catch {
    // Not a JSON problem: the status code says enough.
  }

  if (typeof problem !== 'object' || problem === null) {
    return new ApiError(response.status, {}, null, {}, false)
  }

  const errors = 'errors' in problem && typeof problem.errors === 'object' ? problem.errors : null
  const reason = 'reason' in problem && typeof problem.reason === 'string' ? problem.reason : null

  return new ApiError(
    response.status,
    errors === null
      ? {}
      : Object.fromEntries(
          Object.entries(errors).filter(
            (entry): entry is [string, string] => typeof entry[1] === 'string',
          ),
        ),
    reason,
    problem as Record<string, unknown>,
  )
}
