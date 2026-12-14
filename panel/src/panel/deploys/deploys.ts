/**
 * Deploys as the admin API returns them (`deploys.list`, `deploys.status`),
 * the form that edits one, and what the "Deploy site" button sums up.
 */
/**
 * Where a run stands. From the build hook, which only answers that it got
 * the call: sent, received (never that the build finished), or failed.
 * From what the site's build reports, once it does: building, deployed,
 * or build_failed.
 */
export type DeployRunStatus =
  'sent' | 'received' | 'failed' | 'building' | 'deployed' | 'build_failed'

/** What a site's build reports to its deploy's report address. */
export type BuildReport = 'started' | 'succeeded' | 'failed'

export interface DeployRun {
  status: DeployRunStatus
  /** When it was queued, sent, answered, or reported. */
  at: string
  /** Who started it: Croon, or elsewhere (a `git push`) for a reported build. */
  source: 'croon' | 'external'
  statusCode: number | null
  error: string | null
  /** When a failed run is tried again; null when it is not. */
  nextAttemptAt: string | null
  /** The reason a reported build gave, if any. */
  reason: string | null
}

/** A deploy as anyone who may run it sees it, without its URL. */
export interface DeployStatus {
  id: string
  name: string
  /** Changes sites see made since it last deployed. */
  pendingChanges: number
  lastRun: DeployRun | null
  /** Whether its site ever reported a build: a received call is then followed by one. */
  reported: boolean
}

/** A deploy as admins configure it (`deploys.list`). */
export interface Deploy extends DeployStatus {
  /** Masked (scheme, host, and `/…`): the full URL is never sent back. */
  url: string
  allowPrivateNetwork: boolean
  runOnPublish: boolean
  /** Whether another installation encrypted its URL, to enter again. */
  urlUnreadable: boolean
  /** Its report address, from the installation's root; it works as a password. */
  reportPath: string
  /** When its site last reported a build; null if it never did. */
  lastReportAt: string | null
  createdAt: string
  updatedAt: string
}

export interface DeployForm {
  name: string
  /** A new URL; empty keeps the saved one when editing. */
  url: string
  allowPrivateNetwork: boolean
  runOnPublish: boolean
}

/** The form for a new deploy, or for changing `deploy`. */
export function deployForm(deploy?: Deploy): DeployForm {
  return {
    name: deploy?.name ?? '',
    url: '',
    allowPrivateNetwork: deploy?.allowPrivateNetwork ?? false,
    runOnPublish: deploy?.runOnPublish ?? false,
  }
}

/**
 * The input of `deploys.create`, or of `deploys.update` for `deploy`: the
 * URL only when typed, so the saved one is kept otherwise.
 */
export function deployInput(form: DeployForm, deploy?: Deploy): Record<string, unknown> {
  const input: Record<string, unknown> = {
    name: form.name.trim(),
    allowPrivateNetwork: form.allowPrivateNetwork,
    runOnPublish: form.runOnPublish,
  }

  if (form.url.trim() !== '' || !deploy) {
    input.url = form.url.trim()
  }

  return deploy ? { id: deploy.id, ...input } : input
}

/** Whether a run is still on its way: the panel follows it until the hook answers. */
export function isInFlight(run: DeployRun | null): boolean {
  return run?.status === 'sent'
}

/**
 * Whether a deploy's site is building, or about to: a build reported as
 * started, or a received call of a deploy whose site reports its builds.
 * The panel reads these again more often, until the build reports its end.
 */
export function isBuilding(deploy: DeployStatus): boolean {
  const status = deploy.lastRun?.status

  return status === 'building' || (status === 'received' && deploy.reported)
}

/** How a site's build ended, as it reported since the panel last looked. */
export type BuildEnd = 'deployed' | 'build_failed'

/**
 * The builds that ended between two reads of the deploys: a deploy whose
 * latest run changed to deployed or failed as its build reported. Deploys
 * new in `next`, as on the first read, have nothing to announce.
 */
export function buildEnds(
  previous: readonly DeployStatus[],
  next: readonly DeployStatus[],
): { deploy: DeployStatus; end: BuildEnd }[] {
  const before = new Map(previous.map((deploy) => [deploy.id, deploy.lastRun]))
  const ends: { deploy: DeployStatus; end: BuildEnd }[] = []

  for (const deploy of next) {
    const run = deploy.lastRun
    const known = before.get(deploy.id)

    if (!run || known === undefined) continue
    if (run.status !== 'deployed' && run.status !== 'build_failed') continue
    if (known?.status === run.status && known.at === run.at) continue

    ends.push({ deploy, end: run.status })
  }

  return ends
}

/**
 * The commands a site's build runs to report to the deploy at `address`:
 * one before it starts, one when it succeeds, and one when it fails, with
 * an optional reason.
 */
export function reportCommands(address: string): Record<BuildReport, string> {
  const command = (fields: string): string => `curl -fsS ${fields} "${address}"`

  return {
    started: command('-d status=started'),
    succeeded: command('-d status=succeeded'),
    failed: command('-d status=failed --data-urlencode "reason=Build failed"'),
  }
}

/**
 * What the "Deploy site" button shows for several deploys: the changes
 * still waiting (the most any deploy has, since they are the same changes),
 * and the latest run of any of them.
 */
export function summarize(deploys: readonly DeployStatus[]): {
  pendingChanges: number
  lastRun: DeployRun | null
} {
  let lastRun: DeployRun | null = null

  for (const deploy of deploys) {
    if (deploy.lastRun && (!lastRun || deploy.lastRun.at > lastRun.at)) lastRun = deploy.lastRun
  }

  return {
    pendingChanges: Math.max(0, ...deploys.map((deploy) => deploy.pendingChanges)),
    lastRun,
  }
}
