import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ApiError,
  api,
  onOperation,
  onOperationRunning,
  onUnauthorized,
  operation,
  serverStopped,
} from './api'

function respond(status: number, body: unknown): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify(body), { status })),
  )
}

describe('api', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('returns the decoded body', async () => {
    respond(200, { status: 'ok' })

    await expect(api('/health')).resolves.toEqual({ status: 'ok' })
  })

  it('sends JSON bodies with the JSON content type', async () => {
    respond(201, {})

    await api('/install', { method: 'POST', body: '{}' })

    const [url, init] = vi.mocked(fetch).mock.calls[0] ?? []
    expect(url).toBe('/api/install')
    expect(new Headers(init?.headers).get('Content-Type')).toBe('application/json')
  })

  it('tells listeners which operation succeeded, until they stop', async () => {
    const listener = vi.fn()
    const stop = onOperation(listener)
    respond(200, {})

    await operation('records.publish', { id: 'x' })
    expect(listener).toHaveBeenCalledWith('records.publish')

    stop()
    await operation('records.unpublish', { id: 'x' })
    expect(listener).toHaveBeenCalledTimes(1)
  })

  it('does not tell listeners about failed operations', async () => {
    const listener = vi.fn()
    const stop = onOperation(listener)
    respond(422, { errors: {} })

    await expect(operation('records.publish', { id: 'x' })).rejects.toBeInstanceOf(ApiError)
    expect(listener).not.toHaveBeenCalled()
    stop()
  })

  it('tells running listeners when an operation starts and ends, before a success', async () => {
    const events: string[] = []
    const stopRunning = onOperationRunning((name, running) =>
      events.push(`${name} ${running ? 'started' : 'ended'}`),
    )
    const stop = onOperation((name) => events.push(`${name} succeeded`))
    respond(200, {})

    await operation('records.publish', { id: 'x' })
    respond(422, { errors: {} })
    await expect(operation('records.update', { id: 'x' })).rejects.toBeInstanceOf(ApiError)

    expect(events).toEqual([
      'records.publish started',
      'records.publish ended',
      'records.publish succeeded',
      'records.update started',
      'records.update ended',
    ])
    stopRunning()
    stop()
  })

  it('runs admin operations', async () => {
    respond(200, { role: 'admin' })

    await expect(operation('me.get')).resolves.toEqual({ role: 'admin' })
    const [url, init] = vi.mocked(fetch).mock.calls[0] ?? []
    expect(url).toBe('/api/admin/me.get')
    expect(init?.body).toBe('{}')
  })

  it('reports a lost session to the registered handler', async () => {
    const handler = vi.fn()
    onUnauthorized(handler)
    respond(401, { status: 401 })

    await expect(operation('me.get')).rejects.toBeInstanceOf(ApiError)
    expect(handler).toHaveBeenCalledOnce()
  })

  it('exposes why an operation was denied', async () => {
    respond(403, { status: 403, reason: 'read_only' })

    await expect(operation('tokens.revoke')).rejects.toMatchObject({
      status: 403,
      reason: 'read_only',
    })
  })

  it('exposes the status and field errors of a problem response', async () => {
    respond(422, { status: 422, errors: { 'admin.email': 'invalid', ignored: 1 } })

    const error = await api('/install').catch((caught: unknown) => caught)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ status: 422, errors: { 'admin.email': 'invalid' } })
  })

  it('tells a server that stopped before answering from one of its own errors', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<h1>Internal Server Error</h1>', { status: 500 })),
    )
    const stopped = await operation('updates.check').catch((caught: unknown) => caught)

    respond(500, { status: 500, reason: 'unexpected' })
    const answered = await operation('updates.check').catch((caught: unknown) => caught)

    respond(422, 'not a problem')
    const refused = await operation('updates.check').catch((caught: unknown) => caught)

    expect(serverStopped(stopped)).toBe(true)
    expect(serverStopped(answered)).toBe(false)
    expect(serverStopped(refused)).toBe(false)
    expect(serverStopped(new Error('offline'))).toBe(false)
  })
})
