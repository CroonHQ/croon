import { describe, expect, it } from 'vitest'
import {
  buildEnds,
  deployForm,
  deployInput,
  isBuilding,
  isInFlight,
  reportCommands,
  summarize,
  type Deploy,
  type DeployRun,
  type DeployStatus,
} from './deploys'

const deploy: Deploy = {
  id: '019a8b7c-0000-7000-8000-000000000000',
  name: 'Production site',
  url: 'https://api.vercel.com/…',
  allowPrivateNetwork: false,
  runOnPublish: true,
  urlUnreadable: false,
  reportPath: '/api/deploys/019a8b7c-0000-7000-8000-000000000000/reports/abc',
  lastReportAt: null,
  reported: false,
  pendingChanges: 2,
  lastRun: null,
  createdAt: '2026-11-17 10:00:00',
  updatedAt: '2026-11-17 10:00:00',
}

function run(status: DeployRun['status'], at: string): DeployRun {
  return {
    status,
    at,
    source: 'croon',
    statusCode: null,
    error: null,
    nextAttemptAt: null,
    reason: null,
  }
}

function status(pendingChanges: number, lastRun: DeployRun | null, reported = false): DeployStatus {
  return { id: 'x', name: 'Site', pendingChanges, lastRun, reported }
}

describe('deployInput', () => {
  it('creates a deploy with its name and URL', () => {
    const form = deployForm()
    form.name = ' Production site '
    form.url = ' https://api.netlify.com/build_hooks/abc '

    expect(deployInput(form)).toEqual({
      name: 'Production site',
      url: 'https://api.netlify.com/build_hooks/abc',
      allowPrivateNetwork: false,
      runOnPublish: false,
    })
  })

  it('keeps the saved URL when editing unless a new one is typed', () => {
    const form = deployForm(deploy)

    expect(form).toEqual({
      name: 'Production site',
      url: '',
      allowPrivateNetwork: false,
      runOnPublish: true,
    })
    expect(deployInput(form, deploy)).not.toHaveProperty('url')
    expect(deployInput(form, deploy)).toMatchObject({ id: deploy.id })

    form.url = 'https://api.vercel.com/v1/integrations/deploy/new'

    expect(deployInput(form, deploy)).toMatchObject({
      url: 'https://api.vercel.com/v1/integrations/deploy/new',
    })
  })
})

describe('isInFlight', () => {
  it('follows a run only until the hook answers', () => {
    expect(isInFlight(run('sent', '2026-11-17 10:00:00'))).toBe(true)
    expect(isInFlight(run('failed', '2026-11-17 10:00:00'))).toBe(false)
    expect(isInFlight(run('received', '2026-11-17 10:00:00'))).toBe(false)
    expect(isInFlight(null)).toBe(false)
  })
})

describe('isBuilding', () => {
  it('follows a reported build until it ends, and a received call only where builds report', () => {
    expect(isBuilding(status(0, run('building', '2026-11-17 10:00:00')))).toBe(true)
    expect(isBuilding(status(0, run('received', '2026-11-17 10:00:00'), true))).toBe(true)
    expect(isBuilding(status(0, run('received', '2026-11-17 10:00:00')))).toBe(false)
    expect(isBuilding(status(0, run('deployed', '2026-11-17 10:00:00'), true))).toBe(false)
    expect(isBuilding(status(0, run('build_failed', '2026-11-17 10:00:00'), true))).toBe(false)
    expect(isBuilding(status(0, null, true))).toBe(false)
  })
})

describe('buildEnds', () => {
  it('announces a build that ended since the last read', () => {
    const building = status(0, run('building', '2026-11-17 10:01:00'), true)
    const deployed = status(0, run('deployed', '2026-11-17 10:03:00'), true)
    const failed = status(0, run('build_failed', '2026-11-17 10:04:00'), true)

    expect(buildEnds([building], [deployed])).toEqual([{ deploy: deployed, end: 'deployed' }])
    expect(buildEnds([deployed], [failed])).toEqual([{ deploy: failed, end: 'build_failed' }])
    expect(buildEnds([status(0, null)], [deployed])).toEqual([
      { deploy: deployed, end: 'deployed' },
    ])
  })

  it('stays quiet on the first read, for an unchanged run, and for a build under way', () => {
    const deployed = status(0, run('deployed', '2026-11-17 10:03:00'), true)

    expect(buildEnds([], [deployed])).toEqual([])
    expect(buildEnds([deployed], [{ ...deployed }])).toEqual([])
    expect(
      buildEnds([deployed], [status(0, run('building', '2026-11-17 10:05:00'), true)]),
    ).toEqual([])
    expect(buildEnds([deployed], [status(0, run('failed', '2026-11-17 10:05:00'))])).toEqual([])
  })
})

describe('reportCommands', () => {
  it('reports the three states of a build to the address', () => {
    const address = 'https://cms.example.com/api/deploys/x/reports/abc'
    const commands = reportCommands(address)

    expect(commands.started).toBe(`curl -fsS -d status=started "${address}"`)
    expect(commands.succeeded).toBe(`curl -fsS -d status=succeeded "${address}"`)
    expect(commands.failed).toBe(
      `curl -fsS -d status=failed --data-urlencode "reason=Build failed" "${address}"`,
    )
  })
})

describe('summarize', () => {
  it('shows the most changes any deploy waits for and the latest run of any', () => {
    const latest = run('failed', '2026-11-17 10:05:00')

    expect(
      summarize([
        status(3, run('received', '2026-11-17 10:00:00')),
        status(1, latest),
        status(0, null),
      ]),
    ).toEqual({ pendingChanges: 3, lastRun: latest })
  })

  it('shows nothing for deploys never run with nothing pending', () => {
    expect(summarize([status(0, null)])).toEqual({ pendingChanges: 0, lastRun: null })
    expect(summarize([])).toEqual({ pendingChanges: 0, lastRun: null })
  })
})
