import { expect, test, type Page } from './test.ts'
import { mkdirSync, readdirSync, readFileSync, truncateSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { installationRoot, TEST_PASSWORD } from './installation.ts'
import { createBooks, operation } from './setup.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/**
 * Adds originals to the media library's folder, beside those the media
 * tests uploaded, so a backup with media takes several batches.
 */
function addMediaFiles(count: number): void {
  for (let index = 0; index < count; index++) {
    const folder = join(
      installationRoot,
      'media',
      `019a8b7c-0000-7000-8000-${index.toString(16).padStart(12, '0')}`,
      'r1',
    )
    mkdirSync(folder, { recursive: true })
    writeFileSync(join(folder, `file-${index}.txt`), `file ${index}`)
  }
}

test.describe.serial('backups', () => {
  test('makes a backup with media, shows its progress, checks it, downloads, checks again, and deletes it', async ({
    page,
  }) => {
    addMediaFiles(450)
    await signIn(page)
    // Slower batches, so the progress can be seen between them.
    await page.route('**/api/admin/backups.run', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 400))
      await route.continue()
    })

    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Backups' }).click()
    await expect(page.getByRole('heading', { name: 'Backups' })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Backups/)
    await expect(page.getByText('No backups yet')).toBeVisible()
    await expect(page.getByText(/^Free disk space: /)).toBeVisible()

    await page.getByRole('switch', { name: 'Include the media library' }).check()
    await page.getByRole('button', { name: 'Make backup' }).click()
    await expect(page.getByRole('status').getByText(/^Adding files: \d+ of \d+$/)).toBeVisible()
    await expect(page.getByRole('progressbar', { name: 'Backup progress' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Make backup' })).toBeDisabled()

    // Once made, it is checked without asking.
    await expect(
      page
        .getByRole('status')
        .getByText(/^Checking that the backup is complete: \d+ of \d+ files$/),
    ).toBeVisible({ timeout: 30_000 })
    await expect(page.getByRole('button', { name: 'Make backup' })).toBeDisabled()
    await expect(page.getByRole('status').getByText('Backup made and checked')).toBeVisible({
      timeout: 30_000,
    })
    const row = page.getByRole('row').filter({ hasText: /media files/ })
    await expect(row).toHaveCount(1)
    await expect(row).toContainText(
      /no models, no records, (project images, )?and \d{3} media files/,
    )
    await expect(row).toContainText('Made by hand')
    await row.getByText('Intact', { exact: true }).hover()
    await expect(page.locator('.app-tooltip__text--shown')).toHaveText(
      'Croon checked that the file is complete and undamaged.',
    )

    // The download is an attachment named after the backup.
    const download = page.waitForEvent('download')
    await row.getByRole('link', { name: /^Download the backup made / }).click()
    const file = (await download).suggestedFilename()
    expect(file).toMatch(/^backup-\d{8}-\d{6}-[0-9a-f]{6}\.zip$/)

    const response = await page.request.get(`/api/admin/backups/${file}`)
    expect(response.status()).toBe(200)
    expect(response.headers()['content-type']).toBe('application/zip')
    expect(response.headers()['content-disposition']).toBe(`attachment; filename=${file}`)
    expect((await response.body()).subarray(0, 4).toString('latin1')).toBe('PK\x03\x04')

    await row.getByRole('button', { name: /^More actions for the backup made / }).click()
    await page.getByRole('menuitem', { name: 'Check again' }).click()
    await expect(
      page.getByRole('status').getByText(`${file} is complete and undamaged`),
    ).toBeVisible({ timeout: 30_000 })
    await expect(row).toContainText('Intact')

    await row.getByRole('button', { name: /^More actions for the backup made / }).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    const dialog = page.getByRole('alertdialog')
    await expect(dialog).toContainText('Delete the backup made')
    await dialog.getByRole('button', { name: 'Delete backup' }).click()
    await expect(page.getByRole('status').getByText('Backup deleted')).toBeVisible()
    await expect(page.getByText('No backups yet')).toBeVisible()
  })

  test('leaves a backup whose check could not start in the list, to check by hand', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/backups')
    let refuse = (): void => {}
    const held = new Promise<void>((resolve) => (refuse = resolve))
    await page.route('**/api/admin/backups.verify', async (route) => {
      await held
      await route.abort()
    })
    await page.getByRole('button', { name: 'Make backup' }).click()
    // The finished backup cannot be cancelled while its check starts.
    await expect(page.getByRole('row').filter({ hasText: 'Made by hand' })).toBeVisible({
      timeout: 30_000,
    })
    await expect(page.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    refuse()
    await expect(page.getByRole('alert')).toHaveText(
      'The backup is made, but its check could not start. Use Check in the list.',
    )
    await expect(page.getByRole('progressbar')).toHaveCount(0)

    const row = page.getByRole('row').filter({ hasText: 'Made by hand' })
    await expect(row).toContainText('Not checked')

    await page.unroute('**/api/admin/backups.verify')
    await row.getByRole('button', { name: /^More actions for the backup made / }).click()
    await page.getByRole('menuitem', { name: 'Check', exact: true }).click()
    await expect(row).toContainText('Intact', { timeout: 30_000 })

    // A damaged file is an error, which stays until closed.
    const folder = join(installationRoot, 'storage/backups')
    const file = readdirSync(folder).find((name) => name.endsWith('.zip')) ?? ''
    truncateSync(join(folder, file), 1000)
    await row.getByRole('button', { name: /^More actions for the backup made / }).click()
    await page.getByRole('menuitem', { name: 'Check again' }).click()
    await expect(page.locator('.toast-region__toast--error')).toContainText(
      `${file} is damaged: make a new backup`,
      { timeout: 30_000 },
    )
    await expect(row.getByText('Damaged', { exact: true })).toBeVisible()
  })

  test('keeps the number of backups chosen', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/backups')
    await page.getByLabel('Backups to keep').fill('3')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(
      page.getByRole('status').getByText('The latest 3 backups will be kept'),
    ).toBeVisible()
    await page.reload()
    await expect(page.getByLabel('Backups to keep')).toHaveValue('3')
  })

  test('restores a backup from its file, saying first what that changes, and signs everyone out', async ({
    page,
  }) => {
    await createBooks(page.request)
    await page.goto('/admin/backups')
    await page.getByRole('button', { name: 'Make backup' }).click()
    await expect(page.getByRole('status').getByText('Backup made and checked')).toBeVisible({
      timeout: 30_000,
    })
    const row = page.getByRole('row').filter({ hasText: '1 model and 1 record' })
    const download = page.waitForEvent('download')
    await row.getByRole('link', { name: /^Download the backup made / }).click()
    const archive = await (await download).path()
    await row.getByRole('button', { name: /^More actions for the backup made / }).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete backup' }).click()
    await expect(row).toHaveCount(0)

    // What is added since the backup, and lost with it.
    await operation(page.request, 'models.create', {
      apiKey: 'later',
      kind: 'collection',
      label: 'Later',
    })

    // A file that is not a backup is refused.
    await page.getByLabel('Backup file (.zip)').setInputFiles({
      name: 'other.zip',
      mimeType: 'application/zip',
      buffer: Buffer.from('not a backup'),
    })
    await page.getByRole('button', { name: 'Upload and check' }).click()
    await expect(page.getByText(/^This is not a backup made by Croon/)).toBeVisible()

    await page.getByLabel('Backup file (.zip)').setInputFiles({
      name: 'backup.zip',
      mimeType: 'application/zip',
      buffer: readFileSync(archive),
    })
    await page.getByRole('button', { name: 'Upload and check' }).click()
    await expect(page.getByRole('status').getByText(/^Backup uploaded and checked/)).toBeVisible({
      timeout: 30_000,
    })
    await expect(row).toContainText(/Made by hand, uploaded /)

    await row.getByRole('button', { name: 'Restore' }).click()
    const dialog = page.getByRole('alertdialog')
    await expect(dialog).toContainText('Restore the backup made')
    await expect(dialog.getByText('In the backup').locator('..')).toContainText(
      '1 model and 1 record',
    )
    await expect(dialog.getByText('Now', { exact: true }).locator('..')).toContainText(
      '2 models and 1 record',
    )
    await expect(dialog.getByRole('note')).toContainText('Anything changed or added since is lost.')
    await expect(dialog).toContainText('This backup has no media files')
    await dialog.getByRole('button', { name: 'Restore backup' }).click()

    // The session went with the project as it was.
    await expect(page).toHaveURL(/\/admin\/login\?restored=1$/, { timeout: 30_000 })
    await expect(page.getByText(/^The backup is restored\. Sign in/)).toBeVisible()
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill(TEST_PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()

    const { models } = await operation<{ models: { apiKey: string }[] }>(page.request, 'schema.get')
    expect(models.map((model) => model.apiKey)).toEqual(['books'])

    // How it was before waits in the list, to go back to.
    await page.goto('/admin/backups')
    await expect(
      page.getByRole('row').filter({ hasText: 'Before restoring a backup' }),
    ).toContainText(/2 models and 1 record.*Intact/)
  })
})
