import { expect, test, type Page } from './test.ts'
import { allowTeam, createPerson, TEST_PASSWORD } from './installation.ts'

const EDITOR = 'iris@example.com'

async function signIn(page: Page, email = 'ada@example.com'): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill(email)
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

test.describe.serial('Record list', () => {
  let modelId = ''

  test('finds records by title and acts on the ones ticked', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'leaflet',
      kind: 'collection',
      label: 'Leaflets',
    })
    modelId = model.id
    await adminOperation(page, 'fields.create', {
      modelId,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
      required: true,
    })
    const create = (title: string, publish = false) =>
      adminOperation(page, 'records.create', { modelId, values: { title }, publish })

    await create('École d’été')
    await create('Winter school')
    await create('Spring fair', true)
    await create('Autumn fair', true)

    await page.goto('/admin/content/leaflet')
    const rows = page.locator('tbody tr')
    await expect(rows).toHaveCount(4)

    // Without case or accents, on the server.
    const search = page.getByRole('searchbox', { name: 'Search Leaflets' })
    await search.fill('ECOLE')
    await expect(rows).toHaveCount(1)
    await expect(rows).toContainText('École d’été')
    await search.fill('nothing like this')
    await expect(page.getByText('No records match “nothing like this”')).toBeVisible()
    await search.fill('')
    await expect(rows).toHaveCount(4)

    // Ticking a row does not open it, and only shared actions are offered.
    const bar = page.getByRole('group', { name: 'Selected records' })
    await page.getByRole('checkbox', { name: 'Select Winter school' }).check()
    await expect(page).toHaveURL(/\/admin\/content\/leaflet$/)
    await page.getByRole('checkbox', { name: 'Select Spring fair' }).check()
    await expect(bar).toContainText('2 selected')
    await expect(bar.getByRole('button', { name: 'Publish' })).toHaveCount(0)
    await expect(bar.getByRole('button', { name: 'Unpublish' })).toHaveCount(0)
    await bar.getByRole('button', { name: 'Clear selection' }).click()
    await expect(bar).toHaveCount(0)

    await page.getByRole('checkbox', { name: 'Select Winter school' }).check()
    await page.getByRole('checkbox', { name: 'Select École d’été' }).check()
    await bar.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByText('2 published')).toBeVisible()
    await expect(rows.filter({ hasText: 'Winter school' })).toContainText('Published')
    await expect(bar).toHaveCount(0)

    await page.getByRole('checkbox', { name: 'Select Spring fair' }).check()
    await page.getByRole('checkbox', { name: 'Select Autumn fair' }).check()
    await bar.getByRole('button', { name: 'Unpublish' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Unpublish' }).click()
    await expect(page.getByText('2 unpublished')).toBeVisible()
    await expect(rows.filter({ hasText: 'Spring fair' })).toContainText('Draft')

    // The copy of one record opens, as a draft; the record's own menu makes another.
    await page.getByRole('checkbox', { name: 'Select Winter school' }).check()
    // On a phone the actions are their icons, on one row, and keep their names.
    await page.setViewportSize({ width: 390, height: 800 })
    const middles = await bar.getByRole('button').evaluateAll((buttons) =>
      buttons.map((button) => {
        const box = button.getBoundingClientRect()

        return box.top + box.height / 2
      }),
    )
    expect(middles.length).toBeGreaterThan(3)
    expect(Math.max(...middles) - Math.min(...middles)).toBeLessThan(2)
    // The status sits under the title there, in view without scrolling the table.
    const published = rows.filter({ hasText: 'Winter school' }).getByText('Published')
    await expect(published).toBeInViewport({ ratio: 1 })
    await expect(page.getByRole('columnheader', { name: 'Status' })).toHaveCount(0)
    await page.setViewportSize({ width: 1280, height: 720 })
    await bar.getByRole('button', { name: 'Duplicate' }).click()
    await expect(page.getByText('Record duplicated')).toBeVisible()
    await expect(page).toHaveURL(/\/admin\/content\/leaflet\/[0-9a-f-]{36}$/)
    await expect(page.getByLabel('Title')).toHaveValue('Winter school')
    await expect(page.getByText('Draft', { exact: true }).first()).toBeVisible()
    const firstCopy = page.url()
    // On a phone the status sits beside the title, and says when edits are not saved.
    await page.setViewportSize({ width: 390, height: 800 })
    const heading = page.locator('.record__heading')
    await expect(heading.getByText('Draft', { exact: true })).toBeInViewport({ ratio: 1 })
    await page.getByLabel('Title').fill('Winter school, again')
    await expect(heading.getByText('Draft · Unsaved changes')).toBeInViewport({ ratio: 1 })
    await page.setViewportSize({ width: 1280, height: 720 })
    await page.getByRole('button', { name: 'More actions for this record' }).click()
    await page.getByRole('menuitem', { name: 'Duplicate' }).click()
    await expect(page).not.toHaveURL(firstCopy)
    await expect(page).toHaveURL(/\/admin\/content\/leaflet\/[0-9a-f-]{36}$/)
    // Unsaved edits were saved first, so the copy holds them.
    await expect(page.getByLabel('Title')).toHaveValue('Winter school, again')

    // Copies of several records join the list.
    await page.goto('/admin/content/leaflet')
    await expect(rows).toHaveCount(6)
    await page.getByRole('checkbox', { name: 'Select Spring fair' }).check()
    await page.getByRole('checkbox', { name: 'Select Autumn fair' }).check()
    await bar.getByRole('button', { name: 'Duplicate' }).click()
    await expect(page.getByText('2 duplicated')).toBeVisible()
    await expect(rows).toHaveCount(8)
    await expect(rows.filter({ hasText: 'Spring fair' })).toHaveCount(2)
    await expect(bar).toHaveCount(0)

    await page.getByRole('checkbox', { name: 'Select all 8 shown' }).check()
    await bar.getByRole('button', { name: 'Delete' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete 8 records' }).click()
    await expect(page.getByText('8 deleted')).toBeVisible()
    await expect(page.getByText('No records yet')).toBeVisible()
  })

  test('keeps the list usable when the person changes model during an action', async ({ page }) => {
    await signIn(page)
    const { model: other } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'flyer', kind: 'collection', label: 'Flyers' },
    )
    await adminOperation(page, 'fields.create', {
      modelId: other.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })
    await adminOperation(page, 'records.create', { modelId, values: { title: 'Slow notice' } })

    let release = (): void => undefined
    const released = new Promise<void>((resolve) => {
      release = resolve
    })
    await page.route('**/api/admin/records.publish', async (route) => {
      await released
      await route.continue()
    })

    await page.goto('/admin/content/leaflet')
    await page.getByRole('checkbox', { name: 'Select Slow notice' }).check()
    await page
      .getByRole('group', { name: 'Selected records' })
      .getByRole('button', { name: 'Publish' })
      .click()
    await page.getByRole('link', { name: 'Flyers', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Flyers' })).toBeVisible()

    release()
    await expect(page.getByText('1 published')).toBeVisible()
    await expect(page.getByRole('searchbox', { name: 'Search Flyers' })).toBeEnabled()
    await expect(page.getByRole('group', { name: 'Selected records' })).toHaveCount(0)

    await page.unroute('**/api/admin/records.publish')
    await adminOperation(page, 'models.delete', { id: other.id })
    await page.goto('/admin/content/leaflet')
    await page.getByRole('checkbox', { name: 'Select Slow notice' }).check()
    await page
      .getByRole('group', { name: 'Selected records' })
      .getByRole('button', { name: 'Delete' })
      .click()
    const confirmation = page.getByRole('alertdialog')
    await expect(confirmation).toContainText('This cannot be undone.')
    await confirmation.getByRole('button', { name: 'Delete 1 record' }).click()
    await expect(page.getByText('1 deleted')).toBeVisible()
  })

  test('offers only what the role allows', async ({ page, browser }) => {
    await signIn(page)
    // Custom roles are Croon Pro’s, like the people who hold them.
    allowTeam()
    const { role } = await adminOperation<{ role: { id: string } }>(page, 'roles.create', {
      name: 'Leaflet editors',
      permissions: ['content.manage'],
      scope: {
        models: [{ modelId, actions: ['read', 'create', 'edit', 'publish'] }],
        locales: null,
      },
    })
    const { role: reader } = await adminOperation<{ role: { id: string } }>(page, 'roles.create', {
      name: 'Leaflet writers',
      permissions: ['content.manage'],
      scope: { models: [{ modelId, actions: ['read', 'edit'] }], locales: null },
    })
    await adminOperation(page, 'records.create', { modelId, values: { title: 'Open day' } })
    createPerson('Iris Puig', EDITOR, role.id)
    createPerson('Joan Riba', 'joan@example.com', reader.id)

    const editor = await (await browser.newContext()).newPage()
    await signIn(editor, EDITOR)
    await editor.goto('/admin/content/leaflet')
    await editor.getByRole('checkbox', { name: 'Select Open day' }).check()
    const bar = editor.getByRole('group', { name: 'Selected records' })
    await expect(bar.getByRole('button', { name: 'Publish' })).toBeVisible()
    await expect(bar.getByRole('button', { name: 'Duplicate' })).toBeVisible()
    await expect(bar.getByRole('button', { name: 'Delete' })).toHaveCount(0)
    await editor.context().close()

    const writer = await (await browser.newContext()).newPage()
    await signIn(writer, 'joan@example.com')
    await writer.goto('/admin/content/leaflet')
    await expect(writer.getByRole('link', { name: 'Open day' })).toBeVisible()
    // Editing alone gives nothing to do to several records at once.
    await expect(writer.getByRole('checkbox')).toHaveCount(0)
    await writer.context().close()
  })

  test('filters the list, keeps the filters in the address, and clears them', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'poster',
      kind: 'collection',
      label: 'Posters',
    })
    for (const field of [
      { apiKey: 'title', type: 'text', label: 'Title' },
      { apiKey: 'copies', type: 'number', label: 'Copies' },
    ]) {
      await adminOperation(page, 'fields.create', { modelId: model.id, ...field })
    }
    const create = (title: string, copies: number, publish: boolean) =>
      adminOperation(page, 'records.create', {
        modelId: model.id,
        values: { title, copies },
        publish,
      })
    await create('Large draft', 500, false)
    await create('Large print', 400, true)
    await create('Small print', 5, true)

    await page.goto('/admin/content/poster')
    const rows = page.locator('tbody tr')
    await expect(rows).toHaveCount(3)

    const addFilter = async (target: string, operator: string | null, value: string) => {
      await page.getByRole('button', { name: 'Filter', exact: true }).click()
      const dialog = page.getByRole('dialog', { name: 'Add a filter' })
      await dialog.getByLabel('Filter by').selectOption({ label: target })
      if (operator) await dialog.getByLabel('Condition').selectOption({ label: operator })
      const input = dialog.getByLabel('Value')
      if ((await input.evaluate((element) => element.tagName)) === 'SELECT') {
        await input.selectOption({ label: value })
      } else {
        await input.fill(value)
      }
      await dialog.getByRole('button', { name: 'Add filter' }).click()
      await expect(dialog).toHaveCount(0)
    }

    const filters = page.getByRole('group', { name: 'Filters' })
    await addFilter('Status', null, 'Published')
    await expect(rows).toHaveCount(2)
    await addFilter('Copies', 'is greater than', '10')
    await expect(rows).toHaveCount(1)
    await expect(rows).toContainText('Large print')
    await expect(filters.getByRole('listitem')).toHaveText([
      'Status is Published',
      'Copies is greater than 10',
    ])

    // The address keeps them, so a reload shows the same list.
    await expect(page).toHaveURL(/filter(\[|%5B)status(\]|%5D)(\[|%5B)is(\]|%5D)=published/)
    await page.reload()
    await expect(rows).toHaveCount(1)
    await expect(rows).toContainText('Large print')
    await expect(filters.getByRole('listitem')).toHaveCount(2)

    // A record edited leads back to the list as it was, by the breadcrumb and the sidebar alike.
    const breadcrumb = page.locator('.app-shell__breadcrumb').getByRole('link', { name: 'Posters' })
    const sidebar = page.locator('.content-menu-entry', { hasText: 'Posters' })
    for (const [index, back] of [breadcrumb, sidebar].entries()) {
      await rows.getByRole('link', { name: 'Large print' }).click()
      await expect(page.getByLabel('Title')).toHaveValue('Large print')
      await page.getByLabel('Copies').fill(String(401 + index))
      // The toast of the round before may still show, so the server's answer is what counts.
      const published = page.waitForResponse('**/api/admin/records.publish')
      await page.getByRole('button', { name: 'Publish changes' }).click()
      expect((await published).ok()).toBe(true)
      await back.click()
      await expect(filters.getByRole('listitem')).toHaveCount(2)
      await expect(rows).toHaveCount(1)
    }

    await filters.getByRole('button', { name: 'Remove filter: Status is Published' }).click()
    await expect(rows).toHaveCount(2)
    await addFilter('Copies', 'is greater than', '1000')
    await expect(page.getByText('No records match these filters')).toBeVisible()
    await page.getByRole('button', { name: 'Clear filters' }).click()
    await expect(rows).toHaveCount(3)
    await addFilter('Status', null, 'Draft')
    await filters.getByRole('button', { name: 'Clear all' }).click()
    await expect(rows).toHaveCount(3)
    await expect(page).toHaveURL(/\/admin\/content\/poster$/)

    const { records } = await adminOperation<{ records: { id: string }[] }>(page, 'records.list', {
      modelId: model.id,
    })
    for (const record of records) await adminOperation(page, 'records.delete', { id: record.id })
    await adminOperation(page, 'models.delete', { id: model.id })
  })
})
