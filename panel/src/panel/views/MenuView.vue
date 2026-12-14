<script setup lang="ts">
import { EyeOff, FolderPlus, Images, Inbox, Link2 } from '@lucide/vue'
import Sortable from 'sortablejs'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  useTemplateRef,
  watch,
  type Component,
} from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import { useKeyboardReorder } from '../../shared/reorder'
import { BUILT_IN_ROLES, type Role } from '../auth/access'
import { useSession } from '../auth/session'
import { useRoles } from '../auth/useRoles'
import type { Place } from '../builder/context'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import SchemaStateNotice from '../components/SchemaStateNotice.vue'
import ContentMenu from '../menu/ContentMenu.vue'
import EntryDialog from '../menu/EntryDialog.vue'
import { useFolderState } from '../menu/folderState'
import { menuIcon, ownIcon } from '../menu/icons'
import MenuEditorRow from '../menu/MenuEditorRow.vue'
import MenuItemDialog from '../menu/MenuItemDialog.vue'
import {
  canonical,
  canPlace,
  completeMenu,
  deleteItem,
  editEntry,
  findItem,
  FORMS_KEY,
  isPlaceableEntry,
  keyAtError,
  keyOf,
  MEDIA_KEY,
  moveTo,
  placeOf,
  putItem,
  removeKey,
  sameMenu,
  siblingsOf,
  visibleMenu,
  withFormsEntry,
  type EntryLook,
  type MenuFolder,
  type MenuItem,
  type MenuLink,
  type MenuPlace,
  type Navigation,
} from '../menu/menu'
import { kindScreen, MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'

/**
 * Arranges the Content section of the sidebar: folders, models, links, the
 * media library, and the forms while a package offers them, two levels
 * deep, then what it hides. Every model, the media library, and the forms
 * are in one or the other: a new model starts at the end of the menu, and
 * the forms after the media library, where the sidebar shows them until
 * they are placed. Entries drag by their handle between the menu, folders,
 * and "Hidden" (folders stay at the top, links in the menu); from the
 * keyboard, a handle moves an entry among its siblings and the "⋯" menu
 * moves it elsewhere. Folders and links are added and changed in a dialog;
 * a model's, the media library's, or the forms' entry gets a label and an
 * icon of its own in another, for the menu only. The
 * arrangement is a draft until Save sends the whole menu
 * (`navigation.update`); leaving with unsaved changes asks first. A preview
 * shows the sidebar as each role would see it, the same way the server
 * filters it for each person. A locked structure shows the menu without
 * changing it.
 */
const { t, te } = useI18n()
const schema = useSchema()
const session = useSession()
const toasts = useToasts()
const rolesStore = useRoles()
const { errors, message, capture, clear } = useFormErrors()

const root = useTemplateRef('root')
const stored = schema.navigation
const draft = ref<Navigation>({ items: [] })
const saving = ref(false)
const editable = computed(() => schema.editable.value)
const models = computed<Model[]>(() => [...schema.contentModels.value])
const modelIds = computed(() => models.value.map((model) => model.id))
/** Whether a package offers forms (Pro), so the menu has their entry. */
const formsOffered = kindScreen('form') !== undefined

/**
 * The menu with every model in it, as the server keeps it, and the forms
 * where the sidebar shows them; without a package that offers forms, none.
 */
function completed(navigation: Navigation): Navigation {
  const complete = completeMenu(navigation, modelIds.value)

  return formsOffered ? withFormsEntry(complete) : removeKey(complete, FORMS_KEY)
}

const saved = computed(() => canonical(completed(stored.value)))
const dirty = computed(() => !sameMenu(draft.value, saved.value))
const hidden = computed(() => draft.value.hidden ?? [])
const folders = computed(() =>
  draft.value.items.filter((item): item is MenuFolder => item.kind === 'folder'),
)

// The stored menu (loaded, or changed elsewhere) replaces a draft without
// changes; a model made meanwhile joins a draft with changes at its end, as
// the server adds it.
watch(
  saved,
  (current, previous) => {
    draft.value =
      previous === undefined || sameMenu(draft.value, previous) ? current : completed(draft.value)
  },
  { immediate: true },
)

const { asking: confirmingLeave, leave } = useLeaveGuard(() => dirty.value && !saving.value)

/**
 * The menu last sent to the server: its errors name places in it, such as
 * `items.2.url`, which stay right however the draft moves afterwards.
 */
const sent = ref<Navigation | null>(null)

function errorText(code: string): string {
  return te(`panel.menu.errors.${code}`)
    ? t(`panel.menu.errors.${code}`)
    : t('panel.errors.invalid')
}

/** Server errors by the key of the entry they belong to. */
const entryErrors = computed(() => {
  const found: Record<string, string> = {}

  for (const [key, code] of Object.entries(errors.value)) {
    const entry = sent.value ? keyAtError(sent.value, key) : undefined

    if (entry !== undefined) found[entry] ??= errorText(code)
  }

  return found
})

/** Server errors about the menu as a whole, such as too many entries. */
const menuErrors = computed(() =>
  Object.entries(errors.value)
    .filter(([key]) => !sent.value || keyAtError(sent.value, key) === undefined)
    .map(([key, code]) =>
      key === 'items' && code === 'too_many' ? t('panel.menu.tooMany') : errorText(code),
    ),
)

/* Roles: named in badges and the dialog, and the preview's choice. */

const roles = ref<Role[]>([])
const previewRole = ref<string>(session.actor.value?.role ?? 'admin')

onMounted(async () => {
  try {
    roles.value = await rolesStore.load()
  } catch {
    roles.value = []
  }
})

function roleName(id: string): string {
  return rolesStore.nameOf(id)
}

const previewViewer = computed(() => {
  const role = roles.value.find((candidate) => candidate.id === previewRole.value)

  return (
    role ?? {
      id: previewRole.value,
      permissions: [],
      scope: { models: [], locales: [], forms: [] },
    }
  )
})
const preview = computed(() => visibleMenu(draft.value, previewViewer.value))
const previewFolders = useFolderState(null)
const previewRoles = computed(() =>
  roles.value.length > 0
    ? roles.value.map((role) => role.id)
    : BUILT_IN_ROLES.map((role) => role as string),
)

/* Names and places. */

function modelOf(id: string): Model | undefined {
  return models.value.find((model) => model.id === id)
}

/** The entry's own name: the media library's, the forms', or its model's label. */
function ownNameOf(key: string): string {
  if (key === MEDIA_KEY) return t('panel.nav.media')
  if (key === FORMS_KEY) return t('panel.nav.forms')

  return modelOf(key)?.label ?? key
}

/** The name an entry shows: a folder's or link's label, or the label the menu gives a model or Media. */
function labelOf(key: string): string {
  const item = findItem(draft.value, key)

  if (item?.label) return item.label

  return ownNameOf(key)
}

/** What a row shows: its icon, and its details (a link's address, a model's kind). */
function iconOf(key: string): Component {
  const item = findItem(draft.value, key)

  if (item?.kind === 'folder' || item?.kind === 'link') return menuIcon(item)

  return ownIcon(item?.icon) ?? defaultIconOf(key)
}

/** The icon a model, the media library, or the forms show without one of their own. */
function defaultIconOf(key: string): Component {
  if (key === MEDIA_KEY) return Images
  if (key === FORMS_KEY) return Inbox

  return MODEL_KIND_ICONS[modelOf(key)?.kind ?? 'collection']
}

/** The kind of a hidden entry, by its key, as dragging tells where it may go. */
function hiddenKind(key: string): string {
  if (key === MEDIA_KEY || key === FORMS_KEY) return key

  return 'model'
}

function detailOf(key: string): string | undefined {
  const item = findItem(draft.value, key)

  if (key === MEDIA_KEY) return t('panel.menu.mediaDetail')
  if (key === FORMS_KEY) return t('panel.menu.formsDetail')
  if (item?.kind === 'link') return item.url
  if (item?.kind === 'folder') return undefined

  const kind = t(`panel.kinds.${modelOf(key)?.kind ?? 'collection'}`)

  // A renamed model says which model it is.
  return item?.label ? t('panel.menu.renamedDetail', { kind, name: ownNameOf(key) }) : kind
}

/** The name announced for an entry and given to its handle and menu. */
function spokenName(key: string): string {
  const item = findItem(draft.value, key)

  if (item?.kind === 'folder') return t('panel.menu.folderNamed', { name: item.label })
  if (item?.kind === 'link') return t('panel.menu.linkNamed', { name: item.label })

  return labelOf(key)
}

/** A place as the "⋯" menu names it: `null` for the top, a folder's ID, or `hidden`. */
function containerOf(place: MenuPlace): string | null {
  return place.kind === 'top' ? null : place.kind === 'folder' ? place.id : place.kind
}

function placeFrom(container: string | null): MenuPlace {
  if (container === null || container === 'top') return { kind: 'top' }
  if (container === 'hidden') return { kind: container }

  return { kind: 'folder', id: container }
}

function placesFor(key: string): Place[] {
  const current = placeOf(draft.value, key)
  const all: Place[] = [
    { container: null, label: t('panel.menu.topLevel') },
    ...folders.value.map((folder) => ({
      container: folder.id,
      label: t('panel.menu.folderNamed', { name: folder.label }),
    })),
    { container: 'hidden', label: t('panel.menu.hidden') },
  ]

  return all.filter(
    (place) =>
      canPlace(draft.value, key, placeFrom(place.container)) &&
      (current === undefined || containerOf(current) !== place.container),
  )
}

function canMove(key: string, offset: -1 | 1): boolean {
  const siblings = siblingsOf(draft.value, key)
  const to = siblings.indexOf(key) + offset

  return siblings.includes(key) && to >= 0 && to < siblings.length
}

function badgesOf(item: MenuItem): string[] {
  if (isPlaceableEntry(item)) return []

  return [
    ...(item.kind === 'folder' && item.collapsed ? [t('panel.menu.collapsedBadge')] : []),
    ...(item.roles ?? []).map(roleName),
  ]
}

/* Moving. */

const announcement = ref('')

async function focusMenu(key: string): Promise<void> {
  await nextTick()
  root.value?.querySelector<HTMLElement>(`[data-item-menu="${CSS.escape(key)}"]`)?.focus()
}

async function move(key: string, offset: -1 | 1): Promise<void> {
  const place = placeOf(draft.value, key)
  const siblings = siblingsOf(draft.value, key)
  const to = siblings.indexOf(key) + offset

  if (!place || !canMove(key, offset)) return

  draft.value = moveTo(draft.value, key, place, to)
  announcement.value = t('panel.reorder.moved', {
    name: spokenName(key),
    position: to + 1,
    total: siblings.length,
  })
  await focusMenu(key)
}

async function moveToPlace(key: string, container: string | null): Promise<void> {
  draft.value = moveTo(draft.value, key, placeFrom(container), Infinity)
  announcement.value = t('panel.menu.movedTo', {
    name: spokenName(key),
    place: placesLabel(container),
  })

  // An entry moved to "Hidden" has a row there; others keep theirs.
  await focusMenu(key)
}

function placesLabel(container: string | null): string {
  if (container === null) return t('panel.menu.topLevel')
  if (container === 'hidden') return t('panel.menu.hidden')

  return t('panel.menu.folderNamed', { name: labelOf(container) })
}

const reorder = useKeyboardReorder({
  position: (key) => {
    const siblings = siblingsOf(draft.value, key)
    const index = siblings.indexOf(key)

    return index < 0 ? undefined : { index, count: siblings.length }
  },
  name: spokenName,
  move: (key, index) => {
    const place = placeOf(draft.value, key)

    if (place) draft.value = moveTo(draft.value, key, place, index)
  },
  focus: (key) => {
    root.value?.querySelector<HTMLElement>(`[data-reorder-handle="${CSS.escape(key)}"]`)?.focus()
  },
})

/* Dragging. */

let sortables: Sortable[] = []
let dragAnchor: Node | null = null

function destroySortables(): void {
  sortables.forEach((sortable) => sortable.destroy())
  sortables = []
}

/** Where a dragged entry landed: the place of the list it was dropped in and its index there. */
function dropped(list: HTMLElement, key: string): { place: MenuPlace; index: number } {
  const order = Array.from(list.children).flatMap((child) =>
    child instanceof HTMLElement && child.dataset.key ? [child.dataset.key] : [],
  )

  return { place: placeFrom(list.dataset.place ?? null), index: order.indexOf(key) }
}

watch(
  [root, draft, editable],
  ([element, , canEdit]) => {
    destroySortables()

    if (!element || !canEdit) return

    sortables = Array.from(element.querySelectorAll<HTMLElement>('ol[data-place]')).map((list) =>
      Sortable.create(list, {
        animation: 150,
        forceFallback: true,
        fallbackOnBody: true,
        swapThreshold: 0.65,
        handle: '.menu-row__handle',
        draggable: '[data-key]',
        ghostClass: 'menu-ghost',
        fallbackClass: 'menu-dragging',
        group: {
          name: 'menu',
          put: (to, _from, dragged) => {
            const target = to.el.dataset.place ?? 'top'
            const kind = dragged.dataset.kind

            if (target === 'top') return true
            if (target === 'hidden') return kind === 'model' || kind === 'media' || kind === 'forms'

            return kind !== 'folder'
          },
        },
        onStart: ({ item }) => {
          dragAnchor = item.nextSibling
        },
        onEnd: ({ item, from, to, oldIndex, newIndex }) => {
          const key = item.dataset.key
          const target = key ? dropped(to, key) : null

          // Put the element back where Vue left it: Vue renders the new order.
          from.insertBefore(item, dragAnchor)

          if (!key || !target || target.index < 0) return
          if (from === to && oldIndex === newIndex) return

          draft.value = moveTo(draft.value, key, target.place, target.index)
          announcement.value = t('panel.menu.movedTo', {
            name: spokenName(key),
            place: placesLabel(containerOf(target.place)),
          })
        },
      }),
    )
  },
  { flush: 'post' },
)

onBeforeUnmount(destroySortables)

/* Adding, editing, and removing folders and links. */

const dialogOpen = ref(false)
const dialogKind = ref<'folder' | 'link'>('folder')
const editing = ref<MenuFolder | MenuLink | undefined>()

function add(kind: 'folder' | 'link'): void {
  editing.value = undefined
  dialogKind.value = kind
  dialogOpen.value = true
}

function edit(key: string): void {
  const item = findItem(draft.value, key)

  if (item && isPlaceableEntry(item)) {
    editingEntry.value = key

    return
  }

  if (!item) return

  editing.value = item
  dialogKind.value = item.kind
  dialogOpen.value = true
}

function store(item: MenuFolder | MenuLink): void {
  draft.value = putItem(draft.value, item)
}

const removing = ref<MenuFolder | MenuLink | null>(null)
const confirmingRemoval = computed({
  get: () => removing.value !== null,
  set: (open) => {
    if (!open) removing.value = null
  },
})

function askRemove(key: string): void {
  const item = findItem(draft.value, key)

  if (item?.kind === 'folder' || item?.kind === 'link') removing.value = item
}

function confirmRemoval(): void {
  if (removing.value) draft.value = deleteItem(draft.value, removing.value.id)

  removing.value = null
  dialogOpen.value = false
}

/* The label and icon of models, the media library, and the forms in the menu. */

const editingEntry = ref<string | null>(null)
const entryDialogOpen = computed({
  get: () => editingEntry.value !== null,
  set: (open) => {
    if (!open) editingEntry.value = null
  },
})
const entryLook = computed((): EntryLook => {
  const item = editingEntry.value === null ? undefined : findItem(draft.value, editingEntry.value)

  return { label: item?.label ?? '', icon: item?.icon ?? '' }
})

function storeEntry(look: EntryLook): void {
  if (editingEntry.value !== null) draft.value = editEntry(draft.value, editingEntry.value, look)
}

/* Saving. */

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    sent.value = canonical(draft.value)
    await schema.change('navigation.update', sent.value)
    draft.value = saved.value
    toasts.show(t('panel.toasts.menuSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}

function discard(): void {
  clear()
  sent.value = null
  draft.value = saved.value
}
</script>

<template>
  <PageColumn class="menu-editor">
    <PageHeader :title="t('panel.menu.title')" :description="t('panel.menu.intro')" docs="menu">
      <template v-if="editable" #actions>
        <AppButton variant="secondary" @click="add('folder')">
          <AppIcon :icon="FolderPlus" />
          {{ t('panel.menu.addFolder') }}
        </AppButton>
        <AppButton variant="secondary" @click="add('link')">
          <AppIcon :icon="Link2" />
          {{ t('panel.menu.addLink') }}
        </AppButton>
      </template>
    </PageHeader>

    <AppNotice v-if="!editable && !schema.outOfSync.value">{{ t('panel.menu.locked') }}</AppNotice>
    <SchemaStateNotice />
    <div v-if="message" class="menu-editor__error" role="alert">
      <p>{{ message }}</p>
      <ul v-if="menuErrors.length > 0">
        <li v-for="error in menuErrors" :key="error">{{ error }}</li>
      </ul>
    </div>

    <div class="menu-editor__body">
      <div ref="root" class="menu-editor__lists">
        <section class="menu-editor__section" aria-labelledby="menu-editor-menu">
          <h2 id="menu-editor-menu" class="menu-editor__heading">
            {{ t('panel.menu.sectionMenu') }}
          </h2>
          <ol class="menu-editor__list" data-place="top">
            <li
              v-for="item in draft.items"
              :key="keyOf(item)"
              class="menu-editor__item"
              :data-key="keyOf(item)"
              :data-kind="item.kind"
            >
              <MenuEditorRow
                :item-key="keyOf(item)"
                :name="labelOf(keyOf(item))"
                :spoken-name="spokenName(keyOf(item))"
                :icon="iconOf(keyOf(item))"
                :detail="detailOf(keyOf(item))"
                :badges="badgesOf(item)"
                :error="entryErrors[keyOf(item)]"
                :editable="editable"
                :picked="reorder.picked.value === keyOf(item)"
                :can-move-up="canMove(keyOf(item), -1)"
                :can-move-down="canMove(keyOf(item), 1)"
                :places="placesFor(keyOf(item))"
                :own-item="item.kind === 'folder' || item.kind === 'link'"
                :look-editable="isPlaceableEntry(item)"
                @handle-keydown="reorder.onKeydown($event, keyOf(item))"
                @handle-blur="reorder.onBlur(keyOf(item))"
                @move-up="move(keyOf(item), -1)"
                @move-down="move(keyOf(item), 1)"
                @move-to="moveToPlace(keyOf(item), $event)"
                @edit="edit(keyOf(item))"
                @remove="askRemove(keyOf(item))"
              />
              <ol
                v-if="item.kind === 'folder'"
                class="menu-editor__list menu-editor__list--folder"
                :data-place="item.id"
              >
                <li
                  v-for="entry in item.items"
                  :key="keyOf(entry)"
                  class="menu-editor__item"
                  :data-key="keyOf(entry)"
                  :data-kind="entry.kind"
                >
                  <MenuEditorRow
                    :item-key="keyOf(entry)"
                    :name="labelOf(keyOf(entry))"
                    :spoken-name="spokenName(keyOf(entry))"
                    :icon="iconOf(keyOf(entry))"
                    :detail="detailOf(keyOf(entry))"
                    :badges="badgesOf(entry)"
                    :error="entryErrors[keyOf(entry)]"
                    :editable="editable"
                    :picked="reorder.picked.value === keyOf(entry)"
                    :can-move-up="canMove(keyOf(entry), -1)"
                    :can-move-down="canMove(keyOf(entry), 1)"
                    :places="placesFor(keyOf(entry))"
                    :own-item="entry.kind === 'link'"
                    :look-editable="isPlaceableEntry(entry)"
                    @handle-keydown="reorder.onKeydown($event, keyOf(entry))"
                    @handle-blur="reorder.onBlur(keyOf(entry))"
                    @move-up="move(keyOf(entry), -1)"
                    @move-down="move(keyOf(entry), 1)"
                    @move-to="moveToPlace(keyOf(entry), $event)"
                    @edit="edit(keyOf(entry))"
                    @remove="askRemove(keyOf(entry))"
                  />
                </li>
                <li v-if="item.items.length === 0" class="menu-editor__empty">
                  {{ t('panel.menu.emptyFolder') }}
                </li>
              </ol>
            </li>
            <li v-if="draft.items.length === 0" class="menu-editor__empty">
              {{ t('panel.menu.emptyMenu') }}
            </li>
          </ol>
        </section>

        <section class="menu-editor__section" aria-labelledby="menu-editor-hidden">
          <h2 id="menu-editor-hidden" class="menu-editor__heading">
            <AppIcon :icon="EyeOff" :size="14" />
            {{ t('panel.menu.hidden') }}
          </h2>
          <p class="menu-editor__hint">{{ t('panel.menu.hiddenHint') }}</p>
          <ol class="menu-editor__list" data-place="hidden">
            <li
              v-for="key in hidden"
              :key="key"
              class="menu-editor__item"
              :data-key="key"
              :data-kind="hiddenKind(key)"
            >
              <MenuEditorRow
                :item-key="key"
                :name="labelOf(key)"
                :spoken-name="spokenName(key)"
                :icon="iconOf(key)"
                :detail="detailOf(key)"
                :error="entryErrors[key]"
                :keyboard="false"
                :editable="editable"
                :places="placesFor(key)"
                @move-to="moveToPlace(key, $event)"
              />
            </li>
            <li v-if="hidden.length === 0" class="menu-editor__empty">
              {{ t('panel.menu.emptyHidden') }}
            </li>
          </ol>
        </section>

        <p class="visually-hidden" role="status">
          {{ reorder.announcement.value || announcement }}
        </p>

        <div v-if="editable" class="menu-editor__actions">
          <AppButton :disabled="!dirty" :busy="saving" @click="save">
            {{ t('panel.common.save') }}
          </AppButton>
          <AppButton v-if="dirty" variant="secondary" :disabled="saving" @click="discard">
            {{ t('panel.menu.discard') }}
          </AppButton>
        </div>
      </div>

      <aside class="menu-editor__preview" :aria-labelledby="'menu-editor-preview'">
        <h2 id="menu-editor-preview" class="menu-editor__heading">
          {{ t('panel.menu.preview') }}
        </h2>
        <FormField id="menu-preview-role" :label="t('panel.menu.previewAs')">
          <select id="menu-preview-role" v-model="previewRole">
            <option v-for="role in previewRoles" :key="role" :value="role">
              {{ roleName(role) }}
            </option>
          </select>
        </FormField>
        <div class="menu-editor__sidebar" :aria-label="t('panel.menu.previewLabel')" role="group">
          <p class="menu-editor__sidebar-heading">{{ t('panel.nav.content') }}</p>
          <ContentMenu :menu="preview" :models="models" :folders="previewFolders" preview />
          <p v-if="preview.items.length === 0" class="menu-editor__hint">
            {{ t('panel.menu.previewEmpty') }}
          </p>
        </div>
      </aside>
    </div>

    <EntryDialog
      v-model:open="entryDialogOpen"
      :name="editingEntry === null ? '' : ownNameOf(editingEntry)"
      :default-icon="editingEntry === null ? Images : defaultIconOf(editingEntry)"
      :look="entryLook"
      @save="storeEntry"
    />
    <MenuItemDialog
      v-model:open="dialogOpen"
      :kind="dialogKind"
      :item="editing"
      :available="roles"
      :name-of="roleName"
      @save="store"
      @delete="editing && askRemove(editing.id)"
    />
    <ConfirmDialog
      v-model:open="confirmingRemoval"
      :title="
        t(removing?.kind === 'folder' ? 'panel.menu.removeFolder' : 'panel.menu.removeLink', {
          name: removing?.label ?? '',
        })
      "
      :action="
        t(
          removing?.kind === 'folder'
            ? 'panel.menu.removeFolderAction'
            : 'panel.menu.removeLinkAction',
        )
      "
      @confirm="confirmRemoval"
    >
      <p v-if="removing?.kind === 'folder'">{{ t('panel.menu.removeFolderText') }}</p>
      <p>{{ t('panel.menu.removeOnSave') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="confirmingLeave"
      :title="t('panel.records.leave.title')"
      :action="t('panel.records.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.menu.leaveText') }}</p>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
.menu-editor {
  &__error {
    margin: 0 0 var(--space-m);
    color: var(--color-danger);

    p,
    ul {
      margin: 0;
    }
  }

  &__body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 16rem;
    gap: var(--space-l);
    align-items: start;
    padding-bottom: var(--space-xl);

    @container page (width < 52rem) {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  &__lists {
    display: grid;
    gap: var(--space-l);
  }

  &__section {
    display: grid;
    gap: var(--space-xs);
  }

  &__heading {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__list {
    display: grid;
    gap: 0.375rem;
    min-height: 2.75rem;
    margin: 0;
    padding: 0;
    list-style: none;

    &--folder {
      margin: 0.375rem 0 0 1.5rem;
      padding-left: var(--space-s);
      border-left: 1px solid var(--color-border);
    }
  }

  &__item {
    // Set by SortableJS on the place the dragged entry would land.
    &.menu-ghost {
      opacity: 0.5;
    }

    &.menu-dragging :deep(.menu-row) {
      border-color: var(--color-accent);
      box-shadow: var(--shadow-overlay);
    }
  }

  &__empty {
    display: grid;
    place-items: center;
    min-height: 2.75rem;
    padding: 0 var(--space-s);
    font-size: var(--text-s);
    color: var(--color-faint);
    text-align: center;
    border: 1px dashed var(--color-border-strong);
    border-radius: var(--radius-l);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
  }

  &__preview {
    position: sticky;
    top: var(--space-m);
    display: grid;
    gap: var(--space-s);
  }

  &__sidebar {
    display: grid;
    gap: 2px;
    padding: var(--space-xs) 0.625rem var(--space-s);
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__sidebar-heading {
    margin: var(--space-2xs) var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
  }
}
</style>
