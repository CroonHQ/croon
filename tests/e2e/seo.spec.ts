import { crc32, deflateSync } from 'node:zlib'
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

/** A solid grey square PNG of `size` pixels, to be an icon. */
function squarePng(size: number): Buffer {
  const chunk = (type: string, data: Buffer): Buffer => {
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data])
    const length = Buffer.alloc(4)
    const crc = Buffer.alloc(4)
    length.writeUInt32BE(data.length)
    crc.writeUInt32BE(crc32(body))

    return Buffer.concat([length, body, crc])
  }
  const header = Buffer.alloc(13)
  header.writeUInt32BE(size, 0)
  header.writeUInt32BE(size, 4)
  header.set([8, 2, 0, 0, 0], 8)
  const rows = Buffer.alloc((size * 3 + 1) * size, 128)

  for (let y = 0; y < size; y++) rows[y * (size * 3 + 1)] = 0

  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    chunk('IHDR', header),
    chunk('IDAT', deflateSync(rows)),
    chunk('IEND', Buffer.alloc(0)),
  ])
}

interface Meta {
  title: string
  description: string | null
  canonical: string | null
  noIndex: boolean
  tags: { name?: string; property?: string; content: string }[]
}

test.describe.serial('SEO', () => {
  let modelId = ''
  let primary = ''

  test('sets the project SEO defaults in Settings', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'pressRelease',
      kind: 'collection',
      label: 'Press releases',
      publicRead: true,
    })
    modelId = model.id
    await adminOperation(page, 'fields.create', {
      modelId,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })
    await adminOperation(page, 'fields.create', {
      modelId,
      apiKey: 'slug',
      type: 'slug',
      label: 'Slug',
    })
    const { locales } = await adminOperation<{ locales: { code: string }[] }>(page, 'schema.get')
    primary = locales[0]?.code ?? 'en'

    await page.goto('/admin/seo')
    await expect(page.getByRole('heading', { name: 'SEO', level: 1 })).toBeVisible()
    await page.getByLabel(/^Site name/).fill('Northwind')
    await page.getByLabel(/^Title suffix/).fill(' · Northwind')
    await page.getByLabel(/^Fallback description/).fill('The neighbourhood café.')
    // The site's settings sit in their own tab, kept in the address; the
    // defaults' tab says it holds unsaved changes.
    await page.getByRole('tab', { name: /^Site/ }).click()
    await expect(page).toHaveURL(/\/admin\/seo\?tab=site$/)
    await expect(page.getByRole('tab', { name: /^Defaults.*unsaved changes/ })).toBeVisible()
    await page.getByLabel('Site address').fill('https://example.com')
    await page.getByRole('radio', { name: 'Index' }).click()
    // The sidebar's link to this page changes only the address: nothing is left.
    await page.getByRole('navigation').getByRole('link', { name: 'SEO' }).click()
    await expect(page).toHaveURL(/\/admin\/seo$/)
    await expect(page.getByRole('tab', { name: /^Defaults/, selected: true })).toBeVisible()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(page.getByLabel(/^Site name/)).toHaveValue('Northwind')
    await page.getByRole('tab', { name: /^Site/ }).click()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('SEO saved')).toBeVisible()

    // Settings are kept: the page reads them again, on the same tab.
    await page.reload()
    await expect(page.getByRole('tab', { name: 'Site', selected: true })).toBeVisible()
    await page.getByRole('tab', { name: 'Defaults' }).click()
    await expect(page).toHaveURL(/\/admin\/seo$/)
    await expect(page.getByLabel(/^Site name/)).toHaveValue('Northwind')

    await page.getByRole('tab', { name: /^Site/ }).click()
    await expect(page.getByLabel('Site address')).toHaveValue('https://example.com')

    const site = await page.request.get('/api/content')
    const { seo } = (await site.json()) as { seo: Record<string, unknown> }
    expect(seo).toMatchObject({
      locale: primary,
      siteName: 'Northwind',
      titleSuffix: ' · Northwind',
      description: 'The neighbourhood café.',
      siteUrl: 'https://example.com',
      noIndex: false,
    })
  })

  test('sets an SVG favicon, then the iPhone icon, and serves their links', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/seo?tab=site')
    const favicon = page.getByRole('group', { name: 'Favicon' })
    // The iPhone icon is offered once the favicon is an SVG, or when it is set.
    await expect(page.getByRole('group', { name: /^iPhone icon/ })).toHaveCount(0)

    const svgChooser = page.waitForEvent('filechooser')
    await favicon.getByRole('button', { name: 'Upload' }).click()
    await (
      await svgChooser
    ).setFiles({
      name: 'brand.svg',
      mimeType: 'image/svg+xml',
      buffer: Buffer.from(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>',
      ),
    })
    await expect(favicon.getByText('24 × 24')).toBeVisible()
    const touch = page.getByRole('group', { name: /^iPhone icon/ })
    await expect(touch).toBeVisible()

    const pngChooser = page.waitForEvent('filechooser')
    await touch.getByRole('button', { name: 'Upload' }).click()
    await (
      await pngChooser
    ).setFiles({
      name: 'touch.png',
      mimeType: 'image/png',
      buffer: squarePng(200),
    })
    // The card shows once the upload ends, with the file's size.
    await expect(touch.getByText('200 × 200')).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('SEO saved')).toBeVisible()

    await page.reload()
    await expect(page.getByRole('group', { name: /^iPhone icon/ })).toBeVisible()
    const { seo } = (await (await page.request.get('/api/content')).json()) as {
      seo: { icons: { rel: string; type: string; href: string; sizes?: string }[] }
    }
    expect(seo.icons.map(({ rel, type }) => [rel, type])).toEqual([
      ['icon', 'image/svg+xml'],
      ['apple-touch-icon', 'image/png'],
    ])
    expect(seo.icons[1]?.sizes).toBe('200x200')
  })

  test('adds an SEO field, previews the page, and serves its meta', async ({ page }) => {
    await signIn(page)
    await page.goto(`/admin/models/${modelId}`)
    await page.getByRole('button', { name: 'Add field' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'SEO', exact: true }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('SEO')
    await expect(dialog.getByLabel('Title length')).toHaveValue('70')
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()

    await page.goto('/admin/content/pressRelease/new')
    // The record's title comes first; the SEO field has its own.
    await page.getByLabel('Title', { exact: true }).first().fill('Opening day')
    await page.getByLabel('Slug', { exact: true }).fill('opening-day')
    const seo = page.getByRole('group', { name: 'SEO' })
    const preview = seo.getByRole('region', { name: 'Preview' })

    // Empty, the preview follows the record and the defaults.
    await expect(preview.getByText('Opening day · Northwind')).toBeVisible()
    await expect(preview.getByText('The neighbourhood café.').first()).toBeVisible()
    // Without a canonical address of its own, the preview shows the site's host.
    await expect(preview.getByText('example.com').first()).toBeVisible()

    await seo.getByLabel('Title', { exact: true }).fill('We open on Monday')
    await seo.getByLabel('Description').fill('x'.repeat(170))
    await expect(
      seo.getByText('Longer than 160 characters: search engines may cut it.'),
    ).toBeVisible()
    await seo.getByLabel('Description').fill('Coffee, cake, and a garden.')
    await expect(preview.getByText('We open on Monday · Northwind')).toBeVisible()
    await expect(preview.getByText('Coffee, cake, and a garden.').first()).toBeVisible()

    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()

    const response = await page.request.get('/api/content/pressRelease')
    const { data } = (await response.json()) as {
      data: { seo: { title: string; meta: Meta } }[]
    }
    const meta = data[0]?.seo.meta
    expect(data[0]?.seo.title).toBe('We open on Monday')
    expect(meta).toMatchObject({
      title: 'We open on Monday · Northwind',
      description: 'Coffee, cake, and a garden.',
      canonical: null,
      noIndex: false,
    })
    // Routes belong to the site: Croon serves the slug it builds them from.
    const record = (await (await page.request.get('/api/content/pressRelease')).json()) as {
      data: { meta: { slugs: Record<string, string> } }[]
    }
    expect(record.data[0]?.meta.slugs[primary]).toBe('opening-day')
    expect(meta?.tags).toContainEqual({ property: 'og:site_name', content: 'Northwind' })
  })
})
