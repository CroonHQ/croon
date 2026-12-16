import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { installationRoot, TEST_PASSWORD } from './installation.ts'

const modelFile = join(installationRoot, 'schema', 'models', 'applyNote.json')

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

// The installation runs in production: applying makes a backup first, after the project's name is typed.
test('applies a change made to the schema files outside the panel', async ({ page }) => {
  await signIn(page)
  const created = await page.request.post('/api/admin/models.create', {
    data: { apiKey: 'applyNote', kind: 'collection', label: 'Notes to apply' },
  })
  expect(created.ok()).toBe(true)

  // A pull or an upload changes the file; the database still has the old one.
  const written = readFileSync(modelFile, 'utf8')
  writeFileSync(modelFile, written.replace('"label": "Notes to apply"', '"label": "Applied notes"'))

  await page.goto('/admin/changes')
  await expect(page.getByRole('region', { name: /Applied notes/ })).toBeVisible()
  await page.getByRole('button', { name: 'Apply changes' }).click()

  const dialog = page.getByRole('dialog', { name: 'Apply changes' })
  await expect(dialog.getByText('Every record stays valid.')).toBeVisible()
  await expect(
    dialog.getByText(/A backup of the database and the schema is made before anything is applied/),
  ).toBeVisible()
  await dialog.getByRole('button', { name: 'Apply changes' }).click()

  const project = (await (await page.request.get('/api/project')).json()) as { name: string }
  const confirm = page.getByRole('alertdialog', { name: 'Apply the changes in production?' })
  await confirm.getByLabel(`Type ${project.name} to confirm`).fill(project.name)
  await confirm.getByRole('button', { name: 'Apply changes' }).click()

  await expect(page.getByText('Changes applied')).toBeVisible()
  await expect(page.getByText('The database matches the schema files.')).toBeVisible()
  const history = page.getByRole('region', { name: 'History' })
  // Who applied it, where, and what it did, in one sentence.
  await expect(history.getByText('Changed 1 model.')).toBeVisible()
  await expect(history.getByText('Production', { exact: true })).toBeVisible()
  // The backup made first is linked, and listed in Settings › Backups as made for this apply, checked.
  const link = history.getByRole('link', { name: /^backup-\d{8}-\d{6}-[0-9a-f]{6}\.zip$/ })
  await expect(link).toBeVisible()
  const file = (await link.textContent()) ?? ''
  await link.click()
  await expect(page).toHaveURL(`/admin/backups?backup=${file}`)
  const row = page.locator('tr[aria-current="true"]')
  await expect(row).toBeInViewport()
  await expect(row).toContainText('Before applying 1 schema change')
  await expect(row).toContainText('Intact')

  // An address to a backup no longer kept says so.
  await page.goto('/admin/backups?backup=backup-20200101-000000-abcdef.zip')
  await expect(
    page.getByText('The backup backup-20200101-000000-abcdef.zip is no longer kept.'),
  ).toBeVisible()
})
