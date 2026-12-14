<script setup lang="ts">
import { computed, reactive, ref, useTemplateRef, watch } from 'vue'
import { I18nT, useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import {
  builtInColumns,
  columnChoices,
  columnsFor,
  type ColumnChoice,
} from '../content/listColumns'
import { useSession } from '../auth/session'
import { usePreferences } from '../preferences/usePreferences'
import type { ListColumns, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'

/**
 * Chooses the columns of a model's record list: which fields show after the
 * title and in what order (a checkbox per field, which drags by its handle
 * or moves from the keyboard on it), and whether the languages, status, and
 * last change show; one line below the fields says where the list's image
 * is chosen. For the model (`scope="model"`, in the builder) the choice is everyone's and
 * can be turned off, so the list picks its columns by itself. For the
 * signed-in person (`scope="person"`, above the list) it is their own,
 * starting from the columns they see, and Reset goes back to the model's.
 * A form has no title column and offers every field, has no status or
 * languages, shows when each submission was received in place of the last
 * change, and has no image.
 */
const props = defineProps<{
  model: Model
  scope: 'model' | 'person'
}>()

const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const schema = useSchema()
const preferences = usePreferences()
const session = useSession()
const toasts = useToasts()
const { message, capture, clear } = useFormErrors()

const choosing = ref(false)
const choices = ref<ColumnChoice[]>([])
const builtIn = reactive({ languages: true, status: true, updated: true })
const saving = ref<'save' | 'reset' | null>(null)
const list = useTemplateRef('list')
const reorder = useReorderableList({
  list,
  keys: () => choices.value.map((choice) => choice.field.id),
  name: (id) => choices.value.find((choice) => choice.field.id === id)?.field.label ?? '',
  move: (from, to) => {
    choices.value = moveIndex(choices.value, from, to)
  },
})
const personal = computed(() => props.scope === 'person')
const isForm = computed(() => props.model.kind === 'form')
/** The words of this dialog: a form's where they differ from a model's. */
const words = computed(() => (isForm.value ? 'panel.listColumns.form' : 'panel.listColumns'))
/** Whether the person chose their own columns for this model. */
const hasOwn = computed(
  () => preferences.preferences.value.listColumns[props.model.id] !== undefined,
)
/** The field that gives the list its image, if the model has one. */
const previewField = computed(() =>
  props.model.fields.find((field) => field.id === props.model.previewImageField),
)
/** Above the list, people who can edit the model get a link to its builder; the builder itself is already there. */
const linksToBuilder = computed(() => personal.value && session.can('schema.manage'))
const translated = computed(
  () => schema.localeCodes.value.length > 1 && props.model.fields.some((field) => field.localized),
)

watch(open, (isOpen) => {
  if (!isOpen) return

  const current = personal.value
    ? columnsFor(props.model, preferences.preferences.value.listColumns)
    : props.model.listColumns

  clear()
  reorder.announcement.value = ''
  choosing.value = personal.value || props.model.listColumns !== undefined
  choices.value = columnChoices(props.model, current)
  Object.assign(builtIn, builtInColumns(current))
})

function chosenColumns(): ListColumns {
  return {
    fields: choices.value.filter((choice) => choice.chosen).map((choice) => choice.field.id),
    ...builtIn,
  }
}

/** Saves the choice, or with `reset`, goes back to the model's columns. */
async function save(reset = false): Promise<void> {
  saving.value = reset ? 'reset' : 'save'
  clear()

  try {
    if (personal.value) {
      await preferences.update({
        listColumns: { [props.model.id]: reset ? null : chosenColumns() },
      })
    } else {
      await schema.change('models.update', {
        id: props.model.id,
        listColumns: choosing.value ? chosenColumns() : null,
      })
    }

    open.value = false
    toasts.show(t(reset ? 'panel.toasts.columnsReset' : 'panel.toasts.columnsSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = null
  }
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="t(personal ? 'panel.listColumns.personalTitle' : 'panel.listColumns.title')"
    :description="t(`${words}.${personal ? 'personalDescription' : 'description'}`)"
  >
    <form class="list-columns" novalidate @submit.prevent="save()">
      <p v-if="message" class="list-columns__error" role="alert">{{ message }}</p>
      <label v-if="!personal" class="list-columns__switch">
        <AppSwitch v-model="choosing" />
        {{ t('panel.listColumns.choose') }}
      </label>
      <p v-if="!choosing" class="list-columns__hint">{{ t(`${words}.automatic`) }}</p>

      <template v-else>
        <fieldset class="list-columns__group">
          <legend class="list-columns__legend">{{ t('panel.listColumns.fields') }}</legend>
          <p v-if="choices.length === 0" class="list-columns__hint">
            {{ t(`${words}.noFields`) }}
          </p>
          <ol v-else ref="list" class="list-columns__list">
            <li
              v-for="choice in choices"
              :key="choice.field.id"
              class="list-columns__item"
              :class="{ 'list-columns__item--picked': reorder.picked.value === choice.field.id }"
              data-reorder-item
            >
              <DragHandle
                :item="choice.field.id"
                :name="choice.field.label"
                :picked="reorder.picked.value === choice.field.id"
                @keydown="reorder.onKeydown($event, choice.field.id)"
                @blur="reorder.onBlur(choice.field.id)"
              />
              <label class="list-columns__check">
                <input v-model="choice.chosen" type="checkbox" />
                {{ choice.field.label }}
              </label>
            </li>
          </ol>
        </fieldset>

        <I18nT
          v-if="!isForm"
          :keypath="previewField ? 'panel.listColumns.imageHintSet' : 'panel.listColumns.imageHint'"
          tag="p"
          class="list-columns__hint"
        >
          <template #field>
            <strong>{{ previewField?.label }}</strong>
          </template>
          <template #edit>
            <RouterLink
              v-if="linksToBuilder"
              :to="{ name: 'model', params: { id: model.id } }"
              @click="open = false"
            >
              {{ t('panel.models.edit') }}
            </RouterLink>
            <template v-else>{{ t('panel.models.edit') }}</template>
          </template>
        </I18nT>

        <fieldset class="list-columns__group">
          <legend class="list-columns__legend">{{ t('panel.listColumns.builtIn') }}</legend>
          <label v-if="translated" class="list-columns__check">
            <input v-model="builtIn.languages" type="checkbox" />
            {{ t('panel.records.languages') }}
          </label>
          <label v-if="!isForm" class="list-columns__check">
            <input v-model="builtIn.status" type="checkbox" />
            {{ t('panel.records.status') }}
          </label>
          <label class="list-columns__check">
            <input v-model="builtIn.updated" type="checkbox" />
            {{ t(isForm ? 'panel.listColumns.form.received' : 'panel.records.updated') }}
          </label>
        </fieldset>
      </template>

      <p class="visually-hidden" role="status">{{ reorder.announcement.value }}</p>

      <footer class="list-columns__actions">
        <AppButton
          v-if="personal && hasOwn"
          variant="secondary"
          :busy="saving === 'reset'"
          @click="save(true)"
        >
          {{ t(`${words}.reset`) }}
        </AppButton>
        <AppButton variant="secondary" @click="open = false">{{
          t('panel.common.close')
        }}</AppButton>
        <AppButton type="submit" :busy="saving === 'save'">{{ t('panel.common.save') }}</AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.list-columns {
  display: grid;
  gap: var(--space-m);

  &__switch,
  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__check {
    flex: 1;
    min-width: 0;
  }

  &__group {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
  }

  &__list {
    display: grid;
    gap: 2px;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__item {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 2.25rem;
    padding: 0 var(--space-s) 0 var(--space-2xs);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius);

    &--picked,
    &.reorder-dragging {
      border-color: var(--color-accent);
      box-shadow: var(--shadow-overlay);
    }

    // Set by SortableJS on the place the dragged item would land.
    &.reorder-ghost {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
      border-style: dashed;
      opacity: 0.6;
    }
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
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
