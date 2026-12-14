import { readdirSync } from 'node:fs'
import { defineConfig, devices } from '@playwright/test'
import { workerPort } from './tests/e2e/installation.ts'
import type { InstallationOptions } from './tests/e2e/test.ts'

const testDir = './tests/e2e'

/**
 * How many installations, servers, and browsers run at once: 6 unless
 * `E2E_WORKERS` says otherwise (`E2E_WORKERS=1` runs them one by one).
 */
const workers = Number(process.env.E2E_WORKERS ?? '6')

/**
 * The longest specs go first, so that the run ends with short ones. The rest
 * follow in name order.
 */
const longest = [
  'builder',
  'builder-languages',
  'relations',
  'media',
  'model-options',
  'settings',
  'menu',
  'users',
]

const specs = readdirSync(testDir)
  .filter((file) => file.endsWith('.spec.ts'))
  .map((file) => file.slice(0, -'.spec.ts'.length))
  .sort((a, b) => rank(a) - rank(b) || a.localeCompare(b))

function rank(spec: string): number {
  const index = longest.indexOf(spec)

  return index === -1 ? longest.length : index
}

export default defineConfig<InstallationOptions>({
  testDir,
  // Each spec file is a project of its own: a worker never runs two projects
  // at once, and each project starts from a fresh installation (`test.ts`).
  workers,
  // Twice Playwright's defaults: Croon's and Pro's checks share the machine
  // when they run at once, and each installation answers one request at a time.
  timeout: 60_000,
  expect: { timeout: 10_000 },
  forbidOnly: Boolean(process.env.CI),
  reporter: process.env.CI ? 'github' : 'list',
  use: { trace: 'on-first-retry' },
  projects: specs.map((spec) => ({
    name: spec,
    testMatch: `**/${spec}.spec.ts`,
    // The installer's own tests start from a fresh upload and install it.
    use: { ...devices['Desktop Chrome'], start: spec === 'install' ? 'upload' : 'installed' },
  })),
  // One installation, and one server, for each worker.
  webServer: Array.from({ length: workers }, (_, index) => ({
    command: 'node tests/e2e/server.ts',
    env: { E2E_SERVER_PORT: String(workerPort(index)) },
    url: `http://127.0.0.1:${workerPort(index)}/api/health`,
    reuseExistingServer: false,
    // Lets the server script remove its temporary installation.
    gracefulShutdown: { signal: 'SIGTERM' as const, timeout: 2000 },
  })),
})
