import { execFileSync } from 'node:child_process'
import { cpSync, mkdirSync, mkdtempSync, rmSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { buildExample, buildKit, EXAMPLES } from '../../kit/build.ts'
import { installationRoot } from './installation.ts'
import { operation, signInAsAda } from './setup.ts'
import { expect, test, type Page } from './test.ts'

/**
 * The extension kit's examples, as an author gets them: the kit is built
 * from this checkout, each example's panel code is built with it, and Pro
 * loads both from the installation's `extensions/` (`install-examples.php`).
 */
test.beforeAll(async () => {
  const temporary = resolve(import.meta.dirname, '../../node_modules/.tmp')
  mkdirSync(temporary, { recursive: true })
  const kit = mkdtempSync(join(temporary, 'croon-kit-'))

  try {
    await buildKit(kit)

    for (const name of EXAMPLES) {
      const example = await buildExample(kit, name)
      cpSync(join(example, 'panel'), join(installationRoot, 'extensions', name, 'panel'), {
        recursive: true,
      })
      rmSync(dirname(example), { recursive: true, force: true })
    }
  } finally {
    rmSync(kit, { recursive: true, force: true })
  }

  execFileSync('php', [resolve(import.meta.dirname, 'install-examples.php'), installationRoot])
})

test.afterAll(() => {
  rmSync(join(installationRoot, 'pro'), { recursive: true, force: true })
  rmSync(join(installationRoot, 'extensions'), { recursive: true, force: true })
  execFileSync('php', [
    resolve(import.meta.dirname, 'test-release.php'),
    installationRoot,
    '--forget',
  ])
})

async function signIn(page: Page): Promise<void> {
  await signInAsAda(page.request)
  await page.goto('/admin')
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** An icon as a site would draw it. */
const STAR =
  '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M12 2l3 7h7l-6 4 2 7-6-4-6 4 2-7-6-4h7z"/></svg>'

test('Hello World answers on its own screen', async ({ page }) => {
  await signIn(page)
  await page.goto('/admin/hello')

  await expect(page.getByRole('heading', { name: 'Hello' })).toBeVisible()
  await page.getByRole('button', { name: 'Say hello' }).click()
  await expect(
    page.getByRole('status').filter({ hasText: 'Hello, Ada Lovelace. Croon answered at' }),
  ).toBeVisible()
})

test('the icon set is kept in a list and a form, with its settings in a tab', async ({ page }) => {
  await signIn(page)
  await page.goto('/admin/icons')

  await expect(page.getByRole('heading', { name: 'Icons' })).toBeVisible()
  await expect(page.getByText('No icons yet')).toBeVisible()

  // A file that holds a script is refused next to its field.
  await page.getByRole('button', { name: 'New icon' }).click()
  const form = page.getByRole('dialog', { name: 'New icon' })
  await form.getByLabel('Label').fill('Star')
  await form.getByLabel('Name').fill('star')
  await form.locator('input[type=file]').setInputFiles({
    name: 'star.svg',
    mimeType: 'image/svg+xml',
    buffer: Buffer.from(STAR.replace('<path', '<script>alert(1)</script><path')),
  })
  await form.getByRole('button', { name: 'Save' }).click()
  await expect(form.getByText('The image holds scripts or links')).toBeVisible()

  await form.locator('input[type=file]').setInputFiles({
    name: 'star.svg',
    mimeType: 'image/svg+xml',
    buffer: Buffer.from(STAR),
  })
  await form.getByRole('button', { name: 'Save' }).click()
  await expect(form).toBeHidden()

  const row = page.getByRole('row', { name: /Star/ })
  await expect(row).toContainText('star')
  await page.getByRole('searchbox', { name: 'Search icons' }).fill('moon')
  await expect(page.getByText('No icon matches the search')).toBeVisible()
  await page.getByRole('searchbox', { name: 'Search icons' }).fill('')

  await page.getByRole('tab', { name: 'Settings' }).click()
  await expect(page).toHaveURL(/tab=settings/)
  await page.getByLabel('Preview size').fill('48')
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByText('Settings saved')).toBeVisible()
  expect(await operation<{ previewSize: number }>(page.request, 'icons.settings.get')).toEqual({
    previewSize: 48,
  })
})

test('an icon field offers the set and serves the icon with its markup', async ({ page }) => {
  await signIn(page)
  await operation(page.request, 'icons.save', { name: 'heart', label: 'Heart', svg: STAR })
  const { model } = await operation<{ model: { id: string } }>(page.request, 'models.create', {
    apiKey: 'feature',
    kind: 'collection',
    label: 'Features',
  })
  await operation(page.request, 'fields.create', {
    modelId: model.id,
    apiKey: 'title',
    type: 'text',
    label: 'Title',
  })
  await operation(page.request, 'fields.create', {
    modelId: model.id,
    apiKey: 'icon',
    type: 'icons.icon',
    label: 'Icon',
  })

  await page.goto('/admin/content/feature/new')
  await page.getByLabel('Title').fill('Fast')
  await page.getByLabel('Icon', { exact: true }).selectOption('heart')
  await expect(page.locator('.icon-preview')).toBeVisible()
  await page.getByRole('button', { name: 'Save draft' }).click()
  await expect(page).toHaveURL(/\/admin\/content\/feature\/[0-9a-f-]{36}/)

  const { records } = await operation<{ records: { draft: Record<string, unknown> }[] }>(
    page.request,
    'records.list',
    { modelId: model.id },
  )
  expect(records[0]?.draft.icon).toEqual({ name: 'heart', svg: STAR })
})
