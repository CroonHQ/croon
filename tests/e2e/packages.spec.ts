import { expect, test, type Locator, type Page } from './test.ts'
import { createPerson, TEST_PASSWORD } from './installation.ts'

async function signIn(page: Page, email = 'ada@example.com'): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** A model of the spec's own with one text field and a record, created through the admin API. */
async function packageRecord(page: Page): Promise<{ recordId: string }> {
  const model = (await (
    await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'packageNote', kind: 'collection', label: 'Package notes' },
    })
  ).json()) as { model: { id: string } }
  await page.request.post('/api/admin/fields.create', {
    data: { modelId: model.model.id, apiKey: 'text', type: 'text', label: 'Text' },
  })
  const { record } = (await (
    await page.request.post('/api/admin/records.create', {
      data: { modelId: model.model.id, values: { text: 'As exported' } },
    })
  ).json()) as { record: { id: string } }

  return { recordId: record.id }
}

/** The row of the list showing the one package of `type`. */
function packageRow(page: Page, type: string): Locator {
  return page.getByRole('row').filter({ has: page.getByRole('cell', { name: type, exact: true }) })
}

/** The part of the page that uploads, previews, and imports packages. */
function importRegion(page: Page): Locator {
  return page.getByRole('region', { name: 'Import a package' })
}

/** Types the project's name, as the confirmation's label asks for it. */
async function typeProjectName(page: Page): Promise<void> {
  const field = importRegion(page).getByRole('textbox', {
    name: /^Type .+ to import into production$/,
  })
  const id = (await field.getAttribute('id')) ?? ''
  const label = (await page.locator(`label[for="${id}"]`).textContent()) ?? ''
  await field.fill(label.trim().replace(/^Type (.+) to import into production$/, '$1'))
}

/** The draft text of the spec's record, read through the admin API. */
async function recordText(page: Page, id: string): Promise<unknown> {
  const answer = (await (
    await page.request.post('/api/admin/records.get', { data: { id } })
  ).json()) as {
    record: { draft: { text: unknown } }
  }

  return answer.record.draft.text
}

test.describe.serial('packages', () => {
  test('picks a package to upload in the panel file picker', async ({ page }) => {
    await signIn(page)
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Packages' }).click()

    const upload = importRegion(page).getByRole('button', { name: 'Upload and check' })
    await expect(importRegion(page).getByText('No file chosen')).toBeVisible()
    await expect(upload).toBeDisabled()

    await importRegion(page)
      .getByLabel('Package (.zip)')
      .setInputFiles({ name: 'site.zip', mimeType: 'application/zip', buffer: Buffer.from('PK') })
    await expect(importRegion(page).getByText('site.zip')).toBeVisible()
    await expect(upload).toBeEnabled()
  })

  test('exports a content package and imports it back, replacing a record by its ID', async ({
    page,
  }) => {
    await signIn(page)
    const { recordId } = await packageRecord(page)

    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Packages' }).click()
    await expect(page.getByRole('heading', { name: 'Packages' })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Packages/)
    await expect(page.getByText('No packages yet')).toBeVisible()

    await page.getByRole('radio', { name: 'Content' }).check()
    await page.getByRole('switch', { name: /Include the media library's files/ }).uncheck()
    await page.getByRole('button', { name: 'Make package' }).click()
    await expect(page.getByRole('status').getByText('Package made')).toBeVisible({
      timeout: 30_000,
    })
    const row = packageRow(page, 'Content')
    await expect(row).toHaveCount(1)
    await expect(row).toContainText('Made here')

    const download = page.waitForEvent('download')
    await row.getByRole('link', { name: /^Download the package added / }).click()
    expect((await download).suggestedFilename()).toMatch(/^package-\d{8}-\d{6}-[0-9a-f]{32}\.zip$/)

    // Content changed after the export comes back as the package has it.
    const read = await page.request.post('/api/admin/records.get', { data: { id: recordId } })
    const { record } = (await read.json()) as { record: { meta: { version: number } } }
    await page.request.post('/api/admin/records.update', {
      data: { id: recordId, version: record.meta.version, values: { text: 'Changed here' } },
    })

    await row.getByRole('button', { name: 'Import' }).click()
    const preview = page.getByRole('group', { name: 'What to import' })
    await expect(preview).toBeVisible({ timeout: 30_000 })
    await expect(preview.getByRole('checkbox', { name: 'Content' })).toBeChecked()
    // The record changed here is replaced; what is already as the package has it is unchanged.
    await expect(preview.getByRole('row').filter({ hasText: 'Package notes' })).toHaveText(
      /^Package notes\s*0\s*1\s*0$/,
    )
    // The installation keeps the default name: the package says where it comes from without it.
    await expect(importRegion(page)).toContainText(
      /From a project with no name \(production\), made with Croon /,
    )

    // The installation runs in production: importing data needs the project's name typed.
    const importButton = importRegion(page).getByRole('button', { name: 'Import', exact: true })
    await expect(importButton).toBeDisabled()
    await typeProjectName(page)
    await importButton.click()
    await expect(page.getByRole('status').getByText('Package imported').first()).toBeVisible({
      timeout: 30_000,
    })
    await expect(
      importRegion(page).getByRole('listitem').filter({ hasText: 'Records' }),
    ).toHaveText(/^Records\s*0 added\s*1 replaced\s*\d+ unchanged$/)
    expect(await recordText(page, recordId)).toBe('As exported')

    // The same package again is recognised and taken only when confirmed.
    await importRegion(page).getByRole('button', { name: 'Close' }).click()
    await row.getByRole('button', { name: 'Import' }).click()
    await expect(page.getByText(/^This package was imported here before/)).toBeVisible({
      timeout: 30_000,
    })
    await expect(
      page
        .getByRole('group', { name: 'What to import' })
        .getByRole('row')
        .filter({ hasText: 'Package notes' }),
    ).toHaveText(/^Package notes\s*0\s*0\s*1$/)
    await expect(
      importRegion(page).getByRole('button', { name: 'Import', exact: true }),
    ).toBeDisabled()
    await typeProjectName(page)
    await expect(
      importRegion(page).getByRole('button', { name: 'Import', exact: true }),
    ).toBeDisabled()
    await page.getByRole('switch', { name: 'Import it again' }).check()
    await expect(
      importRegion(page).getByRole('button', { name: 'Import', exact: true }),
    ).toBeEnabled()
    await importRegion(page).getByRole('button', { name: 'Cancel' }).click()
    await expect(
      page.getByRole('status').getByText('Import cancelled: nothing has changed here'),
    ).toBeVisible()
  })

  test('exports a project package and imports it, keeping the structure as it is', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/packages')

    await page.getByRole('radio', { name: 'Schema & settings' }).check()
    await expect(
      page.getByRole('switch', { name: /Include the media library's files/ }),
    ).toHaveCount(0)
    await page.getByRole('button', { name: 'Make package' }).click()
    await expect(page.getByRole('status').getByText('Package made')).toBeVisible({
      timeout: 30_000,
    })
    const row = packageRow(page, 'Schema & settings')
    await expect(row).toContainText('Schema & settings')

    await row.getByRole('button', { name: 'Import' }).click()
    const preview = page.getByRole('group', { name: 'What to import' })
    await expect(preview).toBeVisible({ timeout: 30_000 })
    await expect(preview).toContainText('The schema and settings are the same as here.')
    await expect(preview.getByRole('checkbox', { name: 'Content' })).toHaveCount(0)

    await importRegion(page).getByRole('button', { name: 'Import', exact: true }).click()
    await expect(page.getByRole('status').getByText('Package imported').first()).toBeVisible({
      timeout: 30_000,
    })
    await expect(
      importRegion(page).getByRole('listitem').filter({ hasText: 'Schema & settings' }),
    ).toHaveText(/^Schema & settings\s*0 added\s*0 changed\s*0 removed$/)
    // Every file was already as the package has it: nothing waits in Schema › Changes.
    await expect(page.getByText('The structure waits to be applied.')).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Review the changes' })).toHaveCount(0)

    // A model made since is not in the package: the preview says it goes, with its records.
    const made = await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'packageExtra', kind: 'collection', label: 'Package extras' },
    })
    const { model } = (await made.json()) as { model: { id: string } }
    await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'title', type: 'text', label: 'Title' },
    })
    const created = await page.request.post('/api/admin/records.create', {
      data: { modelId: model.id, values: { title: 'Only here' } },
    })
    const { record } = (await created.json()) as { record: { id: string } }

    await page.reload()
    await row.getByRole('button', { name: 'Import' }).click()
    await expect(preview).toContainText('This structure cannot be applied here', {
      timeout: 30_000,
    })
    await expect(preview).toContainText(/Deleted\s*Package extras\s*1 record · Needs a migration/)
    await expect(preview.getByRole('checkbox', { name: 'Schema & settings' })).not.toBeChecked()
    const files = preview.getByText(/^Schema files: 0 new, \d changed, 1 removed\.$/)
    await expect(preview.getByText('models/packageExtra.json')).toBeHidden()
    await files.click()
    await expect(preview.getByText('models/packageExtra.json')).toBeVisible()
    await importRegion(page).getByRole('button', { name: 'Cancel' }).click()
    await expect(
      page.getByRole('status').getByText('Import cancelled: nothing has changed here'),
    ).toBeVisible()

    await page.request.post('/api/admin/records.delete', { data: { id: record.id } })

    // Without records it can be deleted: the preview warns of that.
    await page.reload()
    await row.getByRole('button', { name: 'Import' }).click()
    await expect(preview).toContainText('1 model it does not have will be deleted', {
      timeout: 30_000,
    })
    await expect(preview.getByRole('checkbox', { name: 'Schema & settings' })).toBeChecked()
    await importRegion(page).getByRole('button', { name: 'Cancel' }).click()
    await expect(
      page.getByRole('status').getByText('Import cancelled: nothing has changed here'),
    ).toBeVisible()
    const deleted = await page.request.post('/api/admin/models.delete', { data: { id: model.id } })
    expect(deleted.ok()).toBe(true)
  })

  test('explains how to install a new server from a package that carries Croon', async ({
    page,
  }) => {
    // Only complete packages carry Croon, and these tests reach no release
    // feed: the list says every package carries it, to show the dialog.
    await page.route('**/api/admin/packages.list', async (route) => {
      const answer = (await (await route.fetch()).json()) as {
        packages: { file: string; release: string | null }[]
      }
      answer.packages = answer.packages.map((item) => ({ ...item, release: '9.0.0' }))
      await route.fulfill({ json: { ...answer, installer: 'https://example.com/install.php' } })
    })
    await signIn(page)
    await page.goto('/admin/packages')

    await page.getByRole('radio', { name: 'Schema & settings' }).check()
    await page.getByRole('button', { name: 'Make package' }).click()

    const dialog = page.getByRole('dialog', { name: 'Install a new server from this package' })
    await expect(dialog).toBeVisible({ timeout: 30_000 })
    await expect(dialog).toContainText('The package carries Croon 9.0.0')
    await expect(dialog.getByRole('listitem')).toHaveCount(3)
    await expect(dialog.getByRole('link', { name: 'Download install.php' })).toHaveAttribute(
      'href',
      'https://example.com/install.php',
    )
    await expect(dialog.getByRole('link', { name: 'Download the package' })).toHaveAttribute(
      'href',
      /\/api\/admin\/packages\/package-.+\.zip$/,
    )
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()

    // Its Download opens the same explanation, which holds the package's own link.
    await packageRow(page, 'Schema & settings')
      .first()
      .getByRole('link', { name: /^Download the package added / })
      .click()
    await expect(dialog).toBeVisible()
  })

  test('lets a developer make and import a project package, leaving the settings to admins', async ({
    page,
  }) => {
    createPerson('Dev Packages', 'dev-packages@example.com', 'developer')
    await signIn(page, 'dev-packages@example.com')

    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Packages' }).click()
    await expect(page.getByRole('radio', { name: 'Complete' })).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Make a backup' })).toHaveCount(0)
    await page.getByRole('radio', { name: 'Schema & settings' }).check()
    await page.getByRole('button', { name: 'Make package' }).click()
    await expect(page.getByRole('status').getByText('Package made')).toBeVisible({
      timeout: 30_000,
    })

    // The newest package, the developer's, comes first once the list shows it.
    await expect(packageRow(page, 'Schema & settings')).toHaveCount(3)
    await packageRow(page, 'Schema & settings')
      .first()
      .getByRole('button', { name: 'Import' })
      .click()
    const preview = page.getByRole('group', { name: 'What to import' })
    await expect(preview).toContainText('Project settings are imported by admins only', {
      timeout: 30_000,
    })
    await importRegion(page).getByRole('button', { name: 'Import', exact: true }).click()
    await expect(page.getByRole('status').getByText('Package imported').first()).toBeVisible({
      timeout: 30_000,
    })
  })
})
