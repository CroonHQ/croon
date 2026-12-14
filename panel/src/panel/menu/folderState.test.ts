import { afterEach, describe, expect, it } from 'vitest'
import { useFolderState } from './folderState'

describe('useFolderState', () => {
  afterEach(() => localStorage.clear())

  it('follows the menu until the person opens or closes a folder, and remembers it', () => {
    const folders = useFolderState('croon.menuFolders.ada')

    expect(folders.isOpen('n_blog00000000', true)).toBe(false)
    expect(folders.isOpen('n_shop00000000', false)).toBe(true)

    folders.toggle('n_blog00000000', true)

    expect(folders.isOpen('n_blog00000000', true)).toBe(true)
    expect(useFolderState('croon.menuFolders.ada').isOpen('n_blog00000000', true)).toBe(true)
    expect(useFolderState('croon.menuFolders.grace').isOpen('n_blog00000000', true)).toBe(false)
  })

  it('keeps a preview’s folders for the visit only and ignores broken storage', () => {
    localStorage.setItem('croon.menuFolders.ada', '[1, 2]')

    expect(useFolderState('croon.menuFolders.ada').state.value).toEqual({})

    const preview = useFolderState(null)
    preview.toggle('n_blog00000000', false)

    expect(preview.isOpen('n_blog00000000', false)).toBe(false)
    expect(localStorage.length).toBe(1)
  })
})
