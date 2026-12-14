<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import { conditionEditor, type ConditionTarget } from '../registries'
import { isConditionKey } from '../schema/fieldDialog'
import { addSection, fieldIdsOf, isSection, sectionPath, updateSection } from '../schema/layout'
import type { Condition, LayoutItem, Model, Section, SectionKind } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { layoutError } from './layoutError'

/**
 * Adds a tab or a group to a model's layout, or renames or collapses
 * `section`. When a package registers a condition editor, a group's
 * settings show it too, to set when the group shows. Every change saves
 * the whole layout through `models.update`.
 * Delete asks the builder to delete the section (`delete`): it confirms on
 * top of this dialog, which stays open until the section is gone.
 */
const props = defineProps<{
  model: Model
  layout: readonly LayoutItem[]
  /** The kind of a new section; ignored when editing one. */
  kind: SectionKind
  section?: Section
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ delete: [section: Section] }>()

const { t } = useI18n()
const schema = useSchema()
const toasts = useToasts()
const editor = conditionEditor()
/** Where the section sits in the layout last sent, which its errors' keys start with. */
const sentPath = ref<string>()
const { errors, message, capture, clear, fieldError } = useFormErrors(
  (key) => key.endsWith('.label') || conditionKeyOf(key) !== undefined,
)

const label = ref('')
const collapsed = ref(false)
const condition = ref<Condition | null>(null)
/** Where a new group goes: a tab's ID, or '' for the top level. */
const place = ref('')
const saving = ref(false)
const kind = computed(() => props.section?.kind ?? props.kind)
const tabs = computed(() =>
  props.layout.filter((item): item is Section => isSection(item) && item.kind === 'tab'),
)
const title = computed(() => {
  if (!props.section)
    return t(kind.value === 'tab' ? 'panel.layout.newTab' : 'panel.layout.newGroup')

  return t(kind.value === 'tab' ? 'panel.layout.editTab' : 'panel.layout.editGroup', {
    name: props.section.label,
  })
})
const conditionTarget = computed<ConditionTarget>(() => ({
  kind: 'group',
  id: props.section?.id,
  fieldIds: props.section ? fieldIdsOf(props.section) : [],
}))
/** The server reports a label by its place in the layout, such as `layout.2.label`. */
const labelError = computed(() => {
  const code = Object.entries(errors.value).find(([key]) => key.endsWith('.label'))?.[1]

  return code === undefined ? undefined : t(`panel.errors.${code}`)
})

/**
 * The key of an error of the group's condition as the condition editor
 * reads it (`condition.values.1`), from the server's (`layout.2.condition.values.1`),
 * while an editor shows it.
 */
function conditionKeyOf(key: string): string | undefined {
  const prefix = `${sentPath.value}.`

  if (editor === undefined || sentPath.value === undefined || !key.startsWith(prefix))
    return undefined

  const rest = key.slice(prefix.length)

  return isConditionKey(rest) ? rest : undefined
}

function conditionError(key: string): string | undefined {
  return sentPath.value === undefined ? undefined : fieldError(`${sentPath.value}.${key}`)
}

watch(open, (isOpen) => {
  if (!isOpen) return

  clear()
  label.value = props.section?.label ?? ''
  collapsed.value = props.section?.collapsed === true
  condition.value = props.section?.condition ?? null
  place.value = ''
})

async function store(layout: LayoutItem[], section: Section, toast: string): Promise<void> {
  saving.value = true
  clear()
  sentPath.value = sectionPath(layout, section)

  try {
    await schema.change('models.update', { id: props.model.id, layout })
    toasts.show(toast)
    open.value = false
  } catch (error) {
    capture(error)

    // Errors other than the name and the condition belong to the layout as a whole.
    if (
      labelError.value === undefined &&
      Object.keys(errors.value).some((key) => conditionKeyOf(key) === undefined)
    ) {
      message.value = layoutError(error)
    }
  } finally {
    saving.value = false
  }
}

function save(): Promise<void> {
  const name = label.value.trim()
  const group = kind.value === 'group'
  const changes = group ? { label: name, collapsed: collapsed.value } : { label: name }

  if (props.section?.id) {
    return store(
      updateSection(
        props.layout,
        props.section.id,
        group && editor ? { ...changes, condition: condition.value } : changes,
      ),
      props.section,
      t('panel.toasts.sectionSaved', { name }),
    )
  }

  const section: Section = {
    kind: kind.value,
    ...changes,
    ...(group && condition.value ? { condition: condition.value } : {}),
    items: [],
  }

  return store(
    addSection(props.layout, section, place.value || null),
    section,
    t('panel.toasts.sectionAdded', { name }),
  )
}

function remove(): void {
  if (props.section) emit('delete', props.section)
}
</script>

<template>
  <AppDialog v-model:open="open" :title="title" width="s">
    <form class="section-dialog" novalidate @submit.prevent="save">
      <p v-if="message" class="section-dialog__error" role="alert">{{ message }}</p>
      <FormField
        id="section-label"
        v-slot="{ describedBy }"
        :label="t('panel.layout.name')"
        :error="labelError"
      >
        <input
          id="section-label"
          v-model="label"
          :aria-describedby="describedBy"
          autocomplete="off"
          required
        />
      </FormField>
      <FormField
        v-if="!section && kind === 'group' && tabs.length > 0"
        id="section-place"
        :label="t('panel.layout.placeIn')"
      >
        <select id="section-place" v-model="place">
          <option value="">{{ t('panel.layout.topLevel') }}</option>
          <option v-for="tab in tabs" :key="tab.id" :value="tab.id">
            {{ t('panel.layout.tab', { name: tab.label }) }}
          </option>
        </select>
      </FormField>
      <div v-if="kind === 'group'" class="section-dialog__switch-field">
        <label class="section-dialog__switch">
          <AppSwitch v-model="collapsed" aria-describedby="section-collapsed-hint" />
          {{ t('panel.layout.collapsed') }}
        </label>
        <p id="section-collapsed-hint" class="section-dialog__hint">
          {{ t('panel.layout.collapsedHint') }}
        </p>
      </div>
      <component
        :is="editor.component"
        v-if="editor && kind === 'group'"
        v-model="condition"
        :model="model"
        :target="conditionTarget"
        :field-error="conditionError"
      />
      <footer class="section-dialog__actions">
        <AppButton v-if="section" variant="danger" @click="remove">
          {{ t('panel.common.delete') }}
        </AppButton>
        <AppButton type="submit" :busy="saving">
          {{
            section
              ? t('panel.common.save')
              : t(kind === 'tab' ? 'panel.layout.addTab' : 'panel.layout.addGroup')
          }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.section-dialog {
  display: grid;
  gap: var(--space-m);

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

  &__error {
    margin: 0;
    color: var(--color-danger);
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
