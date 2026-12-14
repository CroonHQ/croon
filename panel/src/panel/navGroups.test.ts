import { ClipboardList, Receipt, RotateCcw, Undo2 } from '@lucide/vue'
import { describe, expect, it } from 'vitest'
import { navEntry, navGroups, navParent, visibleGroups } from './navigation'
import { registries } from './registries'

// A package adds a group of its own to the Schema area, before Development, and one with no area.
registries.navGroups.add({
  name: 'shop',
  label: 'acme.nav.shop',
  area: 'schema',
  before: 'development',
})
registries.navGroups.add({ name: 'labs', label: 'acme.nav.labs' })
registries.screens.add({
  route: {
    path: '/orders',
    name: 'orders',
    component: {},
    meta: { permission: 'content.manage' },
  },
  nav: { group: 'shop', label: 'acme.nav.orders', icon: ClipboardList, below: ['order'] },
})

// Screens placed in the group by `nav.after`: one after Orders, then one
// more after it, and one after an item the group does not have.
for (const [name, after, icon] of [
  ['returns', 'orders', RotateCcw],
  ['refunds', 'nowhere', Undo2],
  ['exchanges', 'orders', Receipt],
] as const) {
  registries.screens.add({
    route: { path: `/${name}`, name, component: {}, meta: { permission: 'orders.manage' } },
    nav: { group: 'shop', label: `acme.nav.${name}`, icon, after },
  })
}

registries.screens.add({
  route: {
    path: '/invoices',
    name: 'invoices',
    component: {},
    meta: { permission: 'orders.manage' },
  },
  nav: { group: 'shop', label: 'acme.nav.invoices', icon: Receipt },
})

// A chain in Labs, registered out of order: C after B before B exists, B
// after A, A, D after A, E; and two that only name each other.
for (const [name, after] of [
  ['labs-c', 'labs-b'],
  ['labs-b', 'labs-a'],
  ['labs-a', undefined],
  ['labs-d', 'labs-a'],
  ['labs-x', 'labs-y'],
  ['labs-y', 'labs-x'],
  ['labs-e', undefined],
] as const) {
  registries.screens.add({
    route: { path: `/${name}`, name, component: {}, meta: { permission: 'labs.manage' } },
    nav: {
      group: 'labs',
      label: `acme.nav.${name}`,
      icon: ClipboardList,
      ...(after ? { after } : {}),
    },
  })
}

describe('the order of a group’s items', () => {
  it('follows a chain whatever order it registered in, each item followed by its own followers', () => {
    expect(
      navGroups()
        .find((group) => group.name === 'labs')
        ?.items.map(({ route }) => route),
    ).toEqual(['labs-a', 'labs-b', 'labs-c', 'labs-d', 'labs-e', 'labs-x', 'labs-y'])
  })

  it('places an item right after the one it names, after those placed there before, or last', () => {
    expect(
      navGroups()
        .find((group) => group.name === 'shop')
        ?.items.map(({ route }) => route),
    ).toEqual(['orders', 'returns', 'exchanges', 'invoices', 'refunds'])
  })
})

describe('navigation groups a package adds', () => {
  it('go before the group they name, or last, each with its label and area', () => {
    expect(navGroups().map(({ name, label, area }) => [name, label, area])).toEqual([
      ['shop', 'acme.nav.shop', 'schema'],
      ['development', 'panel.nav.development', 'schema'],
      ['settings', 'panel.nav.project', 'settings'],
      ['connections', 'panel.nav.connections', 'settings'],
      ['system', 'panel.nav.system', 'settings'],
      ['labs', 'acme.nav.labs', 'settings'],
    ])
  })

  it('list the screens that name them, to those with their permission', () => {
    expect(navEntry('orders')?.group.name).toBe('shop')
    expect(visibleGroups((permission) => permission === 'content.manage')).toEqual([
      {
        name: 'shop',
        label: 'acme.nav.shop',
        area: 'schema',
        items: [
          {
            route: 'orders',
            label: 'acme.nav.orders',
            icon: ClipboardList,
            permission: 'content.manage',
            below: ['order'],
          },
        ],
      },
    ])
  })

  it('lead the breadcrumbs of the screens below their items to the item', () => {
    expect(navParent('order')?.group.name).toBe('shop')
    expect(navParent('order')?.item.route).toBe('orders')
    expect(navParent('orders')).toBeUndefined()
    expect(navParent('model')?.item.route).toBe('models')
  })

  it('refuse a second group with the same name', () => {
    expect(() =>
      registries.navGroups.add({ name: 'settings', label: 'acme.nav.settings' }),
    ).toThrow('Navigation group "settings" is registered twice.')
  })
})
