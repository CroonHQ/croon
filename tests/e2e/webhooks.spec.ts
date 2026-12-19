import { expect, test, type Page } from './test.ts'
import { receiverPort, TEST_PASSWORD } from './installation.ts'

const receiver = `http://127.0.0.1:${receiverPort}`

interface Received {
  path: string
  headers: Record<string, string>
  body: string
}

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

/** What the e2e server's webhook receiver got so far. */
async function received(page: Page): Promise<Received[]> {
  return (await (await page.request.get(`${receiver}/requests`)).json()) as Received[]
}

interface SyncEntry {
  type: 'upsert' | 'delete'
  id: string
  model: string
  record?: Record<string, unknown>
}

test.describe.serial('Webhooks and sync', () => {
  let modelId = ''
  let recordId = ''

  test('calls a webhook when a record is published and lists the delivery', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'concert',
      kind: 'collection',
      label: 'Concerts',
      publicRead: true,
    })
    modelId = model.id
    await adminOperation(page, 'fields.create', {
      modelId,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    // The old address leads to the Webhooks tab of Integrations.
    await page.goto('/admin/webhooks')
    await expect(page).toHaveURL(/\/admin\/integrations\?tab=webhooks$/)
    await expect(page.getByRole('heading', { name: 'Integrations', level: 1 })).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Webhooks', selected: true })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Integrations/)
    await expect(page.getByText('No webhooks yet')).toBeVisible()
    await page.getByRole('button', { name: 'Add webhook' }).click()

    const dialog = page.getByRole('dialog', { name: 'Add webhook' })
    await dialog.getByLabel('Name').fill('Site build')
    await dialog.getByLabel('URL').fill(`${receiver}/build`)
    await dialog.getByRole('checkbox', { name: 'Concerts' }).check()
    await dialog.getByLabel('Signing secret').fill('a-very-long-signing-secret')
    await dialog.getByLabel('Wait before calling (seconds)').fill('0')
    await dialog.getByRole('button', { name: 'Save' }).click()

    // This machine's address is private: it needs the private network allowed.
    await expect(dialog.getByText(/private network\. Allow the private network/)).toBeVisible()
    await dialog.getByRole('switch', { name: 'Allow the private network' }).check()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(dialog).toBeHidden()

    const row = page.getByRole('row').filter({ hasText: 'Site build' })
    await expect(row).toContainText(`127.0.0.1:${receiverPort}`)
    await expect(row).toContainText('Enabled')

    const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
      modelId,
      values: { title: 'Launch night' },
      publish: true,
    })
    recordId = record.id

    await expect.poll(async () => (await received(page)).length).toBe(1)
    const [call] = await received(page)
    if (!call) throw new Error('The receiver got nothing.')
    const payload = JSON.parse(call.body) as { events: { event: string; record: { id: string } }[] }

    expect(call.path).toBe('/build')
    expect(call.headers['x-croon-event']).toBe('record.published')
    expect(call.headers['x-croon-signature']).toMatch(/^sha256=[0-9a-f]{64}$/)
    expect(payload.events).toMatchObject([
      { event: 'record.published', record: { id: recordId, model: 'concert' } },
    ])

    // The latest deliveries follow the webhooks, in the same tab.
    await page.getByRole('button', { name: 'Refresh' }).click()
    const delivery = page
      .getByRole('region', { name: 'Latest deliveries' })
      .getByRole('row')
      .filter({ hasText: 'Record published' })
    await expect(delivery).toContainText('Delivered')
    await expect(delivery).toContainText('HTTP 200')
  })

  test('sends a test from the panel', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/integrations?tab=webhooks')
    await page.getByRole('button', { name: 'Actions for Site build' }).click()
    await page.getByRole('menuitem', { name: 'Send test' }).click()

    await expect(page.getByText('Test sent to Site build')).toBeVisible()
    await expect.poll(async () => (await received(page)).length).toBe(2)
    // Sending a test moves to the deliveries.
    await expect(page.getByRole('heading', { name: 'Latest deliveries' })).toBeFocused()
    await expect(
      page
        .getByRole('region', { name: 'Latest deliveries' })
        .getByRole('row')
        .filter({ hasText: 'Test' })
        .filter({ hasText: 'Delivered' }),
    ).toBeVisible()
    expect((await received(page))[1]?.headers['x-croon-event']).toBe('webhook.test')
  })

  test('asks for the headers again when the address of a webhook changes', async ({ page }) => {
    await signIn(page)
    const { webhook } = await adminOperation<{ webhook: { id: string } }>(page, 'webhooks.create', {
      name: 'With a key',
      url: `${receiver}/with-a-key`,
      events: ['record.published'],
      headers: [{ name: 'Authorization', value: 'Bearer one' }],
      allowPrivateNetwork: true,
    })
    await page.goto('/admin/integrations?tab=webhooks')
    await page.getByRole('button', { name: 'Actions for With a key' }).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog', { name: 'Edit With a key' })
    const again = dialog.getByText('If the address changes, enter the headers again')
    await expect(again).toHaveCount(0)

    await dialog.getByLabel('URL', { exact: true }).fill(`${receiver}/another-address`)
    await expect(again).toBeVisible()

    // Saving as it is is refused, with the same words.
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(
      dialog.getByRole('alert').filter({ hasText: 'If the address changes' }),
    ).toBeVisible()

    await dialog.getByRole('button', { name: 'Replace headers' }).click()
    await dialog.getByRole('button', { name: 'Remove header 1' }).click()
    await dialog.getByRole('button', { name: 'Save' }).click()

    await expect(page.getByText('With a key saved successfully')).toBeVisible()
    await adminOperation(page, 'webhooks.delete', { id: webhook.id })
  })

  test('moves a webhook used as a build hook to Deploys once confirmed', async ({ page }) => {
    await signIn(page)
    const { webhook } = await adminOperation<{ webhook: { id: string } }>(page, 'webhooks.create', {
      name: 'Static build',
      url: `${receiver}/static-build`,
      events: ['record.published'],
      payload: 'empty',
      allowPrivateNetwork: true,
    })
    await page.goto('/admin/integrations?tab=webhooks')
    const notice = page.getByRole('note').filter({ hasText: 'Static build calls a build hook' })
    await notice.getByRole('button', { name: 'Move to Deploys' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Move Static build to Deploys?' })
    await confirm.getByRole('button', { name: 'Move to Deploys' }).click()

    await expect(page.getByText('Static build moved to Deploys')).toBeVisible()
    await expect(notice).toHaveCount(0)
    await expect(page.getByRole('row').filter({ hasText: 'Static build' })).toContainText('Off')

    await page.getByRole('tab', { name: 'Deploys' }).click()
    const row = page.getByRole('row').filter({ hasText: 'Static build' })
    await expect(row).toContainText('runs on every publish')

    // Leaves the installation as the later steps expect it.
    const { deploys } = await adminOperation<{ deploys: { id: string; name: string }[] }>(
      page,
      'deploys.list',
    )

    for (const deploy of deploys.filter((item) => item.name === 'Static build')) {
      await adminOperation(page, 'deploys.delete', { id: deploy.id })
    }

    await adminOperation(page, 'webhooks.delete', { id: webhook.id })
  })

  test('syncs content with a content token, then only the changes', async ({ page }) => {
    await signIn(page)
    const { secret } = await adminOperation<{ secret: string }>(page, 'contentTokens.create', {
      name: 'Static build',
    })
    const headers = { Authorization: `Bearer ${secret}` }
    const entries: SyncEntry[] = []
    let cursor = ''
    let hasMore = true

    while (hasMore) {
      const response = await page.request.get(`/api/sync${cursor ? `?cursor=${cursor}` : ''}`, {
        headers,
      })
      expect(response.status()).toBe(200)
      const body = (await response.json()) as {
        data: SyncEntry[]
        meta: { cursor: string; hasMore: boolean }
      }
      entries.push(...body.data)
      cursor = body.meta.cursor
      hasMore = body.meta.hasMore
    }

    expect(entries).toContainEqual(
      expect.objectContaining({
        type: 'upsert',
        id: recordId,
        model: 'concert',
        record: expect.objectContaining({ title: 'Launch night' }),
      }),
    )

    await adminOperation(page, 'records.unpublish', { id: recordId })
    const changes = await page.request.get(`/api/sync?cursor=${cursor}`, { headers })

    expect(((await changes.json()) as { data: SyncEntry[] }).data).toEqual([
      { type: 'delete', id: recordId, model: 'concert' },
    ])
  })
})
