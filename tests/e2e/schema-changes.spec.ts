import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { randomUUID } from 'node:crypto'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

const schemaFolder = join(installationRoot, 'schema')
const modelFile = join(schemaFolder, 'models', 'changesNote.json')

/** Writes a schema file as a pull would, in the files' own format. */
function writeSchemaFile(file: string, data: unknown): void {
  writeFileSync(join(schemaFolder, file), `${JSON.stringify(data, null, 4)}\n`)
}

/** A field as a model file holds it. */
function fieldFile(id: string, apiKey: string, label: string, type: string, editor: string) {
  return {
    id,
    apiKey,
    type,
    label,
    required: false,
    localized: false,
    default: null,
    settings: {},
    validations: {},
    presentation: { help: '', placeholder: '', editor, width: 100 },
  }
}

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

test.describe.serial('pending schema changes', () => {
  test('lists a change made to the schema files outside the panel', async ({ page }) => {
    await signIn(page)
    const created = await page.request.post('/api/admin/models.create', {
      data: { apiKey: 'changesNote', kind: 'collection', label: 'Notes' },
    })
    expect(created.ok()).toBe(true)

    await page.goto('/admin/changes')
    await expect(page.getByRole('heading', { name: 'Changes', level: 1 })).toBeVisible()
    await expect(page.getByText('The database matches the schema files.')).toBeVisible()

    // A pull or an upload changes the file; the database still has the old one.
    const written = readFileSync(modelFile, 'utf8')
    writeFileSync(modelFile, written.replace('"label": "Notes"', '"label": "Field notes"'))

    await page.goto('/admin/models')
    await page.getByRole('link', { name: 'See the changes' }).click()
    await expect(page).toHaveURL(/\/admin\/changes$/)

    const section = page.getByRole('region', { name: /Field notes/ })
    await expect(section.getByText('Renames it from Notes to Field notes.')).toBeVisible()
    const safe = section.getByText('Safe', { exact: true })
    await expect(safe).toBeVisible()

    // The tag explains itself on hover or focus, and Escape hides it.
    const help = page.getByText('Applying it changes no stored content.', { exact: false })
    await expect(help).toBeHidden()
    await safe.focus()
    await expect(help).toBeVisible()
    await expect(safe).toHaveAccessibleDescription(/Applying it changes no stored content/)
    await page.keyboard.press('Escape')
    await expect(help).toBeHidden()
  })

  test('says in plain words what applying does, and names the records a migration rewrites', async ({
    page,
  }) => {
    await signIn(page)
    // The panel changes no schema while a pull waits: undo the one the test before made.
    if (existsSync(modelFile)) {
      const pulled = readFileSync(modelFile, 'utf8')
      writeFileSync(modelFile, pulled.replace('"label": "Field notes"', '"label": "Notes"'))
    }

    const { model } = (await (
      await page.request.post('/api/admin/models.create', {
        data: { apiKey: 'changesArticle', kind: 'collection', label: 'Articles' },
      })
    ).json()) as { model: { id: string } }
    await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'title', type: 'text', label: 'Title' },
    })
    await page.request.post('/api/admin/fields.create', {
      data: { modelId: model.id, apiKey: 'summary', type: 'longText', label: 'Summary' },
    })

    for (const title of ['Spring menu', 'Summer terrace', 'Autumn wines']) {
      await page.request.post('/api/admin/records.create', {
        data: { modelId: model.id, values: { title, summary: `${title}\nOpen every day.` } },
      })
    }

    // A pull brings the summary as one line with the migration that converted it, a new
    // model, a hidden language, and a record of initial data.
    const articleFile = join('models', 'changesArticle.json')
    const article = JSON.parse(readFileSync(join(schemaFolder, articleFile), 'utf8')) as {
      fields: ({ id: string; apiKey: string } & Record<string, unknown>)[]
    }
    const before = article.fields.find((field) => field.apiKey === 'summary')
    const title = article.fields.find((field) => field.apiKey === 'title')
    const after = {
      ...before,
      type: 'text',
      settings: {},
      presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
    }
    writeSchemaFile(articleFile, {
      ...article,
      fields: article.fields.map((field) => (field.apiKey === 'summary' ? after : field)),
    })
    const id = `${new Date().toISOString().replace(/[-:]/g, '').slice(0, 15)}Z-e2e0c4a9`
    mkdirSync(join(schemaFolder, 'migrations'), { recursive: true })
    writeSchemaFile(join('migrations', `${id}-convert-articles-summary.json`), {
      id,
      createdAt: `${id.slice(0, 4)}-${id.slice(4, 6)}-${id.slice(6, 8)}T${id.slice(9, 11)}:${id.slice(11, 13)}:${id.slice(13, 15)}Z`,
      description: 'Convert Articles › Summary from longText to text',
      fromHash: null,
      toHash: null,
      steps: [
        {
          kind: 'convertField',
          modelId: model.id,
          fieldId: before?.id,
          from: before,
          to: after,
          type: 'text',
          settings: {},
        },
      ],
    })
    writeSchemaFile(join('models', 'changesEvent.json'), {
      id: 'm_e2eevents000',
      apiKey: 'changesEvent',
      kind: 'collection',
      label: 'Events',
      description: '',
      publicRead: true,
      fields: [
        fieldFile('f_e2eevname000', 'name', 'Name', 'text', 'input'),
        fieldFile('f_e2eevnotes00', 'notes', 'Notes', 'longText', 'textarea'),
      ],
    })
    const project = JSON.parse(readFileSync(join(schemaFolder, 'project.json'), 'utf8')) as {
      locales: { code: string; name: string; status: string }[]
    }
    writeSchemaFile('project.json', {
      ...project,
      locales: [...project.locales, { code: 'fr', name: 'Français', status: 'hidden' }],
    })
    const seeder = randomUUID()
    mkdirSync(join(schemaFolder, 'seeders', 'changesArticle'), { recursive: true })
    writeSchemaFile(join('seeders', 'changesArticle', `${seeder}.json`), {
      id: seeder,
      modelId: model.id,
      status: 'published',
      locales: null,
      position: 1024,
      values: { [title?.id ?? '']: 'Welcome' },
      assets: [],
    })

    await page.goto('/admin/changes')
    await expect(
      page.getByText(
        'Adds the language Français (fr). It starts hidden: editors can translate into it, and sites cannot read it until it is made public.',
      ),
    ).toBeVisible()
    const events = page.getByRole('region', { name: /Events/ })
    await expect(events.getByText('Sites can read its records without a token.')).toBeVisible()
    await expect(
      events.getByText('Fields: Name (Single line) and Notes (Long text).'),
    ).toBeVisible()
    const articles = page.getByRole('region', { name: /Articles/ })
    // The field heads its row; its type change shows the type before and after.
    const summary = articles.getByRole('listitem').filter({ hasText: 'Changes its type:' })
    await expect(summary.getByText('Summary', { exact: true })).toBeVisible()
    await expect(summary.getByText('Long text', { exact: true })).toBeVisible()
    await expect(summary.getByText('Single line', { exact: true })).toBeVisible()
    await expect(
      articles.getByText('Also changes its settings and editor and help text to fit the new type.'),
    ).toBeVisible()
    const migrations = page.getByRole('region', { name: 'Migrations' })
    await expect(
      migrations.getByText('Converts Summary of Articles from Long text to Single line.'),
    ).toBeVisible()
    await expect(
      migrations.getByText(
        'Goes through the 3 records of Articles and rewrites their values where needed.',
      ),
    ).toBeVisible()
    await expect(
      migrations.getByText(`migrations/${id}-convert-articles-summary.json`),
    ).toBeHidden()
    const seeders = page.getByRole('region', { name: 'Initial data' })
    await expect(seeders.getByText('Articles · created published')).toBeVisible()

    await page.getByRole('button', { name: 'Apply changes' }).click()
    const dialog = page.getByRole('dialog', { name: 'Apply changes' })
    await expect(dialog.getByText('3 records have their value rewritten')).toBeVisible()
    await expect(dialog.getByRole('link', { name: 'Open Spring menu' }).first()).toBeVisible()
    await expect(
      dialog.getByRole('cell').filter({ hasText: /^After\s*Spring menu Open every day\.$/ }),
    ).toBeVisible()
    await expect(
      dialog.getByText(
        'A backup of the database and the schema is made before anything is applied. It is listed in Settings › Backups, to go back to it if needed.',
      ),
    ).toBeVisible()
  })
})
