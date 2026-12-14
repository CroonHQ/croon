import { describe, expect, it } from 'vitest'
import navigationSource from '../../../../src/Schema/Navigation.php?raw'
import { MENU_ICONS } from './icons'
import {
  canonical,
  canPlace,
  completeMenu,
  deleteItem,
  editEntry,
  entryIcon,
  entryLabel,
  isCurrentEntry,
  isPlainLabel,
  isSafeUrl,
  keyAtError,
  keyOf,
  moveTo,
  newItemId,
  placeOf,
  putItem,
  removeKey,
  sameMenu,
  siblingsOf,
  visibleMenu,
  withFormsEntry,
  type Navigation,
} from './menu'

const NEWS = 'm_news00000000'
const PAGES = 'm_page00000000'
const HOME = 'm_home00000000'
const MODELS = [HOME, NEWS, PAGES]
const EVERYTHING = { models: null, locales: null, forms: null }

function menu(): Navigation {
  return {
    items: [
      {
        id: 'n_blog00000000',
        kind: 'folder',
        label: 'Blog',
        icon: 'newspaper',
        collapsed: true,
        roles: ['editor'],
        items: [
          { kind: 'model', model: NEWS },
          { id: 'n_site00000000', kind: 'link', label: 'Site', url: 'https://example.com/' },
        ],
      },
      { kind: 'model', model: HOME },
      { id: 'n_media0000000', kind: 'link', label: 'Media', url: '/media', roles: ['developer'] },
      { kind: 'media' },
      { kind: 'model', model: PAGES },
    ],
  }
}

const keys = (navigation: Navigation): string[] => navigation.items.map(keyOf)

describe('menu places', () => {
  it('finds where an entry sits and what it moves among', () => {
    expect(placeOf(menu(), NEWS)).toEqual({ kind: 'folder', id: 'n_blog00000000' })
    expect(placeOf(menu(), HOME)).toEqual({ kind: 'top' })
    expect(placeOf(menu(), 'media')).toEqual({ kind: 'top' })
    expect(placeOf({ items: [], hidden: [PAGES] }, PAGES)).toEqual({ kind: 'hidden' })
    expect(placeOf({ items: [] }, PAGES)).toBeUndefined()
    expect(siblingsOf(menu(), NEWS)).toEqual([NEWS, 'n_site00000000'])
    expect(siblingsOf({ items: [], hidden: [PAGES] }, PAGES)).toEqual([])
  })

  it('adds the media library first and the models it leaves out at the end', () => {
    expect(keys(completeMenu({ items: [{ kind: 'model', model: NEWS }] }, MODELS))).toEqual([
      'media',
      NEWS,
      HOME,
      PAGES,
    ])
    expect(completeMenu(menu(), MODELS)).toEqual(menu())
    expect(keys(completeMenu({ items: [], hidden: ['media', HOME] }, MODELS))).toEqual([
      NEWS,
      PAGES,
    ])
  })

  it('shows the forms after the media library, or first, unless the menu places or hides them', () => {
    expect(keys(withFormsEntry(menu()))).toEqual([
      'n_blog00000000',
      HOME,
      'n_media0000000',
      'media',
      'forms',
      PAGES,
    ])
    expect(keys(withFormsEntry({ items: [{ kind: 'model', model: NEWS }] }))).toEqual([
      'forms',
      NEWS,
    ])
    expect(keys(withFormsEntry({ items: [], hidden: ['media'] }))).toEqual(['forms'])

    const placed: Navigation = { items: [{ kind: 'model', model: NEWS }, { kind: 'forms' }] }
    const hidden: Navigation = { items: [{ kind: 'media' }], hidden: ['forms'] }

    expect(withFormsEntry(placed)).toBe(placed)
    expect(withFormsEntry(hidden)).toBe(hidden)
    // The server does not add the forms: completing a menu leaves them out.
    expect(keys(completeMenu({ items: [] }, []))).toEqual(['media'])
  })

  it('keeps folders at the top and links in the menu', () => {
    const folder = { kind: 'folder', id: 'n_blog00000000' } as const

    expect(canPlace(menu(), 'n_blog00000000', folder)).toBe(false)
    expect(canPlace(menu(), 'n_media0000000', folder)).toBe(true)
    expect(canPlace(menu(), 'n_media0000000', { kind: 'hidden' })).toBe(false)
    expect(canPlace(menu(), PAGES, folder)).toBe(true)
    expect(canPlace(menu(), PAGES, { kind: 'folder', id: 'n_media0000000' })).toBe(false)
    expect(canPlace(menu(), 'media', folder)).toBe(true)
    expect(canPlace(menu(), 'media', { kind: 'hidden' })).toBe(true)
    expect(canPlace(menu(), 'forms', folder)).toBe(true)
    expect(canPlace(menu(), 'forms', { kind: 'hidden' })).toBe(true)
    expect(placeOf(moveTo(menu(), 'forms', folder, 0), 'forms')).toEqual(folder)
    expect(moveTo(menu(), 'forms', { kind: 'hidden' }, 0).hidden).toEqual(['forms'])
  })
})

describe('moving entries', () => {
  it('moves a model and the media library into a folder, then hides them and brings them back', () => {
    const placed = moveTo(
      moveTo(menu(), PAGES, { kind: 'folder', id: 'n_blog00000000' }, 0),
      'media',
      { kind: 'folder', id: 'n_blog00000000' },
      Infinity,
    )
    const folder = placed.items[0]

    expect(folder?.kind === 'folder' && folder.items.map((item) => item.kind)).toEqual([
      'model',
      'model',
      'link',
      'media',
    ])

    const hidden = moveTo(
      moveTo(placed, PAGES, { kind: 'hidden' }, 0),
      'media',
      { kind: 'hidden' },
      0,
    )

    expect(hidden.hidden).toEqual(['media', PAGES])
    expect(placeOf(hidden, 'media')).toEqual({ kind: 'hidden' })
    expect(placeOf(moveTo(hidden, 'media', { kind: 'top' }, 0), 'media')).toEqual({ kind: 'top' })
  })

  it('reorders among siblings and refuses moves that do not fit', () => {
    const moved = moveTo(menu(), 'n_media0000000', { kind: 'top' }, 0)

    expect(keys(moved)).toEqual(['n_media0000000', 'n_blog00000000', HOME, 'media', PAGES])
    expect(moveTo(menu(), 'n_blog00000000', { kind: 'hidden' }, 0)).toEqual(menu())
  })

  it('deletes a folder with its links and moves its models to the end of the menu', () => {
    expect(keys(deleteItem(menu(), 'n_blog00000000'))).toEqual([
      HOME,
      'n_media0000000',
      'media',
      PAGES,
      NEWS,
    ])
    expect(keys(deleteItem(menu(), 'n_media0000000'))).toEqual([
      'n_blog00000000',
      HOME,
      'media',
      PAGES,
    ])
    expect(keys(removeKey(menu(), 'n_blog00000000'))).toEqual([
      HOME,
      'n_media0000000',
      'media',
      PAGES,
    ])
  })

  it('adds a folder or link, or replaces one and keeps a folder’s entries', () => {
    const added = putItem(menu(), {
      id: 'n_new000000000',
      kind: 'link',
      label: 'New',
      url: '/',
    })
    const renamed = putItem(menu(), {
      id: 'n_blog00000000',
      kind: 'folder',
      label: 'News',
      collapsed: false,
      items: [],
    })
    const relinked = putItem(menu(), {
      id: 'n_site00000000',
      kind: 'link',
      label: 'Website',
      url: 'https://example.org/',
    })

    expect(added.items.at(-1)).toMatchObject({ id: 'n_new000000000' })
    expect(renamed.items[0]).toMatchObject({ label: 'News', items: [{ model: NEWS }, {}] })
    expect(relinked.items[0]).toMatchObject({ items: [{}, { label: 'Website' }] })
  })
})

describe('entry labels and icons', () => {
  const look = (label: string, icon = '') => ({ label, icon })

  it('names a model or the media library in the menu, and goes back to its own name', () => {
    const edited = editEntry(editEntry(menu(), NEWS, look('  Articles ')), 'media', look('Images'))

    expect(entryLabel(edited, NEWS)).toBe('Articles')
    expect(entryLabel(edited, 'media')).toBe('Images')
    expect(entryLabel(edited, HOME)).toBeUndefined()
    expect(entryLabel(editEntry(edited, NEWS, look(' ')), NEWS)).toBeUndefined()
    expect(entryLabel(menu(), NEWS)).toBeUndefined()
  })

  it('gives an entry an icon of its own, and goes back to its kind’s', () => {
    const edited = editEntry(menu(), HOME, look('', 'house'))

    expect(entryIcon(edited, HOME)).toBe('house')
    expect(entryLabel(edited, HOME)).toBeUndefined()
    expect(entryIcon(editEntry(edited, HOME, look('')), HOME)).toBeUndefined()
    expect(entryIcon(menu(), HOME)).toBeUndefined()
  })

  it('never edits a folder or a link, nor changes the menu it is given', () => {
    const before = menu()

    expect(editEntry(before, 'n_blog00000000', look('Journal', 'star'))).toEqual(menu())
    expect(editEntry(before, NEWS, look('Articles'))).not.toEqual(before)
    expect(before).toEqual(menu())
  })

  it('keeps them when the entry moves within the menu, and drops them in Hidden', () => {
    const edited = editEntry(menu(), NEWS, look('Articles', 'newspaper'))
    const moved = moveTo(edited, NEWS, { kind: 'top' }, 0)
    const hidden = moveTo(edited, NEWS, { kind: 'hidden' }, 0)

    expect([entryLabel(moved, NEWS), entryIcon(moved, NEWS)]).toEqual(['Articles', 'newspaper'])
    expect([entryLabel(hidden, NEWS), entryIcon(hidden, NEWS)]).toEqual([undefined, undefined])
  })

  it('names the forms and gives them an icon like the media library', () => {
    const edited = editEntry(withFormsEntry(menu()), 'forms', look(' Inbox ', 'mail'))

    expect([entryLabel(edited, 'forms'), entryIcon(edited, 'forms')]).toEqual(['Inbox', 'mail'])
    expect(canonical(edited).items[4]).toEqual({ kind: 'forms', label: 'Inbox', icon: 'mail' })
    expect(canonical({ items: [{ kind: 'forms', label: '', icon: '' }] })).toEqual({
      items: [{ kind: 'forms' }],
    })
  })

  it('saves them only when set', () => {
    const edited = editEntry(menu(), HOME, look('Home page', 'house'))

    expect(canonical(edited).items[1]).toEqual({
      kind: 'model',
      model: HOME,
      label: 'Home page',
      icon: 'house',
    })
    expect(canonical({ items: [{ kind: 'media', label: '', icon: '' }] })).toEqual({
      items: [{ kind: 'media' }],
    })
    expect(sameMenu(edited, menu())).toBe(false)
  })

  it('shows them to those who see the entry', () => {
    const edited = editEntry(menu(), HOME, look('Home page', 'house'))
    const viewer = { id: 'editor', permissions: ['content.manage'], scope: EVERYTHING }

    expect(entryLabel(visibleMenu(edited, viewer), HOME)).toBe('Home page')
    expect(entryIcon(visibleMenu(edited, viewer), HOME)).toBe('house')
  })
})

describe('saving', () => {
  it('compares menus in the form the server stores', () => {
    const tidy: Navigation = {
      items: [
        { id: 'n_f00000000000', kind: 'folder', label: 'F', collapsed: false, items: [] },
        { id: 'n_l00000000000', kind: 'link', label: 'L', url: '/', roles: [] },
      ],
      hidden: [],
    }

    expect(canonical(tidy)).toEqual({
      items: [
        { id: 'n_f00000000000', kind: 'folder', label: 'F', collapsed: false, items: [] },
        { id: 'n_l00000000000', kind: 'link', label: 'L', url: '/' },
      ],
    })
    expect(sameMenu(tidy, canonical(tidy))).toBe(true)
    expect(sameMenu(tidy, menu())).toBe(false)
  })

  it('finds the entry a server error names', () => {
    const navigation = { ...menu(), hidden: [PAGES] }

    expect(keyAtError(navigation, 'items.0.items.1.url')).toBe('n_site00000000')
    expect(keyAtError(navigation, 'items.1.model')).toBe(HOME)
    expect(keyAtError(navigation, 'items.0')).toBe('n_blog00000000')
    expect(keyAtError(navigation, 'hidden.0')).toBe(PAGES)
    expect(keyAtError(navigation, 'items.9.label')).toBeUndefined()
    expect(keyAtError(navigation, 'items')).toBeUndefined()
  })

  it('makes IDs the server accepts', () => {
    expect(newItemId()).toMatch(/^n_[a-z0-9]{12}$/)
  })

  it.each([
    ['https://example.com/preview?draft=1', true],
    ['/content/news', true],
    ['javascript:alert(1)', false],
    ['//evil.example', false],
    ['/\\evil.example', false],
    ['https://', false],
    ['content/news', false],
    ['/media\u202e', false],
    ['JavaScript:alert(1)', false],
    ['java\tscript:alert(1)', false],
    ['\tjavascript:alert(1)', false],
    ['/\t/evil.example', false],
    ['https:\\\\evil.example', false],
    ['/%2F%2Fevil.example', true],
  ])('accepts %s as a link: %s', (url, safe) => {
    expect(isSafeUrl(url)).toBe(safe)
  })

  it('refuses labels with control or direction characters', () => {
    expect(isPlainLabel('Blog')).toBe(true)
    expect(isPlainLabel('Blog\u202e')).toBe(false)
    expect(isPlainLabel('Blog\nNews')).toBe(false)
  })

  it('offers the icons the server accepts, in the same order', () => {
    const list = /ICONS = \[([^\]]*)\]/.exec(navigationSource)?.[1] ?? ''
    const server = [...list.matchAll(/'([a-z-]+)'/g)].map((match) => match[1])

    expect(Object.keys(MENU_ICONS)).toEqual(server)
  })
})

describe('the current page', () => {
  it('marks the entry that opens it', () => {
    const apiKeyOf = (id: string) => (id === NEWS ? 'news' : undefined)
    const record = { name: 'record', path: '/content/news/1', model: 'news' }

    expect(isCurrentEntry({ kind: 'model', model: NEWS }, record, apiKeyOf)).toBe(true)
    expect(isCurrentEntry({ kind: 'model', model: PAGES }, record, apiKeyOf)).toBe(false)
    expect(isCurrentEntry({ kind: 'media' }, { name: 'media', path: '/media' }, apiKeyOf)).toBe(
      true,
    )
    expect(
      isCurrentEntry(
        { id: 'n_l00000000000', kind: 'link', label: 'L', url: '/media' },
        { name: 'media', path: '/media' },
        apiKeyOf,
      ),
    ).toBe(true)
    const formsRoutes = ['pro-forms', 'pro-form']
    expect(
      isCurrentEntry(
        { kind: 'forms' },
        { name: 'pro-form', path: '/forms/x' },
        apiKeyOf,
        formsRoutes,
      ),
    ).toBe(true)
    expect(
      isCurrentEntry({ kind: 'forms' }, { name: 'media', path: '/media' }, apiKeyOf, formsRoutes),
    ).toBe(false)
    expect(isCurrentEntry({ kind: 'forms' }, { name: 'pro-forms', path: '/forms' }, apiKeyOf)).toBe(
      false,
    )
    expect(
      isCurrentEntry(
        { id: 'n_l00000000000', kind: 'link', label: 'L', url: 'https://example.com/' },
        { name: 'media', path: 'https://example.com/' },
        apiKeyOf,
      ),
    ).toBe(false)
  })
})

describe('the menu each role sees', () => {
  it('shows folders and links to their roles, models to those who read them, and the media library to those who may open it', () => {
    const editor = { id: 'editor', permissions: ['content.manage'], scope: EVERYTHING }
    const pagesReader = {
      id: 'readers',
      permissions: ['content.manage'],
      scope: {
        models: [{ modelId: PAGES, actions: ['read' as const] }],
        locales: null,
        forms: null,
      },
    }

    expect(visibleMenu(menu(), editor)).toEqual({
      items: [
        {
          id: 'n_blog00000000',
          kind: 'folder',
          label: 'Blog',
          icon: 'newspaper',
          collapsed: true,
          items: [
            { kind: 'model', model: NEWS },
            { id: 'n_site00000000', kind: 'link', label: 'Site', url: 'https://example.com/' },
          ],
        },
        { kind: 'model', model: HOME },
        { kind: 'media' },
        { kind: 'model', model: PAGES },
      ],
    })
    expect(visibleMenu(menu(), pagesReader)).toEqual({
      items: [{ kind: 'media' }, { kind: 'model', model: PAGES }],
    })
    // News sits in a folder for editors: it is not in a developer's menu.
    const developer = { id: 'developer', permissions: ['content.manage'], scope: EVERYTHING }
    expect(keys({ items: visibleMenu(menu(), developer).items })).toEqual([
      HOME,
      'n_media0000000',
      'media',
      PAGES,
    ])
    expect(visibleMenu(menu(), { id: 'admin', permissions: [], scope: EVERYTHING }).items).toEqual(
      [],
    )
  })

  it('shows the forms to those who manage them, with content or without', () => {
    const withForms = withFormsEntry(menu())
    const formsOnly = { id: 'inbox', permissions: ['forms.manage'], scope: EVERYTHING }
    const editor = { id: 'editor', permissions: ['content.manage'], scope: EVERYTHING }

    expect(visibleMenu(withForms, formsOnly).items).toEqual([{ kind: 'forms' }])
    expect(keys({ items: visibleMenu(withForms, editor).items })).not.toContain('forms')
  })
})
