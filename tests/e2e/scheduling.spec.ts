import { expect, test, type Page } from './test.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill('correct horse battery')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeAttached()
}

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

test.describe.serial('Scheduled publishing', () => {
  let recordId = ''

  test('plans a publication from the record, shows it in the list and in Pending changes, and cancels it', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'gig',
      kind: 'collection',
      label: 'Gigs',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })
    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId: model.id,
      values: { title: 'Summer concert' },
    })
    recordId = record.id

    await page.goto(`/admin/content/gig/${record.id}`)
    const panel = page.locator('#record-panel')
    await panel.getByRole('button', { name: 'Schedule', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Schedule publishing' })
    await dialog.getByLabel('Publish at', { exact: true }).fill('2099-06-21T10:00')
    await dialog.getByRole('button', { name: 'Save schedule' }).click()

    await expect(page.getByRole('status').getByText('Schedule saved')).toBeVisible()
    await expect(panel.getByTestId('schedule-publish')).toContainText('Publishes')
    await expect(panel.getByTestId('schedule-publish')).toContainText('2099')
    await expect(panel.getByTestId('schedule-publish')).toContainText('Ada Lovelace')

    await page.goto('/admin/content/gig')
    const scheduledMark = page
      .getByRole('row', { name: /Summer concert/ })
      .getByTestId('record-scheduled')
    await scheduledMark.hover()
    await expect(page.locator('.app-tooltip__text--shown')).toContainText(/Publishes .*2099/)

    await page.goto('/admin/pending')
    const scheduled = page.getByRole('region', { name: 'Scheduled' })
    await expect(scheduled.getByRole('row', { name: /Summer concert/ })).toContainText('Publish')

    await scheduled.getByRole('link', { name: 'Summer concert' }).click()
    await page.locator('#record-panel').getByRole('button', { name: 'Cancel schedule' }).click()
    await expect(page.getByRole('status').getByText('Schedule cancelled')).toBeVisible()
    await expect(page.locator('#record-panel')).toContainText('No publication planned.')
  })

  test('publishes a due record when the scheduler’s address is called', async ({ page }) => {
    await signIn(page)
    const soon = new Date(Date.now() + 5000).toISOString().replace(/\.\d+Z$/, 'Z')
    await adminOperation(page, 'records.schedule', { id: recordId, publishAt: soon })
    const scheduler = await adminOperation<{ path: string }>(page, 'scheduler.get')

    await page.goto('/admin/integrations?tab=scheduler')
    await expect(page.getByTestId('scheduler-address')).toContainText(scheduler.path)

    await expect(async () => {
      const run = await page.request.get(scheduler.path)
      const record = await adminOperation<{ record: { status: string } }>(page, 'records.get', {
        id: recordId,
      })

      expect(run.ok()).toBe(true)
      expect(record.record.status).toBe('published')
    }).toPass({ timeout: 15_000 })

    await page.goto(`/admin/content/gig/${recordId}`)
    await expect(page.locator('#record-panel')).toContainText('No publication planned.')
    await page.getByRole('button', { name: 'View history' }).click()
    const latest = page.getByRole('dialog', { name: 'History' }).getByRole('listitem').first()
    await expect(latest).toContainText('Published')
    await expect(latest).toContainText('On schedule')
    await expect(latest).toContainText('scheduled by Ada Lovelace')
  })
})
