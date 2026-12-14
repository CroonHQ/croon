<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import type { Role } from '../auth/access'
import MenuIconPicker from './MenuIconPicker.vue'
import { isPlainLabel, isSafeUrl, newItemId, type MenuFolder, type MenuLink } from './menu'

/**
 * Adds a folder or a link to the menu being arranged, or changes `item`:
 * its label, icon, the roles it shows to (none ticked: everyone), and a
 * folder's starting state or a link's address. It changes the editor's
 * draft only; the editor saves the whole menu. Delete asks the editor to
 * remove the item (`delete`), which confirms first.
 */
const props = defineProps<{
  /** The kind of a new item; ignored when editing one. */
  kind: 'folder' | 'link'
  item?: MenuFolder | MenuLink
  available: readonly Role[]
  nameOf: (role: string) => string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ save: [item: MenuFolder | MenuLink]; delete: [] }>()

const { t } = useI18n()

const label = ref('')
const url = ref('')
const icon = ref('')
const collapsed = ref(false)
const roles = ref<string[]>([])
const submitted = ref(false)
const kind = computed(() => props.item?.kind ?? props.kind)
const title = computed(() => {
  if (!props.item) return t(kind.value === 'folder' ? 'panel.menu.newFolder' : 'panel.menu.newLink')

  return t(kind.value === 'folder' ? 'panel.menu.editFolder' : 'panel.menu.editLink', {
    name: props.item.label,
  })
})
const labelError = computed(() => {
  if (!submitted.value) return undefined
  if (label.value.trim() === '') return t('panel.errors.required')

  return isPlainLabel(label.value.trim()) ? undefined : t('panel.menu.plainLabel')
})
const urlError = computed(() => {
  if (!submitted.value || kind.value !== 'link') return undefined
  if (url.value.trim() === '') return t('panel.errors.required')

  return isSafeUrl(url.value.trim()) ? undefined : t('panel.menu.unsafeUrl')
})
/** Roles the item names that no longer exist: kept, though they show it to nobody. */
const missingRoles = computed(() =>
  roles.value.filter((id) => !props.available.some((role) => role.id === id)),
)

watch(open, (isOpen) => {
  if (!isOpen) return

  submitted.value = false
  label.value = props.item?.label ?? ''
  url.value = props.item?.kind === 'link' ? props.item.url : ''
  icon.value = props.item?.icon ?? ''
  collapsed.value = props.item?.kind === 'folder' ? props.item.collapsed : false
  roles.value = [...(props.item?.roles ?? [])]
})

function save(): void {
  submitted.value = true

  if (labelError.value || urlError.value) return

  const common = {
    id: props.item?.id ?? newItemId(),
    label: label.value.trim(),
    ...(icon.value ? { icon: icon.value } : {}),
    ...(roles.value.length > 0 ? { roles: [...roles.value] } : {}),
  }

  emit(
    'save',
    kind.value === 'folder'
      ? {
          ...common,
          kind: 'folder',
          collapsed: collapsed.value,
          items: props.item?.kind === 'folder' ? props.item.items : [],
        }
      : { ...common, kind: 'link', url: url.value.trim() },
  )
  open.value = false
}
</script>

<template>
  <AppDialog v-model:open="open" :title="title" width="m">
    <form class="menu-item-dialog" novalidate @submit.prevent="save">
      <FormField
        id="menu-item-label"
        v-slot="{ describedBy }"
        :label="t('panel.menu.label')"
        :error="labelError"
        required
      >
        <input
          id="menu-item-label"
          v-model="label"
          :aria-describedby="describedBy"
          maxlength="100"
          autocomplete="off"
          required
        />
      </FormField>
      <FormField
        v-if="kind === 'link'"
        id="menu-item-url"
        v-slot="{ describedBy }"
        :label="t('panel.menu.url')"
        :hint="t('panel.menu.urlHint')"
        :error="urlError"
        required
      >
        <input
          id="menu-item-url"
          v-model="url"
          :aria-describedby="describedBy"
          inputmode="url"
          maxlength="2000"
          autocomplete="off"
          spellcheck="false"
          required
        />
      </FormField>
      <MenuIconPicker
        v-model="icon"
        name="menu-item-icon"
        :default-label="t('panel.menu.noIcon')"
      />
      <div v-if="kind === 'folder'" class="menu-item-dialog__switch-field">
        <label class="menu-item-dialog__switch">
          <AppSwitch v-model="collapsed" aria-describedby="menu-item-collapsed-hint" />
          {{ t('panel.menu.collapsed') }}
        </label>
        <p id="menu-item-collapsed-hint" class="menu-item-dialog__hint">
          {{ t('panel.menu.collapsedHint') }}
        </p>
      </div>
      <fieldset class="menu-item-dialog__roles" aria-describedby="menu-item-roles-hint">
        <legend class="menu-item-dialog__legend">{{ t('panel.menu.roles') }}</legend>
        <p id="menu-item-roles-hint" class="menu-item-dialog__hint">
          {{ t('panel.menu.rolesHint') }}
        </p>
        <label v-for="role in available" :key="role.id" class="menu-item-dialog__role">
          <input v-model="roles" type="checkbox" :value="role.id" />
          {{ nameOf(role.id) }}
        </label>
        <label v-for="role in missingRoles" :key="role" class="menu-item-dialog__role">
          <input v-model="roles" type="checkbox" :value="role" />
          {{ t('panel.roles.unknown') }}
        </label>
      </fieldset>
      <footer class="menu-item-dialog__actions">
        <AppButton v-if="item" variant="danger" @click="emit('delete')">
          {{ t('panel.common.delete') }}
        </AppButton>
        <AppButton type="submit">
          {{
            item
              ? t('panel.common.save')
              : t(kind === 'folder' ? 'panel.menu.addFolder' : 'panel.menu.addLink')
          }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.menu-item-dialog {
  display: grid;
  gap: var(--space-m);

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__roles {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__role {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__switch-field {
    display: grid;
    gap: var(--space-2xs);
  }

  &__switch {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;

    :first-child:not(:last-child) {
      margin-right: auto;
    }
  }
}
</style>
