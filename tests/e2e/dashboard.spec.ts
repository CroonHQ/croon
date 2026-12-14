import { expect, test, type Page } from './test.ts'
import { TEST_PASSWORD } from './installation.ts'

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

test.describe.serial('the dashboard', () => {
  test('greets the person and offers new records in the busiest collections', async ({ page }) => {
    await signIn(page)
    // Quieter collections first, so that the three busiest are a choice, with Dispatches in it.
    for (const [apiKey, label] of [
      ['notes', 'Notes'],
      ['events', 'Events'],
      ['venues', 'Venues'],
      ['seasons', 'Seasons'],
    ]) {
      await adminOperation(page, 'models.create', { apiKey, kind: 'collection', label })
    }
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'dispatches',
      kind: 'collection',
      label: 'Dispatches',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    for (const season of ['Spring', 'Summer', 'Autumn', 'Winter']) {
      for (const issue of ['issue', 'supplement']) {
        await adminOperation(page, 'records.create', {
          modelId: model.id,
          values: { title: `${season} ${issue}` },
        })
      }
    }

    const published = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: 'Annual report' },
    })
    await adminOperation(page, 'records.publish', { id: published.record.id })
    await page.reload()

    await expect(page.getByText(/^Good (morning|afternoon|evening), Ada$/)).toBeVisible()
    await expect(page.getByText(/^Here is what is happening in .+\.$/)).toBeVisible()

    const shortcuts = page.getByRole('group', { name: 'New record in' })
    await expect(shortcuts.getByRole('button')).toHaveCount(3)
    await shortcuts.getByRole('button', { name: 'Dispatches' }).click()
    await expect(page).toHaveURL(/\/admin\/content\/dispatches\/new$/)
  })

  test('shows records by status, the latest edits, and a chart with a tooltip per week', async ({
    page,
  }) => {
    await signIn(page)

    const card = page.getByRole('region', { name: 'Content' }).getByRole('link', {
      name: /Dispatches/,
    })
    await expect(card).toContainText('9 records')
    await expect(card).toContainText('1 published · 0 changed · 8 drafts')

    const recent = page.getByRole('region', { name: 'Recently edited' })
    const latest = recent.getByRole('link').first()
    await expect(latest).toContainText('Annual report')
    await expect(latest).toContainText('Published')
    await expect(latest).toContainText('Ada Lovelace')
    await expect(latest).toHaveAccessibleName('Annual report')
    await expect(latest).toHaveAccessibleDescription(/^Published Dispatches .*Ada Lovelace/)
    await expect(recent.getByRole('link')).toHaveCount(8)

    const weeks = page.getByRole('group', { name: 'Weeks of the chart' }).getByRole('button')
    await expect(weeks).toHaveCount(12)
    await weeks.last().focus()
    await expect(weeks.last()).toHaveAccessibleName(
      /^Week of .+: \d+ records created, \d+ published$/,
    )
    await expect(page.locator('.weekly-chart__tip')).toContainText('Created')
    await page.keyboard.press('ArrowLeft')
    await expect(weeks.nth(10)).toBeFocused()
    await expect(page.getByRole('img', { name: /^Bar chart of the last 12 weeks/ })).toBeVisible()
    await expect(page.getByRole('table', { name: 'Records per week' })).toBeAttached()
  })

  test('fits a phone screen', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    await signIn(page)
    await expect(page.getByRole('region', { name: 'Records per week' })).toBeVisible()

    // A string, since the tests are typed without the browser's globals.
    const overflow = await page.evaluate<number>(
      'document.documentElement.scrollWidth - document.documentElement.clientWidth',
    )
    expect(overflow).toBe(0)
  })
})
