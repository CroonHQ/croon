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

async function blockModel(page: Page, apiKey: string, label: string): Promise<string> {
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey,
    kind: 'block',
    label,
  })

  return model.id
}

interface SchemaModel {
  id: string
  apiKey: string
  fields: { id: string; apiKey: string; settings: { models?: string[] } }[]
}

interface StoredPage {
  id: string
  title: string
  sections: { type: string; heading?: string; author?: string; items?: { author: string }[] }[]
}

test.describe.serial('blocks', () => {
  let landing = ''
  let landingModel = ''

  test('builds a page of blocks, nested too, and asks for their required values', async ({
    page,
  }) => {
    await signIn(page)
    const hero = await blockModel(page, 'hero', 'Hero')
    const quote = await blockModel(page, 'pullQuote', 'Pull quote')
    const columns = await blockModel(page, 'columns', 'Columns')
    await adminOperation(page, 'fields.create', {
      modelId: hero,
      apiKey: 'heading',
      type: 'text',
      label: 'Heading',
    })
    await adminOperation(page, 'fields.create', {
      modelId: quote,
      apiKey: 'text',
      type: 'longText',
      label: 'Text',
    })
    await adminOperation(page, 'fields.create', {
      modelId: quote,
      apiKey: 'author',
      type: 'text',
      label: 'Author',
      required: true,
    })
    await adminOperation(page, 'fields.create', {
      modelId: columns,
      apiKey: 'items',
      type: 'blocks',
      label: 'Items',
      settings: { models: [quote] },
    })
    const { model: pages } = await adminOperation<{ model: { id: string } }>(
      page,
      'models.create',
      { apiKey: 'landing', kind: 'collection', label: 'Landing pages', publicRead: true },
    )
    landingModel = pages.id
    await adminOperation(page, 'fields.create', {
      modelId: pages.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })

    // The field dialog offers modular content among the block fields.
    await page.goto(`/admin/models/${pages.id}`)
    await page.getByRole('button', { name: 'Add field' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('button', { name: 'Modular content', exact: true }).click()
    await dialog.getByLabel('Name', { exact: true }).fill('Sections')
    await dialog.getByLabel('Hero', { exact: true }).check()
    await dialog.getByLabel('Pull quote', { exact: true }).check()
    await dialog.getByLabel('Columns', { exact: true }).check()
    await dialog.getByRole('button', { name: 'Add field' }).click()
    await expect(dialog).toBeHidden()

    await page.goto('/admin/content/landing/new')
    await page.getByLabel('Title').fill('Spring')
    const sections = page.getByRole('group', { name: 'Sections' })
    await expect(sections.getByText('No blocks yet.')).toBeVisible()

    const addBlock = async (name: string): Promise<void> => {
      await sections.getByRole('button', { name: 'Add block' }).last().click()
      await page.getByRole('menuitem', { name }).click()
    }

    await addBlock('Hero')
    await expect(sections.getByLabel('Heading')).toBeFocused()
    await page.keyboard.type('Welcome')
    await addBlock('Pull quote')
    await sections.getByLabel('Author').fill('Ada')
    await addBlock('Columns')
    const items = sections.getByRole('group', { name: 'Items' })
    await items.getByRole('button', { name: 'Add Pull quote' }).click()
    await items.getByLabel('Text').fill('Nested words')

    const cards = sections.locator(':scope > ol > li')
    await expect(cards).toHaveCount(3)

    // The quote moves above the hero from the keyboard on its handle.
    await cards.nth(1).getByRole('button', { name: 'Move Ada' }).press('Space')
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('Space')
    await expect(cards.nth(0)).toContainText('Ada')
    await expect(cards.nth(1)).toContainText('Welcome')

    // A collapsed block keeps its summary.
    await cards.nth(1).getByRole('button', { name: /^Hero/ }).click()
    await expect(cards.nth(1).getByLabel('Heading')).toBeHidden()
    await expect(cards.nth(1)).toContainText('Welcome')

    // The nested quote has no author: publishing asks for it inside the closed block.
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    const columnsCard = cards.nth(2)
    await expect(columnsCard.getByLabel('Author')).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByText('Some fields need attention.')).toHaveCount(0)
    await columnsCard.getByRole('button', { name: /^Columns/ }).click()
    await expect(columnsCard.getByText('has errors')).toBeAttached()
    await columnsCard.getByRole('button', { name: /^Columns/ }).click()
    await columnsCard.getByLabel('Author').fill('Grace')

    // A block inside another one duplicates too.
    await columnsCard.getByRole('button', { name: 'Actions for Nested words' }).click()
    await page.getByRole('menuitem', { name: 'Duplicate' }).click()
    await expect(columnsCard.getByLabel('Author')).toHaveCount(2)

    // Deleting a block asks first.
    await addBlock('Hero')
    await expect(cards).toHaveCount(4)
    await cards.nth(3).getByRole('button', { name: 'Actions for Hero' }).click()
    await page.getByRole('menuitem', { name: 'Delete block' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete block' }).click()
    await expect(cards).toHaveCount(3)

    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await expect(page.getByRole('status').getByText(/published/i)).toBeVisible()
    landing = new URL(page.url()).pathname.split('/').at(-1) ?? ''

    const response = await page.request.get(`/api/content/landing/${landing}`)
    const { data } = (await response.json()) as { data: StoredPage }
    expect(data.sections.map((section) => section.type)).toEqual(['pullQuote', 'hero', 'columns'])
    expect(data.sections[1]?.heading).toBe('Welcome')
    expect(data.sections[2]?.items?.map((item) => item.author)).toEqual(['Grace', 'Grace'])
  })

  test('shows a block the field no longer accepts, to be deleted', async ({ page }) => {
    await signIn(page)
    const schema = await adminOperation<{ models: SchemaModel[] }>(page, 'schema.get')
    const field = schema.models
      .find((model) => model.id === landingModel)
      ?.fields.find((item) => item.apiKey === 'sections')
    const hero = schema.models.find((model) => model.apiKey === 'hero')?.id ?? ''
    const kept = ((field?.settings.models ?? []) as string[]).filter((id) => id !== hero)
    await adminOperation(page, 'fields.update', {
      modelId: landingModel,
      id: field?.id,
      settings: { models: kept },
    })

    await page.goto(`/admin/content/landing/${landing}`)
    const sections = page.getByRole('group', { name: 'Sections' })
    const heroCard = sections.locator(':scope > ol > li').nth(1)
    await heroCard.getByRole('button', { name: /^Hero/ }).click()
    await expect(heroCard.getByText('This field no longer accepts Hero blocks.')).toBeVisible()

    // Saving sends the blocks again, and the field refuses that one by its place.
    await page.getByLabel('Title').fill('Spring 2')
    await page.getByRole('button', { name: 'Publish changes' }).click()
    await expect(heroCard.locator('.block-card--invalid')).toBeVisible()
    await heroCard.getByRole('button', { name: 'Actions for Welcome' }).click()
    await expect(page.getByRole('menuitem', { name: 'Duplicate' })).toHaveCount(0)
    await page.getByRole('menuitem', { name: 'Delete block' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete block' }).click()
    await page.getByRole('button', { name: 'Publish changes' }).click()
    await expect(page.getByRole('status').getByText(/published/i)).toBeVisible()
  })

  test('converts a field of a block in the records that hold it', async ({ page }) => {
    await signIn(page)
    const schema = await adminOperation<{ models: SchemaModel[] }>(page, 'schema.get')
    const quote = schema.models.find((model) => model.apiKey === 'pullQuote')?.id ?? ''

    await page.goto(`/admin/blocks/${quote}`)
    await page.getByRole('button', { name: /^Author/ }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Change type' }).click()
    const dialog = page.getByRole('dialog', { name: 'Convert Author' })
    await dialog.getByRole('button', { name: /^Slug/ }).click()
    await dialog.getByRole('button', { name: 'Check records' }).click()

    // The landing page holds the quotes, so its record is the one counted, named, and linked.
    await expect(dialog.getByText('1 record has its value rewritten')).toBeVisible()
    await expect(dialog.getByText(/in the 1 record that holds this block/)).toBeVisible()
    await expect(
      dialog.getByRole('link', { name: 'Open Spring 2 in a new tab' }).first(),
    ).toHaveAttribute('href', `/admin/content/landing/${landing}`)

    await dialog.getByRole('button', { name: 'Convert to Slug' }).click()
    await expect(page.getByRole('status').getByText('Author converted successfully')).toBeVisible()

    const response = await page.request.get(`/api/content/landing/${landing}`)
    const { data } = (await response.json()) as { data: StoredPage }
    expect(data.sections[0]?.author).toBe('ada')
    expect(data.sections[1]?.items?.map((item) => item.author)).toEqual(['grace', 'grace'])
  })
})
