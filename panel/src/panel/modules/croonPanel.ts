/**
 * What a module imports as `@croon/panel`: the panel's shared components,
 * `FieldInput`, the composables of its state, its API client, the types of
 * the registries a module's `register()` receives (with a role's content
 * scope, which a role tab edits), and what an editor of
 * rich text with blocks and record links needs (Pro's structured text):
 * the block cards and their helpers, the record picker, the rich text
 * editor's options, focus helpers, keyboard reordering, and the types of
 * fields and records, of conditions, their interpreter, and their
 * editor, and of generations and their editor; and, for a package that
 * offers forms, the kinds of model, the sidebar's groups, and a model's builder address; and what a screen of
 * its own needs: the page frame and header, form errors, the guard
 * against leaving unsaved changes, code with a copy button, dates in the person's format, file sizes, actions run
 * on several records one at a time, and a record list's columns with
 * their chooser; and, for an action in a record list's header, what the
 * list shows and a list that reorders by dragging; and, for actions
 * beside a record's fields, in its header, and on assets, what each is
 * given, with the assets of the media library; and the building blocks
 * a screen is made of, which style themselves: the table, search box,
 * filter chips and dialog, and bulk actions bar of lists, form grids and
 * collapsible sections, every input usable without a field, asset
 * thumbnails, the folder picker, the language switcher, and the weekly
 * chart; and, for a package that offers a team (Pro's), the roles, what
 * they allow and the role editor's parts, people as `users.list` gives
 * them, and the pieces of the people tab. The panel shares these very values (`shared.ts`);
 * module authors point the name here for type checking (`paths` in their
 * tsconfig, as this project's does for its test module), and the preset
 * never bundles it.
 */
export { ApiError, operation } from '../../shared/api'
export { default as AppButton } from '../../shared/components/AppButton.vue'
export { default as AppDialog } from '../../shared/components/AppDialog.vue'
export { default as AppIcon } from '../../shared/components/AppIcon.vue'
export { default as AppNotice } from '../../shared/components/AppNotice.vue'
export { default as AppSkeleton } from '../../shared/components/AppSkeleton.vue'
export { default as AppSwitch } from '../../shared/components/AppSwitch.vue'
export { default as AppTabs } from '../../shared/components/AppTabs.vue'
export { default as AppTooltip } from '../../shared/components/AppTooltip.vue'
export { default as ConfirmDialog } from '../../shared/components/ConfirmDialog.vue'
export { default as DragHandle } from '../../shared/components/DragHandle.vue'
export { default as EmptyState } from '../../shared/components/EmptyState.vue'
export { default as FileInput } from '../../shared/components/FileInput.vue'
export { default as FormField } from '../../shared/components/FormField.vue'
export { default as LanguageSwitcher } from '../../shared/components/LanguageSwitcher.vue'
export { default as PanelTabs } from '../../shared/components/PanelTabs.vue'
export { default as SegmentedControl } from '../../shared/components/SegmentedControl.vue'
export { default as StatusBadge } from '../../shared/components/StatusBadge.vue'
export { FIELDS } from '../../shared/focus'
export { useRovingFocus } from '../../shared/rovingFocus'
export { isApplePlatform } from '../../shared/shortcuts'
export { moveIndex, useKeyboardReorder } from '../../shared/reorder'
export { useReorderableList } from '../../shared/useReorderableList'
export { randomUuid } from '../../shared/uuid'
export {
  actionCoverage,
  CONTENT_ACTIONS,
  CUSTOM_ROLE_PERMISSIONS,
  FORM_ACTIONS,
  offeredPermissions,
  withAction,
  withActionForAll,
  type ContentAction,
  type ContentScope,
  type ModelScope,
  type Role,
} from '../auth/access'
export { useSession } from '../auth/session'
export { useRoles } from '../auth/useRoles'
export { default as ActionMenu, type ActionMenuItem } from '../components/ActionMenu.vue'
export { default as OnceLink } from '../components/OnceLink.vue'
export { default as TabIntro } from '../components/TabIntro.vue'
export { default as RoleAbilities } from '../roles/RoleAbilities.vue'
export { describeRole, roleDescription } from '../roles/describe'
export {
  displayName,
  userState,
  type IssuedLink,
  type PanelUser,
  type UserState,
} from '../users/users'
export { default as BulkBar } from '../components/BulkBar.vue'
export { default as DataTable } from '../components/DataTable.vue'
export { default as FilterChips } from '../components/FilterChips.vue'
export { default as FilterDialog } from '../components/FilterDialog.vue'
export { default as SearchBox } from '../components/SearchBox.vue'
export type { DataTableColumn } from '../components/DataTable.vue'
export type { FilterChip } from '../components/FilterChips.vue'
export { default as DateTimeInput } from '../components/DateTimeInput.vue'
export { default as LinkInput } from '../components/LinkInput.vue'
export { default as MediaInput } from '../components/MediaInput.vue'
export { default as MediaPickerDialog } from '../components/MediaPickerDialog.vue'
export { default as NumberInput } from '../components/NumberInput.vue'
export { default as RelationInput } from '../components/RelationInput.vue'
export { default as SelectInput } from '../components/SelectInput.vue'
export { default as TextInput } from '../components/TextInput.vue'
export { default as AssetThumbnail } from '../components/AssetThumbnail.vue'
export { default as CollapsibleSection } from '../components/CollapsibleSection.vue'
export { default as ColorInput } from '../components/ColorInput.vue'
export { default as FolderPickerDialog } from '../components/FolderPickerDialog.vue'
export { default as FormGrid } from '../components/FormGrid.vue'
export { default as FormGridItem } from '../components/FormGridItem.vue'
export { default as JsonInput } from '../components/JsonInput.vue'
export { default as LanguagePicker } from '../components/LanguagePicker.vue'
export { default as LocationInput } from '../components/LocationInput.vue'
export { default as MarkdownInput } from '../components/MarkdownInput.vue'
export { default as SlugInput } from '../components/SlugInput.vue'
export { default as TimeZonePicker } from '../components/TimeZonePicker.vue'
export { default as WeeklyChart } from '../components/WeeklyChart.vue'
export { default as BlockCard } from '../components/BlockCard.vue'
export { default as FieldInput } from '../components/FieldInput.vue'
export { default as PageColumn } from '../components/PageColumn.vue'
export { default as PageHeader } from '../components/PageHeader.vue'
export { default as CodeBlock } from '../contentApi/CodeBlock.vue'
export type { CodeLanguage } from '../contentApi/codeLanguage'
export type { ColumnSort } from '../content/columnSort'
export { default as RecordPickerDialog } from '../components/RecordPickerDialog.vue'
export { default as ListColumnsDialog } from '../builder/ListColumnsDialog.vue'
export { runPerRecord, type BulkRun } from '../content/bulkActions'
export { builtInColumns, columnsFor, listColumns, titleField } from '../content/listColumns'
export {
  blockFormKey,
  blockModelIds,
  duplicateBlock,
  hasErrorsInside,
  isBlock,
  newBlock,
} from '../content/blocks'
export { hiddenIds } from '../content/conditions'
export { recordTitle } from '../content/recordTitle'
export type { EditorRecord } from '../content/types'
export type { ChartSeries, WeekCounts } from '../content/weeklyChart'
export type { FieldEditorProps } from '../editors/fieldEditorProps'
export type { SlugSource } from '../editors/slugify'
export { isAllowedHref, starterKitOptions } from '../editors/richText'
export { TOOLBAR_ICONS } from '../editors/toolbarIcons'
export { formatBytes } from '../media/assets'
export type { Asset, AssetFolder, AssetKind } from '../media/types'
export { providePageTitle } from '../pageTitle'
export { useDateFormat, usePreferences } from '../preferences/usePreferences'
export {
  listedIds,
  withToggledId,
  type FieldSettingsPartProps,
} from '../schema/fieldSettingsValues'
export {
  builderRoute,
  isShownKind,
  MODEL_KIND_ICONS,
  type BuilderTab,
  type ModelKindEntry,
} from '../schema/modelKinds'
export {
  DEFAULT_TOOLBAR,
  type BlockValue,
  type Condition,
  type Field,
  type FieldWidth,
  type Generation,
  type ListColumns,
  type Model,
  type ModelKind,
  type ToolbarOption,
} from '../schema/types'
export { useSchema } from '../schema/useSchema'
export { useDelayedFlag } from '../../shared/useDelayedFlag'
export { useToasts } from '../toasts'
export { useFormErrors, type PlacedKeys } from '../useFormErrors'
export { useLeaveGuard } from '../useLeaveGuard'
export { useRouteTab } from '../useRouteTab'
export type { NavBadge } from '../navBadges'
export type { NavGroupArea, NavGroupEntry } from '../navigation'
export type {
  AssetAction,
  AssetActionProps,
  ConditionEditor,
  ConditionEditorProps,
  ConditionTarget,
  FieldAction,
  FieldActionProps,
  FieldConditions,
  FieldEditor,
  FieldSettingsPart,
  GenerationEditor,
  GenerationEditorProps,
  ListAction,
  ListActionProps,
  PackagePermission,
  PanelRegistries,
  PeopleScreen,
  RecordAction,
  RecordActionProps,
  RecordHold,
  RecordListMark,
  RecordListMarks,
  RecordListMarksProps,
  RecordListQuery,
  RecordSession,
  RecordSessionProps,
  RoleTab,
  RoleTabProps,
  Screen,
  ScreenTab,
  Translations,
} from '../registries'
export { packagePermissions, roleTabs } from '../registries'
export type { Registry } from '../registry'
