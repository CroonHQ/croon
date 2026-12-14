import { readonly, shallowRef } from 'vue'
import { api, operation } from '../../shared/api'
import { forgetPreviews } from '../content/recordPreviews'
import { forgetPreviewSettings } from '../previews/usePreviews'
import { allows, allowsForm, editsLocale, type ContentAction, type ContentScope } from './access'

export interface Actor {
  type: 'user' | 'token'
  id: string
  name: string
  /** A person's email; null for API tokens. */
  email: string | null
  /** A built-in role (`admin`, `developer`, `editor`) or a custom role's ID. */
  role: string
  readOnly: boolean
  permissions: string[]
  scope: ContentScope
}

const actor = shallowRef<Actor | null>(null)

/**
 * The signed-in person, shared by the whole panel. The server decides what
 * they may do; the panel only hides what they could not use anyway.
 */
export function useSession() {
  /**
   * Loads the current session; resolves to null when nobody is signed in or
   * the server cannot tell, so the panel falls back to the sign-in screen.
   */
  async function load(): Promise<Actor | null> {
    try {
      actor.value = await operation<Actor>('me.get')
    } catch {
      actor.value = null
    }

    return actor.value
  }

  /** Signs in with what the server answered, such as after accepting an invitation. */
  function start(next: Actor): void {
    actor.value = next
  }

  async function signIn(email: string, password: string): Promise<void> {
    actor.value = await api<Actor>('/auth/login', {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    })
  }

  async function signOut(): Promise<void> {
    try {
      await api<undefined>('/auth/logout', { method: 'POST' })
    } finally {
      actor.value = null
      forgetPreviews()
      forgetPreviewSettings()
    }
  }

  /** Forgets a session the server no longer recognizes. */
  function forget(): void {
    actor.value = null
    forgetPreviews()
    forgetPreviewSettings()
  }

  function can(permission: string): boolean {
    return actor.value?.permissions.includes(permission) ?? false
  }

  /** Whether the person may take `action` on the records of a model. */
  function canContent(modelId: string, action: ContentAction): boolean {
    return (
      can('content.manage') && actor.value !== null && allows(actor.value.scope, modelId, action)
    )
  }

  /** Whether `action` (reading or deleting) may be taken on a form's submissions. */
  function canForm(formId: string, action: ContentAction): boolean {
    return (
      can('forms.manage') && actor.value !== null && allowsForm(actor.value.scope, formId, action)
    )
  }

  /** Whether values in `locale` may change; `null` for values shared by every language. */
  function canEditLocale(locale: string | null): boolean {
    return actor.value !== null && editsLocale(actor.value.scope, locale)
  }

  return {
    actor: readonly(actor),
    load,
    start,
    signIn,
    signOut,
    forget,
    can,
    canContent,
    canForm,
    canEditLocale,
  }
}
