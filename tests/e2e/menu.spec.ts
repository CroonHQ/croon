import { expect, test, type Locator, type Page } from './test.ts'
import { createPerson, TEST_PASSWORD } from './installation.ts'

async function signIn(page: Page, email = 'ada@example.com'): Promise<void> {
  await page.goto('/admin/login')
  await page.getByLabel('Email').fill(email)
  await page.getByLabel('Password').fill(TEST_PASSWORD)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** Runs an admin API operation with the page's session, as the panel does. */
async function adminOperation<T>(page: Page, name: string, input: object = {}): Promise<T> {
  const response = await page.request.post(`/api/admin/${name}`, { data: input })
  expect(response.ok(), `${name}: ${await response.text()}`).toBe(true)

  return (await response.json()) as T
}

/** Drags an entry by its handle onto `target`, moving the pointer in steps as SortableJS needs. */
async function dragTo(page: Page, handle: Locator, target: Locator): Promise<void> {
  // A dialog still closing would take the pointer: wait until none is open.
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await target.scrollIntoViewIfNeeded()
  await handle.hover()
  // Hovering may scroll the handle into view, so the target is measured after it.
  const box = await target.boundingBox()

  if (box === null) throw new Error('The drop target is not visible.')

  await page.mouse.down()
  const start = await handle.boundingBox()
  await page.mouse.move((start?.x ?? 0) + 4, (start?.y ?? 0) + 8, { steps: 4 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2, { steps: 20 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + 1, { steps: 2 })
  await page.mouse.up()
}

test.describe.serial('editorial menu', () => {
  // Tall enough to drag within the menu, which lists every model.
  test.use({ viewport: { width: 1280, height: 2400 } })

  test('arranges the sidebar in folders, with a link and a folder for one role', async ({
    page,
  }) => {
    await signIn(page)
    await adminOperation(page, 'models.create', {
      apiKey: 'menuArticle',
      kind: 'collection',
      label: 'Menu articles',
    })
    await adminOperation(page, 'models.create', {
      apiKey: 'menuEvent',
      kind: 'collection',
      label: 'Menu events',
    })
    await adminOperation(page, 'models.create', {
      apiKey: 'menuSettings',
      kind: 'singleton',
      label: 'Menu settings',
    })
    await page.reload()

    await page.getByRole('navigation').getByRole('button', { name: 'Schema' }).click()
    await page.getByRole('navigation').getByRole('link', { name: 'Menu', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Menu', level: 1 })).toBeVisible()
    const menu = page.getByRole('region', { name: 'Menu' })
    const topLevel = menu.locator('ol[data-place="top"] > li')

    // The media library comes first, and new models at the end: nothing is left out.
    await expect(page.getByRole('region', { name: 'Other' })).toHaveCount(0)
    await expect(topLevel.first()).toContainText('Media')
    await expect(topLevel.last()).toContainText('Menu settings')

    // A folder for everyone, and one for developers only.
    await page.getByRole('button', { name: 'Add folder' }).click()
    let dialog = page.getByRole('dialog', { name: 'New folder' })
    await dialog.getByLabel('Label').fill('Editorial')
    await dialog.getByRole('radio', { name: 'newspaper' }).check()
    await dialog.getByRole('button', { name: 'Add folder' }).click()
    await page.getByRole('button', { name: 'Add folder' }).click()
    dialog = page.getByRole('dialog', { name: 'New folder' })
    await dialog.getByLabel('Label').fill('Developers')
    await dialog.getByRole('checkbox', { name: 'Developer' }).check()
    await dialog.getByRole('button', { name: 'Add folder' }).click()
    await expect(menu.getByText('Developer', { exact: true })).toBeVisible()

    // Models and the media library drag into a folder.
    await dragTo(
      page,
      page.getByRole('button', { name: 'Move Menu articles' }),
      menu.getByRole('listitem').filter({ hasText: 'Editorial' }).getByText('Empty folder.'),
    )
    const editorial = menu.getByRole('listitem').filter({ hasText: 'Editorial' })
    await expect(editorial.getByRole('button', { name: 'Move Menu articles' })).toBeVisible()
    await expect(
      menu.locator('ol[data-place="top"] > li[data-kind="model"]', { hasText: 'Menu articles' }),
    ).toHaveCount(0)
    // The "⋯" menu moves an entry too, without dragging.
    await page.getByRole('button', { name: 'Actions for Menu settings' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Folder Editorial' }).click()
    await expect(editorial.getByRole('button', { name: 'Move Menu settings' })).toBeVisible()

    // A link is checked before it is added, then moved from its "⋯" menu.
    await page.getByRole('button', { name: 'Add link' }).click()
    dialog = page.getByRole('dialog', { name: 'New link' })
    await dialog.getByLabel('Label').fill('Site preview')
    await dialog.getByLabel('Address').fill('javascript:alert(1)')
    await dialog.getByRole('button', { name: 'Add link' }).click()
    await expect(dialog.getByText('Use a web address starting with https://')).toBeVisible()
    await dialog.getByLabel('Address').fill('https://example.com/preview')
    await dialog.getByRole('button', { name: 'Add link' }).click()
    await page.getByRole('button', { name: 'Actions for Link Site preview' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Folder Developers' }).click()
    await expect(
      menu
        .getByRole('listitem')
        .filter({ hasText: 'Developers' })
        .getByRole('button', { name: 'Move Link Site preview' }),
    ).toBeVisible()

    // The preview shows the sidebar as each role sees it, the media library included.
    const preview = page.getByRole('group', { name: 'The sidebar as this role sees it' })
    await page.getByLabel('As role').selectOption({ label: 'Editor' })
    await expect(preview.getByRole('button', { name: 'Editorial' })).toBeVisible()
    await expect(preview.getByRole('button', { name: 'Developers' })).toBeHidden()
    await expect(preview.getByText('Media', { exact: true })).toBeVisible()
    await page.getByLabel('As role').selectOption({ label: 'Developer' })
    await expect(preview.getByRole('button', { name: 'Developers' })).toBeVisible()

    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByRole('status').getByText('Menu saved')).toBeVisible()

    // Admins are not developers: the folder for developers is not theirs.
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    await sidebar.getByRole('button', { name: 'Content' }).click()
    await expect(sidebar.getByRole('button', { name: 'Developers' })).toBeHidden()
    const folder = sidebar.getByRole('button', { name: 'Editorial' })
    await expect(folder).toHaveAttribute('aria-expanded', 'true')
    await folder.click()
    await expect(sidebar.getByRole('link', { name: 'Menu articles' })).toBeHidden()
    await page.reload()
    // The Menu screen shows its own area once loaded; Content is a click away.
    await expect(sidebar.getByRole('button', { name: 'Schema' })).toHaveAttribute(
      'aria-pressed',
      'true',
    )
    await sidebar.getByRole('button', { name: 'Content' }).click()
    await expect(sidebar.getByRole('button', { name: 'Editorial' })).toHaveAttribute(
      'aria-expanded',
      'false',
    )
    await sidebar.getByRole('button', { name: 'Editorial' }).click()
    await sidebar.getByRole('link', { name: 'Menu settings' }).click()
    await expect(page.getByRole('heading', { name: 'Menu settings' })).toBeVisible()
  })

  test('shows a restricted person only their part of the menu', async ({ browser }) => {
    createPerson('Mia Menu', 'mia@example.com', 'editor')
    const page = await (await browser.newContext()).newPage()
    await signIn(page, 'mia@example.com')
    const sidebar = page.getByRole('navigation', { name: 'Main' })

    await expect(sidebar.getByRole('button', { name: 'Editorial' })).toBeVisible()
    await expect(sidebar.getByRole('button', { name: 'Developers' })).toBeHidden()
    await expect(sidebar.getByRole('link', { name: 'Site preview' })).toBeHidden()
    await expect(sidebar.getByRole('link', { name: 'Menu articles' })).toBeVisible()
    // Models made after the menu was arranged sit at its end; there is no "Other".
    await expect(sidebar.getByRole('link', { name: 'Menu events' })).toBeVisible()
    await expect(sidebar.getByRole('button', { name: 'Other' })).toHaveCount(0)
    await expect(sidebar.getByRole('link', { name: 'Media', exact: true })).toBeVisible()
    await expect(sidebar.getByRole('link', { name: 'Menu', exact: true })).toBeHidden()

    await page.close()
  })

  test('hides, edits, deletes, reorders, discards, and shows what the server refuses', async ({
    page,
  }) => {
    await signIn(page)
    const sidebar = page.getByRole('navigation', { name: 'Main' })
    await sidebar.getByRole('button', { name: 'Schema' }).click()
    await sidebar.getByRole('link', { name: 'Menu', exact: true }).click()
    const menu = page.getByRole('region', { name: 'Menu' })
    const hidden = page.getByRole('region', { name: 'Hidden' })
    const save = page.getByRole('button', { name: 'Save', exact: true })

    // Hidden models and a hidden media library leave the sidebar.
    await page.getByRole('button', { name: 'Actions for Menu events' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Hidden' }).click()
    await expect(hidden.getByRole('button', { name: 'Move Menu events' })).toBeVisible()
    await page.getByRole('button', { name: 'Actions for Media' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Hidden' }).click()
    await expect(hidden.getByRole('button', { name: 'Move Media' })).toBeVisible()

    // Folders and links are edited in their dialog and deleted after asking.
    await page.getByRole('button', { name: 'Actions for Folder Developers' }).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog', { name: 'Edit folder Developers' })
    await dialog.getByLabel('Label').fill('Dev tools')
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(menu.getByRole('button', { name: 'Move Folder Dev tools' })).toBeVisible()
    await page.getByRole('button', { name: 'Actions for Link Site preview' }).click()
    await page.getByRole('menuitem', { name: 'Delete' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Delete link Site preview?' })
    await confirm.getByRole('button', { name: 'Delete link' }).click()
    await expect(menu.getByRole('button', { name: 'Move Link Site preview' })).toBeHidden()

    // From the keyboard, a handle picks the entry up and the arrow keys move it.
    const topLevel = menu.locator('ol[data-place="top"] > li')
    const folders = menu.locator('ol[data-place="top"] > li[data-kind="folder"]')
    await expect(folders.first()).toContainText('Editorial')
    await expect(folders.nth(1)).toContainText('Dev tools')
    await menu.getByRole('button', { name: 'Move Folder Editorial' }).focus()
    await page.keyboard.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await expect(folders.first()).toContainText('Dev tools')

    await save.click()
    await expect(page.getByRole('status').getByText('Menu saved')).toBeVisible()
    await sidebar.getByRole('button', { name: 'Content' }).click()
    await expect(sidebar.getByRole('link', { name: 'Menu events' })).toBeHidden()
    await expect(sidebar.getByRole('link', { name: 'Media', exact: true })).toBeHidden()
    // Hidden from the menu, the media library still opens by its address.
    await page.goto('/admin/media')
    await expect(page.getByRole('heading', { name: 'Media', level: 1 })).toBeVisible()
    await page.goto('/admin/menu')

    // Discard returns to the saved menu; leaving with changes asks first.
    await page.getByRole('button', { name: 'Actions for Menu events' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Top of the menu' }).click()
    await expect(hidden.getByRole('button', { name: 'Move Menu events' })).toBeHidden()
    await page.getByRole('button', { name: 'Discard changes' }).click()
    await expect(hidden.getByRole('button', { name: 'Move Menu events' })).toBeVisible()
    await expect(save).toBeDisabled()

    await page.getByRole('button', { name: 'Add link' }).click()
    const link = page.getByRole('dialog', { name: 'New link' })
    await link.getByLabel('Label').fill('Media')
    await link.getByLabel('Address').fill('/media')
    await link.getByRole('button', { name: 'Add link' }).click()
    await sidebar.getByRole('link', { name: 'Models', exact: true }).click()
    const leave = page.getByRole('alertdialog', { name: 'Leave without saving?' })
    await leave.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('heading', { name: 'Menu', level: 1 })).toBeVisible()
    await expect(menu.getByRole('button', { name: 'Move Link Media' })).toBeVisible()
    await page.getByRole('button', { name: 'Discard changes' }).click()

    // A model deleted meanwhile is refused, and the error shows on its row.
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'menuDraft',
      kind: 'collection',
      label: 'Menu drafts',
    })
    await page.goto('/admin/menu')
    // A new model starts at the end of the menu.
    await expect(topLevel.last()).toContainText('Menu drafts')
    await page.getByRole('button', { name: 'Actions for Menu drafts' }).click()
    await page.getByRole('menuitem', { name: 'Move to' }).click()
    await page.getByRole('menuitem', { name: 'Folder Editorial' }).click()
    await adminOperation(page, 'models.delete', { id: model.id })
    await save.click()
    await expect(
      menu.locator('li', { hasText: 'Menu drafts' }).getByText('This model no longer exists.'),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Discard changes' }).click()
  })

  test('gives a model a label and an icon in the menu only, and goes back to its own', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/menu')
    const menu = page.getByRole('region', { name: 'Menu' })
    const sidebar = page.getByRole('navigation', { name: 'Main' })

    await page.getByRole('button', { name: 'Actions for Menu articles' }).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    let dialog = page.getByRole('dialog', { name: 'Edit “Menu articles” in the menu' })
    await expect(dialog.getByLabel('Label')).toHaveAttribute('placeholder', 'Menu articles')
    await expect(dialog.getByRole('radio', { name: 'Default' })).toBeChecked()
    await dialog.getByLabel('Label').fill('  Menu stories ')
    await dialog.getByRole('radio', { name: 'star' }).check()
    await dialog.getByRole('button', { name: 'Save' }).click()
    // The row says which model it names, with the icon chosen.
    const row = menu
      .locator('li[data-kind="model"]')
      .filter({ has: page.getByRole('button', { name: 'Move Menu stories', exact: true }) })
    await expect(row).toContainText('Collection · model “Menu articles”')
    await expect(row.locator('svg.lucide-star')).toBeVisible()
    await expect(
      page
        .getByRole('group', { name: 'The sidebar as this role sees it' })
        .getByText('Menu stories', { exact: true }),
    ).toBeVisible()

    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByRole('status').getByText('Menu saved')).toBeVisible()

    // The sidebar uses the menu's label and icon; the list's title and breadcrumb, its label.
    await sidebar.getByRole('button', { name: 'Content' }).click()
    const link = sidebar.getByRole('link', { name: 'Menu stories', exact: true })
    await expect(link.locator('svg.lucide-star')).toBeVisible()
    await link.click()
    const heading = page.getByRole('heading', { name: 'Menu stories', level: 1 })
    await expect(heading).toBeVisible()
    await expect(page.getByRole('list', { name: 'Location' })).toContainText('Menu stories')
    // The model keeps its own label elsewhere.
    await sidebar.getByRole('button', { name: 'Schema' }).click()
    await sidebar.getByRole('link', { name: 'Models', exact: true }).click()
    await expect(page.getByRole('link', { name: /Menu articles/ })).toBeVisible()

    await page.goto('/admin/menu')
    await page.getByRole('button', { name: 'Actions for Menu stories', exact: true }).click()
    await page.getByRole('menuitem', { name: 'Edit' }).click()
    dialog = page.getByRole('dialog', { name: 'Edit “Menu articles” in the menu' })
    await expect(dialog.getByLabel('Label')).toHaveValue('Menu stories')
    await expect(dialog.getByRole('radio', { name: 'star' })).toBeChecked()
    await dialog.getByRole('button', { name: 'Use “Menu articles”' }).click()
    await dialog.getByRole('radio', { name: 'Default' }).check()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByRole('status').getByText('Menu saved')).toBeVisible()
    await sidebar.getByRole('button', { name: 'Content' }).click()
    const own = sidebar.getByRole('link', { name: 'Menu articles', exact: true })
    await expect(own).toBeVisible()
    await expect(own.locator('svg.lucide-star')).toHaveCount(0)
  })
})
