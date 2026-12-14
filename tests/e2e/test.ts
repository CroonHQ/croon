/**
 * Playwright's `test`, with a fresh installation for every test project.
 *
 * Each worker serves its own installation (`installation.ts`), and a worker
 * runs one project at a time, so each spec file starts from a just-installed
 * Croon and sets up the content it needs, whichever worker runs it and
 * whatever ran there before.
 */
import { test as base } from '@playwright/test'
import { baseURL, resetInstallation, type InstallationStart } from './installation.ts'

export * from '@playwright/test'

/** Options a project sets: the installer's own tests start from a fresh upload. */
export type InstallationOptions = { start: InstallationStart }

export const test = base.extend<object, InstallationOptions & { installation: undefined }>({
  start: ['installed', { scope: 'worker', option: true }],
  installation: [
    async ({ start }, use) => {
      await resetInstallation(start)
      await use(undefined)
    },
    { scope: 'worker', auto: true },
  ],
  // The worker's own server, whichever worker runs the test.
  baseURL,
})
