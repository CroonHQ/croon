import { mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

const schemaFolder = join(installationRoot, 'schema')
const modelFile = join(schemaFolder, 'models', 'migrationNote.json')

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** An ID as Croon makes them: the time in UTC and 8 hex digits. */
function migrationId(): string {
  return `${new Date().toISOString().replace(/[-:]/g, '').slice(0, 15)}Z-e2e0a1b2`
}

// The installation runs in production: the migration runs after the backup, once the project's name is typed.
test('applies a change with the migration that came with it', async ({ page }) => {
  await signIn(page)
  const model = (await (
    await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'migrationNote', kind: 'collection', label: 'Migrated notes' },
    })
  ).json()) as { model: { id: string } }
  const field = (await (
    await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.model.id, apiKey: 'body', type: 'text', label: 'Body' },
    })
  ).json()) as { field: { id: string } }
  const record = (await (
    await page.request.post('/api/admin/records.create', {
      data: { modelId: model.model.id, values: { body: 'Hello' } },
    })
  ).json()) as { record: { id: string } }

  // A pull brings the field translated and the migration that turned translation on where it was made.
  const file = JSON.parse(readFileSync(modelFile, 'utf8')) as {
    fields: { id: string; localized: boolean }[]
  }
  const before = file.fields.find((candidate) => candidate.id === field.field.id)
  const after = { ...before, localized: true }
  writeFileSync(
    modelFile,
    `${JSON.stringify({ ...file, fields: file.fields.map((one) => (one.id === field.field.id ? after : one)) }, null, 4)}\n`,
  )
  const id = migrationId()
  mkdirSync(join(schemaFolder, 'migrations'), { recursive: true })
  writeFileSync(
    join(schemaFolder, 'migrations', `${id}-turn-translation-on.json`),
    `${JSON.stringify(
      {
        id,
        createdAt: `${id.slice(0, 4)}-${id.slice(4, 6)}-${id.slice(6, 8)}T${id.slice(9, 11)}:${id.slice(11, 13)}:${id.slice(13, 15)}Z`,
        description: 'Turn translation on for Migrated notes › Body',
        fromHash: null,
        toHash: null,
        steps: [
          {
            kind: 'translateField',
            modelId: model.model.id,
            fieldId: field.field.id,
            from: before,
            to: after,
            localized: true,
            fromLocale: null,
            copyToAll: false,
          },
        ],
      },
      null,
      4,
    )}\n`,
  )

  await page.goto('/admin/changes')
  const migrations = page.getByRole('region', { name: 'Migrations' })
  await expect(
    migrations.getByText('Turns translation on for Body of Migrated notes.'),
  ).toBeVisible()
  await expect(
    migrations.getByText(
      'Goes through the record of Migrated notes and rewrites its value where needed.',
    ),
  ).toBeVisible()
  // What the other installation wrote is a detail, there when asked for.
  const description = migrations.getByText('Turn translation on for Migrated notes › Body')
  await expect(description).toBeHidden()
  await migrations.getByText('Details', { exact: true }).click()
  await expect(description).toBeVisible()
  const section = page.getByRole('region', { name: /Migrated notes/ })
  await expect(section.getByText('Migrates content', { exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Apply changes' }).click()
  const dialog = page.getByRole('dialog', { name: 'Apply changes' })
  await expect(dialog.getByText('1 record keeps its value')).toBeVisible()
  // A step with counts and nothing to show as an example says no more than its counts.
  await expect(dialog.getByText('For example:')).toBeHidden()
  await expect(dialog.getByText('No record has a value to change.')).toBeHidden()
  await dialog.getByRole('button', { name: 'Apply changes' }).click()

  const project = (await (await page.request.get('/api/project')).json()) as { name: string }
  const confirm = page.getByRole('alertdialog', { name: 'Apply the changes in production?' })
  await confirm.getByLabel(`Type ${project.name} to confirm`).fill(project.name)
  await confirm.getByRole('button', { name: 'Apply changes' }).click()

  await expect(page.getByText('Changes applied')).toBeVisible()
  await expect(
    page.getByRole('region', { name: 'History' }).getByText(/Turns translation on/),
  ).toBeVisible()

  const stored = (await (
    await page.request.post('/api/admin/records.get', { data: { id: record.record.id } })
  ).json()) as { record: { draft: { body: unknown } } }
  expect(Object.values(stored.record.draft.body as Record<string, string>)).toEqual(['Hello'])
})

test('deletes a model with its records after typing its API name, and writes its migration', async ({
  page,
}) => {
  await signIn(page)
  const { model } = (await (
    await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'oldNote', kind: 'collection', label: 'Old notes' },
    })
  ).json()) as { model: { id: string } }
  await page.request.post('/api/admin/fields.create', {
    data: { modelId: model.id, apiKey: 'text', type: 'text', label: 'Text' },
  })

  for (const text of ['One', 'Two', 'Three']) {
    await page.request.post('/api/admin/records.create', {
      data: { modelId: model.id, values: { text } },
    })
  }

  await page.goto(`/admin/models/${model.id}`)
  await page.getByRole('button', { name: 'Edit model' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
  const first = page.getByRole('alertdialog', { name: 'Delete “Old notes”?' })
  await first.getByLabel('Type Old notes to confirm').fill('Old notes')
  await first.getByRole('button', { name: 'Delete model' }).click()

  // It has records: deleting them with it is offered instead.
  const confirm = page.getByRole('alertdialog', { name: 'Delete Old notes with its records?' })
  await expect(
    confirm.getByText('This model has 3 records, which are deleted with it.'),
  ).toBeVisible()
  const action = confirm.getByRole('button', { name: 'Delete with its records' })
  await expect(action).toBeDisabled()
  await confirm.getByLabel('Type oldNote to confirm').fill('oldNote')
  await action.click()

  await expect(page.getByRole('status').getByText('Model deleted')).toBeVisible()
  await expect(page.getByRole('heading', { level: 1, name: 'Models' })).toBeVisible()
  await expect(page.getByRole('main').getByRole('link', { name: /Old notes/ })).toBeHidden()
  const written = readdirSync(join(schemaFolder, 'migrations')).filter((file) =>
    file.includes('delete-the-model-old-notes-oldnote-and-its-records'),
  )
  expect(written).toHaveLength(1)
})

// A type changed by hand in the file, with no migration: nothing can be applied until it is made again from the model.
test('blocks applying a type changed by hand, and says how to make it again', async ({ page }) => {
  await signIn(page)
  const model = (await (
    await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'handNote', kind: 'collection', label: 'Hand notes' },
    })
  ).json()) as { model: { id: string } }
  await page.request.post('/api/admin/fields.create', {
    data: { modelId: model.model.id, apiKey: 'subtitle', type: 'text', label: 'Subtitle' },
  })
  await page.request.post('/api/admin/records.create', {
    data: { modelId: model.model.id, values: { subtitle: 'Kept' } },
  })

  const file = join(schemaFolder, 'models', 'handNote.json')
  const written = readFileSync(file, 'utf8')
  const parsed = JSON.parse(written) as {
    fields: { apiKey: string; type: string; settings: object; presentation: object }[]
  }
  writeFileSync(
    file,
    `${JSON.stringify(
      {
        ...parsed,
        fields: parsed.fields.map((one) =>
          one.apiKey === 'subtitle'
            ? {
                ...one,
                type: 'longText',
                settings: { format: 'plain' },
                presentation: { ...one.presentation, editor: 'textarea' },
              }
            : one,
        ),
      },
      null,
      4,
    )}\n`,
  )

  try {
    await page.goto('/admin/changes')
    const section = page.getByRole('region', { name: /Hand notes/ })
    await expect(section.getByText('Blocks applying', { exact: true })).toBeVisible()
    // This installation runs in production: the change is made again where the project is developed.
    await expect(section.getByText(/^In your local project, undo the edit/)).toBeVisible()
    await expect(section.getByText(/^Commit and deploy/)).toBeVisible()
    const apply = page.getByRole('button', { name: 'Apply changes' })
    await expect(apply).toBeDisabled()
    await expect(apply).toHaveAccessibleDescription(
      /arrived without the migration that converts the content/,
    )
  } finally {
    writeFileSync(file, written)
  }
})
