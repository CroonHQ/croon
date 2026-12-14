import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { randomUUID } from 'node:crypto'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

const seedersFolder = join(installationRoot, 'schema', 'seeders')

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** A model of the spec's own with one text field, created through the admin API. */
async function seedModel(
  page: Page,
  apiKey = 'seedNote',
  label = 'Seed notes',
): Promise<{ modelId: string; fieldId: string }> {
  const model = (await (
    await page.request.post('/api/admin/models.create', {
      data: { apiKey, kind: 'collection', label },
    })
  ).json()) as { model: { id: string } }
  const field = (await (
    await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.model.id, apiKey: 'text', type: 'text', label: 'Text' },
    })
  ).json()) as { field: { id: string } }

  return { modelId: model.model.id, fieldId: field.field.id }
}

test('marks a record as initial data from its editor, and takes the mark off', async ({ page }) => {
  await signIn(page)
  const { modelId, fieldId } = await seedModel(page)
  const { record } = (await (
    await page.request.post('/api/admin/records.create', {
      data: { modelId, values: { text: 'Contact page' } },
    })
  ).json()) as { record: { id: string } }
  const file = join(seedersFolder, 'seedNote', `${record.id}.json`)

  await page.goto(`/admin/content/seedNote/${record.id}`)
  await page.getByRole('button', { name: 'More actions for this record' }).click()
  await page.getByRole('menuitem', { name: 'Mark as initial data' }).click()

  await expect(
    page.getByText('Marked as initial data: it travels with the schema files.'),
  ).toBeVisible()
  await expect(
    page.getByRole('complementary').getByText('Initial data', { exact: true }),
  ).toBeVisible()
  const seeder = JSON.parse(readFileSync(file, 'utf8')) as {
    id: string
    status: string
    values: Record<string, unknown>
  }
  expect(seeder).toMatchObject({
    id: record.id,
    status: 'draft',
    values: { [fieldId]: 'Contact page' },
  })

  await page.getByRole('button', { name: 'More actions for this record' }).click()
  await page.getByRole('menuitem', { name: 'Unmark as initial data' }).click()
  await expect(page.getByText('No longer initial data.')).toBeVisible()
  await expect(
    page.getByRole('complementary').getByText('Initial data', { exact: true }),
  ).toBeHidden()
  expect(existsSync(file)).toBe(false)
})

test('marks a whole model as initial data from its list, and unmarks the ticked records', async ({
  page,
}) => {
  await signIn(page)
  const { modelId } = await seedModel(page, 'seedListed', 'Listed notes')
  const ids: string[] = []

  for (const text of ['First note', 'Second note', 'Third note']) {
    const { record } = (await (
      await page.request.post('/api/admin/records.create', { data: { modelId, values: { text } } })
    ).json()) as { record: { id: string } }
    ids.push(record.id)
  }
  const file = (id: string) => join(seedersFolder, 'seedListed', `${id}.json`)

  await page.goto('/admin/content/seedListed')
  await page.getByRole('button', { name: 'More actions for this model' }).click()
  await page.getByRole('menuitem', { name: 'Mark all as initial data', exact: true }).click()
  await expect(
    page.getByRole('alertdialog', { name: 'Mark every Listed notes record as initial data?' }),
  ).toBeVisible()
  await page.getByRole('button', { name: 'Mark all as initial data', exact: true }).click()

  await expect(page.getByText('3 marked as initial data')).toBeVisible()
  await expect(page.locator('tbody').getByText('Initial data', { exact: true })).toHaveCount(3)
  expect(ids.every((id) => existsSync(file(id)))).toBe(true)

  // The ticked records alone, from the bar of the selection.
  await page.getByRole('row').filter({ hasText: 'First note' }).getByRole('checkbox').check()
  await page.getByRole('button', { name: 'Initial data actions for the selected records' }).click()
  await page.getByRole('menuitem', { name: 'Unmark as initial data' }).click()

  await expect(page.getByText('1 unmarked')).toBeVisible()
  await expect(page.locator('tbody').getByText('Initial data', { exact: true })).toHaveCount(2)
  expect(existsSync(file(ids[0] ?? ''))).toBe(false)
  expect(existsSync(file(ids[1] ?? ''))).toBe(true)
})

// The installation runs in production: the seeder runs after the backup, once the project's name is typed.
test('creates a record of initial data that came with the files, from Changes', async ({
  page,
}) => {
  await signIn(page)
  const models = (await (
    await page.request.post('/api/admin/schema.get', { data: {} })
  ).json()) as {
    models: { id: string; apiKey: string; fields: { id: string; apiKey: string }[] }[]
  }
  const model = models.models.find((candidate) => candidate.apiKey === 'seedNote')
  const field = model?.fields.find((candidate) => candidate.apiKey === 'text')
  expect(model && field).toBeTruthy()

  // A pull brings a record marked as initial data in another installation.
  const id = randomUUID()
  mkdirSync(join(seedersFolder, 'seedNote'), { recursive: true })
  writeFileSync(
    join(seedersFolder, 'seedNote', `${id}.json`),
    `${JSON.stringify(
      {
        id,
        modelId: model?.id,
        status: 'published',
        locales: null,
        position: 1024,
        values: { [field?.id ?? '']: 'From another installation' },
        assets: [],
      },
      null,
      4,
    )}\n`,
  )

  await page.goto('/admin/changes')
  const seeders = page.getByRole('region', { name: 'Initial data' })
  await expect(seeders.getByText('From another installation')).toBeVisible()

  await page.getByRole('button', { name: 'Apply changes' }).click()
  const dialog = page.getByRole('dialog', { name: 'Apply changes' })
  await expect(dialog.getByText('1 record is created if it does not exist yet.')).toBeVisible()
  await dialog.getByRole('button', { name: 'Apply changes' }).click()

  const project = (await (await page.request.get('/api/project')).json()) as { name: string }
  const confirm = page.getByRole('alertdialog', { name: 'Apply the changes in production?' })
  await confirm.getByLabel(`Type ${project.name} to confirm`).fill(project.name)
  await confirm.getByRole('button', { name: 'Apply changes' }).click()

  await expect(page.getByText('Changes applied')).toBeVisible()
  await expect(
    page.getByRole('region', { name: 'History' }).getByText('Initial data: 1 created, 0 skipped'),
  ).toBeVisible()
  await expect(seeders).toBeHidden()

  const stored = (await (
    await page.request.post('/api/admin/records.get', { data: { id } })
  ).json()) as { record: { status: string } }
  expect(stored.record.status).toBe('published')
})
