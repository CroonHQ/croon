/**
 * Installs Croon where a deployment has already put a project's structure
 * in `schema/`, as a push to a server does before anyone opens `/install`:
 * the installer skips the starting point, says what the files hold, and
 * leaves applying them to Schema › Changes. A package beside them makes the
 * installer ask for one of the two to go.
 */
import { cpSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { expect, test } from './test.ts'
import { installationRoot, resetInstallation, TEST_PASSWORD } from './installation.ts'
import { operation, signInAsAda } from './setup.ts'

const schemaFolder = join(installationRoot, 'schema')
const packageFile = join(installationRoot, 'storage', 'packages', 'old-project.zip')

test('installs with the project the deployment brought, once the package beside it goes', async ({
  page,
  request,
}) => {
  // The project's structure, written as an installation writes it.
  await signInAsAda(request)
  await operation(request, 'models.create', {
    apiKey: 'article',
    kind: 'collection',
    label: 'Articles',
  })
  const kept = mkdtempSync(join(tmpdir(), 'croon-e2e-project-'))
  cpSync(schemaFolder, kept, { recursive: true })

  // A fresh upload with those files in schema/, and a package left beside them.
  await resetInstallation('upload')
  rmSync(schemaFolder, { recursive: true, force: true })
  cpSync(kept, schemaFolder, { recursive: true })
  rmSync(kept, { recursive: true, force: true })
  mkdirSync(join(installationRoot, 'storage', 'packages'), { recursive: true })
  writeFileSync(packageFile, 'PK')

  await page.goto('/install/')
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.getByRole('button', { name: 'Continue' }).click()

  await expect(page.getByText('The project’s files and a package are both here.')).toBeVisible()
  await expect(page.getByText('Step 3 of 4: Starting point')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Continue' })).toBeDisabled()

  // The package goes; checking again leads on to the account, the last step now.
  rmSync(packageFile)
  await page.getByRole('button', { name: 'Check again' }).click()
  await expect(page.getByRole('heading', { name: 'Account' })).toBeVisible()
  await expect(page.getByText('Step 3 of 3: Account')).toBeVisible()
  await expect(page.getByText(/already has a project’s structure \(models: 1,/)).toBeVisible()

  // Back goes to the database, past the starting point.
  await page.getByRole('button', { name: 'Back' }).click()
  await expect(page.getByText('Step 2 of 3: Database')).toBeVisible()
  await page.getByRole('button', { name: 'Continue' }).click()

  await page.getByLabel('Your name').fill('Ada Lovelace')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Install Croon' }).click()

  await expect(page.getByRole('heading', { name: 'Croon is installed' })).toBeFocused()
  await expect(page.getByText(/apply it in Schema › Changes/)).toBeVisible()

  // Nothing was applied: the model waits in Schema › Changes.
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
  await page.goto('/admin/changes')
  await expect(page.getByRole('region', { name: /Articles/ })).toBeVisible()
})
