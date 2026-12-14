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

test.describe.serial('Link field', () => {
  test('links to a path, an address, and a record that follows its slug', async ({ page }) => {
    await signIn(page)
    const { model: guide } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      {
        apiKey: 'guide',
        kind: 'collection',
        label: 'Guides',
        publicRead: true,
      },
    )
    await adminOperation(page, 'fields.create', {
      modelId: guide.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    await adminOperation(page, 'fields.create', {
      modelId: guide.id,
      apiKey: 'slug',
      type: 'slug',
      label: 'Slug',
    })
    const { record: target } = await adminOperation<{ record: { id: string } }>(
      page,
      'records.create',
      { modelId: guide.id, values: { name: 'First steps', slug: 'first-steps' }, publish: true },
    )
    const { model: banner } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'banner', kind: 'collection', label: 'Banners', publicRead: true },
    )
    await adminOperation(page, 'fields.create', {
      modelId: banner.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    // The field is created from the builder, with the models it may link to.
    await page.goto(`/admin/models/${banner.id}`)
    await page.getByRole('button', { name: 'Add field' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: /^Link\b/ }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Call to action')
    await dialog.getByRole('checkbox', { name: 'Guides' }).check()
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toHaveCount(0)

    await page.goto('/admin/content/banner/new')
    await page.getByLabel(/^Title/).fill('Spring')
    const group = page.getByRole('radiogroup', { name: 'Where the link goes' })

    // The server refuses another site written as a path.
    await page.getByPlaceholder('/contact').fill('//elsewhere.example')
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByPlaceholder('/contact')).toHaveAttribute('aria-invalid', 'true')

    await group.getByRole('radio', { name: 'Web address' }).check()
    await expect(page.getByPlaceholder('https://example.com')).toHaveValue('')
    await page.getByPlaceholder('https://example.com').fill('https://example.com/spring')
    await group.getByRole('radio', { name: 'Record' }).check()
    await page.getByRole('button', { name: 'Choose existing' }).click()
    await page
      .getByRole('dialog')
      .getByRole('button', { name: /First steps/ })
      .click()
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByRole('status').getByText(/published/i)).toBeVisible()

    const read = async (): Promise<unknown> => {
      const response = await page.request.get('/api/content/banner')
      const { data } = (await response.json()) as { data: { callToAction?: unknown }[] }

      return data[0]?.callToAction
    }
    await expect.poll(read).toEqual({
      type: 'record',
      record: target.id,
      model: 'guide',
      slug: 'first-steps',
      title: 'First steps',
    })

    await adminOperation(page, 'records.update', {
      id: target.id,
      version: (
        await adminOperation<{ record: { meta: { version: number } } }>(page, 'records.get', {
          id: target.id,
        })
      ).record.meta.version,
      values: { slug: 'getting-started' },
    })
    await adminOperation(page, 'records.publish', { id: target.id })
    await expect.poll(read).toMatchObject({ model: 'guide', slug: 'getting-started' })
  })

  test('holds one block in a single block field', async ({ page }) => {
    await signIn(page)
    const { model: hero } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'promo',
      kind: 'block',
      label: 'Promos',
    })
    await adminOperation(page, 'fields.create', {
      modelId: hero.id,
      apiKey: 'heading',
      type: 'text',
      label: 'Heading',
    })
    const { model: campaign } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'campaign', kind: 'collection', label: 'Campaigns', publicRead: true },
    )
    await adminOperation(page, 'fields.create', {
      modelId: campaign.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    await page.goto(`/admin/models/${campaign.id}`)
    await page.getByRole('button', { name: 'Add field' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: /^Single block/ }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Promo')
    await dialog.getByRole('checkbox', { name: 'Promos' }).check()
    await expect(dialog.getByLabel('Most blocks')).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toHaveCount(0)

    await page.goto('/admin/content/campaign/new')
    await page.getByLabel(/^Title/).fill('Spring')
    await page.getByRole('button', { name: 'Add Promos' }).click()
    await expect(page.getByRole('button', { name: 'Add Promos' })).toHaveCount(0)
    await page.getByLabel(/^Heading/).fill('Welcome')
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByRole('status').getByText(/published/i)).toBeVisible()

    const response = await page.request.get('/api/content/campaign')
    const { data } = (await response.json()) as { data: { promo?: unknown }[] }
    expect(data[0]?.promo).toMatchObject({ type: 'promo', heading: 'Welcome' })
  })
})
