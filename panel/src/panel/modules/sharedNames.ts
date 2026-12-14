/**
 * The names the panel and the Vite preset for module authors
 * (`panel/module-preset.ts`) agree on. It imports nothing, so the preset
 * reads it in Node: where the panel exposes what it shares, and which
 * imports of a module become reads of it.
 */

/** The property of `globalThis` that holds what the panel shares (`shared.ts`). */
export const SHARED_GLOBAL = '__croonPanel'

/**
 * Packages a module imports by name and the panel provides at once, by
 * the key that holds each in the shared object: the module uses the
 * panel's own copy instead of bundling a second one.
 */
export const SHARED_PACKAGES = {
  vue: 'vue',
  'vue-router': 'vueRouter',
  'vue-i18n': 'vueI18n',
  '@croon/panel': 'panel',
} as const

/**
 * The rich text editor's packages, which the panel loads only when a form
 * needs them (`richText` in the shared object): a module that imports one
 * waits for them as it loads.
 */
export const RICH_TEXT_PACKAGES = [
  '@tiptap/vue-3',
  '@tiptap/starter-kit',
  '@tiptap/extension-link',
  '@tiptap/extension-code-block',
  '@tiptap/pm/state',
] as const

/**
 * What `@croon/panel` exports: the panel's shared components, the
 * composables of its state, its API client, and what an editor of rich
 * text with blocks and record links needs, the building blocks of its
 * screens, and what a package that offers a team needs. `shared.ts` checks, as it
 * compiles, that `croonPanel.ts` exports these and no other values.
 */
export const PANEL_EXPORTS = [
  'AppButton',
  'AppDialog',
  'AppIcon',
  'AppNotice',
  'AppSkeleton',
  'AppSwitch',
  'AppTabs',
  'AppTooltip',
  'ConfirmDialog',
  'DragHandle',
  'EmptyState',
  'FileInput',
  'FormField',
  'PanelTabs',
  'SegmentedControl',
  'StatusBadge',
  'FieldInput',
  'PageColumn',
  'PageHeader',
  'CodeBlock',
  'providePageTitle',
  'useSchema',
  'useSession',
  'usePreferences',
  'useDateFormat',
  'useFormErrors',
  'useLeaveGuard',
  'useRouteTab',
  'formatBytes',
  'operation',
  'ApiError',
  'useToasts',
  'ActionMenu',
  'BlockCard',
  'RecordPickerDialog',
  'blockFormKey',
  'blockModelIds',
  'duplicateBlock',
  'hasErrorsInside',
  'hiddenIds',
  'isBlock',
  'newBlock',
  'recordTitle',
  'runPerRecord',
  'ListColumnsDialog',
  'builtInColumns',
  'columnsFor',
  'listColumns',
  'titleField',
  'isAllowedHref',
  'starterKitOptions',
  'TOOLBAR_ICONS',
  'MODEL_KIND_ICONS',
  'builderRoute',
  'DEFAULT_TOOLBAR',
  'listedIds',
  'withToggledId',
  'FIELDS',
  'useRovingFocus',
  'isApplePlatform',
  'randomUuid',
  'useKeyboardReorder',
  'moveIndex',
  'useReorderableList',
  'LanguageSwitcher',
  'AssetThumbnail',
  'CollapsibleSection',
  'ColorInput',
  'FolderPickerDialog',
  'FormGrid',
  'FormGridItem',
  'JsonInput',
  'LanguagePicker',
  'LocationInput',
  'MarkdownInput',
  'SlugInput',
  'TimeZonePicker',
  'WeeklyChart',
  'DateTimeInput',
  'LinkInput',
  'MediaInput',
  'MediaPickerDialog',
  'NumberInput',
  'RelationInput',
  'SelectInput',
  'TextInput',
  'BulkBar',
  'DataTable',
  'FilterChips',
  'FilterDialog',
  'SearchBox',
  'useDelayedFlag',
  'useRoles',
  'describeRole',
  'roleDescription',
  'displayName',
  'userState',
  'TabIntro',
  'OnceLink',
  'RoleAbilities',
  'CONTENT_ACTIONS',
  'FORM_ACTIONS',
  'CUSTOM_ROLE_PERMISSIONS',
  'offeredPermissions',
  'actionCoverage',
  'withAction',
  'withActionForAll',
  'isShownKind',
  'roleTabs',
  'packagePermissions',
] as const

/**
 * The panel's Sass mixins a module may use as `@croon/styles/<name>`
 * (`panel/src/styles/_<name>.scss`), which the extension kit ships; the
 * folder's other files are the panel's own.
 */
export const SHARED_STYLES = ['controls', 'field-settings', 'tables'] as const
