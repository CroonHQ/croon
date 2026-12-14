import { expect, test, type Page } from './test.ts'
import { allowTeam, createPerson, TEST_PASSWORD } from './installation.ts'

const REVIEWER = 'nora@example.com'
const WRITER = 'pau@example.com'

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

interface RecordAnswer {
  record: { id: string; meta: { version: number } }
}

// A person who publishes only a model of this test's own, so drafts of
// other models are neither listed nor counted.
test.describe.serial('Pending changes', () => {
  test('lists pending records, publishes the reviewed ones, and keeps those that need fixes', async ({
    page,
    browser,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'circular',
      kind: 'collection',
      label: 'Circulars',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
      required: true,
    })
    // Custom roles are Croon Pro’s, like the people who hold them.
    allowTeam()
    const { role } = await adminOperation<{ role: { id: string } }>(page, 'roles.create', {
      name: 'Circular publishers',
      permissions: ['content.manage'],
      scope: {
        models: [{ modelId: model.id, actions: ['read', 'create', 'edit', 'publish'] }],
        locales: null,
      },
    })
    const create = (values: object, publish = false) =>
      adminOperation<RecordAnswer>(page, 'records.create', { modelId: model.id, values, publish })

    const changed = await create({ title: 'Opening hours' }, true)
    await adminOperation(page, 'records.update', {
      id: changed.record.id,
      version: changed.record.meta.version,
      values: { title: 'Summer opening hours' },
    })
    await create({ title: 'Road works' })
    await create({ title: 'New library card' })
    await create({})
    createPerson('Nora Vidal', REVIEWER, role.id)

    const reviewer = await (await browser.newContext()).newPage()
    await signIn(reviewer, REVIEWER)
    const topBar = reviewer.getByRole('banner')
    const link = topBar.getByRole('link', { name: '4 records with unpublished changes' })
    await expect(link).toHaveText('4 pending')
    await link.click()

    await expect(reviewer).toHaveURL(/\/admin\/pending$/)
    await expect(reviewer.getByRole('heading', { name: 'Pending changes' })).toBeVisible()
    const rows = reviewer.getByRole('row').filter({ has: reviewer.getByRole('checkbox') })
    // The header row has a checkbox too: Select all.
    await expect(rows).toHaveCount(5)
    await expect(rows.filter({ hasText: 'Summer opening hours' })).toContainText('Changed')
    await expect(rows.filter({ hasText: 'Road works' })).toContainText('New')
    await expect(rows.filter({ hasText: 'Road works' })).toContainText('Ada Lovelace')
    await expect(rows.filter({ hasText: 'Road works' })).toContainText('Circulars')
    await expect(reviewer.getByRole('link', { name: 'Road works' })).toHaveAttribute(
      'href',
      /\/admin\/content\/circular\/[0-9a-f-]{36}$/,
    )

    const selectAll = reviewer.getByRole('checkbox', { name: 'Select all 4 shown' })
    await selectAll.check()
    // The tick only has a size inside the checkbox's own grid.
    await expect(selectAll).toHaveCSS('display', 'inline-grid')
    await reviewer.getByRole('button', { name: 'Publish 4 records' }).click()

    await expect(reviewer.getByText('3 published, 1 needs fixes')).toBeVisible()
    await expect(rows).toHaveCount(2)
    await expect(rows.filter({ hasText: 'Untitled' })).toContainText('Complete: Title.')
    await expect(
      topBar.getByRole('link', { name: '1 record with unpublished changes' }),
    ).toBeVisible()

    // Fixed and published from its editor, the top bar follows at once,
    // without changing page.
    await reviewer.getByRole('link', { name: 'Untitled' }).click()
    await reviewer.getByLabel(/^Title/).fill('Holiday closures')
    await reviewer.getByRole('button', { name: 'Publish', exact: true }).click()

    await expect(reviewer.getByRole('status').getByText('Record published')).toBeVisible()
    await expect(topBar.getByRole('link', { name: /unpublished changes/ })).toHaveCount(0)
    await reviewer.goto('/admin/pending')
    await expect(reviewer.getByText('Nothing pending')).toBeVisible()
    await reviewer.context().close()
  })

  test('shows no pending link to people who publish in no model', async ({ page, browser }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const circulars = models.find((model) => model.apiKey === 'circular')
    // Custom roles are Croon Pro’s, like the people who hold them.
    allowTeam()
    const { role } = await adminOperation<{ role: { id: string } }>(page, 'roles.create', {
      name: 'Circular writers',
      permissions: ['content.manage'],
      scope: {
        models: [{ modelId: circulars?.id, actions: ['read', 'create', 'edit'] }],
        locales: null,
      },
    })
    await adminOperation(page, 'records.create', {
      modelId: circulars?.id,
      values: { title: 'Staff meeting' },
    })
    createPerson('Pau Serra', WRITER, role.id)

    const writer = await (await browser.newContext()).newPage()
    await signIn(writer, WRITER)
    await writer.goto('/admin/content/circular')
    await expect(writer.getByRole('link', { name: 'Staff meeting' })).toBeVisible()
    await expect(
      writer.getByRole('banner').getByRole('link', { name: /unpublished changes/ }),
    ).toHaveCount(0)
    // The admin, who publishes everywhere, sees the draft counted.
    await page.goto('/admin/content/circular')
    await expect(
      page.getByRole('banner').getByRole('link', { name: /unpublished changes/ }),
    ).toBeVisible()
    await writer.context().close()
  })

  test('leaves out a record taken off the site until it is edited again', async ({ page }) => {
    await signIn(page)
    const { models } = await adminOperation<{ models: { id: string; apiKey: string }[] }>(
      page,
      'schema.get',
    )
    const circulars = models.find((model) => model.apiKey === 'circular')
    const { record } = await adminOperation<RecordAnswer>(page, 'records.create', {
      modelId: circulars?.id,
      values: { title: 'Withdrawn notice' },
      publish: true,
    })
    await adminOperation(page, 'records.unpublish', { id: record.id })

    await page.goto('/admin/pending')
    await expect(page.getByRole('heading', { name: 'Pending changes' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Staff meeting' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Withdrawn notice' })).toHaveCount(0)

    await adminOperation(page, 'records.update', {
      id: record.id,
      version: (
        await adminOperation<{ record: { meta: { version: number } } }>(page, 'records.get', {
          id: record.id,
        })
      ).record.meta.version,
      values: { title: 'Withdrawn notice, revised' },
    })
    await page.reload()
    await expect(page.getByRole('row', { name: /Withdrawn notice, revised/ })).toContainText(
      'Unpublished',
    )
    await adminOperation(page, 'records.delete', { id: record.id })
  })
})
