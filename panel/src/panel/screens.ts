import {
  CircleArrowUp,
  DatabaseBackup,
  FlaskConical,
  GitCompareArrows,
  Languages,
  ListTree,
  Mail,
  Package,
  Plug,
  SearchCheck,
  Settings2,
  Users,
} from '@lucide/vue'
import { defineAsyncComponent, type AsyncComponentLoader, type Component } from 'vue'
import { coreFieldInputs } from './editors/fieldEditors'
import { peopleScreen, type PanelNotice, type Screen, type ScreenTab } from './registries'
import { coreFieldSettings } from './schema/fieldSettingsParts'
import { AREA_ICONS } from './schema/modelKinds'

type Loader = () => Promise<{ default: Component }>

/** A screen with forms, which loads with the core's field editors so its forms render whole. */
function forms(load: Loader): Loader {
  return async () => (await Promise.all([load(), coreFieldInputs.load()]))[0]
}

/** The model builder, which also edits fields: with the core's parts of the field settings too. */
function builder(load: Loader): Loader {
  return async () => (await Promise.all([forms(load)(), coreFieldSettings.load()]))[0]
}

/**
 * The core's screens, in the order the sidebar lists those it shows: each
 * route, and for the screens past the content, their place in the
 * sidebar's groups (`navigation.ts`). The core registers them (`core.ts`).
 */
export const CORE_SCREENS: Screen[] = [
  {
    route: { path: '/', name: 'dashboard', component: () => import('./views/DashboardView.vue') },
  },
  {
    route: {
      path: '/login',
      name: 'login',
      component: () => import('./views/LoginView.vue'),
      meta: { public: true },
    },
  },
  // Where an agent's application sends people to connect it: any role reaches it.
  {
    route: {
      path: '/authorize',
      name: 'authorize',
      component: () => import('./views/AuthorizeView.vue'),
      meta: { standalone: true },
    },
  },
  // One-time links an admin passed on, or an email brought: open whether or not someone is signed in.
  {
    route: {
      path: '/invite/:secret',
      name: 'invite',
      component: () => import('./views/AccountLinkView.vue'),
      props: { purpose: 'invitation' },
      meta: { public: true, link: true },
    },
  },
  {
    route: {
      path: '/reset/:secret',
      name: 'reset',
      component: () => import('./views/AccountLinkView.vue'),
      props: { purpose: 'reset' },
      meta: { public: true, link: true },
    },
  },
  {
    route: {
      path: '/media',
      name: 'media',
      component: () => import('./views/MediaView.vue'),
      meta: { permission: 'content.manage' },
    },
  },
  {
    route: {
      path: '/pending',
      name: 'pending',
      component: () => import('./views/PendingView.vue'),
      meta: { permission: 'content.manage' },
    },
  },
  {
    route: {
      path: '/content/:model',
      name: 'records',
      component: () => import('./views/RecordsView.vue'),
      meta: { permission: 'content.manage' },
    },
  },
  {
    route: {
      path: '/content/:model/new',
      name: 'record-new',
      component: forms(() => import('./views/RecordView.vue')),
      meta: { permission: 'content.manage' },
    },
  },
  {
    route: {
      path: '/content/:model/:id',
      name: 'record',
      component: forms(() => import('./views/RecordView.vue')),
      meta: { permission: 'content.manage' },
    },
  },
  // Models, blocks, and forms share their list and builder; each lists its own kinds.
  {
    route: {
      path: '/models',
      name: 'models',
      component: () => import('./views/ModelsView.vue'),
      props: { area: 'models' },
      meta: { permission: 'schema.manage' },
    },
    nav: {
      group: 'development',
      label: 'panel.nav.models',
      icon: AREA_ICONS.models,
      below: ['model'],
    },
  },
  {
    route: {
      path: '/models/:id',
      name: 'model',
      component: builder(() => import('./views/ModelView.vue')),
      props: { area: 'models' },
      meta: { permission: 'schema.manage' },
    },
  },
  {
    route: {
      path: '/blocks',
      name: 'blocks',
      component: () => import('./views/ModelsView.vue'),
      props: { area: 'blocks' },
      meta: { permission: 'schema.manage' },
    },
    nav: {
      group: 'development',
      label: 'panel.nav.blocks',
      icon: AREA_ICONS.blocks,
      below: ['block'],
    },
  },
  {
    route: {
      path: '/blocks/:id',
      name: 'block',
      component: builder(() => import('./views/ModelView.vue')),
      props: { area: 'blocks' },
      meta: { permission: 'schema.manage' },
    },
  },
  // Only while a package offers forms, as Pro does.
  {
    route: {
      path: '/form-models',
      name: 'forms',
      component: () => import('./views/ModelsView.vue'),
      props: { area: 'forms' },
      meta: { permission: 'schema.manage', modelKind: 'form' },
    },
    nav: {
      group: 'development',
      label: 'panel.nav.forms',
      icon: AREA_ICONS.forms,
      below: ['form'],
    },
  },
  {
    route: {
      path: '/form-models/:id',
      name: 'form',
      component: builder(() => import('./views/ModelView.vue')),
      props: { area: 'forms' },
      meta: { permission: 'schema.manage', modelKind: 'form' },
    },
  },
  {
    route: {
      path: '/menu',
      name: 'menu',
      component: () => import('./views/MenuView.vue'),
      meta: { permission: 'schema.manage' },
    },
    nav: { group: 'development', label: 'panel.nav.editorialMenu', icon: ListTree },
  },
  {
    route: {
      path: '/changes',
      name: 'schema-changes',
      component: () => import('./views/SchemaChangesView.vue'),
      meta: { permission: 'schema.manage' },
    },
    nav: { group: 'development', label: 'panel.nav.schemaChanges', icon: GitCompareArrows },
  },
  {
    route: {
      path: '/samples',
      name: 'samples',
      component: () => import('./views/SamplesView.vue'),
      meta: { permission: 'schema.manage' },
    },
    nav: { group: 'development', label: 'panel.nav.samples', icon: FlaskConical },
  },
  {
    route: {
      path: '/project',
      name: 'project',
      // Its permission is any of its tabs' (`createPanelRouter`).
      component: () => import('./views/ProjectView.vue'),
      // Email was a tab of General: its old address opens Settings › Email.
      meta: { movedTabs: { email: 'email' } },
    },
    nav: { group: 'settings', label: 'panel.nav.general', icon: Settings2 },
  },
  {
    route: {
      path: '/email',
      name: 'email',
      component: () => import('./views/EmailView.vue'),
      meta: { permission: 'project.manage' },
    },
    nav: { group: 'connections', label: 'panel.nav.email', icon: Mail },
  },
  {
    route: {
      path: '/languages',
      name: 'languages',
      component: () => import('./views/LanguagesView.vue'),
      meta: { permission: 'schema.manage' },
    },
    nav: { group: 'settings', label: 'panel.nav.languages', icon: Languages },
  },
  {
    route: {
      path: '/seo',
      name: 'seo',
      component: () => import('./views/SeoView.vue'),
      meta: { permission: 'project.manage' },
    },
    nav: { group: 'settings', label: 'panel.nav.seo', icon: SearchCheck },
  },
  {
    route: {
      path: '/team',
      name: 'team',
      // Its permission is any of its tabs' (`createPanelRouter`).
      component: () => import('./views/TeamView.vue'),
    },
    nav: { group: 'settings', label: 'panel.nav.team', icon: Users },
  },
  {
    route: {
      path: '/integrations',
      name: 'integrations',
      // Its permission is any of its tabs' (`createPanelRouter`).
      component: () => import('./views/IntegrationsView.vue'),
    },
    nav: { group: 'connections', label: 'panel.nav.integrations', icon: Plug },
  },
  // Addresses of the screens Integrations gathered as tabs.
  {
    route: {
      path: '/webhooks',
      // Deliveries now sit in the Webhooks tab.
      redirect: (to) => ({
        name: 'integrations',
        query: { tab: to.query.tab === 'sync' ? 'sync' : 'webhooks' },
      }),
    },
  },
  {
    route: { path: '/tokens', redirect: { name: 'integrations', query: { tab: 'tokens' } } },
  },
  // The address of the screen Team gathered as a tab.
  {
    route: { path: '/users', redirect: { name: 'team', query: { tab: 'users' } } },
  },
  {
    route: {
      path: '/backups',
      name: 'backups',
      component: () => import('./views/BackupsView.vue'),
      meta: { permission: 'project.manage' },
    },
    nav: { group: 'system', label: 'panel.nav.backups', icon: DatabaseBackup },
  },
  {
    route: {
      path: '/packages',
      name: 'packages',
      component: () => import('./views/PackagesView.vue'),
      meta: { permission: 'schema.manage' },
    },
    nav: { group: 'system', label: 'panel.nav.packages', icon: Package },
  },
  {
    route: {
      path: '/updates',
      name: 'updates',
      // Its permission is any of its tabs' (`createPanelRouter`).
      component: () => import('./views/UpdatesView.vue'),
    },
    nav: { group: 'system', label: 'panel.nav.updates', icon: CircleArrowUp },
  },
  // Pro is a tab of Updates now; the address stays for links to it.
  {
    route: { path: '/pro', name: 'pro', redirect: { name: 'updates', query: { tab: 'pro' } } },
  },
  {
    route: {
      path: '/account',
      name: 'account',
      component: () => import('./views/AccountView.vue'),
    },
  },
  {
    route: {
      path: '/preferences',
      name: 'preferences',
      component: () => import('./views/PreferencesView.vue'),
    },
  },
  {
    route: {
      path: '/:pathMatch(.*)*',
      name: 'not-found',
      component: () => import('./views/NotFoundView.vue'),
    },
  },
]

/**
 * The core's tabs of the screens that gather several, in order; the core
 * registers them (`core.ts`). Settings › Integrations holds what sites
 * and other systems connect to, the site's deploys first, then the
 * preview route of its drafts. Agents (how to connect one through MCP)
 * follows the API tokens it needs. The site guide (`connect`, its address
 * kept from when it was "Connect a site") is a walkthrough used once, so
 * it comes last. Settings › General holds the project's own settings: its
 * appearance, then its limits, and any tab a package adds beside them;
 * Settings › Team the people who sign in (a package adds
 * the roles they hold); Settings › Updates updating Croon, and the Pro key.
 */
export const CORE_TABS: ScreenTab[] = [
  integrationsTab('deploys', 'project.manage', () => import('./deploys/DeploysTab.vue')),
  integrationsTab('previews', 'project.manage', () => import('./previews/PreviewsTab.vue')),
  integrationsTab('webhooks', 'project.manage', () => import('./webhooks/WebhooksTab.vue')),
  integrationsTab('sync', 'project.manage', () => import('./webhooks/SyncTab.vue')),
  integrationsTab('scheduler', 'project.manage', () => import('./scheduler/SchedulerTab.vue')),
  integrationsTab('tokens', 'tokens.manage', () => import('./tokens/TokensTab.vue')),
  integrationsTab('agents', 'tokens.manage', () => import('./agents/AgentsTab.vue')),
  integrationsTab('connect', 'tokens.manage', () => import('./contentApi/ConnectSiteTab.vue')),
  // Pro's tab, with invitations and roles, replaces Community's list (`registries.people`).
  teamTab('users', async () => {
    const registered = peopleScreen()

    return registered ? registered.component : import('./users/PeopleTab.vue')
  }),
  settingsTab('project', 'appearance', () => import('./project/AppearanceTab.vue')),
  settingsTab('project', 'limits', () => import('./project/LimitsTab.vue')),
  settingsTab('updates', 'croon', () => import('./updates/UpdatesTab.vue')),
  settingsTab(
    'updates',
    'pro',
    forms(() => import('./license/LicenseTab.vue')),
  ),
]

/**
 * The core's notices above every screen: for people who manage the team,
 * those Croon Community keeps from signing in.
 */
export const CORE_NOTICES: PanelNotice[] = [
  {
    name: 'suspended',
    component: defineAsyncComponent(() => import('./users/SuspendedNotice.vue')),
  },
]

function integrationsTab(
  value: string,
  permission: string,
  load: () => Promise<{ default: Component }>,
): ScreenTab {
  return {
    screen: 'integrations',
    value,
    permission,
    label: `panel.integrations.tabs.${value}`,
    component: defineAsyncComponent(load),
  }
}

/** A tab of General or Updates, which are for admins. */
function settingsTab(screen: 'project' | 'updates', value: string, load: Loader): ScreenTab {
  return {
    screen,
    value,
    permission: 'project.manage',
    label: `panel.${screen === 'project' ? 'general' : 'updates'}.tabs.${value}`,
    component: defineAsyncComponent(load),
  }
}

function teamTab(value: string, load: AsyncComponentLoader): ScreenTab {
  return {
    screen: 'team',
    value,
    permission: 'users.manage',
    label: `panel.team.tabs.${value}`,
    component: defineAsyncComponent(load),
  }
}
