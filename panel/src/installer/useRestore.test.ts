import { afterEach, describe, expect, it, vi } from 'vitest'
import type { RestoreJob, RestoreState } from './types'
import { useRestore } from './useRestore'

function job(changes: Partial<RestoreJob> = {}): RestoreJob {
  return {
    id: '019a8b7c-0000-7000-8000-000000000001',
    state: 'checking',
    input: { file: 'package-20261122-100000-abcdef.zip' },
    progress: { processed: 0, total: 0 },
    report: { package: { contains: { users: true }, origin: { name: 'Revista' } } },
    error: null,
    ...changes,
  }
}

function answer(restore: RestoreJob | null, installed = false): RestoreState {
  return { job: restore, installed, adminUrl: '/admin/' }
}

/**
 * Answers each request to `/api/install/restore` with the next of
 * `answers` (a status code with a body), and records what was sent.
 */
function serve(answers: [number, unknown][]): { action: string; body: unknown }[] {
  const sent: { action: string; body: unknown }[] = []

  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const [status, body] = answers.shift() ?? [500, {}]
      sent.push({
        action: url.replace(/^\/api\/install\/restore\/?/, '') || 'status',
        body: typeof init?.body === 'string' ? JSON.parse(init.body) : null,
      })

      return new Response(JSON.stringify(body), { status })
    }),
  )

  return sent
}

describe('useRestore', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('runs the restore and confirms it with the password the form held, until it is done', async () => {
    const sent = serve([
      [200, answer(job({ state: 'checked' }))],
      [200, answer(job({ state: 'converting' }))],
      [200, answer(job({ state: 'done' }), true)],
    ])
    const restore = useRestore()
    restore.hold('a long package password')

    await restore.begin(answer(job()))

    expect(sent).toEqual([
      { action: 'run', body: {} },
      { action: 'confirm', body: { password: 'a long package password' } },
      { action: 'run', body: {} },
    ])
    expect(restore.step.value).toBe('done')
  })

  it('asks for the password after a reload, and again when it is wrong', async () => {
    const sent = serve([
      [200, answer(job({ state: 'checked' }))],
      [409, { reason: 'package_password' }],
    ])
    const restore = useRestore()

    await restore.load()
    expect(restore.askPassword.value).toBe(true)

    await restore.confirm('not the password')

    expect(sent.map((request) => request.action)).toEqual(['status', 'confirm'])
    expect(restore.askPassword.value).toBe(true)
    expect(restore.failure.value).toBe('package_password')
  })

  it('stops at a batch that cannot go on, and runs it again on retry', async () => {
    serve([
      [200, answer(job({ state: 'converting', error: 'converting' }))],
      [200, answer(job({ state: 'done' }), true)],
    ])
    const restore = useRestore()

    await restore.begin(answer(job({ state: 'converting' })))
    expect(restore.step.value).toBe('retry')

    await restore.retry()
    expect(restore.step.value).toBe('done')
  })

  it('asks the administrator to sign in again without their session', async () => {
    serve([
      [401, { detail: 'Sign in' }],
      [200, { ...answer(job({ state: 'failed', error: 'package_damaged' })), packages: [] }],
    ])
    const restore = useRestore()

    await restore.load()
    expect(restore.needsSignIn.value).toBe(true)

    await restore.signIn('grace@example.com', 'correct horse battery')
    expect(restore.needsSignIn.value).toBe(false)
    expect(restore.step.value).toBe('choose')
    expect(restore.state.value?.packages).toEqual([])
  })

  it('cancels a restore waiting for its password, then offers the packages again', async () => {
    const sent = serve([
      [200, answer(job({ state: 'checked' }))],
      [200, { ...answer(job({ state: 'cancelled' })), packages: [] }],
    ])
    const restore = useRestore()

    await restore.load()
    await restore.cancel()

    expect(sent.map((request) => request.action)).toEqual(['status', 'cancel'])
    expect(restore.askPassword.value).toBe(false)
    expect(restore.step.value).toBe('choose')
  })
})
