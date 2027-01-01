import { expect, test, type Page } from './test.ts'
import { baseURL, TEST_PASSWORD } from './installation.ts'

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

test.describe.serial('Site guide', () => {
  test('guides a site from a read token to a recipe and a prompt', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'noticeboard',
      kind: 'collection',
      label: 'Noticeboards',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { name: 'Town hall' },
      publish: true,
    })

    // The guide is the last tab, and keeps its address from when it was "Connect a site".
    await page.goto('/admin/integrations')
    await expect(page.getByRole('tab')).toHaveText([
      'Deploys',
      'Previews',
      'Webhooks',
      'Sync API',
      'Scheduler',
      'API tokens',
      'Agents',
      'Site guide',
    ])
    await page.getByRole('tab', { name: 'Site guide' }).click()
    await expect(page).toHaveURL(/\/admin\/integrations\?tab=connect$/)
    await page.goto('/admin/integrations?tab=connect')
    await expect(page.getByRole('tab', { name: 'Site guide', selected: true })).toBeVisible()
    await page.getByLabel('Model', { exact: true }).selectOption({ label: 'Noticeboards' })

    // The token works on the Content API, and only the environment file shows it.
    await page.getByLabel('Token name').fill('Public website')
    await page.getByRole('button', { name: 'Create token' }).click()
    await expect(page.getByText('the token will not be shown again')).toBeVisible()
    const environment = page.getByRole('region', { name: 'Environment file (.env)' })
    const text = (await environment.textContent()) ?? ''
    const secret = /CROON_CONTENT_TOKEN=(crt_\S+?)(?:Copy|\s|$)/.exec(text)?.[1] ?? ''
    expect(secret).not.toBe('')
    const read = () =>
      page.request.get('/api/content/noticeboard', {
        headers: { Authorization: `Bearer ${secret}` },
      })
    expect((await read()).status()).toBe(200)

    // The types come from the schema the installation runs on.
    await expect(page.getByRole('region', { name: 'croon.types.ts' })).toContainText(
      'export interface NoticeboardRecord',
    )

    // The frameworks always come in the same order, and the first is chosen.
    const frameworks = page.getByRole('radiogroup', { name: 'Choose the framework' })
    await expect(frameworks.locator('label')).toHaveText([
      'Next.js',
      'Astro',
      'Nuxt',
      'SvelteKit',
      'Another framework',
    ])
    await expect(frameworks.getByRole('radio', { name: 'Next.js' })).toBeChecked()

    // Each recipe shows its own files, built from the model chosen.
    await expect(
      page.getByRole('heading', { name: 'src/app/api/croon-webhook/route.ts' }),
    ).toBeVisible()
    await page.getByRole('radio', { name: 'Nuxt' }).check()
    await expect(page.getByRole('heading', { name: 'nuxt.config.ts' })).toBeVisible()
    await expect(
      page.getByRole('heading', { name: 'app/pages/noticeboard/[id].vue' }),
    ).toBeVisible()
    await page.getByRole('radio', { name: /Static with sync/ }).check()
    await expect(page.getByRole('heading', { name: 'server/utils/croon-sync.ts' })).toBeVisible()
    await page.getByRole('radio', { name: /Server-rendered with ISR/ }).check()
    await page.getByRole('radio', { name: 'Netlify' }).check()
    await expect(page.getByText('Install @netlify/cache.')).toBeVisible()
    await page.getByRole('radio', { name: 'SvelteKit' }).check()
    await expect(page.getByRole('heading', { name: 'src/lib/server/croon.ts' })).toBeVisible()
    await page.getByRole('radio', { name: 'Another framework' }).check()
    await expect(page.locator('article.connect-site__file')).toHaveCount(0)
    await expect(page.getByText('An app that runs only in the browser')).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Use it in your site' })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Or hand it to an agent' })).toContainText(
      'Authorization: Bearer',
    )
    await page.getByRole('radio', { name: 'Astro' }).check()
    await expect(page.getByRole('heading', { name: 'src/lib/croon.ts' })).toBeVisible()

    const prompt = page.getByRole('region', { name: 'Or hand it to an agent' })
    await expect(prompt).toContainText('Connect this Astro site to its Croon CMS.')
    await expect(prompt).toContainText('`noticeboard` (collection): name (text)')
    await expect(prompt).not.toContainText(secret)

    await page.getByRole('button', { name: 'Revoke Public website' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Revoke token' }).click()
    await expect(page.getByText('Token Public website revoked successfully.')).toBeVisible()
    expect((await read()).status()).toBe(401)
  })
})

test.describe.serial('API panel', () => {
  test('builds a query of a model, copies its code, and tries it', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'])
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'dispatch',
      kind: 'collection',
      label: 'Dispatches',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'headline',
      type: 'text',
      label: 'Headline',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'slug',
      type: 'slug',
      label: 'Address',
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { headline: 'Market day', slug: 'market-day' },
      publish: true,
    })
    await adminOperation(page, 'records.create', {
      modelId: model.id,
      values: { headline: 'Unpublished draft', slug: 'draft' },
    })

    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('tab', { name: 'API' }).click()
    await expect(page).toHaveURL(/\?tab=api$/)

    // It opens with a list ready to copy.
    const code = page.getByRole('region', { name: 'Code' }).locator('pre code').first()
    const start = page.getByLabel('Start from')
    const row = (name: string) => page.locator('.query-row').filter({ hasText: name })
    await expect(start.locator('option:checked')).toHaveText('List published records')
    await expect(row('Fields')).toContainText('All')
    // Dispatches are not public: the token comes from the site's server.
    await expect(page.getByText('Reading this model needs a content token.')).toBeVisible()
    await expect(code).toContainText('/api/content/dispatch')
    await expect(code).toContainText('Authorization: Bearer $CROON_CONTENT_TOKEN')

    await page.getByRole('button', { name: 'Copy the code of “curl”' }).click()
    await expect(page.getByRole('button', { name: /Copy the code/ })).toContainText('Copied')
    const copied = await page.evaluate<string>('navigator.clipboard.readText()')
    expect(copied).toContain(`curl -G '${baseURL}/api/content/dispatch'`)
    expect(copied).toContain("--data-urlencode 'limit=10'")

    // Browser apps never carry a token: they read only public models.
    await page.getByLabel('Code format').selectOption('Vue')
    await expect(page.getByText('A browser app can read only public models.')).toBeVisible()
    await expect(code).toHaveCount(0)
    await page.getByLabel('Code format').selectOption('Next.js')
    await expect(code).toContainText('next: { revalidate: 60 }')
    await page.getByLabel('Code format').selectOption('Astro')
    await expect(code).toContainText("import { CROON_CONTENT_TOKEN } from 'astro:env/server'")

    await page.getByRole('button', { name: 'Try it' }).click()
    const response = page.getByRole('region', { name: 'Response' })
    await expect(response).toContainText('HTTP 200')
    await expect(response).toContainText('Market day')
    await expect(response).not.toContainText('Unpublished draft')
    await expect(response).toContainText('"total": 1')

    // Each control changes the code and what Try it runs, and clears the answer.
    await page.getByLabel('Code format').selectOption('curl')
    await start.selectOption('Find a record by its Address')
    await expect(response).toHaveCount(0)
    await expect(code).toContainText("'filter[slug]=hello-world'")
    await row('Filters').click()
    await page.getByRole('button', { name: 'Add filter' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByLabel('Filter by').locator('option')).toHaveText([
      'Headline',
      'Address',
    ])
    await dialog.getByLabel('Filter by').selectOption('Headline')
    await dialog.getByLabel('Condition').selectOption('contains')
    await dialog.getByLabel('Value').fill('market')
    await dialog.getByRole('button', { name: 'Add filter' }).click()
    await expect(code).toContainText("'filter[headline][contains]=market'")
    // The filters stay open under the dialog, so the one just added shows.
    await page.getByRole('button', { name: 'Remove filter: Address is hello-world' }).click()
    await expect(code).not.toContainText('hello-world')
    await expect(start.locator('option:checked')).toHaveText('Custom query')
    await row('Fields').click()
    await page
      .getByRole('group', { name: 'Fields' })
      .getByRole('button', { name: 'Headline' })
      .click()
    await row('Sort by').click()
    await page.getByRole('radio', { name: 'Published', exact: true }).check()
    await page.getByRole('radio', { name: 'Descending' }).check()
    await expect(page.getByText('add them to sort in the code')).toBeVisible()
    await expect(row('Sort by')).toContainText('Published · Descending')
    await expect(code).toContainText("'sort=-publishedAt'")
    await expect(code).toContainText("'fields=headline'")
    // Escape closes the controls and goes back to their cell.
    await page.keyboard.press('Escape')
    await expect(page.getByRole('radio', { name: 'Descending' })).toHaveCount(0)
    await expect(row('Sort by')).toBeFocused()
    // So does Tab past the last control, which opened on what is chosen.
    await page.keyboard.press('Enter')
    await expect(page.getByRole('radio', { name: 'Descending' })).toBeFocused()
    await page.keyboard.press('Tab')
    await page.keyboard.press('Tab')
    await expect(row('Sort by')).toBeFocused()
    await expect(page.getByRole('radio', { name: 'Descending' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Try it' }).click()
    await expect(response).toContainText('HTTP 200')
    await expect(response).toContainText('Market day')
    await expect(response).not.toContainText('"slug":')

    // A limit the API refuses stays in its field, and never reaches the code.
    await row('Limit').click()
    await page.getByRole('textbox', { name: 'Limit' }).fill('500')
    await expect(page.getByText('Enter a whole number from 1 to 100.')).toBeVisible()
    await expect(code).toContainText("'limit=1'")
    await page.keyboard.press('Escape')
    await row('Limit').click()
    await expect(page.getByRole('textbox', { name: 'Limit' })).toHaveValue('1')
    await page.getByRole('textbox', { name: 'Limit' }).fill('25')
    await expect(code).toContainText("'limit=25'")

    // A reload keeps the tab, and the fields tab is one click away.
    await page.reload()
    await expect(page.getByRole('tab', { name: 'API', selected: true })).toBeVisible()
    await page.getByRole('tab', { name: 'Fields' }).click()
    await expect(page).toHaveURL(new RegExp(`/models/${model.id}$`))
    await expect(page.getByRole('button', { name: 'Add field' })).toBeVisible()
  })
})

test.describe.serial('Previews', () => {
  test('opens a draft on the site from the editor once an address is set', async ({ page }) => {
    await signIn(page)
    const entry = `${baseURL}/api/preview`

    // Without an address, no record shows the button.
    await page.goto('/admin/content/dispatch')
    await page.getByRole('link', { name: 'Market day' }).click()
    await expect(page.getByRole('heading', { name: 'Market day' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Open preview' })).toHaveCount(0)

    // The address is set in Integrations › Previews, and must be a full one.
    await page.goto('/admin/integrations?tab=previews')
    await expect(page.getByRole('tab', { name: 'Previews', selected: true })).toBeVisible()
    const address = page.getByLabel('Preview route address')
    await address.fill('example.com/preview')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText('Enter a full address starting with http://')).toBeVisible()
    await address.fill(entry)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText('Preview route saved')).toBeVisible()

    // A model with a slug field gets the button, which saves edits and opens the site.
    await page.goto('/admin/content/dispatch')
    await page.getByRole('link', { name: 'Market day' }).click()
    await page.getByLabel('Headline').fill('Market day, moved')
    const popupOpened = page.waitForEvent('popup')
    await page.getByRole('button', { name: 'Open preview' }).click()
    const popup = await popupOpened
    await popup.waitForURL(new RegExp(`^${entry}\\?`))
    const link = new URL(popup.url())
    expect(link.searchParams.get('model')).toBe('dispatch')
    expect(link.searchParams.get('id')).toMatch(/^[0-9a-f-]{36}$/)
    expect(link.searchParams.get('locale')).not.toBeNull()
    expect(link.searchParams.get('slug')).toBe('market-day')
    expect(link.searchParams.get('token')).toMatch(/^crp_/)
    await popup.close()

    await page.reload()
    await expect(page.getByLabel('Headline')).toHaveValue('Market day, moved')

    // A model without a slug field has no page to preview.
    await page.goto('/admin/content/noticeboard')
    await page.getByRole('link', { name: 'Town hall' }).click()
    await expect(page.getByRole('heading', { name: 'Town hall' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Open preview' })).toHaveCount(0)

    // An empty address turns previews off again.
    await page.goto('/admin/integrations?tab=previews')
    await address.fill('')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText('Previews turned off')).toBeVisible()
    await page.goto('/admin/content/dispatch')
    await page.getByRole('link', { name: 'Market day' }).click()
    await expect(page.getByLabel('Headline')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Open preview' })).toHaveCount(0)
  })
})
