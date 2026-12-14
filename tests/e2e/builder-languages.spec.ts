/**
 * The model builder and the editor, continued from `builder.spec.ts`:
 * converting and translating fields, and the records of models these tests
 * build themselves, in Català, English, and a hidden Español.
 */
import { expect, test, type Page } from './test.ts'
import { operation, signInAsAda } from './setup.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill('correct horse battery')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** The sidebar area of each page the tests open past Content, where models' records are. */
const AREAS: Partial<Record<string, string>> = {
  Models: 'Schema',
  Languages: 'Settings',
}

/**
 * Opens a page from the sidebar, in its area, and waits for its heading, so
 * what is looked up next is found on that page rather than on the one
 * being left.
 */
async function goTo(page: Page, link: string): Promise<void> {
  const sidebar = page.getByRole('navigation')

  await sidebar.getByRole('button', { name: new RegExp(`^${AREAS[link] ?? 'Content'}`) }).click()
  await sidebar.getByRole('link', { name: link }).click()
  await expect(page.getByRole('heading', { level: 1, name: link, exact: true })).toBeVisible()
}

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

test.describe.serial('the model builder and the editor, in several languages', () => {
  // The languages as the first builder tests leave them (`builder.spec.ts`).
  test.beforeAll(async ({ request }) => {
    await signInAsAda(request)
    await operation(request, 'locales.update', {
      locales: [
        { code: 'ca', name: 'Català', status: 'public' },
        { code: 'en', name: 'English', status: 'public' },
        { code: 'es', name: 'Español', status: 'hidden' },
      ],
    })
  })

  test('converts a text field to a slug', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'places',
      kind: 'collection',
      label: 'Places',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    const created = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Plaça Reial' },
    })
    await adminOperation(page, 'records.publish', { id: created.record.id })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { name: 'carrer-nou' },
    })

    // Loading the page again reads the schema the API just changed.
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Name/ }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Change type' }).click()
    await expect(dialog.getByRole('heading', { name: 'Convert Name' })).toBeVisible()
    await expect(dialog.getByText('Current type: Single line.', { exact: false })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Colour', exact: true })).toBeHidden()
    // Each type offered says what it does to the values records have.
    const slug = dialog.getByRole('button', { name: 'Slug', exact: true })
    await expect(slug).toHaveAccessibleDescription(/Each value becomes a slug/)
    await slug.click()
    await dialog.getByRole('button', { name: 'Check records' }).click()

    await expect(dialog.getByText('2 records checked. Nothing has changed yet.')).toBeVisible()
    await expect(dialog.getByText('1 record has its value rewritten')).toBeVisible()
    await expect(dialog.getByText('1 record keeps its value')).toBeVisible()
    // The rewritten record is named, with its value before and after.
    await expect(dialog.getByRole('link', { name: 'Open Plaça Reial in a new tab' })).toBeVisible()
    const examples = dialog.getByRole('table', { name: 'For example:' })
    await expect(examples.getByRole('columnheader')).toHaveText(['Record', 'Now', 'After'])
    await expect(examples.getByRole('cell')).toContainText(['Plaça Reial', 'placa-reial'])
    const runs = dialog.getByRole('region', { name: 'When you convert' })
    await expect(runs).toContainText('converted on this installation now')
    await expect(runs).toContainText('as a migration')
    await expect(runs).toContainText('No backup is made here')
    await expect(runs).toContainText('It cannot be undone')

    await dialog.getByRole('button', { name: 'Convert to Slug' }).click()
    await expect(page.getByRole('status').getByText('Name converted')).toBeVisible()
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('button', { name: /^Name/ })).toContainText('Slug')

    await page.goto(`/admin/content/places/${created.record.id}`)
    await expect(page.getByLabel(/^Name/)).toHaveValue('placa-reial')
  })

  test('converts a single choice into several options', async ({ page }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const places = models.find((model) => model.apiKey === 'places')
    await adminOperation(page, 'fields.create', {
      modelId: places?.id,
      apiKey: 'kind',
      type: 'select',
      label: 'Kind',
      settings: {
        options: [
          { value: 'square', label: 'Square' },
          { value: 'street', label: 'Street' },
        ],
      },
    })
    const { records } = await adminOperation<{
      records: { id: string; meta: { version: number } }[]
    }>(page, 'records.list', { modelId: places?.id })
    await adminOperation(page, 'records.update', {
      id: records[0]?.id,
      version: records[0]?.meta.version,
      values: { kind: 'square' },
    })

    await page.goto(`/admin/models/${places?.id}`)
    await page.getByRole('button', { name: /^Kind/ }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Change type' }).click()
    await dialog.getByRole('button', { name: 'Several options', exact: true }).click()
    await expect(dialog.getByLabel('Label of option 1')).toHaveValue('Square')
    await dialog.getByRole('button', { name: 'Check records' }).click()
    await expect(dialog.getByText('1 record keeps its value')).toBeVisible()
    // With every value kept, there is nothing to back up or undo.
    await expect(dialog.getByRole('region', { name: 'When you convert' })).not.toContainText(
      /No backup|undone/,
    )
    await expect(dialog.getByText('The editor changes from Menu to Checkboxes.')).toBeVisible()
    await dialog.getByRole('button', { name: 'Convert to Several options' }).click()
    await expect(page.getByRole('status').getByText('Kind converted')).toBeVisible()

    await page.goto(`/admin/content/places/${records[0]?.id}`)
    await expect(page.getByRole('checkbox', { name: 'Square' })).toBeChecked()
    await expect(page.getByRole('checkbox', { name: 'Street' })).not.toBeChecked()
  })

  test('lists the values a conversion would lose, and keeps them when cancelled', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'prices',
      kind: 'collection',
      label: 'Prices',
    })

    for (const [apiKey, label] of [
      ['name', 'Name'],
      ['price', 'Price'],
    ]) {
      await adminOperation(page, 'fields.create', {
        modelId: model.id,
        apiKey,
        type: 'text',
        label,
      })
    }

    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Cap', price: '12,50' },
    })

    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Price/ }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Change type' }).click()
    await dialog.getByRole('button', { name: 'Email', exact: true }).click()

    await expect(dialog.getByText('1 record loses its value')).toBeVisible()
    // Nothing is left to show after, so the table names the value lost alone.
    const lost = dialog.getByRole('table', { name: 'For example:' })
    await expect(lost.getByRole('columnheader')).toHaveText(['Record', 'Value lost'])
    await expect(lost.getByRole('cell')).toContainText(['12,50'])
    // On a phone each record stacks its values, and it is still a table to a screen reader.
    await page.setViewportSize({ width: 375, height: 800 })
    await expect(lost.getByRole('columnheader')).toHaveText(['Record', 'Value lost'])
    await expect(lost.getByText('Value lost').last()).toBeVisible()
    await page.setViewportSize({ width: 1280, height: 720 })

    await dialog.getByRole('button', { name: 'Cancel conversion' }).click()
    await expect(dialog).toBeHidden()
    await page.goto(`/admin/content/prices/${record.id}`)
    await expect(page.getByLabel(/^Price/)).toHaveValue('12,50')
  })

  test('resumes, reviews, and cancels a conversion from the builder', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'venues',
      kind: 'collection',
      label: 'Venues',
    })
    const { field } = await adminOperation<{ field: { id: string } }>(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'label',
      type: 'text',
      label: 'Label',
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { label: 'Hall One' },
    })
    // A check started elsewhere and left before its first batch.
    await adminOperation(page, 'fields.convert', { modelId: model.id, id: field.id, type: 'slug' })

    await page.goto(`/admin/models/${model.id}`)
    await expect(page.getByText('Checking Label: 0 %')).toBeVisible()
    await page.getByRole('button', { name: 'Continue' }).click()

    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText('1 record checked.')).toBeVisible()
    await expect(dialog.getByRole('link', { name: 'Open Hall One in a new tab' })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(page.getByText('The check of Label is ready to review.')).toBeVisible()

    await page.getByRole('button', { name: 'Review' }).click()
    await expect(dialog.getByText('1 record has its value rewritten')).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel conversion' }).click()
    await expect(dialog).toBeHidden()
    await expect(page.getByText('The check of Label is ready to review.')).toBeHidden()
  })

  test('shows unique conflicts and keeps them from being converted', async ({ page }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const venues = models.find((model) => model.apiKey === 'venues')
    await adminOperation(page, 'fields.create', {
      modelId: venues?.id,
      apiKey: 'code',
      type: 'text',
      label: 'Code',
      validations: { unique: true },
    })
    await adminOperation(page, 'records.create', { modelId: venues?.id, values: { code: 'A b' } })
    await adminOperation(page, 'records.create', { modelId: venues?.id, values: { code: 'a-b' } })

    await page.goto(`/admin/models/${venues?.id}`)
    await page.getByRole('button', { name: /^Code/ }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Change type' }).click()
    await dialog.getByRole('button', { name: 'Slug', exact: true }).click()
    await dialog.getByRole('button', { name: 'Check records' }).click()

    await expect(dialog.getByRole('alert')).toContainText('1 record would share its value')
    await expect(dialog.getByRole('button', { name: 'Convert to Slug' })).toBeDisabled()
    await dialog.getByRole('button', { name: 'Cancel conversion' }).click()
    await expect(dialog).toBeHidden()
  })

  test('keeps records from being saved while a field is converted', async ({ page }) => {
    await signIn(page)
    const { models } = await adminOperation<{
      models: { id: string; apiKey: string; fields: { id: string; apiKey: string }[] }[]
    }>(page, 'schema.get')
    const venues = models.find((model) => model.apiKey === 'venues')
    const label = venues?.fields.find((field) => field.apiKey === 'label')
    const { records } = await adminOperation<{ records: { id: string; draft: object }[] }>(
      page,
      'records.list',
      { modelId: venues?.id },
    )
    const hall = records.find((record) => 'label' in record.draft)
    await adminOperation(page, 'records.publish', { id: hall?.id })

    await page.goto(`/admin/content/venues/${hall?.id}`)
    await expect(page.getByLabel(/^Label/)).toHaveValue('Hall One')

    // The conversion is confirmed elsewhere after the editor loaded.
    const { job } = await adminOperation<{ job: { id: string } }>(page, 'fields.convert', {
      modelId: venues?.id,
      id: label?.id,
      type: 'slug',
    })
    let state = 'checking'
    while (state === 'checking') {
      state = (await adminOperation<{ job: { state: string } }>(page, 'jobs.run', { id: job.id }))
        .job.state
    }
    await adminOperation(page, 'jobs.confirm', { id: job.id })

    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('alert')).toContainText('A field of this model is being converted')
    await expect(page.getByText('Label is being converted to another type.')).toBeVisible()
    for (const name of ['Save draft', 'Published', 'Unpublish', 'Delete']) {
      await expect(page.getByRole('button', { name, exact: true })).toBeDisabled()
    }

    await page.goto('/admin/content/venues')
    await expect(page.getByText('Records can be added and saved again')).toBeVisible()
    await expect(page.getByRole('button', { name: 'New record' })).toBeDisabled()

    while (state !== 'done') {
      state = (await adminOperation<{ job: { state: string } }>(page, 'jobs.run', { id: job.id }))
        .job.state
    }
    await page.reload()
    await expect(page.getByRole('button', { name: 'New record' })).toBeEnabled()
  })

  test('stops translating a field with records, keeping the chosen language', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'notes',
      kind: 'collection',
      label: 'Notes',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
      localized: true,
    })
    const both = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: { ca: 'Hola', en: 'Hello' } },
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { title: { ca: 'Només' } },
    })

    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Title/ }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText(/^With records, switching converts/)).toBeVisible()
    await dialog.getByRole('switch', { name: 'Translated' }).click()

    await expect(
      dialog.getByRole('heading', { name: 'Share Title across languages' }),
    ).toBeVisible()
    await dialog.getByRole('radio', { name: /English/ }).check()
    await dialog.getByRole('button', { name: 'Check records' }).click()
    await expect(dialog.getByText('1 record loses its values in other languages')).toBeVisible()
    await expect(
      dialog.getByText('1 record has no value in English and becomes empty'),
    ).toBeVisible()
    await dialog.getByRole('button', { name: 'Share across languages' }).click()
    await expect(page.getByRole('status').getByText('Title converted')).toBeVisible()

    const { record } = await adminOperation<{ record: { draft: { title: unknown } } }>(
      page,
      'records.get',
      { id: both.record.id },
    )
    expect(record.draft.title).toBe('Hello')
    await page.getByRole('button', { name: /^Title/ }).click()
    await expect(dialog.getByRole('switch', { name: 'Translated' })).not.toBeChecked()
  })

  test('translates a field with records, copying its value to every language', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'quotes',
      kind: 'collection',
      label: 'Quotes',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })
    const quote = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: 'Hello' },
    })

    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Title/ }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('switch', { name: 'Translated' }).click()

    await expect(
      dialog.getByRole('heading', { name: 'Translate Title per language' }),
    ).toBeVisible()
    await expect(dialog.getByRole('radio', { name: /^Keep it in .+ only$/ })).toBeChecked()
    await dialog.getByRole('radio', { name: 'Copy it to every language' }).check()
    await dialog.getByRole('button', { name: 'Check records' }).click()
    await expect(dialog.getByText('The value is copied to every language.')).toBeVisible()
    await dialog.getByRole('button', { name: 'Translate per language' }).click()
    await expect(page.getByRole('status').getByText('Title converted')).toBeVisible()

    const { record } = await adminOperation<{ record: { draft: { title: unknown } } }>(
      page,
      'records.get',
      { id: quote.record.id },
    )
    // Every language now holds its own copy of the value.
    const values = Object.values(record.draft.title as Record<string, string>)
    expect(values.length).toBeGreaterThan(1)
    expect(values.every((value) => value === 'Hello')).toBe(true)
  })

  test('chooses the columns of the record list in the builder', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'books',
      kind: 'collection',
      label: 'Books',
    })

    for (const [apiKey, type, label] of [
      ['name', 'text', 'Name'],
      ['pages', 'number', 'Pages'],
      ['isbn', 'text', 'Isbn'],
      ['year', 'number', 'Year'],
    ]) {
      await adminOperation(page, 'fields.create', { modelId: model.id, apiKey, type, label })
    }

    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Dune', pages: 412, isbn: '978-0441013593', year: 1965 },
    })

    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: 'Choose list columns' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('switch', { name: 'Choose the columns' }).check()
    // No field is a column until chosen.
    await expect(dialog.getByRole('checkbox', { name: 'Pages' })).not.toBeChecked()
    await dialog.getByRole('checkbox', { name: 'Isbn' }).check()
    await dialog.getByRole('checkbox', { name: 'Year' }).check()
    // Reordering from the keyboard: Space picks up, arrows move, Escape puts back.
    const year = dialog.getByRole('button', { name: 'Move Year' })
    await dialog.getByRole('button', { name: 'Move Isbn' }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeVisible()
    await expect(dialog.getByRole('status')).toHaveText('Isbn put back at position 2 of 3.')
    await year.focus()
    await page.keyboard.press('Enter')
    await page.keyboard.press('ArrowUp')
    await expect(year).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(dialog.getByRole('status')).toHaveText('Year dropped at position 2 of 3.')
    await dialog.getByRole('checkbox', { name: 'Status' }).uncheck()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('List columns saved')).toBeVisible()

    await goTo(page, 'Books')
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Year', 'Isbn', 'Updated'])
    await expect(page.getByRole('row', { name: /Dune/ })).toContainText('1965978-0441013593')
  })

  test('publishes with required values in every public language only', async ({
    page,
    request,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'talks',
      kind: 'collection',
      label: 'Talks',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
      localized: true,
      required: true,
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: { ca: 'Xerrada' } },
    })

    // English is public, so publishing shows its empty value on its tab.
    await page.goto(`/admin/content/talks/${record.id}`)
    const languages = page.getByRole('tablist', { name: 'Language' })
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(languages.getByRole('tab', { name: /English/ })).toHaveAttribute(
      'aria-selected',
      'true',
    )
    await expect(languages.getByRole('tab', { name: /English/ })).toContainText('has errors')
    await expect(languages.getByRole('tab', { name: /Català/ })).not.toContainText('has errors')
    await expect(page.getByText('This field is required.')).toBeVisible()

    // Spanish is in preparation, so it may stay empty.
    await page.getByLabel(/^Title/).fill('Talk')
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()

    // Making Spanish public asks first, naming the records it would show in Catalan.
    await goTo(page, 'Languages')
    await page.getByLabel('Status of es').selectOption('public')
    await page.getByRole('button', { name: 'Save' }).click()
    const dialog = page.getByRole('dialog', { name: 'Make Español public?' })
    // A confirmation starts on Cancel, never on a sample's link.
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await expect(dialog).toContainText(
      /published records? ha(s|ve) required fields empty in Español/,
    )
    await expect(dialog.getByRole('listitem').filter({ hasText: 'Talks: 1 record' })).toBeVisible()
    await expect(dialog.getByRole('link', { name: 'Open Xerrada in a new tab' })).toHaveAttribute(
      'href',
      `/admin/content/talks/${record.id}`,
    )
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toBeHidden()

    const site = await request.get('/api/content')
    expect((await site.json()).locales).not.toContainEqual(expect.objectContaining({ code: 'es' }))

    // Two languages at once are listed together, and saving anyway makes them public.
    const { locales } = await adminOperation<{ locales: object[] }>(page, 'schema.get')
    await page.getByRole('combobox', { name: 'Add a language' }).fill('fr')
    await page.getByRole('option', { name: 'French — Français · fr' }).click()
    await page.getByLabel('Status of fr').selectOption('public')
    await page.getByRole('button', { name: 'Save' }).click()
    const both = page.getByRole('dialog', { name: 'Make these languages public?' })
    await expect(both).toContainText('required fields empty in Español')
    await expect(both).toContainText('required fields empty in Français')
    await both.getByRole('button', { name: 'Make public anyway' }).click()
    await expect(page.getByRole('status').getByText('Languages saved')).toBeVisible()
    const saved = await (await request.get('/api/content')).json()
    expect(saved.locales.map((locale: { code: string }) => locale.code)).toEqual([
      'ca',
      'en',
      'es',
      'fr',
    ])

    // The languages go back as they were for the tests that follow.
    await adminOperation(page, 'locales.update', { locales })
  })

  test('keeps toasts clear of the record actions', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'toastChecks',
      kind: 'collection',
      label: 'Toast checks',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Checked' },
    })
    await adminOperation(page, 'records.publish', { id: record.id })

    const overlaps = async (): Promise<boolean> => {
      const toast = await page.locator('.toast-region__toast').first().boundingBox()
      const buttons = [
        await page.getByRole('button', { name: 'Unpublish' }).boundingBox(),
        await page.getByRole('button', { name: 'Delete', exact: true }).boundingBox(),
      ]

      return buttons.some(
        (box) =>
          toast !== null &&
          box !== null &&
          toast.x < box.x + box.width &&
          box.x < toast.x + toast.width &&
          toast.y < box.y + box.height &&
          box.y < toast.y + toast.height,
      )
    }

    // Wide, with the side panel open: toasts sit left of it.
    await page.setViewportSize({ width: 1440, height: 900 })
    await page.goto(`/admin/content/toastChecks/${record.id}`)
    await expect(page.getByRole('button', { name: 'Unpublish' })).toBeVisible()
    await page.keyboard.press('ControlOrMeta+s')
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect.poll(overlaps).toBe(false)
    await page.getByRole('status').getByRole('button', { name: 'Dismiss' }).click()

    // Narrow, with the panel open as a drawer: toasts rise above its actions.
    await page.setViewportSize({ width: 390, height: 760 })
    await page.locator('[aria-controls="record-panel"]').click()
    await expect(page.getByRole('dialog', { name: 'Record details' })).toBeVisible()
    await page.getByRole('button', { name: 'Delete', exact: true }).scrollIntoViewIfNeeded()
    await page.keyboard.press('ControlOrMeta+s')
    await expect(page.getByRole('status').getByText('Draft saved')).toBeInViewport()
    await expect.poll(overlaps).toBe(false)
    await adminOperation(page, 'records.delete', { id: record.id })
    await adminOperation(page, 'models.delete', { id: model.id })
  })

  test('opens the record details as a drawer on narrow screens', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'drawerChecks',
      kind: 'collection',
      label: 'Drawer checks',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Narrow' },
    })

    await page.setViewportSize({ width: 390, height: 760 })
    await page.goto(`/admin/content/drawerChecks/${record.id}`)
    const drawer = page.getByRole('dialog', { name: 'Record details' })
    const toggle = page.getByRole('button', { name: 'Show details panel' })
    await expect(drawer).toBeHidden()

    // The actions sit in the bottom bar, at the bottom of the screen however short the form is.
    const save = page.getByRole('button', { name: 'Save draft' })
    await expect(save).toBeInViewport()
    expect((await save.boundingBox())?.y ?? 0).toBeGreaterThan(760 - 80)

    // The drawer takes focus, and the page behind it, top bar included, is inert.
    await toggle.click()
    await expect(drawer).toBeVisible()
    await expect(drawer).toBeFocused()
    await expect(page.locator('.app-shell__page')).toHaveAttribute('inert', '')
    await page.keyboard.press('Escape')
    await expect(drawer).toBeHidden()
    await expect(toggle).toBeFocused()
    await expect(page.locator('.app-shell__page')).not.toHaveAttribute('inert')

    // A click outside closes it too.
    await toggle.click()
    await expect(drawer).toBeVisible()
    await page.mouse.click(20, 400)
    await expect(drawer).toBeHidden()

    // So does its Close button, which returns focus to the toggle.
    await toggle.click()
    await drawer.getByRole('button', { name: 'Close' }).click()
    await expect(drawer).toBeHidden()
    await expect(toggle).toBeFocused()

    await adminOperation(page, 'records.delete', { id: record.id })
    await adminOperation(page, 'models.delete', { id: model.id })
  })

  test("keeps a screen's tabs in view on narrow screens", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 600 })
    await signIn(page)
    await page.goto('/admin/integrations?tab=tokens')

    // A page opened at one of its last tabs scrolls the row to show it (its
    // underline overlaps the row's hairline by a pixel, so not quite all of it).
    await expect(page.getByRole('tab', { name: 'API tokens' })).toBeInViewport({ ratio: 0.9 })

    // The tabs stick while the page scrolls.
    await page.locator('.app-shell__main').evaluate((element) => element.scrollTo(0, 1e6))
    await expect(page.getByRole('tablist', { name: 'Integration sections' })).toBeInViewport()

    // Nothing on the screen scrolls the page sideways.
    const overflow = await page
      .locator('.app-shell__main')
      .evaluate((element) => element.scrollWidth - element.clientWidth)
    expect(overflow).toBe(0)
  })

  test('edits languages as tabs and keeps the actions in a bottom bar', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'events',
      kind: 'collection',
      label: 'Events',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
      localized: true,
    })

    for (let index = 1; index <= 10; index++) {
      await adminOperation(page, 'fields.create', {
        modelId: model.id,
        apiKey: `note${index}`,
        type: 'longText',
        label: `Note ${index}`,
      })
    }

    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: { ca: 'Concert', en: 'Concert' } },
    })

    await page.goto(`/admin/content/events/${record.id}`)
    const languages = page.getByRole('tablist', { name: 'Language' })
    await expect(languages.getByRole('tab', { name: 'Català' })).toHaveAttribute(
      'aria-selected',
      'true',
    )
    await languages.getByRole('tab', { name: 'Català' }).focus()
    await page.keyboard.press('ArrowRight')
    await expect(languages.getByRole('tab', { name: 'English' })).toBeFocused()
    await expect(page.getByRole('tabpanel', { name: 'English' })).toBeVisible()
    await page.keyboard.press('End')
    await expect(languages.getByRole('tab').last()).toHaveAttribute('aria-selected', 'true')
    await page.keyboard.press('Home')
    await expect(languages.getByRole('tab', { name: 'Català' })).toBeFocused()
    await page.keyboard.press('ArrowRight')

    await page.getByRole('button', { name: 'Hide details panel' }).click()
    // Once the panel is closed, the status sits on the bottom bar, left of the actions.
    const publish = page.getByRole('button', { name: 'Publish', exact: true })
    const status = page.locator('.record__bar').getByText('Draft', { exact: true })
    await expect(status).toBeVisible()
    await expect(page.locator('.record__toolbar').getByText('Draft', { exact: true })).toHaveCount(
      0,
    )
    expect((await status.boundingBox())?.x ?? 0).toBeLessThan((await publish.boundingBox())?.x ?? 0)
    await expect(publish).toBeInViewport()

    const last = page.getByLabel('Note 10')
    // Scrolled to the end, the bar still shows and the last field sits above it.
    await last.evaluate((element) => element.closest('.record__main')?.scrollTo(0, 1e6))
    await expect(publish).toBeInViewport()
    const field = await last.boundingBox()
    const bar = await publish.boundingBox()
    expect((field?.y ?? 0) + (field?.height ?? 0)).toBeLessThan(bar?.y ?? 0)

    // A field reached with Tab never hides under the bar.
    const previous = page.getByLabel('Note 4')
    const next = page.getByLabel('Note 5')
    await next.evaluate((element) => {
      const main = element.closest('.record__main')
      const bar = element.ownerDocument.querySelector('.record__bar')

      if (main && bar) {
        main.scrollTop += element.getBoundingClientRect().top - bar.getBoundingClientRect().top + 8
      }
    })
    await previous.focus()
    await page.keyboard.press('Tab')
    await expect(next).toBeFocused()
    const focused = await next.boundingBox()
    const barTop = (await page.locator('.record__bar').boundingBox())?.y ?? 0
    expect((focused?.y ?? 0) + (focused?.height ?? 0)).toBeLessThan(barTop)

    await publish.click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
  })

  test('shows an overview of the content on the dashboard', async ({ page }) => {
    await signIn(page)
    const content = page.getByRole('region', { name: 'Content' })
    const notes = content.getByRole('link', { name: /Notes/ })
    await expect(notes).toContainText('2 records')
    await expect(notes).toContainText('0 published · 0 changed · 2 drafts')
    await expect(content.getByRole('link', { name: /Events/ })).toContainText('1 published')

    const recent = page.getByRole('region', { name: 'Recently edited' })
    await expect(recent.getByRole('listitem').first()).toContainText('Concert')
    await recent.getByRole('link', { name: 'Concert' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/events\//)

    await page.goBack()
    await expect(page.getByRole('img', { name: /^Bar chart of the last 12 weeks/ })).toBeVisible()
  })

  test('keeps the language and layout tabs in view while the form scrolls', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'tours',
      kind: 'collection',
      label: 'Tours',
    })
    const field = async (apiKey: string, label: string, localized = false): Promise<string> =>
      (
        await adminOperation<{ field: { id: string } }>(page, 'fields.create', {
          modelId: model.id,
          apiKey,
          type: apiKey === 'name' ? 'text' : 'longText',
          label,
          localized,
        })
      ).field.id
    const name = await field('name', 'Name', true)
    const notes: string[] = []

    for (let index = 1; index <= 12; index++)
      notes.push(await field(`note${index}`, `Note ${index}`))

    await adminOperation(page, 'models.update', {
      id: model.id,
      layout: [
        name,
        { kind: 'tab', label: 'Details', items: notes },
        { kind: 'tab', label: 'Extra', items: [] },
      ],
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { name: { ca: 'Gira', en: 'Tour' } },
    })

    await page.goto(`/admin/content/tours/${record.id}`)
    const languages = page.getByRole('tablist', { name: 'Language' })
    const layout = page.getByRole('tablist', { name: 'Sections of the form' })
    await expect(layout).toBeVisible()
    await page
      .getByLabel('Note 12')
      .evaluate((element) => element.closest('.record__main')?.scrollTo(0, 1e6))
    await expect(page.getByLabel('Note 12')).toBeInViewport()

    // Scrolled to the end, both rows are still in view, the layout's right below the languages.
    await expect(languages).toBeInViewport({ ratio: 1 })
    await expect(layout).toBeInViewport({ ratio: 1 })
    const first = await languages.boundingBox()
    const second = await layout.boundingBox()
    expect((second?.y ?? 0) + 1).toBeGreaterThanOrEqual((first?.y ?? 0) + (first?.height ?? 0))
    expect(second?.y ?? 0).toBeLessThan((first?.y ?? 0) + (first?.height ?? 0) + 4)

    // A field reached with Shift+Tab from below never hides under the sticky rows.
    const target = page.getByLabel('Note 3')
    await target.evaluate((element) => element.closest('.record__main')?.scrollTo(0, 1e6))
    await page.getByLabel('Note 4').evaluate((element) => element.focus({ preventScroll: true }))
    await page.keyboard.press('Shift+Tab')
    await expect(target).toBeFocused()
    const stuck = await layout.boundingBox()
    expect((await target.boundingBox())?.y ?? 0).toBeGreaterThanOrEqual(
      (stuck?.y ?? 0) + (stuck?.height ?? 0),
    )

    // On a narrow screen the layout's tabs scroll away with the content.
    await page.setViewportSize({ width: 390, height: 780 })
    await page.reload()
    await expect(page.getByRole('tablist', { name: 'Sections of the form' })).toBeInViewport()
    // The page scrolls there, so scroll it to the form's last field.
    await page.getByLabel('Note 12').evaluate((element) => element.scrollIntoView({ block: 'end' }))
    await expect(page.getByLabel('Note 12')).toBeInViewport()
    await expect(page.getByRole('tablist', { name: 'Sections of the form' })).not.toBeInViewport()

    // Over a dialog, the tabs stick to the top of what scrolls.
    await page.setViewportSize({ width: 1280, height: 420 })
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Note 1\b/ }).click()
    const dialog = page.getByRole('dialog')
    const dialogTabs = dialog.getByRole('tablist')
    await dialog.evaluate((element) => element.scrollTo(0, 1e6))
    await expect(dialogTabs).toBeInViewport({ ratio: 1 })
  })

  test('switches the theme', async ({ page }) => {
    await signIn(page)
    await page.getByRole('button', { name: /^Theme: system/ }).click()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
    await page.getByRole('button', { name: /^Theme: light/ }).click()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
  })

  test('starts records in the primary language, and adds and removes record languages', async ({
    page,
    request,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'recipes',
      kind: 'collection',
      label: 'Recipes',
      publicRead: true,
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
      localized: true,
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'code',
      type: 'text',
      label: 'Code',
      localized: true,
      validations: { unique: true },
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { name: { en: 'Spanish omelette' }, code: { en: 'truita' } },
      locales: ['en'],
    })

    // The model starts new records in the primary language only.
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: 'Edit model' }).click()
    const settings = page.getByRole('dialog', { name: 'Model settings' })
    await settings.getByRole('radio', { name: 'Only the primary language' }).check()
    await settings.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Model saved')).toBeVisible()

    await page.goto('/admin/content/recipes/new')
    const languages = page.getByRole('tablist', { name: 'Language' })
    await expect(languages.getByRole('tab')).toHaveCount(1)
    await expect(languages.getByRole('tab', { name: /Català/ })).toBeVisible()
    await page.getByLabel(/^Name/).fill('Truita')
    await page.getByLabel(/^Code/).fill('truita')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

    // Copying the Catalan content into English would repeat another record's unique code.
    await page.getByRole('button', { name: 'Add a language' }).click()
    const add = page.getByRole('dialog', { name: 'Add a language' })
    await add.getByLabel('Language', { exact: true }).selectOption('en')
    await expect(add.getByLabel('Copy content from')).toHaveValue('ca')
    await add.getByRole('button', { name: 'Add language' }).click()
    await expect(add.getByRole('alert')).toHaveText(
      'Code must be unique: another record already uses this value in English. Start empty or change it first.',
    )

    // Starting empty adds it.
    await add.getByRole('radio', { name: 'Start empty' }).check()
    await add.getByRole('button', { name: 'Add language' }).click()
    await expect(page.getByRole('status').getByText('English added to the record')).toBeVisible()
    await expect(add).toBeHidden()
    await expect(languages.getByRole('tab')).toHaveCount(2)
    await expect(languages.getByRole('tab', { name: /English/ })).toHaveAttribute(
      'aria-selected',
      'true',
    )
    await expect(page.getByLabel(/^Name/)).toHaveValue('')

    // Removing Catalan saves the edits not saved yet, then deletes its values.
    await page.getByLabel(/^Name/).fill('Omelette')
    await languages.getByRole('tab', { name: /Català/ }).click()
    await page.getByRole('button', { name: 'More actions for this record' }).click()
    await page.getByRole('menuitem', { name: 'Remove Català' }).click()
    const remove = page.getByRole('alertdialog', { name: 'Remove Català from this record?' })
    await expect(remove).toContainText('Your unsaved changes are saved first.')
    await remove.getByRole('button', { name: 'Remove Català' }).click()
    await expect(page.getByRole('status').getByText('Català removed from the record')).toBeVisible()
    await expect(languages.getByRole('tab')).toHaveCount(1)
    await expect(page.getByLabel(/^Name/)).toHaveValue('Omelette')
    // The last language cannot be removed.
    await page.getByRole('button', { name: 'More actions for this record' }).click()
    await expect(page.getByRole('menuitem', { name: 'Duplicate' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: /^Remove/ })).toHaveCount(0)
    await page.keyboard.press('Escape')

    // Sites read the record only in its language.
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
    const inEnglish = await (await request.get('/api/content/recipes?locale=en')).json()
    const inCatalan = await (await request.get('/api/content/recipes?locale=ca')).json()
    expect(inEnglish.data.map((item: { name: string }) => item.name)).toEqual(['Omelette'])
    expect(inCatalan.meta.total).toBe(0)

    // Once chosen as a column, the list shows the record's languages only.
    await adminOperation(page, 'models.update', {
      id: model.id,
      listColumns: { fields: [], languages: true, status: true, updated: true },
    })
    await page.goto('/admin/content/recipes')
    const row = page.getByRole('row', { name: /Omelette/ })
    await expect(row.locator('.records__locale')).toHaveText(['en'])
  })

  test('sends one action at a time, so a slow save never creates a record twice', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'jottings',
      kind: 'collection',
      label: 'Jottings',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    // The first save waits, as on a slow connection.
    let creations = 0
    let release = (): void => {}
    const waiting = new Promise<void>((resolve) => {
      release = resolve
    })
    await page.route('**/api/admin/records.create', async (route) => {
      creations++
      await waiting
      await route.continue()
    })

    await page.goto('/admin/content/jottings/new')
    await page.getByLabel(/^Title/).fill('Monday')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled()
    // Enter in a field submits the form, which waits too.
    await page.getByLabel(/^Title/).press('Enter')
    release()

    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled()
    expect(creations).toBe(1)
    const { records } = await adminOperation<{ records: { id: string }[] }>(page, 'records.list', {
      modelId: model.id,
    })
    expect(records).toHaveLength(1)
  })

  test('offers nothing to save at the address of a record that no longer exists', async ({
    page,
  }) => {
    await signIn(page)
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: (
        await adminOperation<{ models: { id: string; apiKey: string }[] }>(page, 'schema.get')
      ).models.find((model) => model.apiKey === 'jottings')?.id,
      values: { title: 'Tuesday' },
    })
    await adminOperation(page, 'records.delete', { id: record.id })

    await page.goto(`/admin/content/jottings/${record.id}`)
    await expect(page.getByRole('alert').getByText('This record no longer exists.')).toBeVisible()
    await expect(page.getByLabel(/^Title/)).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Save draft' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Publish', exact: true })).toHaveCount(0)

    await page.getByRole('link', { name: 'Back to Jottings' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Jottings' })).toBeVisible()
    await expect(page.getByRole('row', { name: /Monday/ })).toBeVisible()
  })
})
