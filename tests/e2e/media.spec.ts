import { expect, test, type Locator, type Page } from './test.ts'
import { TEST_PASSWORD } from './installation.ts'
import { addCatalan, png } from './setup.ts'

const HARBOUR = {
  name: 'Harbour.png',
  mimeType: 'image/png',
  buffer: png(800, 450, [40, 120, 200], [10, 40, 90]),
}
const MEADOW = {
  name: 'Meadow.png',
  mimeType: 'image/png',
  buffer: png(640, 480, [120, 200, 90], [30, 90, 40]),
}
const DUNES = {
  name: 'Dunes.png',
  mimeType: 'image/png',
  buffer: png(480, 480, [240, 200, 120], [160, 100, 50]),
}

/** An anchor icon, with a script and a handler the library must not keep. */
const ANCHOR = {
  name: 'Anchor.svg',
  mimeType: 'image/svg+xml',
  buffer: Buffer.from(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" onload="alert(1)">' +
      '<script>alert(document.cookie)</script>' +
      '<circle cx="12" cy="5" r="3" fill="none" stroke="#1d4ed8" stroke-width="2"/>' +
      '<path d="M12 8v14M5 12H2a10 10 0 0 0 20 0h-3" fill="none" stroke="#1d4ed8" stroke-width="2"/>' +
      '</svg>',
  ),
}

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

/** Drags by a handle onto `target`, as SortableJS needs: a short move first, then the target. */
async function dragTo(page: Page, handle: Locator, target: Locator): Promise<void> {
  const box = await target.boundingBox()

  if (box === null) throw new Error('The drop target is not visible.')

  await handle.hover()
  await page.mouse.down()
  const start = await handle.boundingBox()
  await page.mouse.move((start?.x ?? 0) + 4, (start?.y ?? 0) + 8, { steps: 4 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.75, { steps: 20 })
  await page.mouse.move(box.x + box.width / 2, box.y + box.height * 0.75 + 1, { steps: 2 })
  await page.mouse.up()
}

test.describe.serial('the media library and media fields', () => {
  // Images are described in each language: Català and English.
  test.beforeAll(async ({ request }) => {
    await addCatalan(request)
  })

  test('uploads images, describes them per language, and moves a focal point', async ({ page }) => {
    await signIn(page)
    await page.getByRole('link', { name: 'Media', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Media' })).toBeVisible()

    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (await chooser).setFiles([HARBOUR, MEADOW, DUNES])

    for (const name of ['Harbour.png', 'Meadow.png', 'Dunes.png']) {
      await expect(page.getByRole('button', { name: new RegExp(`^${name}`) })).toBeVisible()
    }

    // The same file again is offered as the asset the library has.
    const again = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (await again).setFiles([HARBOUR])
    await expect(page.getByText('The library already has this file.')).toBeVisible()
    await page.getByRole('button', { name: 'Use the existing file' }).click()
    await expect(page.getByText('The library already has this file.')).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toHaveCount(1)

    await page.getByRole('button', { name: /^Harbour\.png/ }).click()
    const drawer = page.getByRole('dialog', { name: 'Harbour.png' })
    await expect(drawer.getByText('800 × 450')).toBeVisible()
    // Only the drawer's content scrolls, its header stays: nothing hidden in
    // it, such as the file input, may stretch the drawer itself.
    await page.setViewportSize({ width: 1280, height: 640 })
    await drawer.getByLabel(/^Alt text/).focus()
    expect(await drawer.evaluate((element) => element.scrollHeight - element.clientHeight)).toBe(0)
    await expect(drawer.getByRole('button', { name: 'Close' })).toBeInViewport()
    await page.setViewportSize({ width: 1280, height: 720 })
    const { locales } = await adminOperation<{ locales: { code: string; name: string }[] }>(
      page,
      'schema.get',
    )
    const [first, second] = locales

    await drawer.getByLabel(/^Alt text/).fill('A harbour at dawn')
    if (second) {
      await drawer.getByRole('tab', { name: second.name }).click()
      await drawer.getByLabel(/^Alt text/).fill('Un port a trenc d’alba')
    }

    const image = drawer.locator('.focal-point__image')
    const box = await image.boundingBox()
    await image.click({ position: { x: (box?.width ?? 0) * 0.25, y: (box?.height ?? 0) * 0.5 } })
    const marker = drawer.getByRole('button', { name: /^Focal point, 25 % across/ })
    await marker.focus()
    await page.keyboard.press('ArrowDown')
    await expect(
      drawer.getByRole('button', { name: /^Focal point, 25 % across and 55 % down/ }),
    ).toBeVisible()
    await drawer.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('File details saved')).toBeVisible()

    const { assets } = await adminOperation<{
      assets: { name: string; alt: Record<string, string>; focalPoint: { x: number; y: number } }[]
    }>(page, 'assets.list', { search: 'Harbour' })
    expect(assets[0]?.alt[first?.code ?? 'en']).toBe('A harbour at dawn')
    expect(assets[0]?.focalPoint.x).toBeCloseTo(0.25, 1)
    expect(assets[0]?.focalPoint.y).toBeCloseTo(0.55, 1)
    if (second) expect(assets[0]?.alt[second.code]).toBe('Un port a trenc d’alba')
  })

  test('uses images in a media field and a gallery, and serves them to sites', async ({ page }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'place',
      kind: 'collection',
      label: 'Places',
      publicRead: true,
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'name',
      type: 'text',
      label: 'Name',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'cover',
      type: 'media',
      label: 'Cover',
      settings: { aspectRatio: '16:9' },
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'photos',
      type: 'gallery',
      label: 'Photos',
    })

    await page.goto('/admin/content/place/new')
    await page.getByLabel('Name').fill('Port de Sóller')

    const cover = page.getByRole('group', { name: 'Cover' })
    await cover.getByRole('button', { name: 'Choose from library' }).click()
    await page
      .getByRole('dialog', { name: 'Choose files for Cover' })
      .getByRole('button', { name: /^Meadow\.png/ })
      .click()
    await expect(cover.getByText('Meadow.png')).toBeVisible()
    // Meadow is 4:3, not the 16:9 the field suggests, and has no alt text.
    await expect(cover.getByText('Not 16:9')).toBeVisible()
    await expect(cover.getByText('No alt text')).toBeVisible()

    const photos = page.getByRole('group', { name: 'Photos' })
    await photos.getByRole('button', { name: 'Choose from library' }).click()
    const picker = page.getByRole('dialog', { name: 'Choose files for Photos' })
    await picker.getByRole('checkbox', { name: /Dunes\.png/ }).check()
    await picker.getByRole('checkbox', { name: /Harbour\.png/ }).check()
    await picker.getByRole('button', { name: 'Add 2 files' }).click()

    const cards = photos.getByRole('list', { name: 'Files in Photos' })
    const names = cards.locator('.media-input__name')
    await expect(names).toHaveText(['Dunes.png', 'Harbour.png'])
    await dragTo(
      page,
      cards.getByRole('button', { name: 'Move Dunes.png', exact: true }),
      cards.getByRole('listitem').nth(1),
    )
    await expect(names).toHaveText(['Harbour.png', 'Dunes.png'])

    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('status').getByText('Record published')).toBeVisible()

    const response = await page.request.get('/api/content/place')
    const { data } = (await response.json()) as {
      data: {
        cover: { url: string; srcset: Record<string, string> | null }
        photos: { id: string; alt: string | null; focalPoint: { x: number } }[]
      }[]
    }
    const place = data[0]
    expect(place?.cover.url).toMatch(/\/media\/[0-9a-f-]{36}\/r1\/meadow\.png$/)
    expect(place?.cover.srcset?.['image/webp']).toContain('w320/meadow.webp')
    expect(place?.photos.map((photo) => photo.alt)[0]).toBeTruthy()
    expect(place?.photos[0]?.focalPoint.x).toBeCloseTo(0.25, 1)

    // A derived size is made on its first request.
    const derived = await page.request.get(
      (place?.cover.srcset?.['image/webp'] ?? '').split(' ')[0] ?? '',
    )
    expect(derived.headers()['content-type']).toBe('image/webp')
  })

  test('refuses to delete an image in use, saying where, and replaces its file', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/media')
    await page.getByRole('button', { name: /^Meadow\.png/ }).click()
    const drawer = page.getByRole('dialog', { name: /^Meadow/ })
    await expect(drawer.getByRole('link', { name: 'Port de Sóller' })).toBeVisible()

    await drawer.getByRole('button', { name: 'Delete file' }).click()
    const confirm = page.getByRole('alertdialog', { name: 'Delete “Meadow.png”?' })
    await confirm.getByRole('button', { name: 'Delete file' }).click()
    await expect(
      confirm.getByText('It cannot be deleted: 1 record uses it.', { exact: false }),
    ).toBeVisible()
    await expect(confirm.getByText(/Port de Sóller/)).toBeVisible()
    await confirm.getByRole('button', { name: 'Cancel' }).click()

    // Texts typed and not saved yet stay when the file is replaced.
    await drawer.getByLabel(/^Alt text/).fill('A wide meadow')
    const chooser = page.waitForEvent('filechooser')
    await drawer.getByRole('button', { name: 'Replace file' }).click()
    await (
      await chooser
    ).setFiles({
      name: 'Meadow wide.png',
      mimeType: 'image/png',
      buffer: png(960, 540, [90, 180, 220], [20, 80, 60]),
    })
    await expect(page.getByRole('status').getByText('File replaced')).toBeVisible()
    await expect(drawer.getByText('960 × 540')).toBeVisible()
    await expect(drawer.getByLabel(/^Alt text/)).toHaveValue('A wide meadow')

    // A save that finds someone changed the file since keeps what was typed, to save again.
    await page.route(
      '**/api/admin/assets.update',
      (route) => route.fulfill({ status: 409, json: { reason: 'changed' } }),
      { times: 1 },
    )
    await drawer.getByRole('button', { name: 'Save' }).click()
    await expect(drawer.getByRole('alert')).toContainText(
      'Someone changed this file in the meantime.',
    )
    await expect(drawer.getByLabel(/^Alt text/)).toHaveValue('A wide meadow')
    await drawer.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByRole('status').getByText('File details saved')).toBeVisible()

    const response = await page.request.get('/api/content/place')
    const { data } = (await response.json()) as { data: { cover: { url: string } }[] }
    expect(data[0]?.cover.url).toMatch(/\/r2\/meadow-wide\.png$/)
  })

  test('uploads an SVG icon and shows it as an image, without what could run', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/media')
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (await chooser).setFiles(ANCHOR)

    const tile = page.getByRole('button', { name: /^Anchor\.svg/ })
    const picture = tile.locator('img')
    await expect(picture).toHaveAttribute('src', /\/r1\/anchor\.svg$/)
    // Drawn by the browser: decoding a picture that fails to load rejects.
    await picture.scrollIntoViewIfNeeded()
    expect(
      await picture.evaluate((image) =>
        'decode' in image ? image.decode().then(() => true) : false,
      ),
    ).toBe(true)
    const source = (await picture.getAttribute('src')) ?? ''

    await tile.click()
    await expect(
      page.getByRole('dialog', { name: 'Anchor.svg' }).getByText('24 × 24'),
    ).toBeVisible()

    const file = await page.request.get(source)
    expect(file.headers()['content-type']).toBe('image/svg+xml')
    expect(file.headers()['content-security-policy']).toBe(
      "default-src 'none'; style-src 'unsafe-inline'; sandbox",
    )
    expect(await file.text()).not.toMatch(/script|onload/)
  })

  test('keeps SVGs out of a field that refuses them, and previews one at full size', async ({
    page,
  }) => {
    await signIn(page)
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'brand',
      kind: 'collection',
      label: 'Brands',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'logo',
      type: 'media',
      label: 'Logo',
    })

    // Accept SVG sits under Images, ticked by default; unticked, it is saved.
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Logo/ }).click()
    let dialog = page.getByRole('dialog', { name: 'Edit Logo' })
    await expect(dialog.getByRole('checkbox', { name: 'Accept SVG' })).toBeChecked()
    // Shown only while the field takes images.
    await dialog.getByRole('checkbox', { name: 'Documents' }).check()
    await dialog.getByRole('checkbox', { name: 'Images' }).uncheck()
    await expect(dialog.getByRole('checkbox', { name: 'Accept SVG' })).toBeHidden()
    await dialog.getByRole('checkbox', { name: 'Images' }).check()
    await dialog.getByRole('checkbox', { name: 'Documents' }).uncheck()
    await dialog.getByRole('checkbox', { name: 'Accept SVG' }).uncheck()
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(dialog).toBeHidden()
    await page.reload()
    await page.getByRole('button', { name: /^Logo/ }).click()
    dialog = page.getByRole('dialog', { name: 'Edit Logo' })
    await expect(dialog.getByRole('checkbox', { name: 'Accept SVG' })).not.toBeChecked()
    await dialog.press('Escape')
    await expect(dialog).toBeHidden()

    // The library picker leaves SVGs out.
    await page.goto('/admin/content/brand/new')
    const logo = page.getByRole('group', { name: 'Logo' })
    await logo.getByRole('button', { name: 'Choose from library' }).click()
    const picker = page.getByRole('dialog', { name: 'Choose files for Logo' })
    await expect(picker.getByRole('button', { name: /^Dunes\.png/ })).toBeVisible()
    await expect(picker.getByRole('button', { name: /^Anchor\.svg/ })).toHaveCount(0)
    await picker.press('Escape')
    await expect(picker).toBeHidden()

    // An SVG chosen anyway is refused before it is sent.
    const chooser = page.waitForEvent('filechooser')
    await logo.getByRole('button', { name: 'Upload' }).click()
    await (await chooser).setFiles(ANCHOR)
    await expect(
      logo.getByText('This field does not accept this type of file, such as SVG images.'),
    ).toBeVisible()
    await expect(logo.getByRole('button', { name: /^Retry/ })).toHaveCount(0)

    // An SVG has no sizes to crop: a large preview, without a focal point.
    await page.goto('/admin/media')
    await page
      .getByRole('button', { name: /^Anchor\.svg/ })
      .first()
      .click()
    const drawer = page.getByRole('dialog', { name: 'Anchor.svg' })
    const preview = drawer.locator('img[src$="anchor.svg"]').first()
    await expect(preview).toBeVisible()
    expect((await preview.boundingBox())?.height ?? 0).toBeGreaterThan(150)
    await expect(drawer.getByRole('button', { name: /^Focal point/ })).toHaveCount(0)
  })

  test('accepts any file as a download, and captions a video reads, in a field of some extensions', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/media')
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (
      await chooser
    ).setFiles([
      { name: 'Chair.glb', mimeType: 'model/gltf-binary', buffer: Buffer.from('glTF\x02\0binary') },
      {
        name: 'Talk.vtt',
        mimeType: 'text/vtt',
        buffer: Buffer.from('WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n'),
      },
      { name: 'Page.html', mimeType: 'text/html', buffer: Buffer.from('<p>Hi</p>') },
      { name: 'Page.php', mimeType: 'text/plain', buffer: Buffer.from('<p>Hi</p>') },
    ])

    // Shown with its extension, and refused when a server could run it.
    const tile = page.getByRole('button', { name: /^Chair\.glb/ })
    await expect(tile.getByText('glb', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: /^Talk\.vtt/ })).toBeVisible()
    await expect(page.getByText('This file is not accepted')).toBeVisible()

    const { assets } = await adminOperation<{ assets: { name: string; url: string }[] }>(
      page,
      'assets.list',
      { extensions: ['glb', 'vtt'], sort: 'name' },
    )
    expect(assets.map((asset) => asset.name)).toEqual(['Chair.glb', 'Talk.vtt'])

    const served = await page.request.get(`/${assets[0]?.url}`)
    expect(served.headers()['content-disposition']).toBe('attachment; filename=chair.glb')
    expect(served.headers()['content-type']).toBe('application/octet-stream')

    // A page is only downloaded.
    const pages = await adminOperation<{ assets: { url: string }[] }>(page, 'assets.list', {
      extensions: ['html'],
    })
    const download = await page.request.get(`/${pages.assets[0]?.url}`)
    expect(pages.assets[0]?.url).toMatch(/\/page\.html\.bin$/)
    expect(download.headers()['content-disposition']).toBe('attachment; filename=page.html')

    // A video's track reads the captions.
    const cues = await page.evaluate<number>(`new Promise((resolve, reject) => {
      const video = document.createElement('video')
      const track = document.createElement('track')

      track.src = ${JSON.stringify(`/${assets[1]?.url}`)}
      video.append(track)
      document.body.append(video)
      track.onload = () => resolve(track.track.cues.length)
      track.onerror = () => reject(new Error('The captions did not load.'))
      track.track.mode = 'hidden'
    })`)
    expect(cues).toBe(1)

    // A field that takes only some extensions, set in Validations.
    const { model } = await adminOperation<{ model: { id: string } }>(page, 'models.create', {
      apiKey: 'talk',
      kind: 'collection',
      label: 'Talks',
    })
    await adminOperation(page, 'fields.create', {
      modelId: model.id,
      apiKey: 'captions',
      type: 'media',
      label: 'Captions',
      settings: { kinds: ['document'] },
    })
    await page.goto(`/admin/models/${model.id}`)
    await page.getByRole('button', { name: /^Captions/ }).click()
    const dialog = page.getByRole('dialog', { name: 'Edit Captions' })
    await dialog.getByRole('tab', { name: 'Validations' }).click()
    const extensions = dialog.getByLabel('Accept only specified extensions')
    await extensions.fill('.VTT, glb')
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(
      dialog.getByText('Tick the kinds of file these extensions belong to, under Settings.'),
    ).toBeVisible()
    await extensions.fill('.VTT, srt')
    await dialog.getByRole('button', { name: 'Save' }).click()
    await expect(dialog).toBeHidden()

    await page.goto('/admin/content/talk/new')
    const captions = page.getByRole('group', { name: 'Captions' })
    const refused = page.waitForEvent('filechooser')
    await captions.getByRole('button', { name: 'Upload' }).click()
    await (
      await refused
    ).setFiles({ name: 'Guide.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') })
    await expect(
      captions.getByText('This field does not accept files with this extension.'),
    ).toBeVisible()
    await captions.getByRole('button', { name: 'Choose from library' }).click()
    const picker = page.getByRole('dialog', { name: 'Choose files for Captions' })
    await expect(picker.getByRole('button', { name: /^Chair\.glb/ })).toHaveCount(0)
    await picker.getByRole('button', { name: /^Talk\.vtt/ }).click()
    await expect(captions.getByText('Talk.vtt')).toBeVisible()
  })

  test('files images in folders, by drag and with Move to, and filters by type and use', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/media')
    // At the root the folder path would only repeat the page's title.
    await expect(page.getByRole('navigation', { name: 'Folders' })).toHaveCount(0)

    // Without folders every file is in the root: there is nowhere to move it, even from a search.
    await page.getByRole('checkbox', { name: 'Select Harbour.png' }).check()
    await expect(page.getByRole('button', { name: 'Delete' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Move to…' })).toHaveCount(0)
    await page.getByLabel('Search by name or alt text').fill('Harbour')
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Move to…' })).toHaveCount(0)
    await page.getByLabel('Search by name or alt text').fill('')
    await page.getByRole('button', { name: 'Clear selection' }).click()

    for (const name of ['Seaside', 'Mountains']) {
      await page.getByRole('button', { name: 'New folder' }).click()
      const dialog = page.getByRole('dialog', { name: 'New folder in Media library' })
      await dialog.getByLabel('Name').fill(name)
      await dialog.getByRole('button', { name: 'Create folder' }).click()
      await expect(page.getByRole('status').getByText(`Folder “${name}” created`)).toBeVisible()
    }

    // A file uploaded inside a folder goes there.
    await page.getByRole('button', { name: /^Seaside/ }).click()
    await expect(page).toHaveURL(/\?folder=[0-9a-f-]{36}/)
    await expect(page.getByRole('navigation', { name: 'Folders' })).toContainText('Seaside')
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (
      await chooser
    ).setFiles({
      name: 'Cliffs.png',
      mimeType: 'image/png',
      buffer: png(320, 240, [200, 180, 150], [90, 70, 50]),
    })
    await expect(page.getByRole('button', { name: /^Cliffs\.png/ })).toBeVisible()
    const { folders } = await adminOperation<{ folders: { id: string; name: string }[] }>(
      page,
      'assetFolders.list',
    )
    const seaside = folders.find((folder) => folder.name === 'Seaside')
    const inSeaside = await adminOperation<{ assets: { name: string }[] }>(page, 'assets.list', {
      folder: seaside?.id,
    })
    expect(inSeaside.assets.map((asset) => asset.name)).toEqual(['Cliffs.png'])

    // Dragging a file onto a folder moves it there; its address stays.
    await page
      .getByRole('navigation', { name: 'Folders' })
      .getByRole('button', { name: 'Media library' })
      .click()
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toBeVisible()
    await page
      .getByRole('button', { name: /^Harbour\.png/ })
      .dragTo(page.getByRole('button', { name: /^Mountains/ }))
    await expect(page.getByRole('status').getByText('1 file moved to Mountains')).toBeVisible()
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toHaveCount(0)
    await page.getByRole('button', { name: /^Mountains/ }).click()
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toBeVisible()

    // Move to… works from the keyboard on a selection.
    await page.getByRole('checkbox', { name: 'Select Harbour.png' }).check()
    await page.getByRole('button', { name: 'Move to…' }).click()
    const move = page.getByRole('dialog', { name: 'Move 1 file to' })
    await move.getByRole('radio', { name: 'Media library' }).check()
    await move.getByRole('button', { name: 'Move here' }).click()
    await expect(page.getByRole('status').getByText('1 file moved to Media library')).toBeVisible()
    await page
      .getByRole('navigation', { name: 'Folders' })
      .getByRole('button', { name: 'Media library' })
      .click()
    await expect(page.getByRole('button', { name: /^Harbour\.png/ })).toBeVisible()

    // Filters live in the address and combine with the folder open.
    await page.getByLabel('Type').selectOption({ label: 'SVG images' })
    await expect(page).toHaveURL(/type=svg/)
    await expect(page.getByRole('button', { name: /^Anchor\.svg/ })).toBeVisible()
    await expect(page.getByRole('button', { name: /^Meadow/ })).toHaveCount(0)
    await page.getByLabel('Type').selectOption({ label: 'All types' })

    // Meadow is a place's cover and Dunes is in its gallery: not offered as unused.
    await page.getByRole('switch', { name: 'Not used anywhere' }).check()
    await expect(page).toHaveURL(/unused=1/)
    await expect(page.getByRole('button', { name: /^Anchor\.svg/ })).toBeVisible()
    await expect(page.getByRole('button', { name: /^Meadow/ })).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Dunes\.png/ })).toHaveCount(0)
    await page.reload()
    await expect(page.getByRole('switch', { name: 'Not used anywhere' })).toBeChecked()
    await expect(page.getByRole('button', { name: /^Anchor\.svg/ })).toBeVisible()
    await expect(page.getByRole('button', { name: /^Meadow/ })).toHaveCount(0)
  })

  test('lists files with their type, weight, and alt text, heaviest first, and keeps the view', async ({
    page,
  }) => {
    await signIn(page)
    await page.goto('/admin/media')
    await page.getByRole('radio', { name: 'List' }).check()

    const harbour = page.getByRole('row', { name: /Harbour\.png/ })
    await expect(harbour).toContainText('PNG')
    await expect(harbour).toContainText('800 × 450')
    await expect(harbour).not.toContainText('No alt text')
    // An image without alt text in the primary language says so.
    await expect(page.getByRole('row', { name: /Anchor\.svg/ })).toContainText('No alt text')

    // The list sorts by its headers instead of the grid's menu: the second click, heaviest first.
    await expect(page.getByLabel('Order')).toHaveCount(0)
    const size = page.getByRole('columnheader', { name: 'Size' })
    await size.getByRole('button').click()
    await expect(size).toHaveAttribute('aria-sort', 'ascending')
    await size.getByRole('button').click()
    await expect(size).toHaveAttribute('aria-sort', 'descending')
    const { assets } = await adminOperation<{ assets: { name: string }[] }>(page, 'assets.list', {
      folder: null,
      sort: '-size',
    })
    await expect(page.getByRole('row').nth(1)).toContainText(assets[0]?.name ?? '')

    // A search covers the whole library, so each file names its folder.
    await page.getByLabel('Search by name or alt text').fill('Cliffs')
    await expect(page.getByRole('columnheader', { name: 'Folder' })).toBeVisible()
    await expect(page.getByRole('row', { name: /Cliffs\.png/ })).toContainText('Seaside')
    await page.getByLabel('Search by name or alt text').fill('')

    // A row drags onto a folder like a tile, and its name opens the file.
    await page
      .getByRole('row', { name: /Harbour\.png/ })
      .dragTo(page.getByRole('button', { name: /^Mountains/ }))
    await expect(page.getByRole('status').getByText('1 file moved to Mountains')).toBeVisible()
    await page.getByRole('button', { name: /^Mountains/ }).click()
    await page.getByRole('button', { name: 'Harbour.png', exact: true }).click()
    await expect(page.getByRole('dialog', { name: 'Harbour.png' })).toBeVisible()
    await page.keyboard.press('Escape')

    // The browser keeps the view and the order, which the grid's menu shows.
    await page.reload()
    await expect(page.getByRole('radio', { name: 'List' })).toBeChecked()
    await expect(page.getByRole('row', { name: /Harbour\.png/ })).toBeVisible()
    await expect(page.getByRole('columnheader', { name: 'Size' })).toHaveAttribute(
      'aria-sort',
      'descending',
    )
    await page.getByRole('radio', { name: 'Grid' }).check()
    await expect(page.getByLabel('Order')).toHaveValue('-size')
    await page.getByLabel('Order').selectOption({ label: 'Newest first' })
  })

  test('deletes selected files, keeping those in use selected', async ({ page }) => {
    await signIn(page)
    await page.goto('/admin/media')
    await page.getByRole('radio', { name: 'Grid' }).check()
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (
      await chooser
    ).setFiles([
      {
        name: 'Spare-1.png',
        mimeType: 'image/png',
        buffer: png(64, 48, [10, 10, 10], [90, 90, 90]),
      },
      {
        name: 'Spare-2.png',
        mimeType: 'image/png',
        buffer: png(48, 64, [20, 20, 20], [80, 80, 80]),
      },
    ])
    await expect(page.getByRole('button', { name: /^Spare-2\.png/ })).toBeVisible()

    // Dunes is in a place's gallery, so the server keeps it.
    for (const name of ['Spare-1.png', 'Spare-2.png', 'Dunes.png']) {
      await page.getByRole('checkbox', { name: `Select ${name}` }).check()
    }
    await page
      .getByRole('region', { name: 'Selected files' })
      .getByRole('button', { name: 'Delete' })
      .click()
    await page
      .getByRole('alertdialog', { name: 'Delete 3 files?' })
      .getByRole('button', { name: 'Delete 3 files' })
      .click()

    await expect(
      page
        .getByRole('alert')
        .getByText('2 files deleted successfully, 1 kept because it is in use'),
    ).toBeVisible()
    await expect(page.getByRole('button', { name: /^Spare-/ })).toHaveCount(0)
    await expect(page.getByRole('checkbox', { name: 'Select Dunes.png' })).toBeChecked()
    await expect(page.getByRole('region', { name: 'Selected files' })).toContainText(
      '1 file selected',
    )
  })

  test('gives an image too large for the server sizes made from a copy of the browser', async ({
    page,
  }) => {
    test.slow()
    await signIn(page)
    await page.getByRole('link', { name: 'Media', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Media' })).toBeVisible()

    // 51.84 megapixels: over the 50 the server processes, whatever its memory.
    const encoded = await page.evaluate<string>(`(async () => {
      const canvas = document.createElement('canvas')
      canvas.width = 7200
      canvas.height = 7200
      const context = canvas.getContext('2d')
      const gradient = context.createLinearGradient(0, 0, 0, 7200)
      gradient.addColorStop(0, '#20456b')
      gradient.addColorStop(1, '#d98a3d')
      context.fillStyle = gradient
      context.fillRect(0, 0, 7200, 7200)

      const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.8))
      const bytes = new Uint8Array(await blob.arrayBuffer())
      let binary = ''

      for (let at = 0; at < bytes.length; at += 32768) {
        binary += String.fromCharCode(...bytes.subarray(at, at + 32768))
      }

      return btoa(binary)
    })()`)

    const created = page.waitForResponse((response) =>
      response.url().endsWith('/api/admin/assets.create'),
    )
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Upload' }).click()
    await (
      await chooser
    ).setFiles([
      { name: 'Panorama.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(encoded, 'base64') },
    ])

    const response = await created
    expect(response.ok()).toBe(true)
    expect(response.request().postDataJSON()).toMatchObject({ copy: expect.any(String) })

    const { asset } = (await response.json()) as {
      asset: { width: number; url: string; thumbnail: string; maxDerivedWidth: number | null }
    }
    expect(asset.width).toBe(7200)
    expect(asset.maxDerivedWidth).toBeGreaterThan(0)
    expect(asset.thumbnail).not.toBe(asset.url)

    // Made from the copy, not redirected to the original.
    const thumbnail = await page.request.get(asset.thumbnail, { maxRedirects: 0 })
    expect(thumbnail.status()).toBe(200)
    expect(thumbnail.headers()['content-type']).toMatch(/^image\//)
    await expect(page.getByRole('button', { name: /^Panorama\.jpg/ })).toBeVisible()
  })
})
