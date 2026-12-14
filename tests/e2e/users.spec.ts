import { writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test, type Page } from './test.ts'
import { addPerson, installationRoot, TEST_PASSWORD } from './installation.ts'
import { operation, signInAsAda } from './setup.ts'

/** The administrator's password after the recovery file. */
const RECOVERED_PASSWORD = 'ada recovers a long one'

async function signIn(page: Page, password = TEST_PASSWORD): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

// Croon Community lets only its administrator sign in; inviting people and roles are Croon Pro's.
test.describe.serial('people in Croon Community', () => {
  test('suspends everyone but the administrator', async ({ page }) => {
    addPerson('Grace Hopper', 'grace@example.com', 'editor')

    await page.goto('/admin/login')
    await page.getByLabel('Email').fill('grace@example.com')
    await page.getByLabel('Password').fill(TEST_PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(
      page.getByText('Only this installation’s administrator can sign in.', { exact: false }),
    ).toBeVisible()

    await signIn(page)
    const notice = page.getByRole('note').filter({ hasText: '1 person cannot sign in' })
    await expect(notice).toBeVisible()
    // With someone to manage, Settings lists Team.
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    await sidebar.getByRole('button', { name: 'Settings' }).click()
    await expect(sidebar.getByRole('link', { name: 'Team' })).toBeVisible()
    await notice.getByRole('link', { name: 'Open Team' }).click()
    await expect(page).toHaveURL(/\/admin\/team/)
    await expect(
      page.getByText('Croon Community lets one person sign in', { exact: false }),
    ).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Roles' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Invite' })).toHaveCount(0)
    await expect(page.getByRole('row', { name: /Grace Hopper/ })).toContainText('Suspended')
    await expect(page.getByRole('row', { name: /Ada Lovelace/ })).toContainText('Active')
    // An admin cannot delete themselves: their row offers nothing.
    await expect(page.getByRole('button', { name: /^Actions for Ada/ })).toHaveCount(0)
  })

  test('keeps a record’s form within the screen under the notice', async ({ page, request }) => {
    await signInAsAda(request)
    const { model } = await operation<{ model: { id: string } }>(request, 'models.create', {
      apiKey: 'albums',
      kind: 'collection',
      label: 'Albums',
    })
    await operation(request, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    // A gallery ends the form with a visually hidden file input.
    await operation(request, 'fields.create', {
      modelId: model.id,
      apiKey: 'photos',
      type: 'gallery',
      label: 'Photos',
    })
    await operation(request, 'records.create', { modelId: model.id, values: { name: 'Coast' } })

    // Shorter than the form, so the form scrolls.
    await page.setViewportSize({ width: 1280, height: 360 })
    await signIn(page)
    await page.goto('/admin/content/albums')
    await page.getByRole('link', { name: 'Coast' }).click()
    await expect(page.getByLabel('Name')).toHaveValue('Coast')
    await expect(page.getByRole('note').filter({ hasText: 'cannot sign in' })).toBeVisible()

    // The form scrolls on its own; the screen around it does not scroll too.
    const overflow = await page
      .locator('.app-shell__main')
      .evaluate((element) => element.scrollHeight - element.clientHeight)
    expect(overflow).toBe(0)
  })

  test('deletes a suspended person', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/team')
    await page.getByRole('button', { name: 'Actions for Grace Hopper' }).click()
    await expect(page.getByRole('menuitem')).toHaveText(['Delete'])
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Delete Grace Hopper?' })
    await confirm.getByLabel('Type Grace Hopper to confirm').fill('Grace Hopper')
    await confirm.getByRole('button', { name: 'Delete' }).click()

    await expect(page.getByRole('status').getByText('Grace Hopper was deleted')).toBeVisible()
    await expect(page.getByRole('row', { name: /Grace Hopper/ })).toHaveCount(0)
    await expect(page.getByText('cannot sign in', { exact: false })).toHaveCount(0)
    // With nobody left but the administrator, Settings no longer lists Team.
    await expect(
      page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'Team' }),
    ).toHaveCount(0)
  })

  test('lets the administrator choose a new password through the recovery file', async ({
    page,
  }) => {
    // Without email, the sign-in screen suggests a code for the file.
    await page.route('**/api/auth/password-reset', (route) =>
      route.fulfill({ status: 409, json: { status: 409, reason: 'mail_unavailable' } }),
    )
    await page.goto('/admin/login')
    await page.getByRole('button', { name: 'Forgot your password?' }).click()
    const dialog = page.getByRole('dialog', { name: 'Reset your password' })
    await dialog.getByRole('button', { name: 'Send link' }).click()
    await expect(dialog).toContainText('holding this code')
    const code = (await dialog.locator('code').textContent()) ?? ''
    expect(code).toMatch(/^[A-Z2-9]{4}(-[A-Z2-9]{4}){4}$/)

    // Someone with access to the server by FTP writes it in the file, and the page reloads.
    writeFileSync(join(installationRoot, 'storage', 'recover'), `${code}\n`)
    await page.reload()
    await expect(
      page.getByRole('heading', { name: 'Choose a new administrator password' }),
    ).toBeVisible()
    await expect(page.getByLabel('Code in the recovery file')).toHaveValue(code)
    await page.getByLabel('Code in the recovery file').fill('AAAA-AAAA-AAAA-AAAA-AAAA')
    await page.getByLabel('New password').fill(RECOVERED_PASSWORD)
    await page.getByLabel('Repeat the password').fill(RECOVERED_PASSWORD)
    await page.getByRole('button', { name: 'Save password' }).click()
    await expect(page.getByText('This is not the code in the file.')).toBeVisible()
    await page.getByLabel('Code in the recovery file').fill(code)
    await page.getByLabel('Repeat the password').fill('something else entirely')
    await page.getByRole('button', { name: 'Save password' }).click()
    await expect(page.getByText('The passwords do not match.')).toBeVisible()
    await page.getByLabel('Repeat the password').fill(RECOVERED_PASSWORD)
    await page.getByRole('button', { name: 'Save password' }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()

    await page.getByRole('button', { name: 'Ada Lovelace, account menu' }).click()
    await page.getByRole('menuitem', { name: 'Sign out' }).click()
    await expect(page.getByRole('heading', { name: /^Sign in to/ })).toBeVisible()
    await signIn(page, RECOVERED_PASSWORD)
  })
})
