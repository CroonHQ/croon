<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import { formatBytes } from '../media/assets'
import { useProject } from './useProject'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'

/**
 * Settings › General › Limits, for admins: the largest upload the media
 * library accepts, with how this server takes uploads, and how many
 * revisions each record keeps. Unsaved changes are named beside Save, and
 * leaving with them asks first. Neither the environment nor schema editing
 * can change here: only `config.php` sets them.
 */

/** Tells the screen whether the form holds unsaved changes, to mark this tab. */
const emit = defineEmits<{ changed: [changed: boolean] }>()

const { t, locale } = useI18n()
const project = useProject()
const toasts = useToasts()
const { message, capture, clear, fieldError } = useFormErrors(['maxUploadMb', 'keepRevisions'])

// A number input's `v-model` holds a number once typed in, and a string while empty.
const form = reactive<{ maxUploadMb: string | number; keepRevisions: string | number }>({
  maxUploadMb: '',
  keepRevisions: '',
})
const saving = ref(false)

/** A number setting as its field holds it: empty while the server has none. */
function numberField(value: number | null): string {
  return value === null ? '' : String(value)
}

/** What a field holds, as text, to compare with the saved setting. */
function entered(value: string | number): string {
  return String(value).trim()
}

/** A field's number to save, or nothing to leave the setting as it is. */
function toSave(value: string | number): number | undefined {
  return entered(value) === '' ? undefined : Number(value)
}

// Each value follows the server only when it changes there, so the
// settings arriving keep an edit of the other one.
watch(
  () => project.maxUploadMb.value,
  (megabytes) => {
    form.maxUploadMb = numberField(megabytes)
  },
  { immediate: true },
)
watch(
  () => project.keepRevisions.value,
  (count) => {
    form.keepRevisions = numberField(count)
  },
  { immediate: true },
)

/** Whether the form differs from the settings saved on the server. */
const dirty = computed(
  () =>
    entered(form.maxUploadMb) !== numberField(project.maxUploadMb.value) ||
    entered(form.keepRevisions) !== numberField(project.keepRevisions.value),
)
watch(dirty, (changed) => emit('changed', changed), { immediate: true })
const { asking, leave } = useLeaveGuard(() => dirty.value && !saving.value)

/** The limits and how this server takes uploads, once the settings have loaded. */
onMounted(() => void project.load().catch(() => undefined))

const uploadNote = computed(() => {
  const limits = project.uploadLimits.value

  if (!limits) return ''

  return limits.requestBytes > 0
    ? t('panel.project.uploadLimits', {
        chunk: formatBytes(limits.chunkBytes, locale.value),
        request: formatBytes(limits.requestBytes, locale.value),
      })
    : t('panel.project.uploadChunks', { chunk: formatBytes(limits.chunkBytes, locale.value) })
})

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    const maxUploadMb = toSave(form.maxUploadMb)
    const keepRevisions = toSave(form.keepRevisions)

    await project.update({
      ...(maxUploadMb === undefined ? {} : { maxUploadMb }),
      ...(keepRevisions === undefined ? {} : { keepRevisions }),
    })
    // The form takes what the server kept, so it is no longer marked as changed.
    form.maxUploadMb = numberField(project.maxUploadMb.value)
    form.keepRevisions = numberField(project.keepRevisions.value)
    toasts.show(t('panel.toasts.limitsSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="limits">
    <form class="limits__form" novalidate @submit.prevent="save">
      <p v-if="message" class="limits__error" role="alert">{{ message }}</p>
      <FormField
        id="project-max-upload"
        :label="t('panel.project.maxUpload')"
        :hint="`${t('panel.project.maxUploadHint')} ${uploadNote}`.trim()"
        :error="fieldError('maxUploadMb')"
      >
        <template #default="{ describedBy }">
          <span class="limits__upload">
            <input
              id="project-max-upload"
              v-model="form.maxUploadMb"
              type="number"
              min="1"
              max="2048"
              step="1"
              inputmode="numeric"
              :aria-describedby="describedBy"
              :aria-invalid="fieldError('maxUploadMb') !== undefined"
            />
            <span aria-hidden="true">{{ t('panel.project.megabytes') }}</span>
          </span>
        </template>
      </FormField>
      <FormField
        id="project-keep-revisions"
        :label="t('panel.project.keepRevisions')"
        :hint="t('panel.project.keepRevisionsHint')"
        :error="fieldError('keepRevisions')"
      >
        <template #default="{ describedBy }">
          <input
            id="project-keep-revisions"
            v-model="form.keepRevisions"
            class="limits__count"
            type="number"
            min="1"
            max="500"
            step="1"
            inputmode="numeric"
            :aria-describedby="describedBy"
            :aria-invalid="fieldError('keepRevisions') !== undefined"
          />
        </template>
      </FormField>
      <footer class="limits__actions">
        <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
        <span v-if="dirty" class="limits__unsaved">{{ t('panel.common.unsaved') }}</span>
      </footer>
    </form>
    <ConfirmDialog
      v-model:open="asking"
      :title="t('panel.project.leave.title')"
      :action="t('panel.project.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.project.leave.limitsText') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.limits {
  padding-bottom: var(--space-xl);

  &__form {
    display: grid;
    gap: var(--space-m);
    max-width: var(--form-width);
  }

  &__upload {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
    color: var(--color-muted);

    input {
      width: 7rem;
    }
  }

  &__count {
    width: 7rem;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__unsaved {
    font-size: var(--text-s);
    color: var(--color-faint);
  }
}
</style>
