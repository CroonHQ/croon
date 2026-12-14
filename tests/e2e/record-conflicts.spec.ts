import { expect, test, type Page } from './test.ts'

async function signIn(page: Page): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill('ada@example.com')
  await page.getByLabel('Password').fill('correct horse battery')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeAttached()
}

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

interface RecordAnswer {
  record: { id: string; draft: { title: string }; meta: { version: number } }
}

test('refuses a save made over someone else’s, and offers to reload or overwrite', async ({
  page,
}) => {
  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'conflictNote',
    kind: 'collection',
    label: 'Conflict notes',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'title',
    type: 'text',
    label: 'Title',
  })
  const { record } = await adminOperation<RecordAnswer>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Library closed on Monday' },
  })
  const saveElsewhere = async (title: string): Promise<void> => {
    const { record: current } = await adminOperation<RecordAnswer>(page, 'records.get', {
      id: record.id,
    })
    await adminOperation(page, 'records.update', {
      id: record.id,
      version: current.meta.version,
      values: { title },
    })
  }

  await page.goto(`/admin/content/conflictNote/${record.id}`)
  await page.getByLabel(/^Title/).fill('Library closed on Tuesday')
  await saveElsewhere('Library closed all week')
  await page.getByRole('button', { name: 'Save draft' }).click()

  const notice = page.getByRole('note').filter({ hasText: 'after you opened it' })
  await expect(notice).toContainText('Ada Lovelace saved this record at')
  await notice.getByRole('button', { name: 'Overwrite' }).click()
  await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()
  await expect
    .poll(
      async () =>
        (await adminOperation<RecordAnswer>(page, 'records.get', { id: record.id })).record.draft
          .title,
    )
    .toBe('Library closed on Tuesday')

  await page.getByLabel(/^Title/).fill('Library closed on Wednesday')
  await saveElsewhere('Library open as usual')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await notice.getByRole('button', { name: 'Reload' }).click()
  await expect(notice).toHaveCount(0)
  await expect(page.getByLabel(/^Title/)).toHaveValue('Library open as usual')

  // Restoring a revision over someone else's save offers the same.
  await saveElsewhere('Library closed for the holidays')
  await page.getByRole('button', { name: 'View history' }).click()
  const history = page.getByRole('dialog', { name: 'History' })
  await history.getByRole('listitem').last().getByRole('button').click()
  const created = page.getByRole('dialog', { name: 'Created' })
  await created.getByRole('button', { name: 'Restore' }).click()
  await page
    .getByRole('alertdialog', { name: 'Restore this revision?' })
    .getByRole('button', { name: 'Restore' })
    .click()
  const restoreNotice = created.getByRole('note').filter({ hasText: 'after you opened it' })
  await restoreNotice.getByRole('button', { name: 'Overwrite' }).click()
  await expect(
    page.getByRole('status').getByText('Revision successfully restored as the draft'),
  ).toBeVisible()
  await expect(page.getByLabel(/^Title/)).toHaveValue('Library closed on Monday')

  // Overwrite repeats only what was refused: a refused copy after a publish copies, and publishes nothing.
  await page.getByRole('button', { name: 'Publish', exact: true }).click()
  await expect(page.getByRole('status').getByText('Record published')).toBeVisible()
  await page.getByLabel(/^Title/).fill('Library closed in August')
  await saveElsewhere('Library closed in July')
  await page.getByRole('button', { name: 'More actions for this record' }).click()
  await page.getByRole('menuitem', { name: 'Duplicate' }).click()
  await notice.getByRole('button', { name: 'Overwrite' }).click()
  await expect(
    page.getByText('Record duplicated successfully: this is the copy, a draft'),
  ).toBeVisible()
  const { record: original } = await adminOperation<
    RecordAnswer & { record: { published: { title: string } | null } }
  >(page, 'records.get', { id: record.id })
  expect(original.draft.title).toBe('Library closed in August')
  expect(original.published?.title).toBe('Library closed on Monday')
  await page.goto(`/admin/content/conflictNote/${record.id}`)
  await expect(page.getByLabel(/^Title/)).toHaveValue('Library closed in August')

  // Overwrite repeats what was refused: here, deleting the record.
  await saveElsewhere('Library closed until further notice')
  await page.getByRole('button', { name: 'Delete', exact: true }).click()
  await page.getByRole('alertdialog').getByRole('button', { name: 'Delete record' }).click()
  await notice.getByRole('button', { name: 'Overwrite' }).click()
  await expect(page.getByText('Record deleted')).toBeVisible()
  expect(
    (await page.request.post('/api/admin/records.get', { data: { id: record.id } })).status(),
  ).toBe(404)
})

test('keeps a save that answers after another record opened out of that record’s form', async ({
  page,
}) => {
  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'switchNote',
    kind: 'collection',
    label: 'Switch notes',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'title',
    type: 'text',
    label: 'Title',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'related',
    type: 'relation',
    label: 'Related',
    settings: { models: [model.id] },
  })
  const { record: first } = await adminOperation<RecordAnswer>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Choir rehearsal' },
  })
  // The second links to the first, so the first's form lists it: one click opens it in the same form.
  const { record: second } = await adminOperation<RecordAnswer>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Bake sale', related: first.id },
  })
  let answer: () => void = () => undefined
  const held = new Promise<void>((resolve) => {
    answer = resolve
  })
  await page.route('**/api/admin/records.update', async (route) => {
    if (route.request().postDataJSON()?.id === first.id) await held
    await route.continue()
  })

  await page.goto(`/admin/content/switchNote/${first.id}`)
  await page.getByLabel(/^Title/).fill('Choir rehearsal moved')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await page.getByRole('link', { name: 'Bake sale' }).click()
  await expect(page.getByLabel(/^Title/)).toHaveValue('Bake sale')

  const saved = (id: string) =>
    page.waitForResponse(
      (response) =>
        response.url().endsWith('/records.update') && response.request().postDataJSON()?.id === id,
    )

  // The first record's answer arrives once the second is in the form.
  const firstSaved = saved(first.id)
  answer()
  await firstSaved
  await page.getByLabel(/^Title/).fill('Bake sale on Friday')
  await Promise.all([saved(second.id), page.getByRole('button', { name: 'Save draft' }).click()])

  const titles = await Promise.all(
    [first, second].map(async ({ id }) => {
      const { record } = await adminOperation<RecordAnswer>(page, 'records.get', { id })

      return record.draft.title
    }),
  )
  expect(titles).toEqual(['Choir rehearsal moved', 'Bake sale on Friday'])
})

test('leaves the person where they are when a record they left is deleted or copied late', async ({
  page,
}) => {
  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'lateNote',
    kind: 'collection',
    label: 'Late notes',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'title',
    type: 'text',
    label: 'Title',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'related',
    type: 'relation',
    label: 'Related',
    settings: { models: [model.id] },
  })
  const { record: first } = await adminOperation<RecordAnswer>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Choir rehearsal' },
  })
  const { record: second } = await adminOperation<RecordAnswer>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Bake sale', related: first.id },
  })

  /** Holds the operation's answer until the function it gives is called. */
  async function hold(name: string): Promise<() => Promise<void>> {
    let release: () => void = () => undefined
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    await page.route(
      `**/api/admin/${name}`,
      async (route) => {
        await held
        await route.continue()
      },
      { times: 1 },
    )

    return async () => {
      const answered = page.waitForResponse((response) => response.url().endsWith(`/${name}`))
      release()
      await (await answered).finished()
      await page.evaluate(
        'new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)))',
      )
    }
  }

  // The second links to the first, so the first's form lists it: one click opens it in the same form.
  await page.goto(`/admin/content/lateNote/${first.id}`)
  const answerCopy = await hold('records.duplicate')
  await page.getByRole('button', { name: 'More actions for this record' }).click()
  await page.getByRole('menuitem', { name: 'Duplicate' }).click()
  await page.getByRole('link', { name: 'Bake sale' }).click()
  await expect(page.getByLabel(/^Title/)).toHaveValue('Bake sale')
  await page.getByLabel(/^Title/).fill('Bake sale on Friday')
  await answerCopy()
  await expect(
    page.getByText('Record duplicated successfully. The copy is a draft in its model'),
  ).toBeVisible()
  await expect(page).toHaveURL(new RegExp(`/content/lateNote/${second.id}$`))
  await expect(page.getByLabel(/^Title/)).toHaveValue('Bake sale on Friday')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

  // A record nothing links to, deleted while the person goes back to the one before and edits it.
  await page.goto(`/admin/content/lateNote/${first.id}`)
  await page.getByRole('link', { name: 'Bake sale on Friday' }).click()
  await expect(page.getByLabel(/^Title/)).toHaveValue('Bake sale on Friday')
  const answerDelete = await hold('records.delete')
  await page.getByRole('button', { name: 'Delete', exact: true }).click()
  await page.getByRole('alertdialog').getByRole('button', { name: 'Delete record' }).click()
  await page.evaluate('history.back()')
  await expect(page.getByLabel(/^Title/)).toHaveValue('Choir rehearsal')
  await page.getByLabel(/^Title/).fill('Choir rehearsal on Monday')
  await answerDelete()
  await expect(page.getByText('Record deleted')).toBeVisible()
  await expect(page).toHaveURL(new RegExp(`/content/lateNote/${first.id}$`))
  await expect(page.getByLabel(/^Title/)).toHaveValue('Choir rehearsal on Monday')
  expect(
    (await page.request.post('/api/admin/records.get', { data: { id: second.id } })).status(),
  ).toBe(404)
})
