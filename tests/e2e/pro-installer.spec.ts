import { expect, test, type Page } from './test.ts'
import { execFileSync, spawn, type ChildProcess } from 'node:child_process'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { installationRoot, port, TEST_PASSWORD } from './installation.ts'

/** Where the development license service listens, past the test license service's port. */
const servicePort = Number(port) + 4
const repository = resolve(import.meta.dirname, '../..')
const version = '9.0.0'

let releases = ''
let service: ChildProcess | null = null

/** Makes the license service offer a Pro release. */
function release(offered: string): void {
  execFileSync('php', [
    resolve(import.meta.dirname, 'pro-release.php'),
    installationRoot,
    releases,
    offered,
    `http://127.0.0.1:${servicePort}`,
  ])
}

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

test.describe.serial('installing Croon Pro', () => {
  test.beforeAll(async () => {
    releases = mkdtempSync(join(tmpdir(), 'croon-e2e-pro-'))
    release(version)
    service = spawn(
      'php',
      ['-S', `127.0.0.1:${servicePort}`, join(repository, 'bin/dev-license-service.php')],
      { env: { ...process.env, CROON_RELEASES: releases }, stdio: 'ignore' },
    )
    await expect
      .poll(async () => {
        try {
          return (await fetch(`http://127.0.0.1:${servicePort}/files/none`)).status
        } catch {
          return 0
        }
      })
      .toBe(404)
  })

  test.afterAll(() => {
    service?.kill()
    rmSync(releases, { recursive: true, force: true })
  })

  test('installs the Croon Pro release the key offers, with its progress', async ({ page }) => {
    await signIn(page)
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Updates' }).click()
    await page.getByRole('tab', { name: 'Pro' }).click()
    await page.getByRole('textbox', { name: /license key/i }).fill('CROON-TEST-0000-1234')
    await page.getByRole('button', { name: 'Activate' }).click()

    const install = page.getByRole('button', {
      name: new RegExp(`Install Croon Pro ${version}|Update to ${version}`),
    })
    await expect(page.getByText(`Croon Pro ${version} is available (`)).toBeVisible()
    // The sidebar and the tab say it too, until it is installed.
    const marks = page.getByText(`Croon Pro ${version} is available`, { exact: true })
    await expect(marks).toHaveCount(2)
    await install.click()

    await expect(
      page.getByText(`Croon Pro ${version} is installed. Reload the panel`),
    ).toBeVisible()
    await expect(marks).toHaveCount(0)
    await page.getByRole('button', { name: 'Reload' }).click()
    await expect(page.getByText('Installed', { exact: true })).toBeVisible()
    await expect(page.getByText(version, { exact: true })).toBeVisible()
    await expect(page.getByText('This is the latest Croon Pro your license offers.')).toBeVisible()
  })

  test('offers a newer Pro found from the Croon tab, with the Pro tab already open', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/updates?tab=pro')
    await expect(page.getByText('This is the latest Croon Pro your license offers.')).toBeVisible()

    release('9.1.0')
    await page.getByRole('tab', { name: 'Croon', exact: true }).click()
    await page.getByRole('button', { name: 'Check for updates' }).click()
    await page.getByRole('tab', { name: 'Pro Croon Pro 9.1.0 is available' }).click()
    await expect(page.getByRole('button', { name: 'Update to 9.1.0' })).toBeVisible()
  })
})
