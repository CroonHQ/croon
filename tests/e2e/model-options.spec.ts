import { expect, test, type Locator, type Page } from './test.ts'
import { TEST_PASSWORD } from './installation.ts'
import { addCatalan, uploadPhoto } from './setup.ts'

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
 * Drags by a handle onto `target`, at `height` of its box from the top: a
 * short first move starts SortableJS's drag, then the pointer settles there.
 */
async function dragTo(page: Page, handle: Locator, target: Locator, height: number): Promise<void> {
  const box = await target.boundingBox()

  if (box === null) throw new Error('The drop target is not visible.')

  await handle.hover()
  await page.mouse.down()
  const start = await handle.boundingBox()
  await page.mouse.move((start?.x ?? 0) + 4, (start?.y ?? 0) + 8, { steps: 4 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * height, { steps: 20 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * height + 1, { steps: 2 })
  await page.mouse.up()
}

/** Waits for the next `records.move` the panel sends, which must succeed. */
async function moveSaved(page: Page): Promise<void> {
  const response = await page.waitForResponse((answer) =>
    answer.url().endsWith('/api/admin/records.move'),
  )
  expect(response.ok(), await response.text()).toBe(true)
}

interface ModelAnswer {
  model: {
    id: string
    previewImageField?: string
    defaultOrder?: object
    seoFallbacks?: object
    incompleteDrafts?: boolean
  }
}

test.describe.serial('model options', () => {
  // A photo in the media library, for a record's preview image, and a second language.
  test.beforeAll(async ({ request }) => {
    await uploadPhoto(request, 'Harbour.png')
    await addCatalan(request)
  })

  let modelId = ''
  const fields: Record<string, string> = {}

  test('sets the presentation, order, and SEO fallbacks of a model in its settings', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<ModelAnswer>(page, 'models.create', {
      apiKey: 'showcase',
      kind: 'collection',
      label: 'Showcase',
    })
    modelId = model.id

    for (const field of [
      { apiKey: 'title', type: 'text', label: 'Title' },
      { apiKey: 'cover', type: 'media', label: 'Cover' },
      { apiKey: 'price', type: 'number', label: 'Price' },
      { apiKey: 'summary', type: 'longText', label: 'Summary' },
      {
        apiKey: 'kicker',
        type: 'text',
        label: 'Kicker',
        validations: { length: { min: 10 } },
      },
      { apiKey: 'seo', type: 'seo', label: 'SEO' },
    ]) {
      const { field: created } = await adminOperation<{ field: { id: string } }>(
        page,
        'fields.create',
        { modelId, ...field },
      )
      fields[field.apiKey] = created.id
    }

    await page.goto(`/admin/models/${modelId}`)
    await page.getByRole('button', { name: 'Edit model' }).click()
    const settings = page.getByRole('dialog', { name: 'Model settings' })
    await expect(settings.getByRole('tab')).toHaveText(['Settings', 'Presentation', 'SEO'])
    await settings.getByRole('switch', { name: /Save incomplete drafts/ }).check()

    await settings.getByRole('tab', { name: 'Presentation' }).click()
    await settings.getByLabel('Preview image').selectOption({ label: 'Cover' })
    await settings.getByLabel('Default order').selectOption({ label: 'Price, descending' })

    await settings.getByRole('tab', { name: 'SEO' }).click()
    await settings.getByLabel('Title from').selectOption({ label: 'Title' })
    await settings.getByLabel('Description from').selectOption({ label: 'Summary' })
    await settings.getByLabel('Sharing image from').selectOption({ label: 'Cover' })
    // A summary in Markdown would show its markup, so only fitting fields are offered.
    await expect(settings.getByLabel('Title from').getByRole('option')).toHaveText([
      'None',
      'Title',
      'Kicker',
    ])

    await settings.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Model saved')).toBeVisible()

    const panel = page.getByRole('complementary', { name: 'Model' })
    await expect(panel.getByText('Price, descending')).toBeVisible()
    await expect(panel.getByText('Cover')).toBeVisible()

    const { models } = await adminOperation<{ models: ModelAnswer['model'][] }>(page, 'schema.get')
    const saved = models.find((item) => item.id === modelId)
    expect(saved).toMatchObject({
      incompleteDrafts: true,
      previewImageField: fields.cover,
      defaultOrder: { by: fields.price, direction: 'desc' },
      seoFallbacks: { title: fields.title, description: fields.summary, image: fields.cover },
    })
  })

  test('lists records in the default order, each with its preview image', async ({ page }) => {
    await signIn(page)
    const { assets } = await adminOperation<{ assets: { id: string; mime: string }[] }>(
      page,
      'assets.list',
      { kinds: ['image'], limit: 100 },
    )
    const photo = assets.find((asset) => asset.mime === 'image/png' || asset.mime === 'image/jpeg')

    if (!photo) throw new Error('The media library needs a photo.')

    for (const values of [
      { title: 'Without a picture', price: 5, kicker: 'Long enough here' },
      { title: 'With a picture', price: 50, cover: photo.id, kicker: 'Long enough here' },
    ]) {
      await adminOperation(page, 'records.create', { modelId, values })
    }

    await page.goto('/admin/content/showcase')
    const rows = page.getByRole('row')
    // Price, descending: the dearer record first, whatever changed last.
    await expect(rows.nth(1)).toContainText('With a picture')
    await expect(rows.nth(2)).toContainText('Without a picture')
    const preview = rows.nth(1).locator('.record-preview img')
    await expect(preview).toHaveAttribute('src', /\/w160-1x1\//)
    await expect(preview).toHaveAttribute('loading', 'lazy')
    await expect(rows.nth(2).locator('.record-preview')).toBeVisible()
    await expect(rows.nth(2).locator('.record-preview img')).toHaveCount(0)

    // The picture has no header: Title heads the titles, and on a phone the status lines up too.
    const left = (target: Locator) => target.evaluate((node) => node.getBoundingClientRect().left)
    const title = await left(rows.nth(1).locator('.records__link'))
    const header = page.getByRole('columnheader', { name: 'Title' })
    expect(Math.abs((await left(header.getByText('Title'))) - title)).toBeLessThan(6)
    await page.setViewportSize({ width: 390, height: 800 })
    await expect(page.getByRole('columnheader', { name: 'Status' })).toHaveCount(0)
    const status = rows.nth(1).locator('.record-list-status')
    await expect(status).toBeInViewport({ ratio: 1 })
    expect(
      Math.abs((await left(status)) - (await left(rows.nth(1).locator('.records__link')))),
    ).toBeLessThan(1)
  })

  test('saves an incomplete draft and marks what publishing still needs', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/content/showcase/new')
    await page.locator('#value-title').fill('Not finished')
    await page.locator('#value-kicker').fill('Short')
    await page.getByRole('button', { name: 'Save draft' }).click()

    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect(
      page.getByText('Draft saved. Complete the marked fields before publishing.'),
    ).toBeVisible()
    await expect(page.getByText('This value is too short.')).toBeVisible()
    await expect(page).toHaveURL(/\/admin\/content\/showcase\/[0-9a-f-]{36}$/)

    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByText('This value is too short.')).toBeVisible()
    await expect(page.getByRole('status').getByText('Record published')).toHaveCount(0)

    await page.locator('#value-kicker').fill('Long enough now')
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
  })

  test('saves but does not publish a record without every language its model needs', async ({
    page,
  }) => {
    await signIn(page)
    const { locales } = await adminOperation<{
      locales: { code: string; name: string; status: string }[]
    }>(page, 'schema.get')
    const [primary, second] = locales.filter((locale) => locale.status === 'public')

    if (!primary || !second) throw new Error('The project needs two public languages.')

    const { model } = await adminOperation<ModelAnswer>(page, 'models.create', {
      apiKey: 'bulletin',
      kind: 'collection',
      label: 'Bulletins',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'headline',
      type: 'text',
      label: 'Headline',
      localized: true,
    })
    // Written in one language before the model needed them all.
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { headline: { [primary.code]: 'Only one' } },
      locales: [primary.code],
    })
    await adminOperation(page, 'models.update', { id: model.id, allLocalesRequired: true })

    await page.goto(`/admin/content/bulletin/${record.id}`)
    const notice = page.getByRole('note').filter({ hasText: 'This model needs every language' })
    await expect(notice).toContainText(second.name)
    // The records list flags the record while it lacks a language.
    await page.goto('/admin/content/bulletin')
    await expect(
      page.getByRole('row', { name: /Only one/ }).getByText(`Missing ${second.code}`),
    ).toBeAttached()

    await page.goto(`/admin/content/bulletin/${record.id}`)
    await page.getByLabel(/^Headline/).fill('Still one')
    await page.getByRole('button', { name: 'Save draft' }).click()
    await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
    await expect(page.getByRole('alert')).toHaveText(
      `Draft saved. Add ${second.name} before publishing.`,
    )

    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('alert')).toContainText(
      `Add ${second.name} before publishing this record.`,
    )
    await expect(page.getByRole('status').getByText('Record published')).toHaveCount(0)

    await notice.getByRole('button', { name: 'Add a missing language' }).click()
    const adding = page.getByRole('dialog', { name: 'Add a language' })
    await adding.getByLabel('Language', { exact: true }).selectOption(second.code)
    await adding.getByRole('button', { name: 'Add language' }).click()
    await expect(page.getByRole('status').getByText(`${second.name} added`)).toBeVisible()
    await expect(notice).toHaveCount(0)
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()

    // The records list flags nothing once every language is there.
    await page.goto('/admin/content/bulletin')
    await expect(page.getByRole('row', { name: /Still one/ })).toBeVisible()
    await expect(page.getByText(`Missing ${second.code}`)).toHaveCount(0)
  })

  test('puts records in a manual order by dragging them, which a reload keeps', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto(`/admin/models/${modelId}`)
    await page.getByRole('button', { name: 'Edit model' }).click()
    const settings = page.getByRole('dialog', { name: 'Model settings' })
    await settings.getByRole('tab', { name: 'Presentation' }).click()
    await settings
      .getByLabel('Default order')
      .selectOption({ label: 'Manual: drag records into place' })
    await settings.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Model saved')).toBeVisible()
    await expect(
      page.getByRole('complementary', { name: 'Model' }).getByText('Manual order'),
    ).toBeVisible()

    await page.goto('/admin/content/showcase')
    const titles = page.locator('.records__link')
    // The records keep the order the list showed before: price, descending.
    await expect(titles).toHaveText(['With a picture', 'Without a picture', 'Not finished'])

    const dragged = moveSaved(page)
    await dragTo(
      page,
      page.getByRole('button', { name: 'Move Not finished', exact: true }),
      page.getByRole('row').nth(1),
      0.25,
    )
    await dragged
    await expect(titles).toHaveText(['Not finished', 'With a picture', 'Without a picture'])

    await page.reload()
    await expect(titles).toHaveText(['Not finished', 'With a picture', 'Without a picture'])

    // The keyboard moves a record too: pick it up, move it down, drop it.
    const moved = moveSaved(page)
    await page.getByRole('button', { name: 'Move Not finished', exact: true }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await moved
    await expect(
      page.getByRole('status').getByText('Not finished dropped at position 2 of 3.'),
    ).toBeAttached()

    await page.reload()
    await expect(titles).toHaveText(['With a picture', 'Not finished', 'Without a picture'])

    // A search shows only part of the order, so the handles wait for it to clear.
    await page.getByRole('searchbox', { name: 'Search Showcase' }).fill('picture')
    await expect(
      page.getByText('Clear the search to put records in order by dragging them.'),
    ).toBeVisible()
    await expect(page.getByRole('button', { name: /^Move / })).toHaveCount(0)
  })
  test('sorts the record list by a column for the person only, which the address keeps', async ({
    page,
  }) => {
    await signIn(page)
    const titles = page.locator('.records__link')
    const header = page.getByRole('columnheader', { name: 'Title' })

    // A manual order is always shown as it is: its headers do not sort, and the address cannot.
    await page.goto('/admin/content/showcase?sort=title')
    await expect(titles).toHaveText(['With a picture', 'Not finished', 'Without a picture'])
    await expect(header.getByRole('button')).toHaveCount(0)
    await expect(header).not.toHaveAttribute('aria-sort')
    await expect(page.getByRole('button', { name: /^Move / })).toHaveCount(3)

    await adminOperation(page, 'models.update', {
      id: modelId,
      defaultOrder: { by: fields.price, direction: 'desc' },
    })
    await page.goto('/admin/content/showcase')
    // Price, descending, records without one last.
    const byDefault = ['With a picture', 'Without a picture', 'Not finished']
    await expect(titles).toHaveText(byDefault)
    await expect(header).toHaveAttribute('aria-sort', 'none')
    // Status names no order people read, so its header is plain text.
    await expect(
      page.getByRole('columnheader', { name: 'Status' }).getByRole('button'),
    ).toHaveCount(0)

    await header.getByRole('button', { name: 'Title' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/showcase\?sort=title$/)
    await expect(titles).toHaveText(['Not finished', 'With a picture', 'Without a picture'])
    await expect(header).toHaveAttribute('aria-sort', 'ascending')

    await header.getByRole('button', { name: 'Title' }).press('Enter')
    await expect(page).toHaveURL(/\?sort=-title$/)
    await expect(titles).toHaveText(['Without a picture', 'With a picture', 'Not finished'])

    await page.reload()
    await expect(titles).toHaveText(['Without a picture', 'With a picture', 'Not finished'])
    await expect(header).toHaveAttribute('aria-sort', 'descending')

    // The model's order is untouched: sites and other people still get it.
    const { models } = await adminOperation<{ models: ModelAnswer['model'][] }>(page, 'schema.get')
    expect(models.find((item) => item.id === modelId)?.defaultOrder).toEqual({
      by: fields.price,
      direction: 'desc',
    })

    // A third click goes back to the default order.
    await header.getByRole('button', { name: 'Title' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/showcase$/)
    await expect(titles).toHaveText(byDefault)
  })

  test('finds models by name and drags them into an order that a reload keeps', async ({
    page,
  }) => {
    await signIn(page)
    // Enough models to drag the third one first.
    for (const [apiKey, label] of [
      ['venue', 'Venues'],
      ['season', 'Seasons'],
    ]) {
      await adminOperation(page, 'models.create', { apiKey, kind: 'collection', label })
    }
    await page.goto('/admin/models')
    const names = page.locator('.models__name')
    const handles = page.getByRole('button', { name: /^Move / })
    const search = page.getByRole('searchbox', { name: 'Search models' })
    await expect(handles.first()).toBeVisible()
    const before = await names.allTextContents()

    // By label or API name, without case; dragging waits for the search to clear.
    await search.fill('SHOWC')
    await expect(names).toHaveText(['Showcase'])
    await expect(
      page.getByText('Clear the search to put models in order by dragging them.'),
    ).toBeVisible()
    await expect(handles).toHaveCount(0)
    await search.fill('nothing like this')
    await expect(page.getByText('No models match “nothing like this”')).toBeVisible()
    await page.getByRole('button', { name: 'Clear search' }).click()
    await expect(search).toHaveValue('')
    await expect(names).toHaveText(before)

    // A–Z and Z–A change the view only, kept in the address, without handles.
    const order = page.getByRole('combobox', { name: 'Order' })
    const byName = [...before].sort((a, b) =>
      a.localeCompare(b, 'en', { sensitivity: 'base', numeric: true }),
    )
    await order.selectOption({ label: 'Name A–Z' })
    await expect(page).toHaveURL(/\/admin\/models\?sort=az$/)
    await expect(names).toHaveText(byName)
    await expect(handles).toHaveCount(0)
    await expect(
      page.getByText('Choose Manual order to put models in order by dragging them.'),
    ).toBeVisible()
    await page.reload()
    await expect(order).toHaveValue('az')
    await order.selectOption({ label: 'Name Z–A' })
    await expect(names).toHaveText([...byName].reverse())
    await order.selectOption({ label: 'Manual order' })
    await expect(page).toHaveURL(/\/admin\/models$/)
    await expect(names).toHaveText(before)
    await expect(handles.first()).toBeVisible()

    // The third model goes first, and the schema keeps it there.
    const saved = page.waitForResponse((answer) =>
      answer.url().endsWith('/api/admin/models.reorder'),
    )
    await dragTo(page, handles.nth(2), page.locator('.models__entry').first(), 0.25)
    const answer = await saved
    expect(answer.ok(), await answer.text()).toBe(true)
    const expected = [before[2] ?? '', ...before.slice(0, 2), ...before.slice(3)]
    await expect(names).toHaveText(expected)

    await page.reload()
    await expect(names).toHaveText(expected)
  })
})
