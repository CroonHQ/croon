import { expect, test, type Page } from './test.ts'
import { baseURL, receiverPort, TEST_PASSWORD } from './installation.ts'

const receiver = `http://127.0.0.1:${receiverPort}`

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

/** How many calls the e2e server's receiver got at the deploy's build hook. */
async function buildCalls(page: Page): Promise<number> {
  const requests = (await (await page.request.get(`${receiver}/requests`)).json()) as {
    path: string
  }[]

  return requests.filter((request) => request.path === '/deploy').length
}

test.describe.serial('Deploys', () => {
  test('adds a deploy, runs it, and shows Deploy site only while one exists', async ({ page }) => {
    await signIn(page)
    const topBar = page.getByRole('banner')
    const deploySite = topBar.getByRole('button', { name: 'Deploy site' })

    // Deploys come first among the integrations.
    await page.goto('/admin/integrations')
    await expect(page.getByRole('tab', { name: 'Deploys', selected: true })).toBeVisible()
    await expect(page.getByText('No deploys yet')).toBeVisible()
    await expect(deploySite).toHaveCount(0)

    await page.getByRole('button', { name: 'Add deploy' }).click()
    const dialog = page.getByRole('dialog', { name: 'Add deploy' })
    await dialog.getByLabel('Name').fill('Production site')
    await dialog.getByLabel('Build hook URL').fill(`${receiver}/deploy`)
    await dialog.getByRole('button', { name: 'Save' }).click()

    // This machine's address is private: the switch to allow it shows then.
    await expect(dialog.getByText(/private network\. Allow the private network/)).toBeVisible()
    await dialog.getByRole('switch', { name: 'Allow the private network' }).check()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(dialog).toBeHidden()

    const row = page.getByRole('row').filter({ hasText: 'Production site' })
    await expect(row).toContainText(`127.0.0.1:${receiverPort}`)
    await expect(row).toContainText('Never run')
    await expect(deploySite).toBeVisible()

    const before = await buildCalls(page)
    await row.getByRole('button', { name: 'Run now' }).click()
    await expect(page.getByText('Deploying Production site')).toBeVisible()
    await expect.poll(() => buildCalls(page)).toBe(before + 1)
    await expect(row).toContainText('Received')
    await expect(topBar).toContainText('Received')
  })

  test('counts the changes since the last run and deploys them from the top bar', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'release',
      kind: 'collection',
      label: 'Releases',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'title',
      type: 'text',
      label: 'Title',
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { title: 'Spring album' },
      publish: true,
    })

    await page.goto('/admin/integrations')
    const topBar = page.getByRole('banner')
    await expect(topBar).toContainText('1 pending change')

    const before = await buildCalls(page)
    await topBar.getByRole('button', { name: 'Deploy site' }).click()
    await expect.poll(() => buildCalls(page)).toBe(before + 1)
    await expect(topBar).not.toContainText('pending change')
    await expect(topBar).toContainText('Received')
  })

  test('runs on every publish once switched on, and shows what the site’s build reports', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/integrations')
    const topBar = page.getByRole('banner')
    const row = page.getByRole('row').filter({ hasText: 'Production site' })
    await expect(page.getByText(/Received means the build hook accepted the call/)).toBeVisible()

    await page.getByRole('button', { name: 'Actions for Production site' }).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog', { name: 'Edit Production site' })
    await expect(dialog.getByRole('heading', { name: 'Build reports' })).toBeVisible()
    await expect(dialog.getByTestId('deploy-last-report')).toHaveText('No report has arrived yet.')
    const address =
      (await dialog.getByLabel('Report address', { exact: true }).textContent())?.trim() ?? ''
    expect(address).toMatch(
      new RegExp(
        `^${baseURL.replaceAll('.', '\\.')}/api/deploys/[0-9a-f-]{36}/reports/[0-9a-f]{40}$`,
      ),
    )
    await expect(dialog.getByLabel('Build report commands', { exact: true })).toContainText(
      `curl -fsS -d status=started "${address}"`,
    )
    await dialog.getByRole('switch', { name: 'Run on every publish' }).check()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(dialog).toBeHidden()
    await expect(row).toContainText('runs on every publish')

    // The site's build reports to Croon, which follows it; the run from the
    // top bar a moment ago is the one it follows. Switching tabs reads the
    // deploys again, as any navigation does, so the toasts follow the build.
    const toasts = page.getByRole('status')
    const readAgain = async (): Promise<void> => {
      await page.getByRole('tab', { name: 'Webhooks' }).click()
      await page.getByRole('tab', { name: 'Deploys' }).click()
    }

    expect((await page.request.post(address, { form: { status: 'started' } })).ok()).toBe(true)
    await readAgain()
    await expect(row).toContainText('Building…')
    await expect(row).toContainText('started by Croon')
    await expect(toasts).toContainText('Building Production site')
    await expect(topBar).not.toContainText('Building…')
    // A build already under way when the panel opens has its toast too.
    await page.reload()
    await expect(toasts).toContainText('Building Production site')

    expect((await page.request.post(address, { form: { status: 'succeeded' } })).ok()).toBe(true)
    await readAgain()
    await expect(row).toContainText('Deployed')
    await expect(toasts).toContainText('Production site deployed')
    await expect(toasts).not.toContainText('Building Production site')
    await expect(topBar).toContainText('Deployed')
    await expect(page.getByText(/Received means the build hook accepted the call/)).toHaveCount(0)

    expect(
      (
        await page.request.post(address, { form: { status: 'failed', reason: 'Out of memory' } })
      ).ok(),
    ).toBe(true)
    await readAgain()
    await expect(row).toContainText('Failed')
    await expect(row).toContainText('Out of memory')
    await expect(page.getByRole('alert')).toContainText(
      'Production site could not be deployed: Out of memory',
    )
  })

  test('deletes the deploy, and Deploy site goes with it', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/integrations')
    await page.getByRole('button', { name: 'Actions for Production site' }).click()
    await page.getByRole('menuitem', { name: 'Delete deploy' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Delete Production site?' })
    await confirm.getByRole('button', { name: 'Delete deploy' }).click()

    await expect(page.getByText('No deploys yet')).toBeVisible()
    await expect(page.getByRole('banner').getByRole('button', { name: 'Deploy site' })).toHaveCount(
      0,
    )
  })
})
