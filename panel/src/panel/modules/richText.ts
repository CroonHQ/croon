import * as codeBlock from '@tiptap/extension-code-block'
import * as link from '@tiptap/extension-link'
import * as state from '@tiptap/pm/state'
import * as starterKit from '@tiptap/starter-kit'
import * as tiptapVue from '@tiptap/vue-3'
import type { RICH_TEXT_PACKAGES } from './sharedNames'

/**
 * The rich text editor's packages, by name, as the panel's own editors use
 * them: loaded only when a module that edits rich text asks for them, and
 * in the chunk the panel's editors share, so there is one copy.
 */
export const richTextPackages: Record<(typeof RICH_TEXT_PACKAGES)[number], object> = {
  '@tiptap/vue-3': tiptapVue,
  '@tiptap/starter-kit': starterKit,
  '@tiptap/extension-link': link,
  '@tiptap/extension-code-block': codeBlock,
  '@tiptap/pm/state': state,
}
