import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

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

test('shows a field whose type is missing as locked, and lets it be deleted', async ({ page }) => {
  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'review',
    kind: 'collection',
    label: 'Reviews',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'verdict',
    type: 'text',
    label: 'Verdict',
  })
  execFileSync('php', [
    resolve(import.meta.dirname, 'add-missing-field.php'),
    installationRoot,
    model.id,
  ])

  // The record editor shows a notice instead of the field's control.
  await page.goto('/admin/content/review/new')
  await expect(page.getByLabel('Verdict')).toBeVisible()
  await expect(
    page.getByText("This field's type, acme.rating, is not available here", { exact: false }),
  ).toBeVisible()

  // The model builder marks it, offers no edit, and deletes it.
  await page.goto(`/admin/models/${model.id}`)
  const card = page.locator('.field-card', { hasText: 'Rating' })
  await expect(card).toContainText('Type not available')
  await expect(card.getByRole('button', { name: /^Rating Type not available/ })).toBeDisabled()
  await card.getByRole('button', { name: 'Actions for Rating' }).click()
  await expect(page.getByRole('menuitem', { name: 'Edit' })).toHaveCount(0)
  await page.getByRole('menuitem', { name: 'Delete' }).click()
  await page.getByRole('alertdialog').getByRole('button', { name: 'Delete field' }).click()
  await expect(page.locator('.field-card', { hasText: 'Rating' })).toHaveCount(0)

  await adminOperation(page, 'models.delete', { id: model.id })
})
