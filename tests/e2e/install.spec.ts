import { expect, test } from './test.ts'
import { createHash, randomBytes } from 'node:crypto'
import { baseURL } from './installation.ts'

test.describe.serial('a fresh installation', () => {
  test('sends visitors to the installer', async ({ page }) => {
    await page.goto('/admin/')

    await expect(page).toHaveURL(/\/install\/$/)
    await expect(page.getByRole('heading', { name: 'Install Croon' })).toBeVisible()
  })

  test("shows Croon's icon in the browser tab", async ({ page, request }) => {
    await page.goto('/install/')

    const href = await page.evaluate<string>("document.querySelector('link[rel=icon]').href")
    const icon = await request.get(href)
    expect(icon.status()).toBe(200)
    expect(icon.headers()['content-type']).toContain('image/svg+xml')
  })

  test('shows the web server rules when private files are served', async ({ page, context }) => {
    // As nginx would without the rules: the source code is served.
    await page.route('**/src/.htaccess', (route) => route.fulfill({ body: 'Require all denied\n' }))
    await context.grantPermissions(['clipboard-read', 'clipboard-write'])
    await page.goto('/install/')

    await expect(page.getByText('Private folders are protected').locator('..')).toContainText(
      'Missing',
    )
    const rules = page.getByRole('region', { name: "Make the web server apply Croon's rules" })
    await expect(rules).toContainText('location ^~ /media/ {')
    await expect(rules).toContainText('client_max_body_size 3m;')
    await expect(page.getByRole('button', { name: 'Continue' })).toBeDisabled()

    await rules.getByRole('button', { name: 'Copy the rules' }).click()
    await expect(rules.getByRole('button', { name: 'Copied' })).toBeVisible()
    expect(await page.evaluate<string>('navigator.clipboard.readText()')).toContain(
      'try_files $uri /index.php$is_args$args;',
    )

    await page.unroute('**/src/.htaccess')
    await page.getByRole('button', { name: 'Check again' }).click()
    await expect(rules).toBeHidden()
  })

  test('installs Croon step by step', async ({ page }) => {
    await page.goto('/install/')

    await expect(page.getByRole('heading', { name: 'Server' })).toBeFocused()
    await expect(page.getByText('Private folders are protected').locator('..')).toContainText('OK')
    await page.getByRole('button', { name: 'Continue' }).click()

    await expect(page.getByRole('heading', { name: 'Database' })).toBeFocused()
    await expect(page.getByRole('radio', { name: /SQLite/ })).toBeChecked()
    await page.getByRole('button', { name: 'Continue' }).click()

    await expect(page.getByRole('heading', { name: 'Starting point' })).toBeFocused()
    await expect(page.getByRole('radio', { name: /An empty installation/ })).toBeChecked()
    await page.getByRole('button', { name: 'Continue' }).click()

    await expect(page.getByRole('heading', { name: 'Account' })).toBeFocused()
    await page.getByRole('radio', { name: /Production/ }).check()
    await expect(page.getByRole('radio', { name: /Open/ })).toBeChecked()
    await page.getByLabel('Your name').fill('Ada Lovelace')
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('short')
    await page.getByRole('button', { name: 'Install Croon' }).click()

    await expect(page.getByText('Use at least 12 characters.')).toBeVisible()
    await expect(page.getByLabel('Password')).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByLabel('Password')).toBeFocused()

    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Install Croon' }).click()

    await expect(page.getByRole('heading', { name: 'Croon is installed' })).toBeFocused()
    await page.getByRole('link', { name: 'Go to the admin panel' }).click()

    await expect(page.getByRole('heading', { name: 'Sign in to Croon' })).toBeVisible()
  })

  test('signs in and out', async ({ page }) => {
    await page.goto('/admin/tokens')
    await expect(page).toHaveURL(/\/admin\/login\?redirect=/)

    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('wrong password')
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page.getByRole('alert')).toHaveText('The email or the password is not correct.')

    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Sign in' }).click()
    // The old address of API tokens leads to its tab of Integrations.
    await expect(page).toHaveURL(/\/admin\/integrations\?tab=tokens$/)
    await expect(page.getByRole('tab', { name: 'API tokens', selected: true })).toBeVisible()

    await page.getByRole('button', { name: 'Ada Lovelace, account menu' }).click()
    await page.getByRole('menuitem', { name: 'Sign out' }).click()
    await expect(page.getByRole('heading', { name: 'Sign in to Croon' })).toBeVisible()
    await page.goto('/admin/')
    await expect(page).toHaveURL(/\/admin\/login$/)
  })

  test('creates an API token that agents can use, then revokes it', async ({ page, request }) => {
    await page.goto('/admin/login')
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
    await expect(page.getByText(/Connected to Croon \d/)).toBeVisible()

    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Integrations' }).click()
    await page.getByRole('tab', { name: 'API tokens' }).click()
    await expect(page.getByText('No tokens yet')).toBeVisible()
    // The admin API's OpenAPI document opens with the panel's session.
    const openApi = page.getByRole('link', { name: 'OpenAPI document' })
    await expect(openApi).toHaveAttribute('href', '/api/admin/openapi.json')
    const document = await page.request.get('/api/admin/openapi.json')
    expect(((await document.json()) as { openapi: string }).openapi).toBe('3.1.0')
    await page.getByLabel('Name').fill('Claude')
    // Croon Community hands out only the administrator's role; the picker says what it allows.
    await expect(page.getByLabel('Role').getByRole('option')).toHaveText(['Admin'])
    await expect(page.getByLabel('Role')).toHaveAccessibleDescription(/^Runs the installation/)
    // By default, destructive operations outside development ask the person first.
    await expect(page.getByLabel('Destructive operations')).toHaveValue('ask')
    await expect(page.getByLabel('Destructive operations')).toHaveAccessibleDescription(
      /waits for your yes in the agent’s conversation/,
    )
    await page.getByRole('button', { name: 'Create token' }).click()

    const secret = (await page.locator('code').textContent()) ?? ''
    expect(secret).toMatch(/^cr_/)
    await expect(page.getByRole('cell', { name: 'Claude', exact: true })).toBeVisible()
    await expect(page.getByRole('columnheader', { name: 'Created' })).toBeVisible()

    const asAgent = () =>
      request.post('/api/admin/me.get', {
        headers: { Authorization: `Bearer ${secret}` },
        data: {},
      })
    expect(await (await asAgent()).json()).toMatchObject({
      type: 'token',
      name: 'Claude',
      role: 'admin',
    })

    // The same token connects an agent through MCP: the Agents tab gives
    // the command, and the endpoint lists the operations as tools.
    await page.getByRole('tab', { name: 'Agents' }).click()
    // The agent chosen decides the steps: a token and a command for one on this machine.
    await expect(page.getByRole('heading', { name: 'Choose the agent' })).toBeVisible()
    await expect(page.getByRole('link', { name: /^Documentation/ })).toHaveAttribute(
      'href',
      'https://croon.dev/docs/agents',
    )
    await expect(page.getByRole('heading', { name: 'Connect Claude Code' })).toBeVisible()
    await expect(
      page.getByText(/^claude mcp add --transport http croon-[a-z0-9-]+ http/),
    ).toContainText('/api/mcp --header "Authorization: Bearer YOUR_API_TOKEN"')
    await page.getByRole('radio', { name: 'Cursor' }).check()
    await expect(page.getByText('Add this to .cursor/mcp.json:')).toBeVisible()
    // One its provider hosts takes only the address and signs the person in: no token step.
    await page.getByRole('radio', { name: 'ChatGPT' }).check()
    await expect(
      page.getByRole('heading', { name: 'Add Croon to ChatGPT as a custom connector' }),
    ).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Create an API token' })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Sign in when it asks' })).toBeVisible()
    await page.getByRole('radio', { name: 'Another' }).check()
    await expect(page.getByRole('heading', { name: 'Point it at the endpoint' })).toBeVisible()
    const tools = await request.post('/api/mcp', {
      headers: { Authorization: `Bearer ${secret}` },
      data: { jsonrpc: '2.0', id: 1, method: 'tools/list' },
    })
    const listed = (await tools.json()) as { result: { tools: { name: string }[] } }
    expect(listed.result.tools.map((tool) => tool.name)).toContain('models.create')
    await page.getByRole('radio', { name: 'Claude Code' }).check()
    await page.getByRole('link', { name: 'Go to API tokens' }).click()

    await page.getByRole('button', { name: 'Revoke Claude' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Revoke “Claude”?' })
    await expect(confirm.getByRole('button', { name: 'Cancel' })).toBeFocused()
    await confirm.getByRole('button', { name: 'Revoke token' }).click()
    await expect(page.getByText('Let agents and integrations use the admin API')).toBeFocused()
    await expect(page.getByText('No tokens yet')).toBeVisible()
    expect((await asAgent()).status()).toBe(401)
  })

  test('connects an agent by signing in, then disconnects it', async ({ page, request }) => {
    const redirectUri = `${baseURL}/admin/`
    const registered = await request.post('/api/oauth/register', {
      data: { client_name: 'Test Agent', redirect_uris: [redirectUri] },
    })
    const { client_id: clientId } = (await registered.json()) as { client_id: string }
    const verifier = randomBytes(32).toString('base64url')
    const challenge = createHash('sha256').update(verifier).digest('base64url')
    const authorize = `/admin/authorize?${new URLSearchParams({
      client_id: clientId,
      redirect_uri: redirectUri,
      response_type: 'code',
      code_challenge: challenge,
      code_challenge_method: 'S256',
      state: 'abc',
    })}`

    // Signed out, the page asks to sign in and comes back with the whole request.
    await page.goto(authorize)
    await expect(page).toHaveURL(/\/admin\/login\?redirect=/)
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Sign in' }).click()

    await expect(page.getByRole('heading', { name: /^Connect “Test Agent” to / })).toBeVisible()
    await expect(page.getByText(new URL(baseURL).host, { exact: true })).toBeVisible()
    // Croon Community connects agents only with the administrator's role.
    await expect(page.getByLabel('Role')).toHaveValue('admin')
    await page.getByRole('button', { name: 'Connect' }).click()
    await page.waitForURL(/code=.*state=abc|state=abc.*code=/)

    const code = new URL(page.url()).searchParams.get('code') ?? ''
    const token = await request.post('/api/oauth/token', {
      form: {
        grant_type: 'authorization_code',
        client_id: clientId,
        code,
        redirect_uri: redirectUri,
        code_verifier: verifier,
      },
    })
    const { access_token: accessToken } = (await token.json()) as { access_token: string }
    const asAgent = () =>
      request.post('/api/mcp', {
        headers: { Authorization: `Bearer ${accessToken}` },
        data: { jsonrpc: '2.0', id: 1, method: 'tools/list' },
      })
    const listed = (await (await asAgent()).json()) as { result: { tools: { name: string }[] } }
    const tools = listed.result.tools.map((tool) => tool.name)
    expect(tools).toContain('records.create')

    await page.goto('/admin/')
    await page.getByRole('navigation').getByRole('button', { name: 'Settings' }).click()
    await page.getByRole('link', { name: 'Integrations' }).click()
    await page.getByRole('tab', { name: 'Agents' }).click()
    await expect(page.getByRole('heading', { name: 'Connected agents' })).toBeVisible()
    await expect(page.getByRole('cell', { name: 'Test Agent', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Disconnect Test Agent' }).click()
    await page
      .getByRole('alertdialog', { name: 'Disconnect “Test Agent”?' })
      .getByRole('button', { name: 'Disconnect', exact: true })
      .click()
    await expect(page.getByText('No agents connected yet')).toBeVisible()
    expect((await asAgent()).status()).toBe(401)
  })

  test('leads from an empty Content section to the first model', async ({ page }) => {
    await page.goto('/admin/login')
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()

    // A fresh installation has no models: the sidebar links to the first.
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    const first = sidebar.getByRole('link', { name: 'Create your first model' })
    await expect(first).toHaveAttribute('href', '/admin/models?new=1')
    await first.click()
    const dialog = page.getByRole('dialog', { name: 'New model' })
    await expect(dialog).toBeVisible()
    // The address drops `new`, so a reload or Back does not open it again.
    await expect(page).toHaveURL(/\/admin\/models$/)
    await dialog.press('Escape')
    await expect(dialog).toBeHidden()
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Models', level: 1 })).toBeVisible()
    await expect(page.getByRole('dialog')).toHaveCount(0)
  })

  test('closes the installer once installed', async ({ page }) => {
    await page.goto('/install/')

    await expect(page).toHaveURL(/\/admin\/$/)
  })

  test('renders the panel for deep links', async ({ page }) => {
    await page.goto('/admin/login')
    await page.getByLabel('Email').fill('ada@example.com')
    await page.getByLabel('Password').fill('correct horse battery')
    await page.getByRole('button', { name: 'Sign in' }).click()
    await page.goto('/admin/does-not-exist')

    await expect(page.getByRole('heading', { name: 'Page not found' })).toBeVisible()
  })
})
