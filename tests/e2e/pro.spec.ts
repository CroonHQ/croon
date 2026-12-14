import { execFileSync } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

const pro = join(installationRoot, 'pro')

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

test.afterEach(() => {
  rmSync(pro, { recursive: true, force: true })
  rmSync(join(installationRoot, 'extensions'), { recursive: true, force: true })
  execFileSync('php', [
    resolve(import.meta.dirname, 'test-release.php'),
    installationRoot,
    '--forget',
  ])
})

test('says why Pro is not loaded, and works without it', async ({ page }) => {
  mkdirSync(pro, { recursive: true })
  writeFileSync(join(pro, 'manifest.json'), '{"format": 1}')

  await signIn(page)
  // A Pro that did not load is not named beside Croon's version.
  await expect(page.getByText(/^Connected to Croon \d+\.\d+\.\d+$/)).toBeVisible()
  // The dashboard shows Content; the Settings switch says something waits there.
  const settings = page.getByRole('navigation').getByRole('button', { name: /^Settings/ })
  await expect(settings).toHaveAccessibleName('Settings, something waits here')
  await settings.click()
  await expect(page.getByRole('link', { name: /Updates/ })).toContainText('!')
  await page.goto('/admin/updates')

  await expect(page.getByText('Croon Pro is installed but not loaded')).toBeVisible()
  await expect(page.getByText('its manifest (pro/manifest.json) is damaged')).toBeVisible()
})

test('lists the extensions Pro loaded and says why it left one out', async ({ page }) => {
  execFileSync('php', [resolve(import.meta.dirname, 'install-pro.php'), installationRoot])

  await signIn(page)
  // The dashboard names the loaded Pro's version beside Croon's.
  await expect(page.getByText(/^Connected to Croon \d+\.\d+\.\d+ · Pro 1\.2\.0$/)).toBeVisible()
  // The dashboard shows Content; the Settings switch says something waits there.
  const settings = page.getByRole('navigation').getByRole('button', { name: /^Settings/ })
  await expect(settings).toHaveAccessibleName('Settings, something waits here')
  await settings.click()
  await expect(page.getByRole('link', { name: /Updates/ })).toContainText('!')
  await page.goto('/admin/updates')

  await expect(page.getByText('Croon Pro 1.2.0')).toBeVisible()
  await expect(page.getByText('Extensions: acme 1.0.0')).toBeVisible()
  await expect(page.getByText('Some extensions are not loaded')).toBeVisible()
  await expect(page.getByText('it was made for another major version of Croon')).toBeVisible()
})

test('marks the field types of a package in the model builder', async ({ page }) => {
  execFileSync('php', [resolve(import.meta.dirname, 'install-pro.php'), installationRoot])

  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'proReview',
    kind: 'collection',
    label: 'Pro reviews',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'stars',
    type: 'acme.rating',
    label: 'Stars',
  })
  await page.goto(`/admin/models/${model.id}`)

  // The field card and the type picker say which extension the type comes from.
  await expect(page.locator('.field-card', { hasText: 'Stars' })).toContainText(
    'From the extension acme',
  )
  await page.getByRole('button', { name: 'Add field' }).click()
  const types = page.getByRole('dialog')
  await expect(
    types.getByRole('button', { name: 'Stars', exact: true }),
  ).toHaveAccessibleDescription('A rating from one to five stars From the extension acme')
  await expect(
    types.getByRole('button', { name: 'Single line', exact: true }),
  ).not.toHaveAccessibleDescription(/From/)
  await page.keyboard.press('Escape')
  await adminOperation(page, 'models.delete', { id: model.id })
})
