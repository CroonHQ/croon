import { describe, expect, it } from 'vitest'
import { describeRole, languageNames, roleDescription } from './describe'

const MODELS = [
  { id: 'm_news', label: 'News' },
  { id: 'm_pages', label: 'Pages' },
]
const LOCALES = [
  { code: 'ca', name: 'Català' },
  { code: 'en', name: 'English' },
]

describe('describeRole', () => {
  it('names the models, actions, languages, and other permissions', () => {
    expect(
      describeRole(
        {
          permissions: ['content.manage', 'tokens.manage'],
          scope: {
            models: [
              { modelId: 'm_news', actions: ['read', 'edit'] },
              { modelId: 'm_pages', actions: ['read', 'edit'] },
            ],
            locales: ['en'],
            forms: null,
          },
        },
        MODELS,
        LOCALES,
      ),
    ).toEqual([
      'News and Pages: read and edit.',
      'Edits English only; other languages and shared fields are read-only.',
      'Also: API tokens.',
    ])
  })

  it('says when a role reaches everything, or nothing', () => {
    expect(
      describeRole(
        { permissions: ['content.manage'], scope: { models: null, locales: null, forms: null } },
        MODELS,
        LOCALES,
      ),
    ).toEqual(['Every model, every action.', 'Edits every language.'])
    expect(
      describeRole(
        { permissions: [], scope: { models: null, locales: null, forms: null } },
        MODELS,
        LOCALES,
      ),
    ).toEqual(['Nothing yet: choose what this role may do.'])
  })
})

describe('languageNames', () => {
  it('names languages as the project does, and keeps the code of one it no longer has', () => {
    expect(languageNames(['ca', 'en'], LOCALES)).toBe('Català and English')
    expect(languageNames(['fr'], LOCALES)).toBe('fr')
  })
})

describe('roleDescription', () => {
  it('translates a built-in role and keeps a custom role’s own words', () => {
    expect(roleDescription({ id: 'editor', builtIn: true, description: '' })).toMatch(
      /^Writes the content/,
    )
    expect(roleDescription({ id: 'r_docs', builtIn: false, description: 'Docs team' })).toBe(
      'Docs team',
    )
  })
})

describe('permissions only a package gives a use to', () => {
  const writers = {
    permissions: ['ai.use', 'project.note'],
    scope: { models: null, locales: null, forms: null },
  }

  it('are not named without a package that registers them, as in Community', () => {
    expect(describeRole(writers, MODELS, LOCALES)).toEqual(['Dashboard note.'])
  })

  it('are named once a package registers them, as Pro does AI', () => {
    expect(describeRole(writers, MODELS, LOCALES, ['ai.use'])).toEqual(['AI and Dashboard note.'])
  })
})
