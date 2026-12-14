import { uploadPhoto } from './setup.ts'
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

test('lists a record’s revisions, compares one with the draft, and restores it', async ({
  page,
}) => {
  await signIn(page)
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'historyNote',
    kind: 'collection',
    label: 'History notes',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'title',
    type: 'text',
    label: 'Title',
  })
  const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
    modelId: model.id,
    values: { title: 'Library closed on Monday' },
    publish: true,
  })

  await page.goto(`/admin/content/historyNote/${record.id}`)
  await page.getByLabel(/^Title/).fill('Library closed on Tuesday')
  await page.getByRole('button', { name: 'Save draft' }).click()
  await expect(page.getByRole('status').getByText('Draft saved')).toBeVisible()

  await page.getByRole('button', { name: 'View history' }).click()
  const drawer = page.getByRole('dialog', { name: 'History' })
  const revisions = drawer.getByRole('listitem')
  await expect(revisions).toHaveCount(3)
  await expect(revisions.nth(0)).toContainText('Saved')
  await expect(revisions.nth(1)).toContainText('Published')
  await expect(revisions.nth(2)).toContainText('Created')
  await expect(revisions.nth(0)).toContainText('Ada Lovelace')

  await revisions.nth(1).getByRole('button').click()
  const revision = page.getByRole('dialog', { name: 'Published' })
  const title = revision.getByRole('row', { name: /Title/ })
  await expect(title).toContainText('Library closed on Monday')
  await expect(title).toContainText('Library closed on Tuesday')

  await revision.getByRole('button', { name: 'All revisions' }).click()
  await expect(page.getByRole('dialog', { name: 'History' })).toBeVisible()
  await revisions.nth(1).getByRole('button').click()
  await revision.getByRole('button', { name: 'Restore' }).click()
  await page
    .getByRole('alertdialog', { name: 'Restore this revision?' })
    .getByRole('button', { name: 'Restore' })
    .click()

  await expect(
    page.getByRole('status').getByText('Revision successfully restored as the draft'),
  ).toBeVisible()
  await expect(page.getByLabel(/^Title/)).toHaveValue('Library closed on Monday')

  await page.getByRole('button', { name: 'View history' }).click()
  await expect(
    page.getByRole('dialog', { name: 'History' }).getByRole('listitem').first(),
  ).toContainText('Restored from an earlier revision')
})

test('names the blocks, SEO parts, and files that changed', async ({ page, request }) => {
  const harbour = await uploadPhoto(request, 'Harbour.png')
  await signIn(page)
  const { model: hero } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'historyHero',
    kind: 'block',
    label: 'Hero',
  })
  await adminOperation(page, 'fields.create', {
    modelId: hero.id,
    apiKey: 'heading',
    type: 'text',
    label: 'Heading',
  })
  const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
    apiKey: 'historyPage',
    kind: 'collection',
    label: 'History pages',
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'sections',
    type: 'blocks',
    label: 'Sections',
    settings: { models: [hero.id] },
  })
  await adminOperation(page, 'fields.create', {
    modelId: model.id,
    apiKey: 'seo',
    type: 'seo',
    label: 'SEO',
  })
  const block = { id: '019a8b7c-0000-7000-8000-000000000001', type: hero.id }
  const { record } = await adminOperation<{ record: { id: string } }>(page, 'records.create', {
    modelId: model.id,
    values: {
      sections: [{ ...block, values: { heading: 'Opening hours' } }],
      seo: { title: 'Library', twitterCard: 'summary' },
    },
    publish: true,
  })
  await adminOperation(page, 'records.update', {
    id: record.id,
    version: 1,
    values: {
      sections: [
        { ...block, values: { heading: 'Opening times' } },
        {
          id: '019a8b7c-0000-7000-8000-000000000002',
          type: hero.id,
          values: { heading: 'Holidays' },
        },
      ],
      seo: {
        title: 'Library',
        description: 'Hours and holidays',
        image: harbour,
        twitterCard: 'summary_large_image',
      },
    },
  })

  await page.goto(`/admin/content/historyPage/${record.id}`)
  await page.getByRole('button', { name: 'View history' }).click()
  await page
    .getByRole('dialog', { name: 'History' })
    .getByRole('listitem')
    .filter({ hasText: 'Published' })
    .getByRole('button')
    .click()

  const revision = page.getByRole('dialog', { name: 'Published' })
  const heading = revision.getByRole('row', { name: 'Sections 1 · Hero › Heading' })
  await expect(heading).toContainText('Opening hours')
  await expect(heading).toContainText('Opening times')
  await expect(revision.getByRole('row', { name: 'Sections 2 · Hero added' })).toContainText(
    'Holidays',
  )
  await expect(revision.getByRole('row', { name: 'SEO Description' })).toContainText(
    'Hours and holidays',
  )
  const image = revision.getByRole('row', { name: 'SEO Sharing image' })
  await expect(image).toContainText('Harbour.png')
  const card = revision.getByRole('row', { name: 'SEO X card' })
  await expect(card).toContainText('Small image')
  await expect(card).toContainText('Large image')
  await expect(revision.getByRole('row', { name: /^SEO Title/ })).toHaveCount(0)
})
