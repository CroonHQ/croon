import { expect, test, type Page } from './test.ts'
import { baseURL, createPerson, TEST_PASSWORD } from './installation.ts'
import { createBooks } from './setup.ts'

/** A 96 × 32 PNG: a wide logo, as large as the smallest one accepted is high. */
const LOGO = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAGAAAAAgCAIAAABiouoDAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAARUlEQVRo3u3QMQ0AMAgAsLETiZjBOgoQQNJKaGTXY/cVCBIkSJAgQYIEIUiQIEGCBAkShCBBggQJEiRIEIIECRIkSNBdA7CGASMvlURJAAAAAElFTkSuQmCC',
  'base64',
)

/** A 64 × 64 PNG, the smallest icon accepted. */
const ICON = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAUUlEQVRo3u3PMQ0AMAgAMNiJRMxgfSo4SFoHzZqOy14cJyAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgILDvAwojAWNF1ITGAAAAAElFTkSuQmCC',
  'base64',
)

/** A 2 × 2 PNG, too small for any image of the project. */
const TINY = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWOMjr7GwMDAxMDAwMDAAAASPwGQDWLIhgAAAABJRU5ErkJggg==',
  'base64',
)

async function signIn(page: Page, email = 'ada@example.com'): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** Opens the menu under the person's name at the foot of the sidebar. */
async function openAccountMenu(page: Page): Promise<void> {
  await page.getByRole('button', { name: /, account menu$/ }).click()
}

async function signOut(page: Page): Promise<void> {
  await openAccountMenu(page)
  await page.getByRole('menuitem', { name: 'Sign out' }).click()
  await expect(page.getByRole('heading', { name: /^Sign in to/ })).toBeVisible()
}

test.describe.serial('settings', () => {
  test.beforeAll(async ({ request }) => {
    await createBooks(request)
  })

  test('opens My account, Preferences, and Sign out from the menu under the name', async ({
    page,
  }) => {
    await signIn(page)
    await openAccountMenu(page)
    await expect(page.getByRole('menuitem')).toHaveText(['My account', 'Preferences', 'Sign out'])
    await page.getByRole('menuitem', { name: 'My account' }).click()
    await expect(page.getByRole('heading', { name: 'My account' })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText('My account')

    await page.getByLabel('Name', { exact: true }).fill('Ada King')
    await page.getByRole('button', { name: 'Update account' }).click()
    await expect(page.getByRole('status').getByText('Account saved')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Ada King, account menu' })).toBeVisible()
    await page.getByLabel('Name', { exact: true }).fill('Ada Lovelace')
    await page.getByRole('button', { name: 'Update account' }).click()
    await expect(page.getByRole('button', { name: 'Ada Lovelace, account menu' })).toBeVisible()

    // The menu works from the keyboard.
    await page.getByRole('button', { name: 'Ada Lovelace, account menu' }).focus()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('menuitem', { name: 'My account' })).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await expect(page.getByRole('heading', { name: 'Preferences' })).toBeVisible()
    await expect(page.getByLabel('Name', { exact: true })).toHaveCount(0)

    await signOut(page)
  })

  test('keeps preferences on the server, across reloads and devices', async ({ page, browser }) => {
    await signIn(page)
    await openAccountMenu(page)
    await page.getByRole('menuitem', { name: 'Preferences' }).click()
    await expect(page.getByRole('heading', { name: 'Preferences' })).toBeVisible()

    await page.getByRole('radio', { name: 'Dark' }).check()
    await page.getByLabel('Date format').selectOption('ymd')
    await page.getByRole('switch', { name: '24-hour clock' }).check()
    await page.getByRole('combobox', { name: 'Time zone' }).fill('madrid')
    await page.getByRole('option', { name: /\) Madrid — Europe\/Madrid$/ }).click()
    await expect(page.getByRole('combobox', { name: 'Time zone' })).toHaveValue(
      /^\(UTC\+0[12]:00\) Madrid — Europe\/Madrid$/,
    )
    await expect(page.getByText(/^Now: \d{4}-\d{2}-\d{2} \d{2}:\d{2}$/)).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Preferences saved')).toBeVisible()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')

    await page.reload()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    await expect(page.getByRole('combobox', { name: 'Time zone' })).toHaveValue(/Europe\/Madrid$/)

    // Another browser has no copy of the theme: it comes from the server.
    const other = await browser.newContext()
    const otherPage = await other.newPage()
    await signIn(otherPage)
    await expect(otherPage.locator('html')).toHaveAttribute('data-theme', 'dark')
    await other.close()

    await page.getByRole('navigation').getByRole('link', { name: 'Books' }).click()
    await page.getByRole('row', { name: /Dune/ }).locator('time').hover()
    await expect(page.locator('.app-tooltip__text--shown')).toHaveText(
      /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/,
    )

    // The quick switch in the sidebar changes the same preference.
    await page.getByRole('button', { name: /^Theme: dark/ }).click()
    await expect(page.locator('html')).not.toHaveAttribute('data-theme', /./)
    await page.reload()
    await expect(page.getByRole('button', { name: /^Theme: system/ })).toBeVisible()
  })

  test('applies and saves the theme as soon as it is chosen', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' })
    await signIn(page)
    await openAccountMenu(page)
    await page.getByRole('menuitem', { name: 'Preferences' }).click()
    const html = page.locator('html')
    const scheme = () =>
      page.evaluate<string>('getComputedStyle(document.documentElement).colorScheme')

    await page.getByRole('radio', { name: 'Light' }).check()
    await expect(html).toHaveAttribute('data-theme', 'light')
    await expect(page.getByRole('button', { name: 'Theme: light. Switch to dark' })).toBeVisible()
    expect(await scheme()).toBe('light')

    // Saved without pressing Save.
    await page.reload()
    await expect(html).toHaveAttribute('data-theme', 'light')
    await expect(page.getByRole('radio', { name: 'Light' })).toBeChecked()

    // The sidebar's quick switch and the preferences stay in step.
    await page.getByRole('button', { name: /^Theme: light/ }).click()
    await expect(page.getByRole('radio', { name: 'Dark' })).toBeChecked()
    await expect(html).toHaveAttribute('data-theme', 'dark')

    await page.getByRole('radio', { name: 'System' }).check()
    await expect(html).not.toHaveAttribute('data-theme', /./)
    expect(await scheme()).toBe('dark')
    await page.reload()
    await expect(page.getByRole('radio', { name: 'System' })).toBeChecked()
    expect(await scheme()).toBe('dark')
  })

  test('chooses personal list columns and resets them to the model’s', async ({ page }) => {
    await signIn(page)
    await page.getByRole('navigation').getByRole('link', { name: 'Books' }).click()
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Year', 'Isbn', 'Updated'])

    await page.getByRole('button', { name: 'Columns' }).click()
    const dialog = page.getByRole('dialog', { name: 'Your columns' })
    await dialog.getByRole('checkbox', { name: 'Year' }).uncheck()
    await dialog.getByRole('checkbox', { name: 'Pages' }).check()
    // Dragging Pages by its handle above Isbn.
    const isbn = await dialog.getByRole('button', { name: 'Move Isbn' }).boundingBox()
    await dialog.getByRole('button', { name: 'Move Pages' }).hover()
    await page.mouse.down()
    await page.mouse.move((isbn?.x ?? 0) + 8, (isbn?.y ?? 0) + 2, { steps: 16 })
    await page.mouse.up()
    await expect(dialog.getByRole('status')).toHaveText('Pages dropped at position 2 of 3.')
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('List columns saved')).toBeVisible()
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Pages', 'Isbn', 'Updated'])

    await page.reload()
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Pages', 'Isbn', 'Updated'])

    await page.getByRole('button', { name: 'Columns' }).click()
    await page.getByRole('button', { name: "Reset to the model's columns" }).click()
    await expect(page.getByRole('columnheader')).toHaveText(['Name', 'Year', 'Isbn', 'Updated'])
  })

  test('sets the project’s name, colour, logos, and icon, shown on the sign-in screen and the tab', async ({
    page,
  }) => {
    await signIn(page)
    const original = await page.request.post('/api/admin/project.settings.get', { data: {} })
    const { settings } = (await original.json()) as {
      settings: { name: string; accentColor: string }
    }
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('navigation').getByRole('link', { name: 'General' }).click()
    await expect(page.getByRole('heading', { name: 'General', level: 1 })).toBeVisible()
    // General opens on Appearance; the limits are a tab of their own.
    await expect(page.getByRole('tab')).toHaveText(['Appearance', 'Limits'])
    await expect(page.getByRole('tab', { name: 'Appearance' })).toHaveAttribute(
      'aria-selected',
      'true',
    )
    await expect(page.getByLabel('Revisions per record')).toHaveCount(0)

    await page.getByLabel('Accent colour').fill('#facc15')
    await expect(page.getByRole('note')).toContainText('hard to read on white')
    await page.getByLabel('Accent colour').fill('#0a7f5a')
    await expect(page.getByRole('note')).toBeHidden()
    // A name with a space at its end: the server keeps it trimmed, and once
    // saved the form no longer says it holds unsaved changes.
    await page.getByLabel('Name').fill('Acme Studio ')
    await expect(page.getByRole('figure')).toContainText('Acme Studio')
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible()
    // Leaving with them asks first; staying keeps them.
    await page.getByRole('navigation').getByRole('link', { name: 'Email' }).click()
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await expect(leave).toContainText('Your changes to the project are not saved.')
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(page).toHaveURL(/\/admin\/project$/)
    await expect(page.getByLabel('Name')).toHaveValue('Acme Studio ')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Project saved')).toBeVisible()
    await expect(page.getByText('Unsaved changes', { exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Acme Studio' })).toBeVisible()

    // Without an icon, the tab shows the project's initial.
    await expect(page.locator('link[rel="icon"]')).toHaveAttribute('href', /^data:image\/svg\+xml,/)

    const upload = (image: string, buffer: Buffer) =>
      page.locator(`#project-${image}-file`).setInputFiles({
        name: `${image}.png`,
        mimeType: 'image/png',
        buffer,
      })
    await upload('logo', LOGO)
    await expect(page.getByRole('status').getByText('Logo uploaded')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Remove logo', exact: true })).toBeVisible()
    await upload('logoDark', LOGO)
    await expect(page.getByRole('status').getByText('Dark logo uploaded')).toBeVisible()
    // An icon too small is refused, and says why.
    await upload('icon', TINY)
    await expect(page.locator('#project-icon-error')).toContainText('too small')
    await upload('icon', ICON)
    await expect(page.getByRole('status').getByText('Icon uploaded')).toBeVisible()
    await expect(page.locator('#project-icon-error')).toHaveCount(0)
    const uploaded = await page.request.post('/api/admin/project.settings.get', { data: {} })
    const images = ((await uploaded.json()) as { settings: Record<string, { file: string }> })
      .settings

    await signOut(page)
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Sign in to Acme Studio' })).toBeVisible()
    await expect(page.locator('link[rel="icon"]')).toHaveAttribute(
      'href',
      new RegExp(`/api/project/logo/${images.icon?.file}$`),
    )
    // Each theme shows its own logo.
    await page.emulateMedia({ colorScheme: 'light' })
    await expect(page.locator(`img[src$="${images.logo?.file}"]`)).toBeVisible()
    await page.emulateMedia({ colorScheme: 'dark' })
    await expect(page.locator(`img[src$="${images.logoDark?.file}"]`)).toBeVisible()
    await page.emulateMedia({ colorScheme: 'light' })
    await expect(page.getByRole('button', { name: 'Sign in' })).toHaveCSS(
      'background-color',
      'rgb(10, 127, 90)',
    )

    // A logo that cannot be loaded gives way to the name.
    await page.route('**/api/project/logo/**', (route) => route.fulfill({ status: 404 }))
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Sign in to Acme Studio' })).toBeVisible()
    await signIn(page)
    const brand = page.getByRole('link', { name: 'Acme Studio' })
    await expect(brand).toContainText('Acme Studio')
    await expect(brand.locator('img')).toHaveCount(0)

    // The tests after this one find the project as it was.
    for (const [name, input] of [
      ['project.logo.delete', { image: 'logo' }],
      ['project.logo.delete', { image: 'logoDark' }],
      ['project.logo.delete', { image: 'icon' }],
      ['project.settings.update', { name: settings.name, accentColor: settings.accentColor }],
    ] as const) {
      const response = await page.request.post(`/api/admin/${name}`, { data: input })
      expect(response.ok(), await response.text()).toBe(true)
    }
  })

  test('sets the project’s limits in their own tab of General', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/project?tab=limits')
    await expect(page.getByRole('tab', { name: 'Limits' })).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByLabel('Name')).toHaveCount(0)
    const revisions = page.getByLabel('Revisions per record')
    await expect(revisions).toHaveValue('50')

    // An unsaved change marks the tab and stays while Appearance shows.
    await revisions.fill('20')
    await expect(page.getByText('Unsaved changes', { exact: true })).toBeVisible()
    await expect(page.getByRole('tab', { name: 'Limits has unsaved changes' })).toBeVisible()
    await page.getByRole('tab', { name: /Appearance/ }).click()
    await expect(page.getByLabel('Name')).toBeVisible()
    await page.getByRole('tab', { name: /Limits/ }).click()
    await expect(revisions).toHaveValue('20')
    // Leaving with it asks first; staying keeps it.
    await page.getByRole('navigation').getByRole('link', { name: 'Email' }).click()
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await expect(leave).toContainText('Your changes to the limits are not saved.')
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(revisions).toHaveValue('20')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Limits saved')).toBeVisible()
    await expect(page.getByText('Unsaved changes', { exact: true })).toHaveCount(0)
    const saved = await page.request.post('/api/admin/project.settings.get', { data: {} })
    expect(
      ((await saved.json()) as { settings: { keepRevisions: number } }).settings.keepRevisions,
    ).toBe(20)

    // The tests after this one find the project as it was.
    const response = await page.request.post('/api/admin/project.settings.update', {
      data: { keepRevisions: 50 },
    })
    expect(response.ok(), await response.text()).toBe(true)
  })

  test('sets how email is sent, and shows why a test email failed', async ({ page }) => {
    await signIn(page)
    // Email is a screen of its own; its address as a tab of General (0.5.9) leads to it.
    await page.goto('/admin/project?tab=email')
    await expect(page).toHaveURL(/\/admin\/email$/)
    await expect(page.getByRole('heading', { name: 'Email', level: 1 })).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Email/)
    // The installer recorded the address it was reached by.
    await expect(page.getByLabel('Panel address')).toHaveValue(baseURL)
    await expect(page.getByLabel('Host')).toHaveCount(0)

    // Off asks for nothing more.
    await page.getByRole('radio', { name: 'Off' }).check()
    await expect(page.getByLabel('Panel address')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Send a test email' })).toHaveCount(0)

    await expect(page.getByText('Unsaved changes')).toBeVisible()
    // Leaving with the unsaved change asks first; staying keeps it.
    await page.getByRole('navigation').getByRole('link', { name: 'General' }).click()
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await expect(leave).toBeVisible()
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(page).toHaveURL(/\/admin\/email$/)
    await expect(page.getByRole('radio', { name: 'Off' })).toBeChecked()

    // Nothing listens on port 1, so the SMTP server's refusal comes back at once.
    await page.getByRole('radio', { name: 'SMTP server' }).check()
    await page.getByLabel('Host').fill('127.0.0.1')
    await page.getByLabel('Port').fill('1')
    await page.getByLabel('Encryption').selectOption('none')
    await page.getByLabel('Username').fill('web@example.com')
    await page.getByLabel('Password', { exact: true }).fill('mailbox password')
    await expect(page.getByRole('button', { name: 'Send a test email' })).toBeDisabled()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Email settings saved')).toBeVisible()
    await expect(page.getByLabel('Password', { exact: true })).toHaveValue('')
    await expect(page.getByText('A password is saved.')).toBeVisible()

    await page.getByRole('button', { name: 'Send a test email' }).click()
    await expect(
      page.getByText(/^The test email could not be sent: .*127\.0\.0\.1:1/),
    ).toBeVisible()

    // A saved password is for the server it was saved for: another host takes it again.
    await page.getByLabel('Host').fill('127.0.0.2')
    await expect(page.getByText('Enter the password again, or remove the saved one')).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Email settings saved')).toHaveCount(0)
    await expect(page.locator('#mail-smtp-password-error')).toContainText(
      'Enter the password again',
    )
    await page.getByLabel('Host').fill('127.0.0.1')

    // The tests after this one send with the server's mail function again.
    await page.getByLabel('Remove the saved password').check()
    await page.getByRole('radio', { name: 'Server’s mail function' }).check()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Email settings saved')).toBeVisible()
    await expect(page.getByLabel('Remove the saved password')).toHaveCount(0)

    // A test that went out says what to do if it never arrives; here it never sends an email.
    await page.route('**/api/admin/mail.test', (route) =>
      route.fulfill({ json: { sentTo: 'ada@example.com' } }),
    )
    await page.getByRole('button', { name: 'Send a test email' }).click()
    await expect(page.getByText(/^Test email sent to ada@example\.com\..*SPF record/)).toBeVisible()
  })

  test('sends a password reset link from the sign-in screen, or says to ask an admin', async ({
    page,
  }) => {
    // The request itself is tested on the server; here it never sends an email.
    let asked: unknown = null
    await page.route('**/api/auth/password-reset', async (route) => {
      asked = route.request().postDataJSON()
      await route.fulfill({ status: 202, json: {} })
    })
    await page.goto('/admin/login')
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByRole('button', { name: 'Forgot your password?' }).click()
    const dialog = page.getByRole('dialog', { name: 'Reset your password' })
    await expect(dialog.getByLabel('Email')).toHaveValue('ada@example.com')
    await dialog.getByRole('button', { name: 'Send link' }).click()
    await expect(dialog).toContainText('If an account exists with ada@example.com')
    await expect(dialog).toContainText('check the spam folder')
    expect(asked).toEqual({ email: 'ada@example.com', locale: 'en' })
    await dialog.getByRole('button', { name: 'Close', exact: true }).last().click()
    await expect(dialog).toBeHidden()

    await page.route('**/api/auth/password-reset', (route) =>
      route.fulfill({ status: 409, json: { status: 409, reason: 'mail_unavailable' } }),
    )
    await page.getByRole('button', { name: 'Forgot your password?' }).click()
    await dialog.getByRole('button', { name: 'Send link' }).click()
    await expect(dialog).toContainText('Ask an administrator of the project')
    await expect(dialog.getByLabel('Email')).toHaveCount(0)
  })

  test('shows one area of the sidebar at a time and marks the current page apart from a hovered one', async ({
    page,
  }) => {
    await signIn(page)
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    const switches = sidebar.getByRole('group', { name: 'Sidebar areas' }).getByRole('button')
    const schema = sidebar.getByRole('button', { name: 'Schema' })
    const settings = sidebar.getByRole('button', { name: 'Settings' })

    // The dashboard opens on Content, its links alone.
    await expect(switches).toHaveCount(3)
    for (const [index, name] of ['Content', 'Schema', 'Settings'].entries()) {
      await expect(switches.nth(index)).toHaveAccessibleName(name)
    }
    await expect(sidebar.getByRole('button', { name: 'Content' })).toHaveAttribute(
      'aria-pressed',
      'true',
    )
    await expect(sidebar.getByRole('link', { name: 'Media', exact: true })).toBeVisible()
    await expect(sidebar.getByRole('link', { name: 'Models' })).toHaveCount(0)

    // Schema lists the structure with no heading; switching does not leave the page.
    await schema.click()
    await expect(schema).toHaveAttribute('aria-pressed', 'true')
    await expect(page).toHaveURL(/\/admin\/$/)
    await expect(sidebar.getByRole('heading')).toHaveCount(0)
    await expect(sidebar.getByRole('link')).toHaveText([
      'Models',
      'Blocks',
      'Menu',
      'Changes',
      'Sample content',
    ])
    await expect(sidebar.getByRole('link', { name: 'Media', exact: true })).toHaveCount(0)

    // Settings holds the project's screens, what it connects to, and the installation's, under three headings.
    // Team is left out: in Croon Community with one person, it has nobody to manage.
    await settings.click()
    await expect(sidebar.getByRole('heading')).toHaveText(['Project', 'Connections', 'System'])
    await expect(sidebar.getByRole('link')).toHaveText([
      'General',
      'Languages',
      'SEO',
      'Email',
      'Integrations',
      'Backups',
      'Packages',
      /^Updates/,
    ])

    // Going to a screen shows its area, and the breadcrumbs name it.
    await page.goto('/admin/integrations')
    await expect(settings).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*Integrations/)
    const current = sidebar.getByRole('link', { name: 'Integrations' })
    const hovered = sidebar.getByRole('link', { name: 'Email' })
    await expect(current).toHaveAttribute('aria-current', 'page')
    await hovered.hover()
    // The background and weight of a sidebar link, as drawn.
    const look = (name: string): Promise<string> =>
      page.evaluate(`(() => {
        const link = [...document.querySelectorAll('nav a')].find(
          (element) => element.textContent.trim().startsWith('${name}'),
        )
        const style = getComputedStyle(link)

        return style.backgroundColor + ' ' + style.fontWeight
      })()`)
    expect(await look('Email')).not.toMatch(/^rgba\(0, 0, 0, 0\)/)
    expect(await look('Integrations')).not.toBe(await look('Email'))
    await expect(current).toHaveCSS('font-weight', '600')

    // Peeking at another area, then opening a screen of the same area, shows that area again.
    await sidebar.getByRole('button', { name: 'Content' }).click()
    await page.getByRole('tab', { name: 'API tokens' }).click()
    await expect(settings).toHaveAttribute('aria-pressed', 'true')

    await page.goto('/admin/seo')
    await expect(settings).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByRole('list', { name: 'Location' })).toHaveText(/Settings.*SEO/)
    await expect(sidebar.getByRole('link', { name: 'SEO' })).toHaveAttribute('aria-current', 'page')

    // A screen of no area, such as the dashboard, keeps the area last shown.
    await page.getByRole('complementary').getByRole('link').first().click()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    await expect(settings).toHaveAttribute('aria-pressed', 'true')
  })

  test('lets developers edit the dashboard note, and editors read it', async ({ page }) => {
    createPerson('Grace Hopper', 'grace@example.com', 'developer')
    createPerson('Edsger Dijkstra', 'edsger@example.com', 'editor')

    await signIn(page, 'grace@example.com')
    // Developers see Languages, Integrations with what tokens open, and Packages alone in
    // Settings, and nothing they may not use.
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    await sidebar.getByRole('button', { name: 'Settings' }).click()
    await expect(sidebar.getByRole('link')).toHaveText(['Languages', 'Integrations', 'Packages'])
    await sidebar.getByRole('link', { name: 'Integrations' }).click()
    // The site guide, used once, comes after API tokens, which the screen opens on.
    await expect(page.getByRole('tab')).toHaveText(['API tokens', 'Agents', 'Site guide'])
    await expect(page.getByRole('tab', { name: 'API tokens', selected: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Create token' })).toBeVisible()
    await page.goto('/admin/')
    await page.getByRole('button', { name: 'Add a note' }).click()
    await page
      .getByRole('textbox', { name: 'Note for the team' })
      .fill(
        '## Welcome\n\nPublish **before noon**. See the [guide](https://example.com).\n\n<img src=x onerror="window.hacked = true">',
      )
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('Note saved')).toBeVisible()

    const note = page.getByRole('region', { name: 'Note for the team' })
    await expect(note.getByRole('heading', { name: 'Welcome' })).toBeVisible()
    await expect(note.locator('strong')).toHaveText('before noon')
    await expect(note.getByRole('link', { name: 'guide' })).toHaveAttribute('target', '_blank')
    await expect(note.locator('img')).toHaveCount(0)
    expect(await page.evaluate("'hacked' in window")).toBe(false)

    await signOut(page)
    await signIn(page, 'edsger@example.com')
    await expect(
      page
        .getByRole('region', { name: 'Note for the team' })
        .getByRole('heading', { name: 'Welcome' }),
    ).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit note' })).toHaveCount(0)
    // Editors have Content alone, with no switcher.
    await expect(page.getByRole('navigation').getByRole('group')).toHaveCount(0)
    await expect(page.getByRole('navigation').getByRole('link', { name: 'General' })).toHaveCount(0)
  })
})
