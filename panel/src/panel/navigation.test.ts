import { describe, expect, it } from 'vitest'
import {
  allowsAny,
  isCurrent,
  navEntry,
  navGroups,
  navParent,
  visibleGroups,
  visibleTabs,
} from './navigation'
import { registries, screenTabs } from './registries'
import { createPanelRouter, movedTabScreen } from './router'

const router = createPanelRouter()

const names = (groups: ReturnType<typeof visibleGroups>) =>
  groups.map((group) => [group.name, group.items.map((item) => item.route)])

const areas = (groups: ReturnType<typeof visibleGroups>) =>
  groups.map((group) => [group.name, group.area])

describe('navigation', () => {
  it('shows every group to admins, in order', () => {
    expect(names(visibleGroups(() => true))).toEqual([
      ['development', ['models', 'blocks', 'menu', 'schema-changes', 'samples']],
      ['settings', ['project', 'languages', 'seo', 'team']],
      ['connections', ['email', 'integrations']],
      ['system', ['backups', 'packages', 'updates']],
    ])
  })

  it('puts Development in the Schema area, and Settings, Connections, and System in the Settings area', () => {
    expect(areas(visibleGroups(() => true))).toEqual([
      ['development', 'schema'],
      ['settings', 'settings'],
      ['connections', 'settings'],
      ['system', 'settings'],
    ])
  })

  it('shows only the items a permission opens, and leaves out empty groups', () => {
    const developer = ['schema.manage', 'tokens.manage']

    expect(names(visibleGroups((permission) => developer.includes(permission)))).toEqual([
      ['development', ['models', 'blocks', 'menu', 'schema-changes', 'samples']],
      ['settings', ['languages']],
      ['connections', ['integrations']],
      ['system', ['packages']],
    ])
    expect(visibleGroups(() => false)).toEqual([])
  })

  it('leaves out an item its route says has nothing to show', () => {
    const settings = visibleGroups(
      () => true,
      (route) => route !== 'team',
    ).find((group) => group.name === 'settings')

    expect(settings?.items.map((item) => item.route)).not.toContain('team')
    expect(settings?.items.map((item) => item.route)).toContain('languages')
  })

  it('shows a screen with tabs to anyone who has one of them, on the first they may use', () => {
    const tokensOnly = (permission: string) => permission === 'tokens.manage'

    expect(visibleTabs(screenTabs('integrations'), () => true)).toEqual([
      'deploys',
      'previews',
      'webhooks',
      'sync',
      'scheduler',
      'tokens',
      'agents',
      'connect',
    ])
    expect(visibleTabs(screenTabs('integrations'), tokensOnly)).toEqual([
      'tokens',
      'agents',
      'connect',
    ])
    expect(visibleTabs(screenTabs('team'), () => true)).toEqual(['users'])
    expect(visibleTabs(screenTabs('project'), () => true)).toEqual(['appearance', 'limits'])
    expect(visibleTabs(screenTabs('updates'), () => true)).toEqual(['croon', 'pro'])
    expect(allowsAny(['project.manage', 'tokens.manage'], tokensOnly)).toBe(true)
    expect(allowsAny('project.manage', tokensOnly)).toBe(false)
  })

  it('finds the group and item of a screen, not of the screens below it', () => {
    expect(navEntry('backups')?.group.name).toBe('system')
    expect(navEntry('integrations')?.group.name).toBe('connections')
    expect(navEntry('team')?.group.name).toBe('settings')
    expect(navEntry('seo')?.item.label).toBe('panel.nav.seo')
    expect(navEntry('model')).toBeUndefined()
    expect(navEntry('dashboard')).toBeUndefined()
  })

  it('marks an item current on its screen and the screens below it', () => {
    const models = navEntry('models')?.item

    if (!models) throw new Error('Models is missing.')

    expect(isCurrent(models, 'models')).toBe(true)
    expect(isCurrent(models, 'model')).toBe(true)
    expect(isCurrent(models, 'project')).toBe(false)
  })

  it('asks for the permission each route asks for, and a tabbed screen for its tabs’ permissions', () => {
    for (const item of navGroups().flatMap((group) => group.items)) {
      if (item.tabs) {
        const permissions = [...new Set(item.tabs.map((tab) => tab.permission))]

        expect(typeof item.permission === 'string' ? [item.permission] : item.permission).toEqual(
          permissions,
        )
      }

      for (const route of [item.route, ...(item.below ?? [])]) {
        expect(router.hasRoute(route), route).toBe(true)
        expect(
          router.getRoutes().find((record) => record.name === route)?.meta.permission,
          route,
        ).toEqual(item.permission)
      }
    }
  })

  it('sends the addresses of the screens gathered as tabs to their tab', () => {
    // Where an old address leads: its route's redirect, as the router follows it.
    const tabOf = (address: string) => {
      const from = router.resolve(address)
      const redirect = from.matched[0]?.redirect
      const to = { ...from, name: from.name ?? undefined }
      const target = typeof redirect === 'function' ? redirect(to, to) : redirect

      if (typeof target !== 'object' || !('name' in target)) throw new Error(address)

      const params = 'params' in target ? target.params : undefined
      const query = 'query' in target ? target.query : undefined

      return [target.name, query?.tab, params?.id]
    }

    expect(tabOf('/webhooks')).toEqual(['integrations', 'webhooks', undefined])
    expect(tabOf('/webhooks?tab=deliveries')).toEqual(['integrations', 'webhooks', undefined])
    expect(tabOf('/webhooks?tab=sync')).toEqual(['integrations', 'sync', undefined])
    expect(tabOf('/tokens')).toEqual(['integrations', 'tokens', undefined])
    expect(tabOf('/users')).toEqual(['team', 'users', undefined])
    expect(tabOf('/pro')).toEqual(['updates', 'pro', undefined])
  })

  it('sends General’s old Email tab to Settings › Email, and only that tab', () => {
    expect(movedTabScreen(router.resolve('/project?tab=email'))).toBe('email')
    expect(movedTabScreen(router.resolve('/project?tab=limits'))).toBeNull()
    expect(movedTabScreen(router.resolve('/project'))).toBeNull()
    expect(movedTabScreen(router.resolve('/seo?tab=email'))).toBeNull()
    expect(router.resolve('/email').name).toBe('email')
  })

  // Last: what it registers stays for the rest of this file.
  it('lists a screen and a tab a package registers after the core’s', () => {
    const page = { render: () => null }
    registries.screens.add({
      route: {
        path: '/license',
        name: 'license',
        component: page,
        meta: { permission: 'project.manage' },
      },
      nav: { group: 'system', label: 'acme.nav.license', icon: page },
    })
    registries.tabs.add({
      screen: 'integrations',
      value: 'ai',
      permission: 'tokens.manage',
      label: 'panel.ai',
      component: page,
    })

    expect(names(visibleGroups(() => true)).at(-1)).toEqual([
      'system',
      ['backups', 'packages', 'updates', 'license'],
    ])
    expect(
      visibleTabs(screenTabs('integrations'), (permission) => permission === 'tokens.manage'),
    ).toEqual(['tokens', 'agents', 'connect', 'ai'])
    // A package's screen below a core one, as Pro's role editor below Team.
    registries.screens.add({
      route: { path: '/team/roles/new', name: 'role-new', component: page },
      below: 'team',
    })
    const team = navEntry('team')?.item

    expect(team && isCurrent(team, 'role-new')).toBe(true)
    expect(navParent('role-new')?.item.route).toBe('team')
    expect(() =>
      registries.tabs.add({
        screen: 'team',
        value: 'users',
        permission: 'users.manage',
        label: 'x',
        component: page,
      }),
    ).toThrow('Tab "team:users" is registered twice.')
  })
})
