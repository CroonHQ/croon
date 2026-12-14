import { describe, expect, it } from 'vitest'
import {
  actionCoverage,
  allows,
  CUSTOM_ROLE_PERMISSIONS,
  offeredPermissions,
  editsLocale,
  grantableRoles,
  summarize,
  toggleAction,
  withAction,
  withActionForAll,
} from './access'

const ORDER = ['m_news', 'm_pages', 'm_people']

describe('allows', () => {
  it('reaches every model without a list, and only listed actions with one', () => {
    const scope = {
      models: [{ modelId: 'm_news', actions: ['read' as const, 'edit' as const] }],
      locales: null,
      forms: null,
    }

    expect(allows({ models: null, locales: null, forms: null }, 'm_any', 'delete')).toBe(true)
    expect(allows(scope, 'm_news', 'edit')).toBe(true)
    expect(allows(scope, 'm_news', 'publish')).toBe(false)
    expect(allows(scope, 'm_pages', 'read')).toBe(false)
  })
})

describe('editsLocale', () => {
  it('edits shared values only with every language', () => {
    const scope = { models: null, locales: ['en'], forms: null }

    expect(editsLocale(scope, 'en')).toBe(true)
    expect(editsLocale(scope, 'ca')).toBe(false)
    expect(editsLocale(scope, null)).toBe(false)
    expect(editsLocale({ models: null, locales: null, forms: null }, null)).toBe(true)
  })
})

describe('toggleAction', () => {
  it('adds reading with any action and removes everything without it', () => {
    expect(toggleAction([], 'publish', true)).toEqual(['read', 'publish'])
    expect(toggleAction(['read', 'publish'], 'edit', true)).toEqual(['read', 'edit', 'publish'])
    expect(toggleAction(['read', 'edit'], 'edit', false)).toEqual(['read'])
    expect(toggleAction(['read', 'edit'], 'read', false)).toEqual([])
  })
})

describe('the scope matrix', () => {
  it('switches one cell, keeping models in the project order', () => {
    const scope = withAction([], 'm_people', 'edit', true, ORDER)

    expect(withAction(scope, 'm_news', 'read', true, ORDER)).toEqual([
      { modelId: 'm_news', actions: ['read'] },
      { modelId: 'm_people', actions: ['read', 'edit'] },
    ])
    expect(withAction(scope, 'm_people', 'read', false, ORDER)).toEqual([])
  })

  it('switches a column for every model and tells how much of it is on', () => {
    const all = withActionForAll([], 'create', true, ORDER)

    expect(all.map((entry) => entry.actions)).toEqual([
      ['read', 'create'],
      ['read', 'create'],
      ['read', 'create'],
    ])
    expect(actionCoverage(all, 'create', ORDER)).toBe('all')
    expect(actionCoverage(withAction(all, 'm_news', 'create', false, ORDER), 'create', ORDER)).toBe(
      'some',
    )
    expect(actionCoverage(all, 'delete', ORDER)).toBe('none')
    expect(withActionForAll(all, 'read', false, ORDER)).toEqual([])
  })

  it('switches a column for every model, keeping the matrix order', () => {
    const order = ['m_news', 'm_pages']
    const edited = withActionForAll([], 'edit', true, order)

    expect(edited).toEqual([
      { modelId: 'm_news', actions: ['read', 'edit'] },
      { modelId: 'm_pages', actions: ['read', 'edit'] },
    ])
    expect(actionCoverage(edited, 'edit', order)).toBe('all')
    expect(actionCoverage(edited, 'delete', order)).toBe('none')
  })
})

describe('summarize', () => {
  it('counts the models of each action and keeps other permissions apart', () => {
    expect(
      summarize({
        permissions: ['content.manage', 'tokens.manage'],
        scope: {
          models: [
            { modelId: 'm_news', actions: ['read', 'edit'] },
            { modelId: 'm_pages', actions: ['read'] },
          ],
          locales: ['en'],
          forms: null,
        },
      }),
    ).toEqual({
      permissions: ['tokens.manage'],
      content: { models: 2, actions: { read: 2, edit: 1 } },
      locales: ['en'],
    })
  })

  it('has no content without the content permission', () => {
    expect(
      summarize({
        permissions: ['schema.manage'],
        scope: { models: null, locales: null, forms: null },
      }),
    ).toEqual({ permissions: ['schema.manage'], content: null, locales: null })
  })
})

describe('the permissions the role editor offers', () => {
  it('leaves AI out without a package that registers it, and Forms without forms', () => {
    expect(offeredPermissions([], false)).not.toContain('ai.use')
    expect(offeredPermissions([], false)).not.toContain('forms.manage')
    expect(offeredPermissions(['ai.use'], true)).toEqual([...CUSTOM_ROLE_PERMISSIONS])
    expect(
      summarize({
        permissions: ['ai.use', 'tokens.manage'],
        scope: { models: null, locales: null, forms: null },
      }).permissions,
    ).toEqual(['tokens.manage'])
  })
})

describe('grantableRoles', () => {
  const roles = [
    { id: 'admin', grantable: true },
    { id: 'editor', grantable: true },
    { id: 'r1', grantable: true },
    { id: 'developer', grantable: false },
  ]

  it('offers the roles the person may hand out with a team', () => {
    expect(grantableRoles(roles, true).map((role) => role.id)).toEqual(['admin', 'editor', 'r1'])
  })

  it('offers only the administrator’s role without a team', () => {
    expect(grantableRoles(roles, false).map((role) => role.id)).toEqual(['admin'])
  })
})
