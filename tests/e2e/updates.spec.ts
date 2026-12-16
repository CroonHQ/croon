import { expect, test, type Page } from './test.ts'
import { execFileSync } from 'node:child_process'
import {
  appendFileSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { createServer, type Server } from 'node:http'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { installationRoot, port, TEST_PASSWORD } from './installation.ts'
import { operation } from './setup.ts'

/** Where the tests' release feed listens, past the webhook receiver's port. */
const feedPort = Number(port) + 2
const release = '99.0.0'
/** The Croon Pro the license service offers for that release's contract, once the test offers it. */
const pro = '99.1.0'
let proOffered = false

let feedFolder = ''
let feed: Server | null = null

/** Points the installation at a feed of a newer release signed with a key made for this run. */
function useTestRelease(folder: string): void {
  execFileSync('php', [
    resolve(import.meta.dirname, 'test-release.php'),
    installationRoot,
    folder,
    `http://127.0.0.1:${feedPort}/stable.json`,
    release,
  ])
}

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

test.describe.serial('updates', () => {
  test.beforeAll(async () => {
    feedFolder = mkdtempSync(join(tmpdir(), 'croon-e2e-feed-'))
    useTestRelease(feedFolder)
    feed = createServer((request, response) => {
      const name = (request.url ?? '').replace(/^\/(files\/)?/, '')

      if (request.method === 'POST') {
        const offer = { version: pro, manifest: `files/croon-pro-${pro}.json`, archive: 'pro.zip' }
        const answer =
          name === 'v1/pro'
            ? { release: proOffered ? offer : null }
            : { token: null, domains: [] as string[] }
        response.writeHead(200).end(JSON.stringify(answer))

        return
      }

      try {
        response
          .writeHead(200)
          .end(readFileSync(join(feedFolder, name.replace(/[^a-z0-9.-]/gi, ''))))
      } catch {
        response.writeHead(404).end()
      }
    })
    await new Promise<void>((done) => feed?.listen(feedPort, '127.0.0.1', done))
  })

  test.afterAll(async () => {
    await new Promise((done) => feed?.close(done))
    rmSync(feedFolder, { recursive: true, force: true })
  })

  test('checks for a release, downloads and verifies it, and waits to install it', async ({
    page,
  }) => {
    await signIn(page)
    // The Pro tab reads the license only once it is opened.
    let licenseReads = 0
    page.on('request', (request) => {
      if (request.url().endsWith('/api/admin/license.get')) licenseReads++
    })
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Updates' }).click()

    await expect(page.getByRole('heading', { name: 'Updates' })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Updates/)
    await expect(page.getByText(/^Croon \S+, on PHP \S+$/)).toBeVisible()
    expect(licenseReads).toBe(0)

    // Rules edited on the server are kept, and the update says so.
    const mediaRules = join(installationRoot, 'media/.htaccess')
    const shippedRules = readFileSync(mediaRules, 'utf8')
    appendFileSync(mediaRules, '# a rule of our own\n')

    await page.getByRole('button', { name: 'Check for updates' }).click()
    const available = page.getByRole('region', { name: `Croon ${release} is available` })
    await expect(available).toBeVisible()
    await expect(available.getByRole('link', { name: 'Release notes' })).toHaveAttribute(
      'href',
      `https://example.com/notes/${release}`,
    )
    await expect(available.getByRole('listitem').filter({ hasText: 'Missing' })).toHaveCount(0)
    await expect(available.getByRole('link', { name: 'Go to Backups' })).toBeVisible()

    const update = available.getByRole('button', { name: `Update to ${release}` })
    await expect(update).toBeDisabled()
    await available.getByLabel('I have a recent backup, or accept the risk').check()
    await update.click()

    const progress = page.getByRole('region', { name: 'Update progress' })
    await expect(progress.getByRole('status')).toHaveText(`Ready to install Croon ${release}`)
    await expect(progress).toContainText(
      'config.php, storage, media, and schema are never touched, except the server rules Croon ships in them.',
    )
    await expect(progress.getByRole('note')).toHaveText(
      /^media\/\.htaccess was edited on this server or cannot be written, so the update keeps it/,
    )
    await expect(progress.getByRole('button', { name: 'Install now' })).toBeVisible()

    // The update survives leaving the page.
    await page.reload()
    await expect(progress.getByRole('button', { name: 'Install now' })).toBeVisible()

    // A site that is building is named, since the update could make its build
    // fail; the update can be installed all the same.
    const added = await operation<{ deploy: { id: string; reportPath: string } }>(
      page.request,
      'deploys.create',
      {
        name: 'Production site',
        url: `http://127.0.0.1:${feedPort}/deploy`,
        allowPrivateNetwork: true,
        runOnPublish: false,
      },
    )
    const report = async (status: string): Promise<void> => {
      const response = await page.request.post(added.deploy.reportPath, { form: { status } })
      expect(response.ok(), await response.text()).toBe(true)
    }
    const building = progress.getByText(/^Production site is being deployed right now\./)
    await report('started')
    await page.reload()
    await expect(building).toBeVisible()
    await expect(progress.getByRole('button', { name: 'Install now' })).toBeEnabled()
    await report('succeeded')
    await page.reload()
    await expect(progress.getByRole('button', { name: 'Install now' })).toBeVisible()
    await expect(building).toHaveCount(0)
    await operation(page.request, 'deploys.delete', { id: added.deploy.id })

    await progress.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('status').getByText('Update cancelled')).toBeVisible()
    await expect(progress).toBeHidden()
    await expect(available).toBeVisible()
    writeFileSync(mediaRules, shippedRules)
  })

  test('explains a release whose signature does not verify', async ({ page }) => {
    // A new key for the same feed: the published manifest is no longer trusted.
    const other = mkdtempSync(join(tmpdir(), 'croon-e2e-other-'))
    useTestRelease(other)
    rmSync(other, { recursive: true, force: true })

    await signIn(page)
    await page.goto('/admin/updates')
    await page.getByRole('button', { name: 'Check for updates' }).click()

    await expect(page.getByRole('alert')).toHaveText(
      'The release is not signed by a trusted key. Nothing was installed.',
    )
    useTestRelease(feedFolder)
  })

  test('says to commit and deploy where the installation is a Git repository', async ({ page }) => {
    const repository = join(installationRoot, '.git')
    mkdirSync(repository)

    try {
      await signIn(page)
      await page.goto('/admin/updates')
      await page.getByRole('button', { name: 'Check for updates' }).click()

      const available = page.getByRole('region', { name: `Croon ${release} is available` })
      await expect(available.getByText('This installation is a Git repository.')).toBeVisible()
      await expect(available.getByText(/commit them and deploy/)).toBeVisible()
      await expect(available.getByRole('button', { name: `Update to ${release}` })).toBeVisible()
    } finally {
      rmSync(repository, { recursive: true, force: true })
    }
  })

  test('announces a release but leaves installing it to the deployment', async ({ page }) => {
    // config.php says the project's deployment copies the code.
    const configFile = join(installationRoot, 'config.php')
    const written = readFileSync(configFile, 'utf8')
    expect(written).toContain("'mode' => 'builtin'")
    writeFileSync(configFile, written.replace("'mode' => 'builtin'", "'mode' => 'deployment'"))

    try {
      await signIn(page)
      await page.goto('/admin/updates')
      await page.getByRole('button', { name: 'Check for updates' }).click()

      const available = page.getByRole('region', { name: `Croon ${release} is available` })
      await expect(available.getByText('This installation is updated by deploying.')).toBeVisible()
      await expect(available.getByRole('button', { name: `Update to ${release}` })).toHaveCount(0)
      await expect(page.getByText('Install a release you upload')).toHaveCount(0)
    } finally {
      writeFileSync(configFile, written)
    }
  })

  test('updates to a major the installed Croon Pro is not made for, once accepted', async ({
    page,
  }) => {
    execFileSync('php', [resolve(import.meta.dirname, 'install-pro.php'), installationRoot])
    execFileSync('php', [
      resolve(import.meta.dirname, 'pro-release.php'),
      installationRoot,
      feedFolder,
      pro,
      `http://127.0.0.1:${feedPort}`,
      '99',
    ])
    writeFileSync(
      join(installationRoot, 'storage/license.json'),
      JSON.stringify({
        key: 'CROON-TEST-0000-1234',
        token: null,
        domains: [],
        checkedAt: '2026-11-27 10:00:00',
        error: null,
      }),
    )

    await signIn(page)
    await page.goto('/admin/updates')
    const check = page.getByRole('button', { name: 'Check for updates' })
    await check.click()
    await expect(
      page.getByText('Your license covers no Croon Pro for that version yet.'),
    ).toBeVisible()

    proOffered = true
    await check.click()
    const available = page.getByRole('region', { name: `Croon ${release} is available` })
    await expect(available).toContainText(`until you install Croon Pro ${pro} in Settings`)
    const update = available.getByRole('button', { name: `Update to ${release}` })
    await available.getByLabel('I have a recent backup, or accept the risk').check()
    await expect(update).toBeDisabled()
    await available.getByLabel(`I will install Croon Pro ${pro} after updating`).check()
    await update.click()

    const progress = page.getByRole('region', { name: 'Update progress' })
    await expect(progress.getByRole('status')).toHaveText(`Ready to install Croon ${release}`)
    await progress.getByRole('button', { name: 'Cancel' }).click()
    await expect(progress).toBeHidden()

    // The same release uploaded by hand waits for the same acceptance.
    await page.getByText('Install a release you upload').click()
    await page.getByLabel('Release ZIP').setInputFiles(join(feedFolder, `croon-${release}.zip`))
    await page
      .getByLabel('Signed manifest (.json)')
      .setInputFiles(join(feedFolder, `croon-${release}.json`))
    const submit = page.getByRole('button', { name: 'Upload and verify' })
    await submit.click()
    const upload = page.getByRole('group').filter({ has: submit })
    await upload.getByLabel(`I will install Croon Pro ${pro} after updating`).check()
    await submit.click()
    await expect(progress.getByRole('status')).toHaveText(`Ready to install Croon ${release}`)
    await progress.getByRole('button', { name: 'Cancel' }).click()
    await expect(progress).toBeHidden()
  })
})
