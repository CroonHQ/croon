import { expect, test, type Page } from './test.ts'
import { execFileSync } from 'node:child_process'
import { createServer, type Server } from 'node:http'
import { resolve } from 'node:path'
import { installationRoot, port, TEST_PASSWORD } from './installation.ts'

/** Where the tests' license service listens, past the release feed's port. */
const servicePort = Number(port) + 3
const validKey = 'CROON-TEST-0000-1234'

let service: Server | null = null
let cancelled = false

function useLicenseService(url: string): void {
  execFileSync('php', [resolve(import.meta.dirname, 'license-service.php'), installationRoot, url])
}

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

test.describe.serial('license', () => {
  test.beforeAll(async () => {
    // Activates one key for one domain, until it is cancelled, and refuses every other key.
    service = createServer((request, response) => {
      let body = ''
      request.on('data', (chunk: Buffer) => (body += chunk.toString()))
      request.on('end', () => {
        const { key } = JSON.parse(body) as { key: string }
        const answer =
          key === validKey && !cancelled
            ? { status: 200, json: { token: 'payload.signature', domains: ['shop.example'] } }
            : { status: 403, json: { error: 'invalid_key' } }

        response
          .writeHead(answer.status, { 'Content-Type': 'application/json' })
          .end(JSON.stringify(answer.json))
      })
    })
    await new Promise<void>((done) => service?.listen(servicePort, '127.0.0.1', done))
    useLicenseService(`http://127.0.0.1:${servicePort}`)
  })

  test.afterAll(async () => {
    await new Promise((done) => service?.close(done))
  })

  test('activates a Pro key, shows it by its last characters, and removes it', async ({ page }) => {
    await signIn(page)
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Updates' }).click()
    await page.getByRole('tab', { name: 'Pro' }).click()
    await expect(page).toHaveURL(/\/admin\/updates\?tab=pro$/)
    // Without a key, the screen says what Pro adds and links to where it is bought.
    await expect(page.getByRole('link', { name: /Get Croon Pro/ })).toHaveAttribute(
      'href',
      'https://croon.dev/pro',
    )

    const key = page.getByRole('textbox', { name: /license key/i })
    await key.fill('CROON-WRONG-KEY')
    await page.getByRole('button', { name: 'Activate' }).click()
    await expect(page.getByText('This license key is not valid.')).toBeVisible()

    await key.fill(validKey)
    await page.getByRole('button', { name: 'Activate' }).click()
    await expect(page.getByText('Croon Pro is activated for the domains below')).toBeVisible()
    await expect(page.getByText('…1234')).toBeVisible()
    await expect(page.getByText('shop.example')).toBeVisible()
    await expect(page.getByRole('link', { name: /Get Croon Pro/ })).toHaveCount(0)
    await expect(page.getByText(validKey)).toHaveCount(0)

    await page.reload()
    await expect(page.getByText('…1234')).toBeVisible()

    await page.getByRole('button', { name: 'Remove key' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Remove key' }).click()
    await expect(page.getByRole('textbox', { name: /license key/i })).toBeVisible()
    await expect(page.getByText('…1234')).toHaveCount(0)
  })

  test('shows a cancelled key as refused after a check on either tab', async ({ page }) => {
    const activated = page.getByText('Croon Pro is activated for the domains below')
    const refused = page.getByText('The license service no longer accepts this key')
    const notice = page.getByRole('note').filter({ hasText: '1 person cannot sign in' })
    // Someone who may sign in only while Pro is activated.
    await page.route('**/api/admin/users.list', async (route) => {
      const response = await route.fetch()
      const answer = (await response.json()) as { users: object[] }
      const person = { ...answer.users[0], id: 'grace', suspended: cancelled }
      await route.fulfill({ response, json: { ...answer, users: [...answer.users, person] } })
    })

    await signIn(page)

    for (const check of ['Pro', 'Croon']) {
      cancelled = false
      await page.goto('/admin/updates?tab=pro')
      const change = page.getByRole('button', { name: 'Change key' })
      const key = page.getByRole('textbox', { name: /license key/i })
      await expect(change.or(key)).toBeVisible()
      if (await change.isVisible()) await change.click()
      await key.fill(validKey)
      await page.getByRole('button', { name: 'Activate' }).click()
      await expect(activated).toBeVisible()
      await expect(notice).toBeHidden()

      cancelled = true

      if (check === 'Pro') {
        await page.getByRole('button', { name: 'Check now' }).click()
      } else {
        await page.getByRole('tab', { name: 'Croon', exact: true }).click()
        await page.getByRole('button', { name: 'Check for updates' }).click()
        await page.getByRole('tab', { name: 'Pro', exact: true }).click()
      }

      await expect(refused).toBeVisible()
      await expect(activated).toBeHidden()
      await expect(notice).toBeVisible()
    }
  })

  test('outlines a tab panel reached with the keyboard, not one clicked', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/updates?tab=pro')
    const panel = page.getByRole('tabpanel', { name: 'Pro' })

    await panel.getByRole('heading').first().click()
    await expect(panel).toBeFocused()
    await page.keyboard.press('Shift')
    await expect(panel).toHaveCSS('outline-style', 'none')

    await page.getByRole('tab', { name: 'Pro' }).focus()
    await page.keyboard.press('Tab')
    await expect(panel).toBeFocused()
    await expect(panel).toHaveCSS('outline-style', 'solid')
  })

  test('says in the sidebar and on the Pro tab that there is a newer Pro', async ({ page }) => {
    let proUpdate: string | null = null
    // What the server answers, with the Pro release of this test (`ProInstallTest` covers the real one).
    await page.route(/\/api\/admin\/updates\.(status|check)$/, async (route) => {
      const response = await route.fetch()
      await route.fulfill({ response, json: { ...(await response.json()), proUpdate } })
    })
    await signIn(page)
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Updates' }).click()
    await expect(page.getByRole('button', { name: 'Check for updates' })).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Pro', exact: true })).toBeVisible()

    proUpdate = '9.9.0'
    await page.getByRole('button', { name: 'Check for updates' }).click()
    await expect(
      page.getByRole('link', { name: /Updates.*Croon Pro 9\.9\.0 is available/ }),
    ).toBeVisible()
    const tab = page.getByRole('tab', { name: 'Pro Croon Pro 9.9.0 is available' })
    await expect(tab).toBeVisible()

    // Without a newer one, both marks leave.
    proUpdate = null
    await page.getByRole('button', { name: 'Check for updates' }).click()
    await expect(tab).toBeHidden()
    await expect(page.getByRole('link', { name: 'Updates', exact: true })).toBeVisible()
  })
})
