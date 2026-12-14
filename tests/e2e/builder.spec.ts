import { expect, test, type Locator, type Page } from './test.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill('correct horse battery')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** Runs an admin API operation with the page's session, as the panel does. */
/**
 * Drags by a handle onto a point inside `target`: a short first move starts
 * SortableJS's drag, then the pointer settles on the target at `fraction` of
 * its height, away from the edges where the drop place is ambiguous.
 */
async function dragTo(page: Page, handle: Locator, target: Locator, fraction = 0.5): Promise<void> {
  const box = await target.boundingBox()

  if (box === null) {
    throw new Error('The drop target is not visible.')
  }

  await handle.hover()
  await page.mouse.down()
  const start = await handle.boundingBox()
  await page.mouse.move((start?.x ?? 0) + 4, (start?.y ?? 0) + 8, { steps: 4 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * fraction, { steps: 20 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * fraction + 1, { steps: 2 })
  await page.mouse.up()
}

/** The sidebar area of each page the tests open past Content, where models' records are. */
const AREAS: Partial<Record<string, string>> = {
  Models: 'Schema',
  Blocks: 'Schema',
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

async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

test.describe.serial('the model builder and the editor', () => {
  test('builds a model with fields', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page.getByRole('button', { name: 'New model' }).click()

    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Name', { exact: true }).fill('Blog posts')
    await expect(dialog.getByLabel('API name')).toHaveValue('blogPosts')
    await dialog.getByLabel('Public reading').check()
    await dialog.getByRole('button', { name: 'New model' }).click()

    await expect(page.getByRole('heading', { name: 'Blog posts' })).toBeVisible()
    await page.getByRole('button', { name: 'Add field' }).click()
    // The type picker opens on its search; arrow keys move from it through the types.
    const search = page.getByRole('dialog').getByRole('searchbox', { name: 'Search field types' })
    await expect(search).toBeFocused()
    await search.press('ArrowDown')
    await expect(
      page.getByRole('dialog').getByRole('button', { name: 'Single line', exact: true }),
    ).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(
      page.getByRole('dialog').getByRole('button', { name: 'Long text', exact: true }),
    ).toBeFocused()
    await page.keyboard.press('ArrowLeft')
    await page.keyboard.press('Enter')
    await expect(page.getByRole('dialog').getByLabel('Name', { exact: true })).toBeFocused()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Headline')
    await page.getByRole('dialog').getByRole('tab', { name: 'Validations' }).click()
    await page.getByRole('dialog').getByLabel('Required to publish').check()
    await page.getByRole('dialog').getByRole('button', { name: 'Add field' }).click()

    await page.getByRole('button', { name: 'Add field' }).click()
    // The search matches names, descriptions, and types without case; Enter takes the first match.
    const types = page.getByRole('dialog')
    await types.getByRole('searchbox', { name: 'Search field types' }).fill('nothing like it')
    await expect(types.getByText('No matching field type.')).toBeVisible()
    await types.getByRole('searchbox', { name: 'Search field types' }).fill('boolean')
    await expect(types.getByRole('button', { name: 'Yes or no', exact: true })).toBeVisible()
    await types.getByRole('searchbox', { name: 'Search field types' }).fill('WHOLE')
    await expect(types.getByRole('heading', { name: 'Number' })).toBeVisible()
    await expect(types.getByRole('heading', { name: 'Text' })).toHaveCount(0)
    await expect(types.getByRole('button', { name: 'Decimal', exact: true })).toHaveCount(0)
    await types.getByRole('searchbox', { name: 'Search field types' }).press('Enter')
    await expect(page.getByRole('dialog', { name: 'Add field' })).toHaveAccessibleDescription(
      'Integer',
    )
    await expect(types.getByLabel('Name', { exact: true })).toBeFocused()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Reading time')
    await page.getByRole('dialog').getByRole('button', { name: 'Add field' }).click()

    await expect(page.getByRole('button', { name: /^Headline/ })).toBeVisible()
    // The row menu moves fields from the keyboard and keeps focus on its button.
    const readingTimeMenu = page.getByRole('button', { name: 'Actions for Reading time' })
    await readingTimeMenu.click()
    await expect(page.getByRole('menuitem', { name: 'Move down' })).toHaveAttribute(
      'data-disabled',
      '',
    )
    await page.getByRole('menuitem', { name: 'Move up' }).click()
    const fields = page
      .getByRole('list')
      .filter({ has: page.getByRole('button', { name: /^Actions for/ }) })
    await expect(fields.getByRole('listitem').first()).toContainText('Reading time')
    await expect(readingTimeMenu).toBeFocused()

    // Dragging keeps the new order at once and after saving.
    const handle = fields.getByRole('button', { name: /^Move / }).nth(1)
    const target = await fields.getByRole('listitem').first().boundingBox()
    await handle.hover()
    await page.mouse.down()
    await page.mouse.move((target?.x ?? 0) + 40, (target?.y ?? 0) + 4, { steps: 12 })
    await page.mouse.up()
    await expect(fields.getByRole('listitem').first()).toContainText('Headline')
    await page.reload()
    await expect(fields.getByRole('listitem').first()).toContainText('Headline')
  })

  test('writes, publishes, and serves a record', async ({ page, request }) => {
    await signIn(page)
    await goTo(page, 'Blog posts')
    await page.getByRole('button', { name: 'New record' }).click()

    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByText('This field is required.')).toBeVisible()

    await page.getByLabel(/^Headline/).fill('First post')
    await page.getByLabel('Reading time').fill('4')
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
    // The site shows it as it is, so there is nothing left to publish.
    await expect(page.getByRole('button', { name: 'Published' })).toBeDisabled()
    await page.getByLabel('Reading time').fill('5')
    await expect(page.getByRole('button', { name: 'Publish changes' })).toBeEnabled()
    await page.getByLabel('Reading time').fill('4')

    const response = await request.get('/api/content/blogPosts')
    expect(await response.json()).toMatchObject({
      data: [{ headline: 'First post', readingTime: 4 }],
    })
  })

  test('collapses the record side panel and remembers it', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Blog posts')
    await page.getByRole('link', { name: 'First post' }).click()

    const panel = page.getByRole('complementary', { name: 'Record details' })
    await expect(panel).toBeVisible()
    await page.getByRole('button', { name: 'Hide details panel' }).click()
    await expect(panel).toBeHidden()
    await expect(page.getByRole('button', { name: 'Published', exact: true })).toBeVisible()

    await page.reload()
    await expect(page.getByLabel(/^Headline/)).toHaveValue('First post')
    await expect(panel).toBeHidden()
    await page.keyboard.press('ControlOrMeta+Period')
    await expect(panel).toBeVisible()
  })

  test('links records, switches values, and saves with the keyboard', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await expect(page.getByRole('heading', { level: 1, name: 'Models' })).toBeVisible()
    await page
      .getByRole('main')
      .getByRole('link', { name: /Blog posts/ })
      .click()

    const dialog = page.getByRole('dialog')
    const addField = async (variant: string, name: string, target = true): Promise<void> => {
      await page.getByRole('button', { name: 'Add field' }).click()
      await dialog.getByRole('button', { name: variant, exact: true }).click()
      await dialog.getByLabel('Name', { exact: true }).fill(name)
      if (target) await dialog.getByLabel('Blog posts').check()
      await dialog.getByRole('button', { name: 'Add field' }).click()
      await expect(dialog).toBeHidden()
    }

    await addField('Several records', 'Related')
    await expect(page.getByRole('status').getByText('Field added')).toBeVisible()
    await addField('One record', 'Lead')
    // A yes or no is never required, so it has no Validations tab.
    await page.getByRole('button', { name: 'Add field' }).click()
    await dialog.getByRole('button', { name: 'Yes or no', exact: true }).click()
    await expect(dialog.getByRole('tab', { name: 'Default value' })).toBeVisible()
    await expect(dialog.getByRole('tab', { name: 'Validations' })).toBeHidden()
    await dialog.getByLabel('Name', { exact: true }).fill('Featured')
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()

    await goTo(page, 'Blog posts')
    await page.getByRole('link', { name: 'First post' }).click()

    // A single relation: choosing a record links it at once and hides the buttons.
    const leadField = page.getByRole('group', { name: 'Lead' })
    const lead = leadField.getByRole('list', { name: 'Records linked in Lead' })
    await leadField.getByRole('button', { name: 'Choose existing' }).click()
    await page
      .getByRole('dialog', { name: 'Choose records for Lead' })
      .getByRole('button', { name: /First post/ })
      .click()
    await expect(lead).toContainText('First post')
    await expect(leadField.getByRole('button', { name: 'Choose existing' })).toBeHidden()

    // Several relations: link, then remove.
    const relatedField = page.getByRole('group', { name: 'Related' })
    const related = relatedField.getByRole('list', { name: 'Records linked in Related' })
    await relatedField.getByRole('button', { name: 'Choose existing' }).click()
    const picker = page.getByRole('dialog', { name: 'Choose records for Related' })
    await picker.getByRole('checkbox', { name: /First post/ }).check()
    await picker.getByRole('button', { name: 'Link 1 record' }).click()
    await expect(related).toContainText('First post')
    await related.getByRole('button', { name: 'Remove First post' }).click()
    await expect(related).toBeHidden()
    await expect(relatedField.getByRole('button', { name: 'Choose existing' })).toBeFocused()

    const featured = page.getByRole('switch', { name: 'Featured' })
    await featured.check()
    await expect(featured).toBeChecked()

    await page.keyboard.press('ControlOrMeta+s')
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

    await page.reload()
    await expect(featured).toBeChecked()
    await expect(lead).toContainText('First post')

    // Leave the record unlinked, so it can be deleted later.
    await lead.getByRole('button', { name: 'Remove First post' }).click()
    await expect(lead).toBeHidden()
    await page.keyboard.press('ControlOrMeta+s')
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
  })

  test('adds languages and edits translations', async ({ page, request }) => {
    await signIn(page)
    await goTo(page, 'Languages')
    // Searching by its own name finds a language; choosing it names it in itself.
    const picker = page.getByRole('combobox', { name: 'Add a language' })
    await picker.fill('català')
    await page.getByRole('option', { name: 'Catalan — Català · ca' }).click()
    await expect(page.getByLabel('Name of ca')).toHaveValue('Català')
    await expect(page.getByLabel('Status of ca')).toHaveValue('hidden')
    await expect(picker).toHaveValue('')
    // Languages of the project are left out.
    await picker.fill('català')
    await expect(page.getByText('No language matches.')).toBeVisible()
    // The keyboard picks the language with the typed code, listed first.
    await picker.fill('es')
    const first = page.getByRole('listbox').getByRole('option').first()
    await expect(first).toHaveAccessibleName('Spanish — Español · es')
    await expect(first).toHaveAttribute('data-highlighted', '')
    await page.keyboard.press('Enter')
    await expect(page.getByLabel('Name of es')).toHaveValue('Español')
    // A name being typed is no code to offer; a former code finds its language.
    await picker.fill('ger')
    await expect(page.getByRole('option', { name: /^Use/ })).toHaveCount(0)
    await picker.fill('iw')
    await expect(page.getByRole('listbox').getByRole('option').first()).toHaveAccessibleName(
      'Hebrew — עברית · he',
    )
    // A valid code missing from the list is used as typed, never preselected.
    await picker.fill('tlh')
    const custom = page.getByRole('option', { name: 'Use “tlh”' })
    await expect(custom).toBeVisible()
    await expect(custom).not.toHaveAttribute('data-highlighted')
    await page.keyboard.press('ArrowDown')
    await expect(custom).toHaveAttribute('data-highlighted', '')
    await page.keyboard.press('Enter')
    await expect(page.getByLabel('Status of tlh')).toHaveValue('hidden')
    await page.getByRole('button', { name: 'Remove tlh' }).click()
    // Moving a language to the top, from the keyboard, makes it primary.
    await page.getByRole('button', { name: 'Move Català' }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowUp')
    await expect(page.getByRole('button', { name: 'Move Català' })).toBeFocused()
    await page.keyboard.press('Space')
    await expect(
      page.getByRole('status').getByText('Català dropped at position 1 of 3.'),
    ).toBeAttached()
    await expect(page.getByLabel('Status of en')).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Languages saved')).toBeVisible()

    const site = await request.get('/api/content')
    expect(await site.json()).toMatchObject({
      primaryLocale: 'ca',
      locales: [
        { code: 'ca', name: 'Català', status: 'public' },
        { code: 'en', name: 'English', status: 'public' },
      ],
    })

    await goTo(page, 'Models')
    await expect(page.getByRole('heading', { level: 1, name: 'Models' })).toBeVisible()
    await page
      .getByRole('main')
      .getByRole('link', { name: /Blog posts/ })
      .click()
    await page.getByRole('button', { name: 'Add field' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'One option', exact: true }).click()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Section')
    await page.getByRole('dialog').getByRole('button', { name: 'Add option' }).click()
    await page.getByRole('dialog').getByLabel('Label of option 1').fill('News')
    await page.getByRole('dialog').getByLabel('Value of option 1').fill('news')
    await page.getByRole('dialog').getByRole('button', { name: 'Add field' }).click()

    await page.getByRole('button', { name: 'Add field' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Long text', exact: true }).click()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Summary')
    await page.getByRole('dialog').getByLabel('Translated').check()
    await page.getByRole('dialog').getByRole('button', { name: 'Add field' }).click()

    await goTo(page, 'Blog posts')
    await page.getByRole('link', { name: 'First post' }).click()
    await page.getByLabel('Section', { exact: true }).selectOption('news')
    await page.getByLabel(/^Summary/).fill('Resum')
    await page.getByRole('tab', { name: 'English' }).click()
    await expect(page.getByLabel(/^Summary/)).toHaveValue('')
    await page.getByLabel(/^Summary/).fill('Summary')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByText('Changes not published')).toBeVisible()

    await page.getByRole('tab', { name: 'Català' }).click()
    await expect(page.getByLabel(/^Summary/)).toHaveValue('Resum')
  })

  test('unpublishes and deletes records', async ({ page, request }) => {
    await signIn(page)
    await goTo(page, 'Blog posts')
    await page.getByRole('link', { name: 'First post' }).click()

    await page.getByRole('button', { name: 'Unpublish' }).click()
    const unpublish = page.getByRole('alertdialog', { name: 'Unpublish “First post”?' })
    await expect(unpublish).toContainText('you can publish it again')
    await unpublish.getByRole('button', { name: 'Unpublish' }).click()
    await expect(page.getByText('Draft', { exact: true })).toBeVisible()
    expect(await (await request.get('/api/content/blogPosts')).json()).toMatchObject({ data: [] })

    await page.getByRole('button', { name: 'Delete', exact: true }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Delete “First post”?' })
    await expect(confirm.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await confirm.getByRole('button', { name: 'Delete record' }).click()
    await expect(page.getByText('No records yet')).toBeVisible()
  })

  test('edits model settings and fields', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await expect(page.getByRole('heading', { level: 1, name: 'Models' })).toBeVisible()
    await page
      .getByRole('main')
      .getByRole('link', { name: /Blog posts/ })
      .click()

    await page.getByRole('button', { name: /^Section/ }).click()
    await page.getByRole('dialog').getByRole('tab', { name: 'Presentation' }).click()
    await page.getByRole('dialog').getByLabel('Help text').fill('Where the post appears.')
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('dialog')).toBeHidden()
    await expect(page.getByRole('status').getByText('Field saved')).toBeVisible()

    await page.getByRole('button', { name: /^Summary/ }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click()
    await page
      .getByRole('alertdialog', { name: 'Delete “Summary”?' })
      .getByRole('button', { name: 'Delete field' })
      .click()
    await expect(page.getByRole('button', { name: /^Summary/ })).toBeHidden()

    await page.getByRole('button', { name: 'Edit model' }).click()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Posts')
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('heading', { name: 'Posts' })).toBeVisible()
  })

  test('sets validations and presentation in the field dialog', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page.getByRole('button', { name: 'New model' }).click()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Articles')
    await page.getByRole('dialog').getByRole('button', { name: 'New model' }).click()
    await expect(page.getByRole('heading', { name: 'Articles' })).toBeVisible()

    const dialog = page.getByRole('dialog')
    await page.getByRole('button', { name: 'Add field', exact: true }).click()
    await dialog.getByRole('button', { name: 'Single line', exact: true }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Code')
    await dialog.getByRole('tab', { name: 'Validations' }).click()
    await dialog.getByLabel('Minimum length').fill('3')
    await dialog.getByRole('tab', { name: 'Presentation' }).click()
    await dialog.getByRole('radio', { name: '50 %' }).check()
    await dialog.getByLabel('Use as record title').check()
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()
    await expect(page.getByRole('button', { name: /^Code/ })).toBeVisible()

    // An error on another tab marks it and shows it.
    await page.getByRole('button', { name: 'Add field', exact: true }).click()
    await dialog.getByRole('button', { name: 'Single line', exact: true }).click()
    await dialog.getByRole('tab', { name: 'Validations' }).click()
    await dialog
      .getByLabel('Common formats')
      .selectOption({ label: 'Lowercase, digits and hyphens (slug)' })
    await expect(dialog.getByLabel('Format (regular expression)')).toHaveValue(
      '^[a-z0-9]+(?:-[a-z0-9]+)*$',
    )
    await dialog.getByRole('button', { name: 'Add field' }).click()
    const settings = dialog.getByRole('tab', { name: /^Settings/ })
    await expect(settings).toHaveAttribute('aria-selected', 'true')
    await expect(settings).toContainText('has errors')
    await dialog.getByLabel('Name', { exact: true }).fill('Slug')
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()

    await goTo(page, 'Articles')
    await page.getByRole('button', { name: 'New record' }).click()
    await page.getByLabel('Code').fill('ab')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByText('This value is too short.')).toBeVisible()

    await page.getByLabel('Code').fill('abc')
    await page.getByLabel('Slug').fill('Not a slug')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByText('Lowercase, digits and hyphens (slug)')).toBeVisible()

    await page.getByLabel('Slug').fill('a-slug')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect(page.getByRole('heading', { name: 'abc' })).toBeVisible()
  })

  test('arranges fields in tabs and groups', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page
      .getByRole('main')
      .getByRole('link', { name: /Articles/ })
      .click()

    const dialog = page.getByRole('dialog')
    // Groups and tabs wait in the header's menu, after Add field.
    const menu = page.getByRole('button', { name: 'Add a group or a tab' })
    await menu.click()
    await expect(page.getByRole('menuitem')).toHaveText(['Add group', 'Add tab'])
    await page.getByRole('menuitem', { name: 'Add group' }).click()
    await dialog.getByLabel('Name').fill('SEO')
    await dialog.getByLabel('Collapsed by default').check()
    await dialog.getByRole('button', { name: 'Add group' }).click()
    await expect(page.getByRole('status').getByText('SEO added')).toBeVisible()

    await menu.click()
    await page.getByRole('menuitem', { name: 'Add tab' }).click()
    await dialog.getByLabel('Name').fill('Content')
    await dialog.getByRole('button', { name: 'Add tab' }).click()
    await expect(page.getByRole('region', { name: 'Content' })).toBeVisible()

    await page.getByRole('button', { name: 'Add field to SEO' }).click()
    await dialog.getByRole('button', { name: 'Single line', exact: true }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Meta title')
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()
    await expect(
      page
        .getByRole('listitem')
        .filter({ hasText: 'SEO' })
        .getByRole('button', { name: /^Meta title/ }),
    ).toBeVisible()

    await page.getByRole('button', { name: 'Actions for Code' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Tab Content' }).click()
    await expect(
      page.getByRole('region', { name: 'Content' }).getByRole('button', { name: /^Code/ }),
    ).toBeVisible()

    await goTo(page, 'Articles')
    await page.getByRole('link', { name: 'abc' }).click()
    await expect(page.getByRole('tab', { name: 'Content' })).toHaveAttribute(
      'aria-selected',
      'true',
    )
    await expect(page.getByLabel('Meta title')).toBeHidden()
    await page.getByRole('main').getByText('SEO', { exact: true }).click()
    await expect(page.getByLabel('Meta title')).toBeVisible()

    await page.getByLabel('Code').fill('x')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('tab', { name: /^Content/ })).toContainText('has errors')
    await expect(page.getByText('This value is too short.')).toBeVisible()
  })

  test('adds fields of the newer types and edits them', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page.getByRole('button', { name: 'New model' }).click()
    await page.getByRole('dialog').getByLabel('Name', { exact: true }).fill('Pages')
    await page.getByRole('dialog').getByRole('button', { name: 'New model' }).click()
    await expect(page.getByRole('heading', { name: 'Pages' })).toBeVisible()

    const dialog = page.getByRole('dialog')
    const addField = async (variant: string, name: string): Promise<void> => {
      await page.getByRole('button', { name: 'Add field', exact: true }).click()
      await dialog.getByRole('button', { name: variant, exact: true }).click()
      await dialog.getByLabel('Name', { exact: true }).fill(name)
    }
    const save = async (): Promise<void> => {
      await dialog.getByRole('button', { name: 'Add field' }).click()
      await expect(dialog).toBeHidden()
    }

    // The picker moves with the arrow keys and chooses with Enter.
    await page.getByRole('button', { name: 'Add field', exact: true }).click()
    await dialog.getByRole('button', { name: 'Single line', exact: true }).focus()
    await page.keyboard.press('ArrowDown')
    await expect(dialog.getByRole('button', { name: 'Long text', exact: true })).toBeFocused()
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('Enter')
    await expect(dialog.getByText('Titles, names, short texts.')).toBeVisible()
    await dialog.getByLabel('Name', { exact: true }).fill('Title')
    await save()

    await addField('Slug', 'Slug')
    await dialog.getByLabel('Made from').selectOption({ label: 'Title' })
    await save()

    await addField('HTML', 'Body')
    await dialog.getByLabel('Strikethrough').check()
    await save()
    await expect(page.getByRole('button', { name: /^Body/ })).toContainText('HTML')

    await addField('Colour', 'Accent')
    await save()

    await goTo(page, 'Pages')
    await page.getByRole('button', { name: 'New record' }).click()

    // The slug follows the title until it is edited by hand.
    await page.getByLabel('Title', { exact: true }).fill('Hello, World!')
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('hello-world')
    await page.getByLabel('Title', { exact: true }).fill('Hello again')
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('hello-again')
    await page.getByLabel('Slug', { exact: true }).fill('custom')
    await page.getByLabel('Title', { exact: true }).fill('Hello there')
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('custom')
    await page.getByRole('button', { name: 'Make again from Title' }).click()
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('hello-there')

    // Bold text made in the WYSIWYG editor survives saving and reloading.
    const body = page.getByRole('textbox', { name: 'Body' })
    const formatting = page.getByRole('toolbar', { name: 'Formatting of Body' })
    await body.click()
    await formatting.getByRole('button', { name: /^Bold/ }).click()
    await expect(formatting.getByRole('button', { name: /^Bold/ })).toHaveAttribute(
      'aria-pressed',
      'true',
    )
    await page.keyboard.type('Strong words')
    await formatting.getByRole('button', { name: /^Bold/ }).click()
    await page.keyboard.type(' and plain ones')
    await expect(formatting.getByRole('button', { name: 'Strikethrough' })).toBeVisible()
    await expect(formatting.getByRole('button', { name: /^Italic/ })).toBeVisible()

    await page.getByLabel('Accent', { exact: true }).fill('#FF8800')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

    await page.reload()
    await expect(body.locator('strong')).toHaveText('Strong words')
    await expect(body).toContainText('and plain ones')
    await expect(page.getByLabel('Accent', { exact: true })).toHaveValue('#ff8800')
    await expect(page.getByLabel('Choose a colour')).toHaveValue('#ff8800')
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('hello-there')

    // The list shows the title, the status, and the update time until other columns are chosen.
    await goTo(page, 'Pages')
    await expect(page.getByRole('columnheader')).toHaveText(['Title', 'Status', 'Updated'])

    const { models } = await adminOperation<{
      models: { id: string; apiKey: string; fields: { id: string; apiKey: string }[] }[]
    }>(page, 'schema.get')
    const pages = models.find((model) => model.apiKey === 'pages')
    const accent = pages?.fields.find((field) => field.apiKey === 'accent')
    const columns = { fields: [accent?.id], languages: false, status: true, updated: true }
    await adminOperation(page, 'models.update', { id: pages?.id, listColumns: columns })

    try {
      await page.reload()
      await expect(page.getByRole('cell', { name: '#ff8800' })).toBeVisible()
    } finally {
      // Later tests expect the automatic columns.
      await adminOperation(page, 'models.update', { id: pages?.id, listColumns: null })
    }
  })

  test('formats text, links, and checks JSON and locations before saving', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page.getByRole('main').getByRole('link', { name: /Pages/ }).click()

    const dialog = page.getByRole('dialog')
    for (const [variant, name] of [
      ['Markdown', 'Summary'],
      ['Location', 'Place'],
      ['JSON', 'Data'],
    ] as const) {
      await page.getByRole('button', { name: 'Add field', exact: true }).click()
      await dialog.getByRole('button', { name: variant, exact: true }).click()
      await dialog.getByLabel('Name', { exact: true }).fill(name)
      await dialog.getByRole('button', { name: 'Add field' }).click()
      await expect(dialog).toBeHidden()
    }

    await goTo(page, 'Pages')
    await page.getByRole('link', { name: 'Hello there' }).click()

    // Markdown: toolbar buttons and ⌘B insert syntax; ⌘Z undoes them.
    const summary = page.getByRole('textbox', { name: 'Summary' })
    const markdown = page.getByRole('toolbar', { name: 'Formatting of Summary' })
    await summary.fill('word')
    await summary.press('ControlOrMeta+a')
    await markdown.getByRole('button', { name: /^Bold/ }).click()
    await expect(summary).toHaveValue('**word**')
    await summary.press('ControlOrMeta+z')
    await expect(summary).toHaveValue('word')
    await summary.press('ControlOrMeta+a')
    await summary.press('ControlOrMeta+b')
    await expect(summary).toHaveValue('**word**')
    await markdown.getByRole('button', { name: /^Bold/ }).focus()
    await page.keyboard.press('ArrowRight')
    await expect(markdown.getByRole('button', { name: /^Italic/ })).toBeFocused()

    // WYSIWYG links: invalid addresses are refused, Escape closes the form.
    const body = page.getByRole('textbox', { name: 'Body' })
    const formatting = page.getByRole('toolbar', { name: 'Formatting of Body' })
    const linkButton = formatting.getByRole('button', { name: 'Link' })
    await body.getByText('and plain ones').click()
    for (let i = 0; i < 20; i++) await page.keyboard.press('ArrowRight')
    await page.keyboard.type(' site')
    for (let i = 0; i < 4; i++) await page.keyboard.press('Shift+ArrowLeft')
    await linkButton.click()
    await expect(linkButton).toHaveAttribute('aria-expanded', 'true')
    await page.getByLabel('Link address').fill('javascript:alert(1)')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByRole('alert').getByText(/Use an http, https, or mailto/)).toBeVisible()
    await page.getByLabel('Link address').fill('/about')
    await page.getByLabel('Link address').press('Enter')
    await expect(body.locator('a[href="/about"]')).toHaveText('site')

    await body.locator('a').click()
    await linkButton.click()
    await expect(page.getByLabel('Link address')).toHaveValue('/about')
    await page.getByRole('button', { name: 'Remove link' }).click()
    await expect(body.locator('a')).toHaveCount(0)

    await linkButton.click()
    await page.getByLabel('Link address').press('Escape')
    await expect(page.getByLabel('Link address')).toBeHidden()
    await expect(body).toBeFocused()
    await expect(linkButton).toHaveAttribute('aria-expanded', 'false')

    await body.getByText('and plain ones').click()
    for (let i = 0; i < 25; i++) await page.keyboard.press('ArrowRight')
    for (let i = 0; i < 4; i++) await page.keyboard.press('Shift+ArrowLeft')
    await linkButton.click()
    await page.getByLabel('Link address').fill('https://example.com/')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(body.locator('a[href="https://example.com/"]')).toHaveText('site')
    await expect(body).toBeFocused()
    // Typing after the link lets the editor catch up with the caret before Enter.
    await page.keyboard.press('ArrowRight')
    await page.keyboard.type('.')
    await page.keyboard.press('Enter')
    await page.keyboard.type('Second paragraph')

    // JSON and locations the editor cannot read block saving.
    const data = page.getByRole('textbox', { name: 'Data' })
    await data.fill('{"order": [3, 1')
    await expect(page.getByText('This is not valid JSON: it will not be saved')).toBeVisible()
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByText('This is not valid JSON. Fix it to save the record.')).toBeVisible()
    await expect(data).toBeFocused()
    await data.fill('{"order": [3, 1]}')

    await page.getByLabel('Latitude').fill('41.39')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(
      page.getByText('Enter both coordinates, within range, to save the record.'),
    ).toBeVisible()
    await page.getByLabel('Longitude').fill('2.17')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

    await page.reload()
    await expect(body.locator('p')).toHaveCount(2)
    await expect(body.locator('strong')).toHaveText('Strong words')
    await expect(body.locator('a[href="https://example.com/"]')).toHaveText('site')
    await expect(body.locator('p').last()).toHaveText('Second paragraph')
    await expect(summary).toHaveValue('**word**')
    await expect(data).toHaveValue('{\n  "order": [\n    3,\n    1\n  ]\n}')
    await expect(page.getByLabel('Latitude')).toHaveValue('41.39')

    // Once published, the slug no longer follows the title.
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
    await page.getByLabel('Title', { exact: true }).fill('A new title')
    await expect(page.getByLabel('Slug', { exact: true })).toHaveValue('hello-there')
  })

  test('opens the record of a singleton directly', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page.getByRole('button', { name: 'New model' }).click()
    // The kind comes first, as cards that arrow keys move between.
    const dialog = page.getByRole('dialog', { name: 'New model' })
    const kinds = dialog.getByRole('radiogroup', { name: 'Kind' })
    await expect(kinds.getByRole('radio', { name: 'Collection' })).toBeFocused()
    await expect(kinds.getByRole('radio', { name: 'Collection' })).toBeChecked()
    await page.keyboard.press('ArrowRight')
    await expect(kinds.getByRole('radio', { name: 'Singleton' })).toBeChecked()
    await dialog.getByLabel('Name', { exact: true }).fill('Home')
    await dialog.getByRole('button', { name: 'New model' }).click()
    await expect(page.getByRole('heading', { name: 'Home' })).toBeVisible()

    // Once created, the kind shows fixed.
    await page.getByRole('button', { name: 'Edit model' }).click()
    const settings = page.getByRole('dialog', { name: 'Model settings' })
    await expect(settings.getByRole('group', { name: 'Kind' })).toContainText('Singleton')
    await expect(settings.getByRole('radiogroup', { name: 'Kind' })).toHaveCount(0)
    await expect(settings.getByLabel('Name', { exact: true })).toBeFocused()
    await page.keyboard.press('Escape')

    await page.getByRole('navigation').getByRole('button', { name: 'Content' }).click()
    await page.getByRole('navigation').getByRole('link', { name: 'Home' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/home\/new$/)
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/home\/[0-9a-f-]{36}$/)

    await page.getByRole('navigation').getByRole('link', { name: 'Home' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/home\/[0-9a-f-]{36}$/)
  })

  test('keeps blocks apart from models', async ({ page }) => {
    await signIn(page)
    await goTo(page, 'Blocks')
    await expect(page.getByRole('heading', { name: 'Blocks' })).toBeVisible()
    await expect(page.getByText('No blocks yet', { exact: true })).toBeVisible()
    await expect(
      page
        .getByRole('note')
        .getByText('Fields such as modular content place blocks inside records.'),
    ).toBeVisible()

    // A block has no kind to choose and no record options.
    await page.getByRole('button', { name: 'New block' }).click()
    const dialog = page.getByRole('dialog', { name: 'New block' })
    await expect(dialog.getByLabel('Name', { exact: true })).toBeFocused()
    await expect(dialog.getByRole('radiogroup', { name: 'Kind' })).toHaveCount(0)
    await expect(dialog.getByLabel('Public reading')).toHaveCount(0)
    await expect(dialog.getByText('New records start with')).toHaveCount(0)
    await dialog.getByLabel('Name', { exact: true }).fill('Quote')
    await dialog.getByRole('button', { name: 'New block' }).click()

    await expect(page).toHaveURL(/\/admin\/blocks\/[^/]+$/)
    await expect(page.getByRole('heading', { name: 'Quote' })).toBeVisible()
    await expect(
      page.getByRole('note').getByText(/^Fields such as modular content place blocks/),
    ).toBeVisible()
    // A block opened under the models' address moves to its own.
    const blockId = new URL(page.url()).pathname.split('/').pop() ?? ''
    await page.goto(`/admin/models/${blockId}`)
    await expect(page).toHaveURL(new RegExp(`/admin/blocks/${blockId}$`))
    await expect(page.getByRole('heading', { name: 'Quote' })).toBeVisible()
    const breadcrumb = page.getByRole('list', { name: 'Location' })
    await expect(breadcrumb.getByRole('link', { name: 'Blocks' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit block' })).toBeVisible()

    await goTo(page, 'Blocks')
    await expect(page.getByRole('main').getByRole('link', { name: /^Quote/ })).toBeVisible()
    await goTo(page, 'Models')
    await expect(page.getByRole('main').getByRole('link', { name: /^Home/ })).toBeVisible()
    await expect(page.getByRole('main').getByRole('link', { name: /^Quote/ })).toHaveCount(0)
  })

  test('collapses the sidebar and remembers it', async ({ page }) => {
    await signIn(page)
    await page.getByRole('button', { name: 'Hide sidebar' }).click()
    await expect(page.getByRole('navigation')).toBeHidden()

    await page.reload()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    await expect(page.getByRole('navigation')).toBeHidden()
    await page.keyboard.press('ControlOrMeta+Backslash')
    await expect(page.getByRole('navigation')).toBeVisible()
  })

  test('opens the sidebar over the content on narrow screens', async ({ page }) => {
    await page.setViewportSize({ width: 600, height: 800 })
    await signIn(page)

    const menu = page.getByRole('dialog', { name: 'Menu' })
    const show = page.getByRole('button', { name: 'Show sidebar' })
    await expect(page.getByRole('navigation')).toBeHidden()

    await show.click()
    await expect(menu).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(menu).toBeHidden()
    await expect(show).toBeFocused()

    await show.click()
    await expect(menu).toBeVisible()
    await page.mouse.click(580, 400)
    await expect(menu).toBeHidden()

    await show.click()
    await menu.getByRole('button', { name: 'Schema' }).click()
    await menu.getByRole('link', { name: 'Models' }).click()
    await expect(page).toHaveURL(/\/admin\/models$/)
    await expect(menu).toBeHidden()
  })

  test('shows every tab as a section and drags fields, groups, and tabs between them', async ({
    page,
  }) => {
    await signIn(page)
    await goTo(page, 'Models')
    await page
      .getByRole('main')
      .getByRole('link', { name: /Articles/ })
      .click()

    await page.getByRole('button', { name: 'Actions for Group SEO' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    // A group never goes into another group: only the top level and tabs are offered.
    await expect(page.getByRole('menuitem', { name: /^Group/ })).toHaveCount(0)
    await page.getByRole('menuitem', { name: 'Tab Content' }).click()
    const content = page.getByRole('region', { name: 'Content' })
    await expect(content.getByText('SEO', { exact: true })).toBeVisible()

    // A new tab shows as a section under the others, with every field still in view.
    const dialog = page.getByRole('dialog')
    await page.getByRole('button', { name: 'Add a group or a tab' }).click()
    await page.getByRole('menuitem', { name: 'Add tab' }).click()
    await dialog.getByLabel('Name').fill('Extra')
    await dialog.getByRole('button', { name: 'Add tab' }).click()
    const extra = page.getByRole('region', { name: 'Extra' })
    await expect(extra).toBeVisible()
    await expect(content.getByRole('button', { name: /^Code/ })).toBeVisible()
    const tabs = page.getByRole('region', { name: /^(Content|Extra)$/ })
    await expect(tabs).toHaveCount(2)

    // The menu still moves a tab.
    await page.getByRole('button', { name: 'Actions for Tab Extra' }).click()
    await page.getByRole('menuitem', { name: 'Move up' }).click()
    await expect(tabs.first()).toHaveAccessibleName('Extra')
    await expect(page.getByRole('button', { name: 'Actions for Tab Extra' })).toBeFocused()

    // Dragging a tab's header handle reorders the tabs.
    await dragTo(page, page.getByRole('button', { name: 'Move Tab Content' }), extra, 0.25)
    await expect(tabs.first()).toHaveAccessibleName('Content')
    await page.reload()
    await expect(tabs.first()).toHaveAccessibleName('Content')

    // From the keyboard, the handle picks the tab up and the arrow keys move it.
    await page.getByRole('button', { name: 'Move Tab Content' }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await expect(page.getByRole('button', { name: 'Move Tab Content' })).toBeFocused()
    await page.keyboard.press('Space')
    await expect(
      page.getByRole('status').getByText('Content dropped at position 2 of 2.'),
    ).toBeAttached()
    await expect(tabs.first()).toHaveAccessibleName('Extra')
    await page.reload()
    await expect(tabs.first()).toHaveAccessibleName('Extra')

    // Dragging a group by its handle moves it back to the top level.
    await dragTo(
      page,
      page.getByRole('button', { name: 'Move Group SEO' }),
      page.getByRole('button', { name: /^Slug/ }),
      0.3,
    )
    await expect(tabs.getByText('SEO', { exact: true })).toHaveCount(0)
    await page.reload()
    await expect(page.getByRole('button', { name: 'Actions for Group SEO' })).toBeVisible()
    await expect(tabs.getByText('SEO', { exact: true })).toHaveCount(0)

    // Dragging a field into another tab's section moves it there.
    const empty = extra.getByText('No fields here yet')
    await expect(empty).toBeVisible()
    await dragTo(page, page.getByRole('button', { name: 'Move Slug' }), empty)
    await expect(extra.getByRole('button', { name: /^Slug/ })).toBeVisible()
    await page.reload()
    await expect(extra.getByRole('button', { name: /^Slug/ })).toBeVisible()

    // The record editor keeps real tabs, in the builder's order.
    await goTo(page, 'Articles')
    await page.getByRole('link', { name: 'abc' }).click()
    await expect(page.getByRole('tab').first()).toHaveText('Extra')
  })
})
