import { Blocks, Boxes, ClipboardList, File, Newspaper } from '@lucide/vue'
import type { Component } from 'vue'
import type { LocationQueryValue, RouteLocationRaw } from 'vue-router'
import type { NavBadge } from '../navBadges'
import { registries } from '../registries'
import type { Model, ModelKind } from './types'

/** The icon of each kind of model, the same in the sidebar, lists, and headers. */
export const MODEL_KIND_ICONS: Record<ModelKind, Component> = {
  collection: Newspaper,
  singleton: File,
  block: Blocks,
  form: ClipboardList,
}

/** The kinds a new model can be; blocks are created from their own page. */
export type ModelKindName = Exclude<ModelKind, 'block'>

/**
 * A kind a new model can be, as the model dialog offers it
 * (`ModelKindPicker`): its icon, and the i18n keys of its name and of
 * what it holds. The core registers collections and singletons; forms
 * show only once a package registers their kind, as Pro does. A kind may
 * bring tabs of its own to its models' builder, after Fields (`tabs`), an
 * action to its Schema page's header (`listAction`), and a Content
 * screen that lists its records (`screen`, with the routes below it in
 * `screenBelow`), as Pro's forms bring their Settings and API tabs, the
 * project's spam protection, and Content › Forms with their submissions.
 * Only the form kind's screen shows in the editorial menu, as its forms
 * entry, with the pill `screenBadge` gives it, such as the submissions
 * nobody has read.
 */
export interface ModelKindEntry {
  kind: ModelKindName
  icon: Component
  label: string
  hint: string
  tabs?: BuilderTab[]
  listAction?: Component
  /** The name of the route of the Content screen that lists the kind's records. */
  screen?: string
  /** Routes below that screen, such as one form or one submission. */
  screenBelow?: string[]
  /** A pill beside the screen's entry in the menu, or null for none; read reactively. */
  screenBadge?: () => NavBadge | null
}

/** The routes of a kind's Content screen: its own first, then those below it. */
export interface KindScreen {
  route: string
  routes: readonly string[]
  badge: () => NavBadge | null
}

/**
 * The Content screen of the kind `kind`, while a package registers the
 * kind with one; the editorial menu's forms entry opens the form kind's.
 */
export function kindScreen(kind: ModelKindName): KindScreen | undefined {
  const entry = registries.modelKinds.find(kind)

  return entry?.screen
    ? {
        route: entry.screen,
        routes: [entry.screen, ...(entry.screenBelow ?? [])],
        badge: entry.screenBadge ?? (() => null),
      }
    : undefined
}

/**
 * A tab a kind adds to its models' builder: `value` names it in the
 * address (`?tab=`), `label` is an i18n key, and `component` is given the
 * model as `model`. The builder keeps every tab mounted while a kind adds
 * one, so a tab holding its own unsaved form keeps it.
 */
export interface BuilderTab {
  value: string
  label: string
  component: Component
}

/** The core's kinds of model, in the order the model dialog offers them; the core registers them (`core.ts`). */
export const CORE_MODEL_KINDS: ModelKindEntry[] = (['collection', 'singleton'] as const).map(
  (kind) => ({
    kind,
    icon: MODEL_KIND_ICONS[kind],
    label: `panel.kinds.${kind}`,
    hint: `panel.kindHints.${kind}`,
  }),
)

/** The kinds a new model can be, in the order they registered. */
export function modelKinds(): readonly ModelKindEntry[] {
  return registries.modelKinds.all()
}

/**
 * The kind a page address asks a new model to start as
 * (`/models?new=singleton`), when it is a registered kind of the models
 * area; anything else, `?new` alone included, leaves the dialog's own
 * default.
 */
export function requestedKind(
  value: LocationQueryValue | LocationQueryValue[] | undefined,
): ModelKindName | undefined {
  return modelKinds().find((entry) => entry.kind === value && areaOf(entry.kind) === 'models')?.kind
}

/**
 * Whether the panel shows models of `kind`: blocks, and the registered
 * kinds. Form models without a package that offers forms are kept in the
 * schema files but left out of every list.
 */
export function isShownKind(kind: ModelKind): boolean {
  return kind === 'block' || registries.modelKinds.find(kind) !== undefined
}

/**
 * Whether records of `kind` are content: collections and singletons, which
 * the menu, the dashboard, record pickers, and the Content API offer.
 * Blocks have no records of their own, and a form's records are the
 * submissions it receives, never published nor edited.
 */
export function isContentKind(kind: ModelKind): boolean {
  return kind === 'collection' || kind === 'singleton'
}

/**
 * Where the Schema area lists a model, each with its own page and
 * builder: collections and singletons are the models, which hold content;
 * blocks are sections placed inside block fields; forms, while a package
 * offers them, receive what visitors send. Each area's list and builder
 * routes are named after it (`models` and `model`, `blocks` and `block`,
 * `forms` and `form`).
 */
export type SchemaArea = 'models' | 'blocks' | 'forms'

/** The icon of each area, in the sidebar and on its empty list. */
export const AREA_ICONS: Record<SchemaArea, Component> = {
  models: Boxes,
  blocks: Blocks,
  forms: ClipboardList,
}

const AREA_BUILDERS: Record<SchemaArea, string> = {
  models: 'model',
  blocks: 'block',
  forms: 'form',
}

export function areaOf(kind: ModelKind): SchemaArea {
  if (kind === 'block') return 'blocks'

  return kind === 'form' ? 'forms' : 'models'
}

/** Whether `model` is listed in `area`: never while its kind is not shown. */
export function inArea(model: Pick<Model, 'kind'>, area: SchemaArea): boolean {
  return isShownKind(model.kind) && areaOf(model.kind) === area
}

/** The builder of `model`, under the area that lists it. */
export function builderRoute(model: Pick<Model, 'id' | 'kind'>): RouteLocationRaw {
  return { name: AREA_BUILDERS[areaOf(model.kind)], params: { id: model.id } }
}
