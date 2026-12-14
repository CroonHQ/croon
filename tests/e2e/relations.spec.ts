import { expect, test, type Locator, type Page } from './test.ts'
import { TEST_PASSWORD } from './installation.ts'
import { addCatalan } from './setup.ts'

/** A 96 × 32 PNG, for the project's logo: as high as the smallest one accepted. */
const LOGO = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAGAAAAAgCAIAAABiouoDAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAARUlEQVRo3u3QMQ0AMAgAsLETiZjBOgoQQNJKaGTXY/cVCBIkSJAgQYIEIUiQIEGCBAkShCBBggQJEiRIEIIECRIkSNBdA7CGASMvlURJAAAAAElFTkSuQmCC',
  'base64',
)

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeAttached()
}

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

/**
 * Drags by a handle onto the middle of `target`: a short first move starts
 * SortableJS's drag, then the pointer settles on the target.
 */
async function dragTo(page: Page, handle: Locator, target: Locator): Promise<void> {
  const box = await target.boundingBox()

  if (box === null) throw new Error('The drop target is not visible.')

  await handle.hover()
  await page.mouse.down()
  const start = await handle.boundingBox()
  await page.mouse.move((start?.x ?? 0) + 4, (start?.y ?? 0) + 8, { steps: 4 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.75, { steps: 20 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.75 + 1, { steps: 2 })
  await page.mouse.up()
}

test.describe.serial('relations, record details, and confirmations', () => {
  // Records are written in two languages: Català, the primary one, and English.
  test.beforeAll(async ({ request }) => {
    await addCatalan(request)
  })

  test('links an existing author through the search picker', async ({ page }) => {
    await signIn(page)
    const { model: authors } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'author', kind: 'collection', label: 'Authors' },
    )
    await adminOperation(page, 'fields.create', {
      modelId: authors.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
      required: true,
    })
    const { model: articles } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'article', kind: 'collection', label: 'Articles' },
    )
    await adminOperation(page, 'fields.create', {
      modelId: articles.id,
      apiKey: 'headline',
      type: 'text',
      label: 'Headline',
    })
    await adminOperation(page, 'fields.create', {
      modelId: articles.id,
      apiKey: 'path',
      type: 'slug',
      label: 'Path',
      presentation: { prefix: 'articles/' },
    })
    await adminOperation(page, 'fields.create', {
      modelId: articles.id,
      apiKey: 'authors',
      type: 'relations',
      label: 'Authors',
      settings: { models: [authors.id] },
    })

    for (const name of ['Grace Hopper', 'Katherine Johnson', 'Margaret Hamilton']) {
      await adminOperation(page, 'records.create', { modelId: authors.id, values: { name } })
    }

    await page.goto('/admin/content/article/new')
    await page.getByLabel('Headline').fill('Moonshot')
    await expect(page.locator('#value-path-prefix')).toHaveText('articles/')

    const field = page.getByRole('group', { name: 'Authors' })
    await expect(field.getByText('No records linked yet.')).toBeVisible()
    await field.getByRole('button', { name: 'Choose existing' }).click()

    const picker = page.getByRole('dialog', { name: 'Choose records for Authors' })
    const search = picker.getByRole('searchbox', { name: 'Search Authors' })
    await expect(search).toBeFocused()
    await expect(picker.getByRole('checkbox')).toHaveCount(3)
    await search.fill('hop')
    await expect(picker.getByRole('checkbox')).toHaveCount(1)
    await picker.getByRole('checkbox', { name: /Grace Hopper/ }).check()
    await picker.getByRole('button', { name: 'Link 1 record' }).click()
    await expect(picker).toBeHidden()

    const cards = field.getByRole('list', { name: 'Records linked in Authors' })
    await expect(cards.getByRole('listitem')).toHaveCount(1)
    await expect(cards).toContainText('Grace Hopper')
    await expect(cards).toContainText('Draft')
    await expect(cards.getByRole('button', { name: 'Open Grace Hopper' })).toBeVisible()

    // Linked records are left out of the picker.
    await field.getByRole('button', { name: 'Choose existing' }).click()
    await expect(picker.getByRole('checkbox')).toHaveCount(2)
    await picker.getByRole('checkbox', { name: /Katherine Johnson/ }).check()
    await picker.getByRole('button', { name: 'Link 1 record' }).click()
    await expect(cards.getByRole('listitem')).toHaveCount(2)
  })

  test('creates an author in place and links it, keeping the article as it was', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/content/article/new')
    await page.getByLabel('Headline').fill('Apollo')

    const field = page.getByRole('group', { name: 'Authors' })
    await field.getByRole('button', { name: 'Create new' }).click()

    const drawer = page.getByRole('dialog', { name: 'New record in Authors' })
    await expect(drawer.getByLabel('Name')).toBeFocused()
    // Required values are asked for only when publishing, as on the record's own page.
    await drawer.getByRole('button', { name: 'Save and publish' }).click()
    await expect(drawer.getByText('This field is required.')).toBeVisible()
    await drawer.getByLabel('Name').fill('Annie Easley')
    await drawer.getByRole('button', { name: 'Save and publish' }).click()
    await expect(drawer).toBeHidden()

    const cards = field.getByRole('list', { name: 'Records linked in Authors' })
    await expect(cards).toContainText('Annie Easley')
    await expect(cards).toContainText('Published')
    await expect(page.getByLabel('Headline')).toHaveValue('Apollo')

    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
  })

  test('keeps a record created in place linked when publishing fails, and asks before discarding', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/content/article/new')
    const field = page.getByRole('group', { name: 'Authors' })
    const drawer = page.getByRole('dialog', { name: 'New record in Authors' })
    const discard = page.getByRole('alertdialog', { name: 'Discard your changes?' })

    // Closing with typed values asks first; going back keeps them.
    await field.getByRole('button', { name: 'Create new' }).click()
    await drawer.getByLabel('Name').fill('Draft author')
    await drawer.getByRole('button', { name: 'Cancel' }).click()
    await expect(discard.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await discard.getByRole('button', { name: 'Cancel' }).click()
    await expect(drawer.getByLabel('Name')).toHaveValue('Draft author')
    await page.keyboard.press('Escape')
    await discard.getByRole('button', { name: 'Discard changes' }).click()
    await expect(drawer).toBeHidden()
    await expect(field.getByText('No records linked yet.')).toBeVisible()

    // A refused publish leaves the new record linked once, as a draft.
    await field.getByRole('button', { name: 'Create new' }).click()
    await drawer.getByRole('button', { name: 'Save and publish' }).click()
    await expect(drawer.getByText('This field is required.')).toBeVisible()
    // Nothing typed since it was saved, so closing does not ask.
    await drawer.getByRole('button', { name: 'Cancel' }).click()
    await expect(drawer).toBeHidden()
    const cards = field.getByRole('list', { name: 'Records linked in Authors' })
    await expect(cards.getByRole('listitem')).toHaveCount(1)
    await expect(cards).toContainText('Untitled')
    await expect(cards).toContainText('Draft')
  })

  test('reorders linked records by dragging and from the keyboard', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/content/article')
    await page.getByRole('link', { name: 'Apollo' }).click()

    const field = page.getByRole('group', { name: 'Authors' })
    await field.getByRole('button', { name: 'Choose existing' }).click()
    const picker = page.getByRole('dialog', { name: 'Choose records for Authors' })
    await picker.getByRole('checkbox', { name: /Grace Hopper/ }).check()
    await picker.getByRole('checkbox', { name: /Katherine Johnson/ }).check()
    await picker.getByRole('button', { name: 'Link 2 records' }).click()

    const cards = field.getByRole('list', { name: 'Records linked in Authors' })
    const titles = cards.locator('.relation-input__title')
    await expect(titles).toHaveText(['Annie Easley', 'Grace Hopper', 'Katherine Johnson'])

    await dragTo(
      page,
      cards.getByRole('button', { name: 'Move Annie Easley', exact: true }),
      cards.getByRole('listitem').nth(2),
    )
    await expect(titles).toHaveText(['Grace Hopper', 'Katherine Johnson', 'Annie Easley'])

    await cards.getByRole('button', { name: 'Move Annie Easley', exact: true }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('Home')
    await page.keyboard.press('Space')
    await expect(titles).toHaveText(['Annie Easley', 'Grace Hopper', 'Katherine Johnson'])
    await expect(
      page.getByRole('status').getByText('Annie Easley dropped at position 1 of 3.'),
    ).toBeAttached()

    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await page.reload()
    await expect(titles).toHaveText(['Annie Easley', 'Grace Hopper', 'Katherine Johnson'])
  })

  test('edits a linked author in the drawer, keeping the article as it was', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/content/article')
    await page.getByRole('link', { name: 'Apollo' }).click()
    await page.getByLabel('Headline').fill('Apollo 11')

    const field = page.getByRole('group', { name: 'Authors' })
    const cards = field.getByRole('list', { name: 'Records linked in Authors' })
    // The reordering test above left her first.
    const annie = cards.getByRole('listitem').first()
    const discard = page.getByRole('alertdialog', { name: 'Discard your changes?' })
    await annie.getByRole('button', { name: 'Open Annie Easley' }).click()

    const drawer = page.getByRole('dialog', { name: 'Edit Annie Easley' })
    await expect(drawer.getByLabel('Name')).toHaveValue('Annie Easley')
    await expect(drawer.getByLabel('Name')).toBeFocused()
    const fullPage = drawer.getByRole('link', { name: 'Open full page (opens in a new tab)' })
    await expect(fullPage).toHaveAttribute('target', '_blank')
    await expect(fullPage).toHaveAttribute('href', /^\/admin\/content\/author\/[0-9a-f-]{36}$/)

    // Closing with an edit asks first; going back keeps it.
    await drawer.getByLabel('Name').fill('Annie J. Easley')
    await drawer.getByRole('button', { name: 'Cancel' }).click()
    await discard.getByRole('button', { name: 'Cancel' }).click()
    await expect(drawer.getByLabel('Name')).toHaveValue('Annie J. Easley')

    // Saving shows the new title and status on the card, and the article keeps its edit.
    await drawer.getByRole('button', { name: 'Save draft' }).click()
    await expect(drawer).toBeHidden()
    await expect(annie).toContainText('Annie J. Easley')
    await expect(annie).toContainText('Changed')
    await expect(page.getByLabel('Headline')).toHaveValue('Apollo 11')

    // Discarding leaves the record as saved; publishing shows on the card.
    await annie.getByRole('button', { name: 'Open Annie J. Easley' }).click()
    const edited = page.getByRole('dialog', { name: 'Edit Annie J. Easley' })
    await edited.getByLabel('Name').fill('Someone else')
    await page.keyboard.press('Escape')
    await discard.getByRole('button', { name: 'Discard changes' }).click()
    await expect(edited).toBeHidden()
    await expect(annie).toContainText('Annie J. Easley')
    // A refused publish keeps the drawer open with the errors; the draft saved first shows on the card.
    await annie.getByRole('button', { name: 'Open Annie J. Easley' }).click()
    await edited.getByLabel('Name').fill('')
    await edited.getByRole('button', { name: 'Publish' }).click()
    const untitled = page.getByRole('dialog', { name: 'Edit Untitled' })
    await expect(untitled.getByText('This field is required.')).toBeVisible()
    // Saved before publishing, so closing does not ask.
    await untitled.getByRole('button', { name: 'Cancel' }).click()
    await expect(untitled).toBeHidden()
    await expect(annie).toContainText('Untitled')
    await annie.getByRole('button', { name: 'Open Untitled' }).click()
    await untitled.getByLabel('Name').fill('Annie J. Easley')
    await untitled.getByRole('button', { name: 'Publish' }).click()
    await expect(untitled).toBeHidden()
    await expect(annie).toContainText('Annie J. Easley')
    await expect(annie).toContainText('Published')
    await expect(page.getByLabel('Headline')).toHaveValue('Apollo 11')

    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
  })

  test('opens one drawer at a time, and never saves a linked record it cannot read', async ({
    page,
  }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const modelId = (apiKey: string): string =>
      models.find((model) => model.apiKey === apiKey)?.id ?? ''
    const { model: issues } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'issue', kind: 'collection', label: 'Issues' },
    )
    await adminOperation(page, 'fields.create', {
      modelId: issues.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    await adminOperation(page, 'fields.create', {
      modelId: issues.id,
      apiKey: 'lead',
      type: 'relation',
      label: 'Lead article',
      settings: { models: [modelId('article')] },
    })
    await adminOperation(page, 'fields.create', {
      modelId: issues.id,
      apiKey: 'editor',
      type: 'relation',
      label: 'Editor',
      settings: { models: [modelId('author')] },
    })
    const author = (name: string) =>
      adminOperation<{ record: { id: string } }>(page, 'records.create', {
        modelId: modelId('author'),
        values: { name },
      })
    const { record: dorothy } = await author('Dorothy Vaughan')
    const { record: mary } = await author('Mary Jackson')
    const { record: gemini } = await adminOperation<{ record: { id: string } }>(
      page,
      'records.create',
      { modelId: modelId('article'), values: { headline: 'Gemini', authors: [dorothy.id] } },
    )
    const { record: issue } = await adminOperation<{ record: { id: string } }>(
      page,
      'records.create',
      {
        modelId: issues.id,
        values: { name: 'Spring', lead: gemini.id, editor: mary.id },
      },
    )

    await page.goto(`/admin/content/issue/${issue.id}`)

    // Cards inside the drawer offer neither Open nor Create new.
    await page
      .getByRole('group', { name: 'Lead article' })
      .getByRole('button', { name: 'Open Gemini' })
      .click()
    const article = page.getByRole('dialog', { name: 'Edit Gemini' })
    const authors = article.getByRole('group', { name: 'Authors' })
    await expect(authors).toContainText('Dorothy Vaughan')
    await expect(authors.getByRole('button', { name: 'Choose existing' })).toBeVisible()
    await expect(authors.getByRole('button', { name: /^Open / })).toHaveCount(0)
    await expect(authors.getByRole('button', { name: 'Create new' })).toHaveCount(0)
    await article.getByRole('button', { name: 'Cancel' }).click()
    await expect(article).toBeHidden()

    // A linked record deleted since shows why, offers no save, and can be removed.
    await adminOperation(page, 'records.delete', { id: mary.id })
    const field = page.getByRole('group', { name: 'Editor' })
    await field.getByRole('button', { name: 'Open Mary Jackson' }).click()
    const drawer = page.getByRole('dialog', { name: 'Edit record in Authors' })
    await expect(drawer.getByRole('alert')).toContainText('This record no longer exists.')
    await expect(drawer.getByRole('button', { name: 'Remove from this field' })).toBeFocused()
    await expect(drawer.getByRole('button', { name: 'Retry' })).toBeVisible()
    await expect(drawer.getByRole('button', { name: 'Save draft' })).toHaveCount(0)
    await expect(drawer.getByRole('button', { name: 'Publish' })).toHaveCount(0)
    await expect(drawer.getByLabel('Name')).toHaveCount(0)
    await drawer.getByRole('button', { name: 'Remove from this field' }).click()
    await expect(drawer).toBeHidden()
    await expect(field.getByText('No records linked yet.')).toBeVisible()

    const { records } = await adminOperation<{ records: unknown[] }>(page, 'records.list', {
      modelId: modelId('author'),
      search: 'Mary Jackson',
    })
    expect(records).toHaveLength(0)
  })

  test('shows record details, copies the ID, and lists the records that link here', async ({
    page,
    context,
  }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'])
    await signIn(page)
    await page.goto('/admin/content/author')
    await page.getByRole('link', { name: 'Grace Hopper' }).click()

    const details = page.getByRole('complementary', { name: 'Record details' })
    await expect(details.getByRole('heading', { name: 'Record info' })).toBeVisible()
    await expect(details).toContainText('Created by')
    await expect(details).toContainText('Ada Lovelace')
    await expect(details.getByRole('heading', { name: 'Published version' })).toBeVisible()
    await expect(details).toContainText('First published')

    const id = page.url().split('/').at(-1) ?? ''
    // The ID is cut short in the side panel, so hovering it shows the whole.
    await details.getByText(id).hover()
    await expect(page.locator('.app-tooltip__text--shown')).toHaveText(id)
    await details.getByRole('button', { name: 'Copy record ID' }).click()
    await expect(details.getByRole('status').getByText('Copied')).toBeAttached()
    expect(await page.evaluate<string>('navigator.clipboard.readText()')).toBe(id)

    const links = details.getByRole('region', { name: /Links/ })
    await expect(links.getByRole('link', { name: 'Apollo' })).toBeVisible()
    await expect(links).toContainText('Articles')

    await page.goto('/admin/content/author')
    await page.getByRole('link', { name: 'Margaret Hamilton' }).click()
    await expect(details.getByText('No records link here.')).toBeVisible()
  })

  test('confirms deleting a record in a dialog, with Cancel first', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/content/author')
    await page.getByRole('link', { name: 'Margaret Hamilton' }).click()

    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const dialog = page.getByRole('alertdialog', { name: 'Delete “Margaret Hamilton”?' })
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await expect(dialog).toContainText('This cannot be undone.')
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Margaret Hamilton' })).toBeVisible()

    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await dialog.getByRole('button', { name: 'Delete record' }).click()
    await expect(page.getByRole('status').getByText('Record deleted')).toBeVisible()
    await expect(page.getByRole('link', { name: 'Margaret Hamilton' })).toBeHidden()

    // A record other records link to says so before it goes.
    await page.getByRole('link', { name: 'Grace Hopper' }).click()
    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    await expect(page.getByRole('alertdialog')).toContainText('1 record links here')
    await page.getByRole('alertdialog').getByRole('button', { name: 'Cancel' }).click()
  })

  test('asks to type the name before deleting a model', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'scratch',
      kind: 'collection',
      label: 'Scratch pad',
    })
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: 'Edit model' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()

    const confirm = page.getByRole('alertdialog', { name: 'Delete “Scratch pad”?' })
    const action = confirm.getByRole('button', { name: 'Delete model' })
    const name = confirm.getByLabel('Type Scratch pad to confirm')
    await expect(name).toBeFocused()
    await expect(action).toBeDisabled()
    await name.fill('scratch pad')
    await expect(action).toBeDisabled()
    await name.fill('Scratch pad')
    await action.click()
    await expect(page.getByRole('status').getByText('Model deleted')).toBeVisible()
    await expect(page.getByRole('heading', { level: 1, name: 'Models' })).toBeVisible()
    await expect(page.getByRole('main').getByRole('link', { name: /Scratch pad/ })).toBeHidden()
  })

  test('asks before removing a language, the logo, a field with values, and a group', async ({
    page,
  }) => {
    await signIn(page)

    // A saved language with content asks for its name: a translated model has records.
    const phrases = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'phrase',
      kind: 'collection',
      label: 'Phrases',
    })
    await adminOperation(page, 'fields.create', {
      modelId: phrases.model.id,
      apiKey: 'text',
      type: 'text',
      label: 'Text',
      localized: true,
    })
    await adminOperation(page, 'records.create', {
      modelId: phrases.model.id,
      values: { text: { en: 'Good morning' } },
    })
    await page.goto('/admin/languages')
    const picker = page.getByRole('combobox', { name: 'Add a language' })
    await picker.fill('fr')
    await page.getByRole('option', { name: /· fr$/ }).first().click()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Languages saved')).toBeVisible()
    await page.getByRole('button', { name: 'Remove fr' }).click()
    const language = page.getByRole('alertdialog', { name: /^Remove .+\?$/ })
    const name = language.getByLabel(/^Type .+ to confirm$/)
    await expect(name).toBeFocused()
    await expect(language.getByRole('button', { name: 'Remove language' })).toBeDisabled()
    await page.keyboard.press('Escape')
    await expect(page.getByLabel('Name of fr')).toBeVisible()
    await page.getByRole('button', { name: 'Remove fr' }).click()
    await name.fill(await page.getByLabel('Name of fr').inputValue())
    await language.getByRole('button', { name: 'Remove language' }).click()
    await expect(page.getByLabel('Name of fr')).toBeHidden()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Languages saved')).toBeVisible()

    // The logo.
    await page.goto('/admin/project')
    await page.locator('#project-logo-file').setInputFiles({
      name: 'logo.png',
      mimeType: 'image/png',
      buffer: LOGO,
    })
    await expect(page.getByRole('status').getByText('Logo uploaded')).toBeVisible()
    await page.getByRole('button', { name: 'Remove logo' }).click()
    const logo = page.getByRole('alertdialog', { name: 'Remove the logo?' })
    await expect(logo.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await logo.getByRole('button', { name: 'Remove logo' }).click()
    await expect(page.getByRole('status').getByText('Logo removed')).toBeVisible()

    // A field of a model with records asks for its name; cancelling returns to the field.
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'gadget',
      kind: 'collection',
      label: 'Gadgets',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'notes',
      type: 'text',
      label: 'Notes',
    })
    await adminOperation(page, 'records.create', { modelId: model.id, values: { notes: 'Hi' } })
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Notes/ }).click()
    const fieldDialog = page.getByRole('dialog', { name: 'Edit Notes' })
    await fieldDialog.getByLabel('Name', { exact: true }).fill('Notes edited')
    await fieldDialog.getByRole('button', { name: 'Delete' }).click()
    const field = page.getByRole('alertdialog', { name: 'Delete “Notes”?' })
    await expect(field.getByRole('button', { name: 'Delete field' })).toBeDisabled()
    await field.getByRole('button', { name: 'Cancel' }).click()
    await expect(fieldDialog.getByLabel('Name', { exact: true })).toHaveValue('Notes edited')
    await fieldDialog.getByRole('button', { name: 'Delete' }).click()
    await field.getByLabel('Type Notes to confirm').fill('Notes')
    await field.getByRole('button', { name: 'Delete field' }).click()
    await expect(page.getByRole('status').getByText('Field deleted')).toBeVisible()
    await expect(fieldDialog).toBeHidden()

    // A group: its fields would stay.
    await page.getByRole('button', { name: 'Add a group or a tab' }).click()
    await page.getByRole('menuitem', { name: 'Add group' }).click()
    await page.getByRole('dialog').getByLabel('Name').fill('Extras')
    await page.getByRole('dialog').getByRole('button', { name: 'Add group' }).click()
    await expect(page.getByRole('status').getByText('Extras added')).toBeVisible()
    await page.getByRole('button', { name: 'Actions for Group Extras' }).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    const group = page.getByRole('alertdialog', { name: 'Delete “Extras”?' })
    await expect(group).toContainText('Its fields move to where it was.')
    await group.getByRole('button', { name: 'Delete group' }).click()
    await expect(
      page.getByRole('status').getByText('Extras deleted successfully; its fields stay'),
    ).toBeVisible()
  })

  test('marks unsaved changes and asks before leaving them', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'notice',
      kind: 'collection',
      label: 'Notices',
    })
    const field = async (apiKey: string, localized = false): Promise<string> =>
      (
        await adminOperation<{ field: { id: string } }>(page, 'fields.create', {
          modelId: model.id,
          apiKey,
          type: 'text',
          label: apiKey === 'title' ? 'Title' : 'Body',
          localized,
        })
      ).field.id
    const title = await field('title', true)
    const body = await field('body')
    await adminOperation(page, 'models.update', {
      id: model.id,
      layout: [
        title,
        { kind: 'tab', label: 'Details', items: [body] },
        { kind: 'tab', label: 'Extra', items: [] },
      ],
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: { ca: 'Avís', en: 'Notice' }, body: 'Text' },
    })

    await page.goto(`/admin/content/notice/${record.id}`)
    const details = page.getByRole('complementary', { name: 'Record details' })
    const languages = page.getByRole('tablist', { name: 'Language' })
    await expect(details.getByText('Draft', { exact: true })).toBeVisible()

    await languages.getByRole('tab', { name: /^English/ }).click()
    await page.getByLabel(/^Title/).fill('Notice!')
    // The details panel stacks the status and the unsaved changes as two pills.
    await expect(details.getByText('Draft', { exact: true })).toBeVisible()
    await expect(details.getByText('Unsaved changes', { exact: true })).toBeVisible()
    await expect(
      languages.getByRole('tab', { name: /^English.*has unsaved changes$/ }),
    ).toBeVisible()
    await expect(languages.getByRole('tab', { name: /^Català.*has unsaved changes$/ })).toHaveCount(
      0,
    )
    await page.getByRole('tab', { name: 'Details' }).click()
    await page.getByLabel('Body').fill('New text')
    await expect(page.getByRole('tab', { name: 'Details has unsaved changes' })).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Extra', exact: true })).toBeVisible()

    // Leaving asks first: Cancel stays with the changes, Leave goes without them.
    await page.getByRole('navigation').getByRole('link', { name: 'Notices' }).click()
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(page).toHaveURL(new RegExp(`/admin/content/notice/${record.id}$`))
    await expect(page.getByLabel('Body')).toHaveValue('New text')
    await page.getByRole('navigation').getByRole('link', { name: 'Notices' }).click()
    await leave.getByRole('button', { name: 'Leave without saving' }).click()
    await expect(page.getByRole('heading', { name: 'Notices' })).toBeVisible()

    // Saving clears the changes, so leaving asks nothing.
    await page.getByRole('link', { name: 'Avís' }).click()
    await page.getByRole('tab', { name: 'Details' }).click()
    await expect(page.getByLabel('Body')).toHaveValue('Text')
    await page.getByLabel('Body').fill('Saved text')
    await expect(details.getByText('Draft', { exact: true })).toBeVisible()
    await expect(details.getByText('Unsaved changes', { exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect(details.getByText('Draft', { exact: true })).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Details', exact: true })).toBeVisible()
    await page.getByRole('navigation').getByRole('link', { name: 'Notices' }).click()
    await expect(page.getByRole('heading', { name: 'Notices' })).toBeVisible()
    await expect(leave).toHaveCount(0)
  })

  test('saves and publishes in one step for a model that publishes on save', async ({ page }) => {
    await signIn(page)
    await page.getByRole('navigation').getByRole('button', { name: 'Schema' }).click()
    await page.getByRole('navigation').getByRole('link', { name: 'Models' }).click()
    await page.getByRole('button', { name: 'New model' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Name', { exact: true }).fill('Menus')
    await dialog.getByLabel('Publish when saved').check()
    await dialog.getByRole('button', { name: 'New model' }).click()
    await expect(page.getByRole('heading', { name: 'Menus' })).toBeVisible()
    const summary = page.getByRole('complementary', { name: 'Model', exact: true })
    await expect(summary.getByText('Publish when saved')).toBeVisible()
    const modelId = new URL(page.url()).pathname.split('/').pop() ?? ''
    await adminOperation(page, 'fields.create', {
      modelId,
      apiKey: 'label',
      type: 'text',
      label: 'Label',
      required: true,
    })

    await page.goto('/admin/content/menus/new')
    const save = page.getByRole('button', { name: 'Save', exact: true })
    await expect(save).toBeVisible()
    await expect(page.getByRole('button', { name: 'Save draft' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Publish', exact: true })).toHaveCount(0)

    // A missing required value keeps the record as a draft and says why.
    await save.click()
    await expect(page.getByText('Saved, but not published')).toBeVisible()
    await expect(page.getByText('This field is required.')).toBeVisible()
    const details = page.getByRole('complementary', { name: 'Record details' })
    await expect(details.getByText('Not published yet', { exact: true })).toBeVisible()

    await page.getByLabel(/^Label/).fill('Main menu')
    await expect(details.getByText('Not published yet', { exact: true })).toBeVisible()
    await expect(details.getByText('Unsaved changes', { exact: true })).toBeVisible()
    await save.click()
    await expect(page.getByRole('status').getByText('Saved and published')).toBeVisible()
    await expect(details.getByText('Published', { exact: true })).toBeVisible()

    await page.getByLabel(/^Label/).fill('Top menu')
    await save.click()
    await expect(page.getByRole('status').getByText('Saved and published')).toBeVisible()
    await expect(details.getByText('Published', { exact: true })).toBeVisible()
    await expect(details.getByRole('button', { name: 'Unpublish' })).toBeVisible()
    const id = new URL(page.url()).pathname.split('/').pop() ?? ''
    const { record } = await adminOperation<{ record: { status: string; published: object } }>(
      page,
      'records.get',
      { id },
    )
    expect(record).toMatchObject({ status: 'published', published: { label: 'Top menu' } })
  })

  test('shows unsaved changes and publishes on save in the record drawer', async ({ page }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const modelId = (apiKey: string): string =>
      models.find((model) => model.apiKey === apiKey)?.id ?? ''
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'site',
      kind: 'collection',
      label: 'Sites',
    })
    for (const [apiKey, label, target] of [
      ['name', 'Name', null],
      ['menu', 'Menu', 'menus'],
      ['notice', 'Notice', 'notice'],
    ] as const) {
      await adminOperation(page, 'fields.create', {
        modelId: model.id,
        apiKey,
        label,
        ...(target
          ? { type: 'relation', settings: { models: [modelId(target)] } }
          : { type: 'text' }),
      })
    }
    const { records } = await adminOperation<{ records: { id: string }[] }>(page, 'records.list', {
      modelId: modelId('notice'),
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Main site', notice: records[0]?.id },
    })

    await page.goto('/admin/content/site')
    await expect(page.getByRole('heading', { name: 'Sites', level: 1 })).toBeVisible()
    await page.getByRole('link', { name: 'Main site' }).click()

    // A model that publishes on save has one Save in the drawer too.
    await page
      .getByRole('group', { name: 'Menu' })
      .getByRole('button', { name: 'Create new' })
      .click()
    const menu = page.getByRole('dialog', { name: 'New record in Menus' })
    await expect(menu.getByRole('button', { name: 'Save draft' })).toHaveCount(0)
    await expect(menu.getByRole('button', { name: 'Save and publish' })).toHaveCount(0)
    await menu.getByRole('button', { name: 'Save', exact: true }).click()
    // A missing required value keeps the drawer open; the record is linked as saved.
    await expect(menu.getByText('Saved, but not published')).toBeVisible()
    await expect(menu.getByText('This field is required.')).toBeVisible()
    await expect(menu.getByText('Not published yet', { exact: true })).toBeVisible()
    await menu.getByLabel(/^Label/).fill('Footer menu')
    await expect(menu.getByText('Not published yet · Unsaved changes')).toBeVisible()
    await menu.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(menu).toBeHidden()
    const menuCard = page.getByRole('group', { name: 'Menu' }).getByRole('listitem')
    await expect(menuCard).toContainText('Footer menu')
    await expect(menuCard).toContainText('Published')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

    // Unsaved changes in a drawer show in its status, its tabs, and on Save draft.
    await page.getByRole('button', { name: 'Open Avís' }).click()
    const notice = page.getByRole('dialog', { name: 'Edit Avís' })
    const saveDraft = notice.getByRole('button', { name: 'Save draft' })
    await expect(notice.getByText('Draft', { exact: true })).toBeVisible()
    await expect(saveDraft).not.toHaveClass(/--unsaved/)
    await notice
      .getByRole('tablist', { name: 'Language' })
      .getByRole('tab', { name: /^English/ })
      .click()
    await notice.getByLabel(/^Title/).fill('Notice, again')
    await notice.getByRole('tab', { name: 'Details' }).click()
    await notice.getByLabel('Body').fill('Drawer text')
    await expect(notice.getByText('Draft · Unsaved changes')).toBeVisible()
    await expect(notice.getByRole('tab', { name: /^English.*has unsaved changes$/ })).toBeVisible()
    await expect(notice.getByRole('tab', { name: 'Details has unsaved changes' })).toBeVisible()
    await expect(saveDraft).toHaveClass(/record-drawer__save--unsaved/)

    // Leaving the page underneath asks for the drawer's values too.
    await page.evaluate('history.back()')
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await expect(leave).toBeVisible()
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(notice.getByLabel('Body')).toHaveValue('Drawer text')

    await saveDraft.click()
    await expect(notice).toBeHidden()
    await page.evaluate('history.back()')
    await expect(page.getByRole('heading', { name: 'Sites', level: 1 })).toBeVisible()
  })

  test('shows the linked records’ titles in relation columns of the list', async ({ page }) => {
    await signIn(page)
    const create = async <T>(name: string, input: object): Promise<T> =>
      adminOperation<T>(page, name, input)
    const { model: critics } = await create<{ model: { id: string } }>('models.create', {
      apiKey: 'critic',
      kind: 'collection',
      label: 'Critics',
    })
    await create('fields.create', {
      modelId: critics.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    const { model: reviews } = await create<{ model: { id: string } }>('models.create', {
      apiKey: 'review',
      kind: 'collection',
      label: 'Reviews',
    })
    await create('fields.create', {
      modelId: reviews.id,
      apiKey: 'verdict',
      type: 'text',
      label: 'Verdict',
    })
    await create('fields.create', {
      modelId: reviews.id,
      apiKey: 'lead',
      type: 'relation',
      label: 'Lead critic',
      settings: { models: [critics.id] },
    })
    await create('fields.create', {
      modelId: reviews.id,
      apiKey: 'panel',
      type: 'relations',
      label: 'Panel',
      settings: { models: [critics.id] },
    })

    const recordIds: string[] = []
    const ids: string[] = []

    for (const name of ['Pauline Kael', 'Roger Ebert', 'Agnès Varda']) {
      const { record } = await create<{ record: { id: string } }>('records.create', {
        modelId: critics.id,
        values: { name },
      })
      ids.push(record.id)
    }

    for (const values of [
      { verdict: 'Masterpiece', lead: ids[0], panel: ids },
      { verdict: 'Fine', lead: ids[1], panel: [ids[1]] },
    ]) {
      const { record } = await create<{ record: { id: string } }>('records.create', {
        modelId: reviews.id,
        values,
      })
      recordIds.push(record.id)
    }

    try {
      await page.goto('/admin/content/review')
      await expect(page.getByRole('columnheader')).toHaveText(['Verdict', 'Status', 'Updated'])

      await page.getByRole('button', { name: 'Columns' }).click()
      const dialog = page.getByRole('dialog', { name: 'Your columns' })
      await expect(dialog.getByText('Only you see this choice.')).toBeVisible()
      await expect(
        dialog.getByText('The list’s image is chosen in Edit model → Preview image.'),
      ).toBeVisible()
      await expect(dialog.getByRole('link', { name: 'Edit model' })).toBeVisible()
      await dialog.getByRole('checkbox', { name: 'Lead critic' }).check()
      await dialog.getByRole('checkbox', { name: 'Panel' }).check()
      await dialog.getByRole('button', { name: 'Save' }).click()
      await expect(page.getByRole('status').getByText('List columns saved')).toBeVisible()

      await expect(page.getByRole('columnheader')).toHaveText([
        'Verdict',
        'Lead critic',
        'Panel',
        'Status',
        'Updated',
      ])
      // The first title, and how many more, with every title on hover.
      const first = page.getByRole('row', { name: /Masterpiece/ })
      await expect(first.getByRole('cell', { name: 'Pauline Kael', exact: true })).toBeVisible()
      await first.getByText('Pauline Kael +2').hover()
      await expect(page.locator('.app-tooltip__text--shown')).toHaveText(
        'Pauline Kael, Roger Ebert, Agnès Varda',
      )
      const second = page.getByRole('row', { name: /Fine/ })
      await expect(second.getByRole('cell', { name: 'Roger Ebert', exact: true })).toHaveCount(2)
    } finally {
      for (const id of recordIds) await create('records.delete', { id })

      await page.getByRole('button', { name: 'Columns' }).click()
      await page.getByRole('button', { name: "Reset to the model's columns" }).click()

      for (const id of ids) await create('records.delete', { id })

      await create('models.delete', { id: reviews.id })
      await create('models.delete', { id: critics.id })
    }
  })
})
