/**
 * Installs a second, fresh Croon with the example project, looks at what
 * it brings, and removes it whole from Schema › Sample content.
 *
 * The new installation is served on its own port (three after the tests'
 * one; the next two are the webhook receiver's and the package restore's)
 * by a PHP server this spec starts and stops, laid out as `server.ts` lays
 * out the first.
 */
import { spawn, type ChildProcess } from 'node:child_process'
import { copyFileSync, mkdirSync, rmSync, symlinkSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { expect, test } from './test.ts'
import { installationRoot, port, TEST_PASSWORD } from './installation.ts'

const repository = resolve(import.meta.dirname, '../..')
const examplePort = String(Number(port) + 3)
const exampleRoot = `${installationRoot}-example`
const exampleUrl = `http://127.0.0.1:${examplePort}`
const MODELS = ['Projects', 'Clients', 'Services', 'Team', 'Journal', 'Pages', 'Site settings']

let server: ChildProcess | null = null

test.describe.serial('installing with the example project', () => {
  test.beforeAll(async () => {
    rmSync(exampleRoot, { recursive: true, force: true })
    mkdirSync(exampleRoot, { recursive: true })
    mkdirSync(join(exampleRoot, 'storage'))
    mkdirSync(join(exampleRoot, 'media'))
    copyFileSync(join(repository, 'index.php'), join(exampleRoot, 'index.php'))
    copyFileSync(join(repository, 'media/.htaccess'), join(exampleRoot, 'media/.htaccess'))
    copyFileSync(join(repository, 'serve.php'), join(exampleRoot, 'serve.php'))

    for (const folder of ['src', 'vendor', 'assets']) {
      symlinkSync(join(repository, folder), join(exampleRoot, folder))
    }

    server = spawn(
      'php',
      ['-S', `127.0.0.1:${examplePort}`, '-t', exampleRoot, join(exampleRoot, 'serve.php')],
      { stdio: 'ignore' },
    )

    await expect
      .poll(async () => (await fetch(`${exampleUrl}/api/health`).catch(() => null))?.status, {
        timeout: 10_000,
      })
      .toBe(200)
  })

  test.afterAll(() => {
    server?.kill()
    rmSync(exampleRoot, { recursive: true, force: true })
  })

  test('installs the example project, which the panel then removes whole', async ({ page }) => {
    await page.goto(`${exampleUrl}/install/`)

    await expect(page.getByRole('heading', { name: 'Server' })).toBeFocused()
    await page.getByRole('button', { name: 'Continue' }).click()
    await page.getByRole('button', { name: 'Continue' }).click()

    // Starting empty stays the default; the example sits beside it.
    await expect(page.getByRole('heading', { name: 'Starting point' })).toBeFocused()
    await expect(page.getByRole('radio', { name: /An empty installation/ })).toBeChecked()
    const example = page.getByRole('radio', { name: /Start with an example project/ })
    await expect(example).toBeEnabled()
    await expect(example.locator('..')).toContainText('Schema › Sample content')
    await example.check()
    await expect(page.getByRole('radio', { name: /An empty installation/ })).not.toBeChecked()
    await page.getByRole('button', { name: 'Continue' }).click()

    await page.getByRole('radio', { name: /Production/ }).check()
    await page.getByLabel('Your name').fill('Grace Hopper')
    await page.getByLabel('Email').fill('grace@example.com')
    await page.getByLabel('Password', { exact: true }).fill(TEST_PASSWORD)
    await page.getByRole('button', { name: 'Install Croon' }).click()

    await expect(page.getByRole('heading', { name: 'Croon is installed' })).toBeFocused({
      timeout: 60_000,
    })
    await page.getByRole('link', { name: 'Go to the admin panel' }).click()

    await page.getByLabel('Email').fill('grace@example.com')
    await page.getByLabel('Password').fill(TEST_PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()

    // The example's models are in the sidebar, and its records are samples.
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    // "Team" is also the people's page, so look in the Content section only.
    const sidebar = page.getByRole('navigation', { name: 'Main' }).locator('#app-nav-content')
    for (const label of MODELS) {
      await expect(sidebar.getByRole('link', { name: label, exact: true })).toBeVisible()
    }

    await sidebar.getByRole('link', { name: 'Projects', exact: true }).click()
    await expect(page.locator('tbody tr').first()).toBeVisible()
    await expect(page.locator('tbody').getByText('Sample', { exact: true }).first()).toBeVisible()

    // Fields side by side line up, also when only one of them has a hint.
    await sidebar.getByRole('link', { name: 'Services', exact: true }).click()
    await page.locator('tbody tr').first().getByRole('link').first().click()
    const price = await page.getByLabel(/^Price from/).boundingBox()
    const colour = await page.getByLabel(/^Colour/).boundingBox()
    expect(price).not.toBeNull()
    expect(colour?.y).toBe(price?.y)

    // Schema › Sample content offers to remove it, and says what goes.
    await page.goto(`${exampleUrl}/admin/samples`)
    const section = page.getByRole('region', { name: 'Example project' })
    await expect(section).toContainText('This installation started with the example project')
    await expect(section).toContainText('11 models: Clients, Gallery, Hero,')
    await expect(section).toContainText('21 records')
    await section.getByRole('button', { name: 'Remove the example project' }).click()

    const dialog = page.getByRole('alertdialog', { name: 'Remove the example project?' })
    await expect(dialog).toContainText('These models will be deleted: Clients, Gallery, Hero,')
    await expect(dialog).toContainText('This cannot be undone.')
    // Nothing was written by hand, so no name is asked for.
    await expect(dialog.getByLabel(/^Type .* to confirm$/)).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Remove the example project' }).click()

    await expect(
      page.getByText('Example project removed successfully: 11 models, 21 records, 13 images.'),
    ).toBeVisible()
    await expect(section).toHaveCount(0)
    await page
      .getByRole('navigation', { name: 'Main' })
      .getByRole('button', { name: 'Content' })
      .click()
    for (const label of MODELS) {
      await expect(sidebar.getByRole('link', { name: label, exact: true })).toHaveCount(0)
    }
  })
})
