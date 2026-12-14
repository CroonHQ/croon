/**
 * Installs a second, fresh Croon from a complete package of the tests'
 * installation, as someone moving a project to a new server does: the
 * package is uploaded "by FTP" beside the new installation's files, and
 * `/install` moves it into `storage/packages/`, shows it for its password,
 * and restores it whole.
 *
 * The new installation is served on its own port (two after the tests'
 * one; the next is the webhook receiver's) by a PHP server this spec
 * starts and stops, laid out as `server.ts` lays out the first.
 */
import { spawn, type ChildProcess } from 'node:child_process'
import { copyFileSync, existsSync, mkdirSync, rmSync, symlinkSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { expect, test } from './test.ts'
import { installationRoot, port, TEST_PASSWORD } from './installation.ts'
import { operation, signInAsAda } from './setup.ts'

const repository = resolve(import.meta.dirname, '../..')
const restorePort = String(Number(port) + 2)
const restoreRoot = `${installationRoot}-restore`
const restoreUrl = `http://127.0.0.1:${restorePort}`
const PACKAGE_PASSWORD = 'a long package password'

let server: ChildProcess | null = null

/**
 * Exports a complete package of the tests' installation, with its people
 * and without the Croon release (the tests reach no release feed), and
 * returns its file name.
 */
async function exportPackage(request: import('./test.ts').APIRequestContext): Promise<string> {
  await request.post('/api/auth/login', {
    data: { email: 'ada@example.com', password: TEST_PASSWORD },
  })
  type Answer = { job: { id: string; state: string; report: { package?: { file: string } } } }
  let answer = (await (
    await request.post('/api/admin/packages.create', {
      data: {
        type: 'complete',
        media: false,
        users: true,
        release: false,
        password: PACKAGE_PASSWORD,
      },
    })
  ).json()) as Answer

  for (
    let batch = 0;
    ['checking', 'converting'].includes(answer.job.state) && batch < 500;
    batch++
  ) {
    answer = (await (
      await request.post('/api/admin/packages.run', { data: { id: answer.job.id } })
    ).json()) as Answer
  }

  return answer.job.report.package?.file ?? ''
}

test.describe.serial('installing from a package', () => {
  test.beforeAll(async ({ request }) => {
    // A model of its own, which the restored installation shows.
    await signInAsAda(request)
    await operation(request, 'models.create', {
      apiKey: 'packageNote',
      kind: 'collection',
      label: 'Package notes',
    })
    const file = await exportPackage(request)
    expect(file).toMatch(/\.zip$/)

    rmSync(restoreRoot, { recursive: true, force: true })
    mkdirSync(restoreRoot, { recursive: true })
    mkdirSync(join(restoreRoot, 'storage'), { recursive: true })
    mkdirSync(join(restoreRoot, 'media'))
    copyFileSync(join(repository, 'index.php'), join(restoreRoot, 'index.php'))
    copyFileSync(join(repository, 'media/.htaccess'), join(restoreRoot, 'media/.htaccess'))
    copyFileSync(join(repository, 'serve.php'), join(restoreRoot, 'serve.php'))
    copyFileSync(join(installationRoot, 'storage/packages', file), join(restoreRoot, 'revista.zip'))

    for (const folder of ['src', 'vendor', 'assets']) {
      symlinkSync(join(repository, folder), join(restoreRoot, folder))
    }

    server = spawn(
      'php',
      ['-S', `127.0.0.1:${restorePort}`, '-t', restoreRoot, join(restoreRoot, 'serve.php')],
      { stdio: 'ignore' },
    )

    await expect
      .poll(async () => (await fetch(`${restoreUrl}/api/health`).catch(() => null))?.status, {
        timeout: 10_000,
      })
      .toBe(200)
  })

  test.afterAll(() => {
    server?.kill()
    rmSync(restoreRoot, { recursive: true, force: true })
  })

  test('restores a complete package whole into a new installation', async ({ page }) => {
    await page.goto(`${restoreUrl}/install/`)

    await expect(page.getByRole('heading', { name: 'Server' })).toBeFocused()
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(page.getByRole('heading', { name: 'Database' })).toBeFocused()
    await page.getByRole('button', { name: 'Continue' }).click()

    await expect(page.getByRole('heading', { name: 'Starting point' })).toBeFocused()
    await expect(
      page.getByRole('group', { name: 'A package was found in the folder' }),
    ).toBeVisible()
    await expect(page.getByRole('radio', { name: /Continue with the package/ })).toBeChecked()
    // Moved out of the served folder as soon as the installer looked.
    expect(existsSync(join(restoreRoot, 'storage/packages/revista.zip'))).toBe(true)
    expect(existsSync(join(restoreRoot, 'revista.zip'))).toBe(false)
    // Its name stays hidden until the password opens it.
    await expect(page.getByText('revista.zip')).toHaveCount(0)

    // Without the package, the other starting points show instead of the password.
    await page.getByRole('radio', { name: /Continue without the package/ }).check()
    await expect(page.getByLabel('Package password')).toHaveCount(0)
    await expect(page.getByRole('radio', { name: /An empty installation/ })).toBeChecked()
    await page.getByRole('radio', { name: /Continue with the package/ }).check()
    await expect(page.getByRole('radio', { name: /An empty installation/ })).toHaveCount(0)

    // With it, the password is needed, and Continue opens the package.
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(page.getByText('Type the package’s password.')).toBeVisible()
    await page.getByLabel('Package password').fill('not the password')
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(
      page.getByText('This is not the password the package was made with.'),
    ).toBeVisible()
    await page.getByLabel('Package password').fill(PACKAGE_PASSWORD)
    await page.getByRole('button', { name: 'Continue' }).click()

    // The one package the password opens is chosen, and the step went on.
    await expect(page.getByRole('heading', { name: 'Account' })).toBeFocused()
    await page.getByRole('button', { name: 'Back' }).click()
    const choice = page.getByRole('radio', { name: /revista\.zip/ })
    await expect(choice).toBeChecked()
    await expect(choice.locator('..')).toContainText('It includes people and secrets.')
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(page.getByRole('heading', { name: 'Account' })).toBeFocused()
    await page.getByLabel('Your name').fill('Grace Hopper')
    await page.getByLabel('Email').fill('grace@example.com')
    await page.getByLabel('Password', { exact: true }).fill(TEST_PASSWORD)
    await page.getByRole('button', { name: 'Install Croon' }).click()

    await expect(page.getByRole('heading', { name: 'Croon is installed' })).toBeFocused({
      timeout: 60_000,
    })
    await page.getByRole('link', { name: 'Go to the admin panel' }).click()

    // The installer signed its administrator in; the structure and people came with the package.
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Package notes', exact: true })).toBeVisible()
    await page.goto(`${restoreUrl}/admin/team`)
    await expect(page.getByText('ada@example.com')).toBeVisible()
  })
})
