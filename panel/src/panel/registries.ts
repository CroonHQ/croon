import type { Component } from 'vue'
import type { RouteRecordRaw } from 'vue-router'
import { i18n, type Locale } from '../shared/i18n'
import type { Asset } from './media/types'
import type { NavGroupEntry } from './navigation'
import { createRegistry, type Registry } from './registry'
import type { FieldTypeEntry } from './schema/fieldTypes'
import type { FieldFamilyEntry, FieldVariant } from './schema/fieldVariants'
import type { ModelKindEntry } from './schema/modelKinds'
import type {
  Condition,
  Field,
  FieldTypeName,
  Generation,
  ListColumns,
  Model,
  ModelKind,
} from './schema/types'

/**
 * The control for a value of a field of `type` (with `editor`, the one a
 * field's presentation chooses; without, any editor of the type). It takes
 * `field`, `id`, `describedBy`, `invalid`, `source`, `readonly`, `path`, and
 * the value as `v-model`, and emits `unreadable` (see `FieldInput.vue`).
 */
export interface FieldEditor {
  type: FieldTypeName
  editor?: string
  component: Component
}

/**
 * A part of the field dialog's settings, shown for the fields `appliesTo`
 * accepts, in the order the parts register. It takes `type`, `fields` (the
 * model's other fields), `fieldError`, and the settings as `v-model` (see
 * `FieldSettings.vue`).
 */
export interface FieldSettingsPart {
  name: string
  appliesTo: (type: FieldTypeName, settings: Readonly<Record<string, unknown>>) => boolean
  component: Component
}

/** What a screen's route says of itself, as the router reads it (`router.ts`). */
declare module 'vue-router' {
  interface RouteMeta {
    /** Reachable without signing in. */
    public?: boolean
    /** Permission the route needs, or any of a list; the server enforces it again. */
    permission?: string | readonly string[]
    /** A one-time account link, shown even to someone signed in. */
    link?: boolean
    /** Needs a signed-in person but renders alone, outside the panel's frame. */
    standalone?: boolean
    /** Reachable, and listed in the sidebar, only while a package offers this kind of model. */
    modelKind?: ModelKind
    /**
     * Tabs that became screens of their own, by the `?tab=` value they had:
     * the route with that value goes to the screen, whether it is entered
     * or only its query changes (`router.ts`).
     */
    movedTabs?: Record<string, string>
  }
}

/**
 * A screen of the panel: its route, and for a screen the sidebar lists,
 * its place there. A screen with tabs needs any of its tabs' permissions,
 * and the router sets that as its route's permission. The sidebar shows a
 * screen to those with its route's permission, so a listed screen names
 * one. All screens register before the router is made, when the panel
 * starts.
 */
export interface Screen {
  route: RouteRecordRaw
  /**
   * For a screen the sidebar does not list, the route of the listed one it
   * sits below, as a package's screen below a core one (Pro's role editor
   * below Team): that item stays current on it, and the breadcrumbs pass
   * through it.
   */
  below?: string
  nav?: {
    /** The name of a registered group (`navGroups`). */
    group: string
    /** The i18n key of its label. */
    label: string
    icon: Component
    /** Routes below the item's screen, such as one model of the models list. */
    below?: string[]
    /**
     * The route of the item of the group it follows (`email`), as a package
     * places its screen among the core's. The items that follow the same
     * one come right after it in the order they registered, each followed
     * by the items that follow it, whatever order the chain registered in:
     * B after A, C after B, and D after A give A, B, C, D. Without it, or
     * when the group has no such item, it comes last.
     */
    after?: string
  }
}

/**
 * A tab of a screen that gathers several (`?tab=`): shown to those with
 * `permission`, labelled by the i18n key `label`, and rendering `component`.
 */
export interface ScreenTab {
  screen: string
  value: string
  permission: string
  label: string
  component: Component
}

/**
 * A tab of the role editor, after its own (Permissions, and Models while
 * the role grants content): shown while the role grants `permission`,
 * labelled by the i18n key `label`, and rendering `component`, which edits
 * the role's content scope (`RoleTabProps`). `errorKey` is the part of the
 * role it edits, as the server keys its errors (`scope.locales`): an error
 * there marks the tab, and the editor knows that part has a tab of its own.
 */
export interface RoleTab {
  value: string
  label: string
  permission: string
  errorKey: string
  component: Component
}

/**
 * What a role tab's component takes besides the role's content scope,
 * which it edits as `v-model` (a `ContentScope`).
 */
export interface RoleTabProps {
  fieldError: (key: string) => string | undefined
}

/**
 * Settings › Team › Users, as a package replaces it (Pro's, with
 * invitations and roles): `component` renders the whole tab. At most one
 * registers: without one, the tab is Croon Community's list, where people
 * are only deleted.
 */
export interface PeopleScreen {
  component: Component
}

/**
 * Makes some fields read only in the record editor when `locks` says so,
 * by their type and settings, for values the server refuses to change
 * anyway, such as Pro's on a domain its activation does not cover. `locks`
 * is called while rendering, so it may read reactive state that loads
 * later, such as the signed-in person's role.
 */
export interface FieldLock {
  name: string
  locks: (field: Pick<Field, 'type' | 'settings'>) => boolean
}

/**
 * Works out a field's or a group's `condition` in the record editor and in
 * blocks, the way the server does: whether it shows its target. `valueOf`
 * reads a field of `model` by its ID, as the form holds it now (a
 * translated field's value in the language shown, null when it has none);
 * `locale` is that language when the target is translated (a group: when
 * it holds a translated field), and null otherwise. At most one registers:
 * without one, every field shows.
 */
export interface FieldConditions {
  shows(
    condition: Condition,
    model: Model,
    valueOf: (fieldId: string) => unknown,
    locale: string | null,
  ): boolean
}

/**
 * What a condition is set on: a field (`id` absent while it is being
 * added; `localized` whether it is translated) or a group (`id` absent
 * while it is being added; `fieldIds` the fields it holds).
 */
export interface ConditionTarget {
  kind: 'field' | 'group'
  id?: string
  localized?: boolean
  fieldIds?: string[]
}

/**
 * What the condition editor takes: the model, the target, the condition as
 * `v-model` (null for always shown), and the error of a key of the
 * condition as the server keys them (`condition`, `condition.field`,
 * `condition.values.1`).
 */
export interface ConditionEditorProps {
  model: Model
  target: ConditionTarget
  modelValue: Condition | null
  fieldError: (key: string) => string | undefined
}

/**
 * The control that sets a field's or a group's condition, in the field
 * dialog and in a group's settings (`ConditionEditorProps`; it emits
 * `update:modelValue`). At most one registers: without one, neither shows
 * it, and the condition a field or group has stays as it is.
 */
export interface ConditionEditor {
  component: Component
}

/**
 * What the generation editor takes: the model, the field's ID (`fieldId`,
 * absent while it is being added) and its type, the generation as
 * `v-model` (null for not generated), and the error of a key of it as the server keys them (`generation`,
 * `generation.instruction`, `generation.fields.0`).
 */
export interface GenerationEditorProps {
  model: Model
  fieldId?: string
  type: FieldTypeName
  modelValue: Generation | null
  fieldError: (key: string) => string | undefined
}

/**
 * The control that sets how a field's value is generated, in a tab of its
 * own of the field dialog (`GenerationEditorProps`; it emits
 * `update:modelValue`), for the fields that can be (`canGenerate()`).
 * `label` is the tab's message key, and `offers` says whether the field
 * has anything to be generated from (one already generated always shows
 * the tab). At most one registers: without one, the dialog does not show
 * it, and what a field has stays as it is.
 */
export interface GenerationEditor {
  component: Component
  label: string
  offers: (model: Model, fieldId?: string) => boolean
}

/**
 * A permission of the core that only a package gives a use to, such as
 * Pro's AI (`ai.use`): the role editor offers it only while a package
 * registers it, though the server keeps it either way.
 */
export interface PackagePermission {
  name: string
}

/**
 * A notice shown above every screen to everyone signed in, such as Pro's on
 * a domain its activation does not cover: `component` renders it, or
 * renders nothing while there is nothing to say.
 */
export interface PanelNotice {
  name: string
  component: Component
}

/**
 * What a model's record list shows now, as `records.list` takes it: the
 * person's search, sort, and filters (each absent when there is none), and
 * the columns they see (the fields after the title, and the built-in
 * ones).
 */
export interface RecordListQuery {
  search?: string
  sort?: string
  filter?: Record<string, unknown>
  columns: ListColumns
}

/**
 * What a record list's action is given: the model, what the list shows
 * (`query`), and how many records that is (`total`, as `records.list`
 * counted them).
 */
export interface ListActionProps {
  model: Model
  query: RecordListQuery
  total: number
}

/**
 * An action in the header of a collection's record list, after the core's
 * own, such as Pro's Export: `component` renders it, given
 * `ListActionProps`, and may render nothing for a model it does not act on.
 */
export interface ListAction {
  name: string
  component: Component
}

/**
 * What an action beside a field of the record editor is given: the
 * record's `model`; the `field`, which inside a block is a field of the
 * block's model, not of `model`; the record's ID (`recordId`, null while
 * it is new); the language open (`locale`) and the record's languages
 * (`locales`, for a new record those it starts with); the record's
 * `values` as the form holds them, unsaved changes included (by API name,
 * a translated field's by language); the field's `value` in the language
 * open (inside a block, the block's); and `setValue`, which sets it as an
 * unsaved change, as typing it would.
 */
export interface FieldActionProps {
  model: Model
  field: Field
  recordId: string | null
  locale: string
  locales: readonly string[]
  values: Readonly<Record<string, unknown>>
  value: unknown
  setValue: (value: unknown) => void
}

/**
 * An action at the end of a field's label row in the record editor, and
 * in the record drawer, inside blocks too, such as Pro's AI: `component`
 * renders it, given `FieldActionProps`, and may render nothing for a
 * field it does not act on. Fields the person may not change, and those
 * a field lock makes read only or whose type is missing, have none.
 */
export interface FieldAction {
  name: string
  component: Component
}

/**
 * What an action in the record editor's header is given: the record's
 * `model`, `recordId` (null while it is new), the language open
 * (`locale`), the record's languages (`locales`), and its `values` as the
 * form holds them, as `FieldActionProps` says; `editable`, whether the
 * person may change a field of the model in the language open; `disabled`,
 * while the editor loads or saves; and `setValue`, which sets a field's
 * value in a language as an unsaved change (a field that is not
 * translated has one value, whatever the language).
 */
export interface RecordActionProps {
  model: Model
  recordId: string | null
  locale: string
  locales: readonly string[]
  values: Readonly<Record<string, unknown>>
  editable: (field: Field) => boolean
  disabled: boolean
  setValue: (field: Field, locale: string, value: unknown) => void
}

/**
 * An action in the header of the record editor, before its "⋯" menu,
 * such as Pro's AI translation: `component` renders it, given
 * `RecordActionProps`, and may render nothing for a model it does not act
 * on.
 */
export interface RecordAction {
  name: string
  component: Component
}

/**
 * What keeps the record editor read only while someone else edits the
 * record: `message`, the sentence shown above the form, and `action`, a
 * button beside it that may lift it (such as Pro's Take over), or null.
 */
export interface RecordHold {
  message: string
  action: { label: string; run: () => void } | null
}

/**
 * What a record session is given while a saved record is open in the
 * record editor or the record drawer: the record's `model` and `recordId`;
 * `version`, the version of its draft the form shows (`meta.version`);
 * `dirty`, whether the form holds changes not saved yet; `hold`, which
 * makes the whole form read only with a `RecordHold`, or lets it go with
 * null; and `reload`, which reads the record again into the form,
 * dropping its unsaved changes.
 */
export interface RecordSessionProps {
  model: Model
  recordId: string
  version: number
  dirty: boolean
  hold: (hold: RecordHold | null) => void
  reload: () => void
}

/**
 * What follows who else has a record open, such as Pro's presence and
 * edit locks: `component` renders in the header of the record editor and
 * the record drawer, given `RecordSessionProps`, for as long as the record
 * is open there. One at most.
 */
export interface RecordSession {
  component: Component
}

/**
 * A mark on a row of the record list: `initials` in a small round badge,
 * and `label`, which says what it means (its tooltip, and what screen
 * readers read).
 */
export interface RecordListMark {
  initials: string
  label: string
}

/**
 * What record list marks are given: the list's `model`, the IDs of the
 * records it shows (`recordIds`), and `mark`, which sets the marks of
 * those rows (by record ID; a row without one has none).
 */
export interface RecordListMarksProps {
  model: Model
  recordIds: readonly string[]
  mark: (marks: Readonly<Record<string, RecordListMark>>) => void
}

/**
 * What marks rows of the record list, such as Pro marking the records
 * someone is editing: `component` renders once with the list, given
 * `RecordListMarksProps`, and shows nothing itself. One at most.
 */
export interface RecordListMarks {
  component: Component
}

/**
 * What an action on an asset is given: the `asset`; where it shows
 * (`place`: the media library's `details`, roomy, or a media field's
 * `card`, one row); the language its texts are shown in (`locale`); its
 * `alt` text and `title` in that language as shown now; and `apply`,
 * which takes new texts for that language. In the details they become
 * unsaved changes of the form, saved with it; on a card, which has no
 * form, `apply` saves them at once (`assets.update`), and throws what the
 * server answers.
 */
export interface AssetActionProps {
  asset: Asset
  place: 'details' | 'card'
  locale: string
  alt: string
  title: string
  apply: (texts: { alt?: string; title?: string }) => void | Promise<void>
}

/**
 * An action on an asset, in the media library's details (beside its
 * texts) and on each card of a media field, such as Pro's AI alt text:
 * `component` renders it, given `AssetActionProps`, and may render nothing
 * for an asset it does not act on. Only people who manage media see them,
 * as only they change an asset's texts.
 */
export interface AssetAction {
  name: string
  component: Component
}

/**
 * Interface strings a package adds to a language, merged into the panel's
 * own. They are merged, not checked: a package keeps its strings under its
 * own key (`acme.*`), so it never replaces one of the panel's.
 */
export interface Translations {
  add(locale: Locale, messages: Record<string, unknown>): void
}

/**
 * Everything the panel offers that a package can add to: field types and
 * the type picker's families and variants, field editors, parts of the
 * field settings, the kinds a new model can be, the sidebar's groups,
 * screens, the tabs of screens that gather several, the people tab, the
 * role editor's tabs and the permissions it offers that only a package gives a use to,
 * field locks, the interpreter and the editor of conditions, the editor
 * of generations, notices, the actions of record lists, of fields and of
 * the header of the record
 * editor, and of assets, the record session and the marks of the record
 * list, and translations. The core
 * registers its own first, when the panel starts
 * (`core.ts`), so the rest of the panel reads these instead of fixed lists.
 */
export interface PanelRegistries {
  fieldTypes: Registry<FieldTypeEntry>
  fieldFamilies: Registry<FieldFamilyEntry>
  fieldVariants: Registry<FieldVariant>
  fieldEditors: Registry<FieldEditor>
  fieldSettings: Registry<FieldSettingsPart>
  modelKinds: Registry<ModelKindEntry>
  navGroups: Registry<NavGroupEntry>
  screens: Registry<Screen>
  tabs: Registry<ScreenTab>
  roleTabs: Registry<RoleTab>
  people: Registry<PeopleScreen>
  permissions: Registry<PackagePermission>
  fieldLocks: Registry<FieldLock>
  fieldConditions: Registry<FieldConditions>
  conditionEditors: Registry<ConditionEditor>
  generationEditors: Registry<GenerationEditor>
  notices: Registry<PanelNotice>
  listActions: Registry<ListAction>
  fieldActions: Registry<FieldAction>
  recordActions: Registry<RecordAction>
  assetActions: Registry<AssetAction>
  recordSessions: Registry<RecordSession>
  recordListMarks: Registry<RecordListMarks>
  translations: Translations
}

export const registries: PanelRegistries = {
  fieldTypes: createRegistry('Field type', (type) => type.name),
  fieldFamilies: createRegistry('Field family', (family) => family.name),
  fieldVariants: createRegistry('Field variant', (variant) => variant.name),
  // A type's own editor is keyed by the type alone, one for an editor of it as `type:editor`.
  fieldEditors: createRegistry('Field editor', (editor) =>
    editor.editor === undefined ? editor.type : `${editor.type}:${editor.editor}`,
  ),
  fieldSettings: createRegistry('Field settings part', (part) => part.name),
  modelKinds: createRegistry('Model kind', (entry) => entry.kind),
  navGroups: createRegistry('Navigation group', (group) => group.name),
  screens: createRegistry('Screen', (screen) => String(screen.route.name ?? screen.route.path)),
  tabs: createRegistry('Tab', (tab) => `${tab.screen}:${tab.value}`),
  roleTabs: createRegistry('Role tab', (tab) => tab.value),
  permissions: createRegistry('Permission', (permission) => permission.name),
  fieldLocks: createRegistry('Field lock', (lock) => lock.name),
  // One of each at most: a second, whatever it is, raises.
  fieldConditions: createRegistry('Field conditions', () => 'interpreter'),
  conditionEditors: createRegistry('Condition editor', () => 'editor'),
  generationEditors: createRegistry('Generation editor', () => 'editor'),
  people: createRegistry('People screen', () => 'people'),
  recordSessions: createRegistry('Record session', () => 'session'),
  recordListMarks: createRegistry('Record list marks', () => 'marks'),
  notices: createRegistry('Notice', (notice) => notice.name),
  listActions: createRegistry('List action', (action) => action.name),
  fieldActions: createRegistry('Field action', (action) => action.name),
  recordActions: createRegistry('Record action', (action) => action.name),
  assetActions: createRegistry('Asset action', (action) => action.name),
  translations: {
    add(locale, messages) {
      i18n.global.mergeLocaleMessage(locale, messages)
    },
  },
}

/** The editor for a field: the one of its type and editor, or else its type's. */
export function fieldEditorFor(
  field: Pick<Field, 'type' | 'presentation'>,
): FieldEditor | undefined {
  return (
    registries.fieldEditors.find(`${field.type}:${field.presentation.editor}`) ??
    registries.fieldEditors.find(field.type)
  )
}

/** Whether a registered field lock makes `field` read only. */
export function isFieldLocked(field: Pick<Field, 'type' | 'settings'>): boolean {
  return registries.fieldLocks.all().some((lock) => lock.locks(field))
}

/** The interpreter of conditions, when a package registered one. */
export function fieldConditions(): FieldConditions | undefined {
  return registries.fieldConditions.find('interpreter')
}

/** What follows who else has a record open, when a package registered it. */
export function recordSession(): RecordSession | undefined {
  return registries.recordSessions.find('session')
}

/** What marks rows of the record list, when a package registered it. */
export function recordListMarks(): RecordListMarks | undefined {
  return registries.recordListMarks.find('marks')
}

/** The condition editor, when a package registered one. */
export function conditionEditor(): ConditionEditor | undefined {
  return registries.conditionEditors.find('editor')
}

/** The people tab a package registered, if any. */
export function peopleScreen(): PeopleScreen | undefined {
  return registries.people.find('people')
}

/** The role editor's tabs packages registered, in order. */
export function roleTabs(): readonly RoleTab[] {
  return registries.roleTabs.all()
}

/** The permissions packages give a use to, which the role editor offers. */
export function packagePermissions(): string[] {
  return registries.permissions.all().map(({ name }) => name)
}

/** The generation editor, when a package registered one. */
export function generationEditor(): GenerationEditor | undefined {
  return registries.generationEditors.find('editor')
}

/** The tabs of `screen`, in the order they registered. */
export function screenTabs(screen: string): ScreenTab[] {
  return registries.tabs.all().filter((tab) => tab.screen === screen)
}
