import { describe, expect, it, vi } from 'vitest'
import { createPanelRouter } from './router'

// An admin signed in, with the schema and preferences loaded: the guard's
// other checks pass, so what is tested is where it sends a moved tab.
vi.mock('./auth/session', () => ({
  useSession: () => ({
    actor: { value: { type: 'user' } },
    load: async () => ({ type: 'user' }),
    can: () => true,
    canContent: () => true,
  }),
}))
vi.mock('./schema/useSchema', () => ({
  useSchema: () => ({
    schema: { value: {} },
    load: async () => undefined,
    modelByApiKey: () => null,
  }),
}))
vi.mock('./preferences/usePreferences', () => ({
  usePreferences: () => ({ loaded: () => true, load: async () => undefined }),
}))

describe('the panel’s router', () => {
  it('opens Settings › Email from General’s old Email tab, entering General or already on it', async () => {
    const router = createPanelRouter()

    await router.push('/project?tab=email')
    expect(router.currentRoute.value.name).toBe('email')

    await router.push('/project')
    expect(router.currentRoute.value.name).toBe('project')

    // Only the query changes: no route is entered, and the guard still sends it on.
    await router.push({ name: 'project', query: { tab: 'email' } })
    expect(router.currentRoute.value.name).toBe('email')
  })
})
