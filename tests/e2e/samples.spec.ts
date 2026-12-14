import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

const configFile = join(installationRoot, 'config.php')

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeAttached()
}

test.describe.serial('Sample content', () => {
  /** The config as the installer wrote it, put back when the project goes live. */
  let original = ''
  /** The model the first test makes, which the next one fills again. */
  let modelId = ''

  // The tests' installation is a production one, where samples are not made.
  test.beforeAll(() => {
    original = readFileSync(configFile, 'utf8')
    writeFileSync(
      configFile,
      original.replace(/(['"]environment['"]\s*=>\s*['"])production(['"])/, '$1development$2'),
    )
  })

  test('makes sample records, marks them in the list, and removes them', async ({ page }) => {
    await signIn(page)
    const created = await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'sampleNote', kind: 'collection', label: 'Sample notes' },
    })
    expect(created.ok()).toBe(true)
    const { model } = (await created.json()) as { model: { id: string } }
    modelId = model.id
    const field = await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'title', type: 'text', label: 'Title', required: true },
    })
    expect(field.ok()).toBe(true)
    const cover = await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'cover', type: 'media', label: 'Cover' },
    })
    expect(cover.ok()).toBe(true)

    await page.goto('/admin/samples')
    await expect(page.getByRole('heading', { name: 'Sample content', level: 1 })).toBeVisible()
    const row = page
      .getByRole('listitem')
      .filter({ hasText: 'Sample notes' })
      .filter({ hasText: /sample records?/ })
    await expect(row).toContainText('0 sample records')
    await expect(row.getByRole('button', { name: /Remove/ })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Remove all sample records' })).toHaveCount(0)

    // The rows only count; one form above them generates.
    await expect(row.getByRole('button', { name: /Generate/ })).toHaveCount(0)
    await expect(row.getByRole('spinbutton')).toHaveCount(0)
    const form = page.getByRole('form', { name: 'Generate sample records' })
    const records = form.getByLabel('Records to make')
    await records.fill('3')
    await form.getByLabel('Model to make them in').selectOption({ label: 'Sample notes' })
    await expect(records).toHaveValue('3')
    await form.getByRole('button', { name: 'Generate' }).click()
    await expect(row).toContainText('3 sample records')
    await expect(page.getByText('3 records created')).toBeVisible()
    // The cover field gets placeholder pictures, a few shared by every record.
    const files = page.getByText(/^3 sample files in the media library\./)
    await expect(files).toBeVisible()

    await page.goto('/admin/media')
    await expect(page.getByText('1600 × 1067 · Sample')).toHaveCount(3)

    // The record list marks each one.
    await page.goto('/admin/content/sampleNote')
    await expect(page.locator('tbody tr')).toHaveCount(3)
    await expect(page.locator('tbody').getByText('Sample', { exact: true })).toHaveCount(3)

    // A record someone wrote, so the list has both kinds, linked to a sample.
    const samples = await page.request.post('/api/admin/records.list', { data: { modelId } })
    const { records: made } = (await samples.json()) as { records: { id: string }[] }
    const related = await page.request.post('/api/admin/fields.create', {
      data: {
        modelId,
        apiKey: 'related',
        type: 'relation',
        label: 'Related',
        settings: { models: [modelId] },
      },
    })
    expect(related.ok()).toBe(true)
    const written = await page.request.post('/api/admin/records.create', {
      data: { modelId, values: { title: 'Written here', related: made[0]?.id } },
    })
    expect(written.ok()).toBe(true)

    // The count on the sample content page opens the list with only the samples.
    await page.goto('/admin/samples')
    await row.getByRole('link', { name: '3 sample records' }).click()
    await expect(page.locator('tbody tr')).toHaveCount(3)
    await expect(page.locator('tbody').getByText('Written here')).toHaveCount(0)

    // The filter dialog offers the opposite, in place of that filter.
    await page.getByRole('button', { name: 'Filter', exact: true }).click()
    const filter = page.getByRole('dialog')
    await filter.getByLabel('Filter by').selectOption({ label: 'Sample content' })
    await filter.getByLabel('Condition').selectOption({ label: 'no' })
    await filter.locator('button[type=submit]').click()
    await expect(page.locator('tbody tr')).toHaveCount(1)
    await expect(page.locator('tbody').getByText('Written here')).toBeVisible()

    // In development the dashboard has nothing to warn about.
    const listed = page.waitForResponse('**/api/admin/samples.list')
    await page.goto('/admin')
    await listed
    await expect(page.getByText(/sample records? (is|are) published/)).toHaveCount(0)

    // Removing asks first, and leaves no sample behind.
    await page.goto('/admin/samples')
    await row.getByRole('button', { name: /Remove/ }).click()
    const dialog = page.getByRole('alertdialog')
    await expect(dialog).toContainText('Delete 3 sample records of Sample notes?')
    await expect(dialog).toContainText('1 other record links to them')
    await expect(dialog).toContainText('Sample files of the media library that nothing uses')
    await dialog.getByRole('button', { name: 'Delete records' }).click()
    await expect(row).toContainText('0 sample records')
    await expect(page.getByText('3 sample files deleted')).toBeVisible()
    await expect(files).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Remove all sample records' })).toHaveCount(0)

    // Only the record someone wrote is left, and samples are no longer a filter.
    await page.goto('/admin/content/sampleNote')
    await expect(page.locator('tbody tr')).toHaveCount(1)
    await page.getByRole('button', { name: 'Filter', exact: true }).click()
    await expect(filter.getByRole('option', { name: 'Status' })).toHaveCount(1)
    await expect(filter.getByRole('option', { name: 'Sample content' })).toHaveCount(0)

    // The next test starts with no records.
    const { record } = (await written.json()) as { record: { id: string } }
    const deleted = await page.request.post('/api/admin/records.delete', {
      data: { id: record.id },
    })
    expect(deleted.ok()).toBe(true)
  })

  test('converts samples into real content, one from its page and several from the list', async ({
    page,
  }) => {
    await signIn(page)
    const generated = await page.request.post('/api/admin/samples.generate', {
      data: { modelId, count: 4 },
    })
    expect(generated.ok()).toBe(true)

    await page.goto('/admin/content/sampleNote')
    const badges = page.locator('tbody').getByText('Sample', { exact: true })
    await expect(badges).toHaveCount(4)
    await page.locator('tbody tr').first().getByRole('link').first().click()

    // One record, from its own menu, which then has nothing more to keep.
    const menu = page.getByRole('button', { name: 'More actions for this record' })
    const action = page.getByRole('menuitem', { name: 'Convert into real content' })
    await menu.click()
    await action.click()
    const dialog = page.getByRole('alertdialog')
    await expect(dialog).toContainText('This cannot be undone.')
    await dialog.getByRole('button', { name: 'Convert into real content' }).click()
    await expect(page.getByText('It is no longer sample content')).toBeVisible()
    await menu.click()
    await expect(page.getByRole('menuitem', { name: 'Duplicate' })).toBeVisible()
    await expect(action).toHaveCount(0)
    await page.keyboard.press('Escape')

    // Several, from the list: only while every record ticked is a sample.
    await page.goto('/admin/content/sampleNote')
    await expect(badges).toHaveCount(3)
    const bar = page.getByRole('group', { name: 'Selected records' })
    const keep = bar.getByRole('button', { name: 'Convert into real content' })
    await page.getByRole('checkbox', { name: 'Select all 4 shown' }).check()
    await expect(bar).toBeVisible()
    await expect(keep).toHaveCount(0)
    await page.locator('tbody tr').filter({ hasNotText: 'Sample' }).getByRole('checkbox').uncheck()
    await page
      .locator('tbody tr')
      .filter({ hasText: 'Sample' })
      .first()
      .getByRole('checkbox')
      .uncheck()
    await keep.click()
    await dialog.getByRole('button', { name: 'Convert into real content' }).click()
    await expect(page.getByText('2 converted into real content')).toBeVisible()
    await expect(badges).toHaveCount(1)

    // Removing samples leaves the records kept, and the files they use.
    await page.goto('/admin/samples')
    await page.getByRole('button', { name: 'Remove all sample records' }).click()
    await dialog.getByRole('button', { name: 'Delete records' }).click()
    await expect(page.getByText('1 record deleted')).toBeVisible()
    await page.goto('/admin/content/sampleNote')
    await expect(page.locator('tbody tr')).toHaveCount(3)
    await page.goto('/admin/media')
    await expect(page.getByText(/· Sample$/).first()).toBeVisible()

    // The next test starts with no records.
    const listed = await page.request.post('/api/admin/records.list', { data: { modelId } })
    const { records } = (await listed.json()) as { records: { id: string }[] }

    for (const { id } of records) {
      expect((await page.request.post('/api/admin/records.delete', { data: { id } })).ok()).toBe(
        true,
      )
    }
  })

  test('converts every sample of a model into real content from the sample content page', async ({
    page,
  }) => {
    await signIn(page)
    const generated = await page.request.post('/api/admin/samples.generate', {
      data: { modelId, count: 3 },
    })
    expect(generated.ok()).toBe(true)

    await page.goto('/admin/samples')
    await page
      .getByRole('button', { name: 'Convert the sample records of Sample notes into real content' })
      .click()
    const dialog = page.getByRole('alertdialog')
    await expect(dialog).toContainText('3 sample records of Sample notes become real content.')
    await expect(dialog).toContainText('This cannot be undone.')
    await dialog.getByRole('button', { name: 'Convert records' }).click()
    await expect(page.getByText('3 records converted into real content')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Convert all into real content' })).toHaveCount(0)

    await page.goto('/admin/content/sampleNote')
    await expect(page.locator('tbody tr')).toHaveCount(3)
    await expect(page.locator('tbody').getByText('Sample', { exact: true })).toHaveCount(0)

    // The next test starts with no records.
    const listed = await page.request.post('/api/admin/records.list', { data: { modelId } })
    const { records } = (await listed.json()) as { records: { id: string }[] }

    for (const { id } of records) {
      expect((await page.request.post('/api/admin/records.delete', { data: { id } })).ok()).toBe(
        true,
      )
    }
  })

  test('generates in every model, one after the other, leaving a singleton with its record out', async ({
    page,
  }) => {
    await signIn(page)
    const created = await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'sampleSettings', kind: 'singleton', label: 'Sample settings' },
    })
    expect(created.ok()).toBe(true)
    const { model } = (await created.json()) as { model: { id: string } }
    const field = await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'tagline', type: 'text', label: 'Tagline' },
    })
    expect(field.ok()).toBe(true)

    await page.goto('/admin/samples')
    const form = page.getByRole('form', { name: 'Generate sample records' })
    const choice = form.getByLabel('Model to make them in')
    await expect(choice).toHaveValue('every')
    await expect(choice.getByRole('option', { name: 'Sample settings' })).toHaveCount(1)
    await expect(form).toContainText('A singleton gets its one record')
    await form.getByLabel('Records to make').fill('2')
    await form.getByRole('button', { name: 'Generate' }).click()

    const notes = page.getByRole('listitem').filter({ hasText: 'Sample notes' })
    const settings = page.getByRole('listitem').filter({ hasText: 'Sample settings' })
    await expect(notes).toContainText('2 sample records')
    await expect(settings).toContainText('1 sample record')
    await expect(page.getByText('3 records created')).toBeVisible()
    // The singleton has its record now, so the form no longer offers it.
    await expect(settings).toContainText('Its record already exists.')
    await expect(choice.getByRole('option', { name: 'Sample settings' })).toHaveCount(0)

    // The next test starts with no samples and only the collection.
    await page.getByRole('button', { name: 'Remove all sample records' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete records' }).click()
    await expect(page.getByText('3 records deleted')).toBeVisible()
    const deleted = await page.request.post('/api/admin/models.delete', { data: { id: model.id } })
    expect(deleted.ok()).toBe(true)
  })

  test('warns on the dashboard while samples are published outside development', async ({
    page,
  }) => {
    await signIn(page)
    const generated = await page.request.post('/api/admin/samples.generate', {
      data: { modelId, count: 2 },
    })
    expect(generated.ok()).toBe(true)

    // The project goes live with its samples in it.
    writeFileSync(configFile, original)

    await page.goto('/admin')
    const warning = page.getByText('2 sample records are published on the site.')
    await expect(warning).toBeVisible()
    await page.getByRole('link', { name: 'Review and remove them' }).click()

    // Here samples are removed, never made.
    await expect(page.getByRole('heading', { name: 'Sample content', level: 1 })).toBeVisible()
    await expect(page.getByText('Samples are made in development only.')).toBeVisible()
    await expect(page.getByRole('button', { name: /Generate/ })).toHaveCount(0)
    await page.getByRole('button', { name: 'Remove all sample records' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete records' }).click()
    await expect(page.getByRole('button', { name: 'Remove all sample records' })).toHaveCount(0)

    const listed = page.waitForResponse('**/api/admin/samples.list')
    await page.goto('/admin')
    await listed
    await expect(warning).toHaveCount(0)
  })
})
