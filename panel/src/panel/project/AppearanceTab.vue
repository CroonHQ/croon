<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import ColorInput from '../components/ColorInput.vue'
import ProjectBrand from '../components/ProjectBrand.vue'
import { isHexColor } from '../editors/values'
import { accentPalette, lowContrast } from './accent'
import ProjectImageField from './ProjectImageField.vue'
import { useProject } from './useProject'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'
import { useDarkTheme } from '../useTheme'

/**
 * Settings › General › Appearance, for admins: the project's name, logos,
 * icon, and accent colour, shown on the sign-in screen, in the sidebar, and
 * in the tab, with a preview of the sidebar's header before saving. Each
 * image is uploaded as soon as it is chosen (`ProjectImageField`). Unsaved
 * changes are named beside Save, and leaving with them asks first. The
 * project's limits have a tab of their own (`LimitsTab`).
 */
const NAME_MAX_LENGTH = 60

/** Tells the screen whether the form holds unsaved changes, to mark this tab. */
const emit = defineEmits<{ changed: [changed: boolean] }>()

const { t } = useI18n()
const project = useProject()
const toasts = useToasts()
const dark = useDarkTheme()
const { message, capture, clear, fieldError } = useFormErrors(['name', 'accentColor'])

const form = reactive({
  name: '',
  accentColor: null as unknown,
})
const saving = ref(false)

// Each value follows the server only when it changes there, so an image
// upload or removal keeps unsaved edits of the name and the colour.
watch(
  () => project.brand.value.name,
  (name) => {
    form.name = name
  },
  { immediate: true },
)
watch(
  () => project.brand.value.accentColor,
  (color) => {
    form.accentColor = color
  },
  { immediate: true },
)

/** The colour as it saves: none for an empty field. */
const savedColor = computed(() =>
  typeof form.accentColor === 'string' && form.accentColor !== '' ? form.accentColor : null,
)
/** Whether the form differs from the settings saved on the server. */
const dirty = computed(
  () =>
    form.name !== project.brand.value.name ||
    savedColor.value?.toLowerCase() !== project.brand.value.accentColor?.toLowerCase(),
)
watch(dirty, (changed) => emit('changed', changed), { immediate: true })
const { asking, leave } = useLeaveGuard(() => dirty.value && !saving.value)

const accent = computed(() =>
  typeof form.accentColor === 'string' && isHexColor(form.accentColor, false)
    ? form.accentColor
    : null,
)
/** The accent tokens of the preview, in the theme being shown. */
const previewStyle = computed(() => {
  const palette = accent.value ? accentPalette(accent.value) : null
  const colors = palette && (dark.value ? palette.dark : palette.light)

  return colors
    ? {
        '--color-accent': colors.accent,
        '--color-accent-soft': colors.soft,
        '--color-on-accent': colors.onAccent,
      }
    : {}
})
/** The settings as saved now, which another admin may have changed since the panel loaded. */
onMounted(() => void project.load().catch(() => undefined))

const preview = computed(() => ({
  ...project.brand.value,
  name: form.name.trim() || project.brand.value.name,
  accentColor: accent.value,
}))

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    await project.update({ name: form.name, accentColor: savedColor.value })
    // The form takes what the server kept, trimmed and normalized, so it
    // is no longer marked as changed.
    form.name = project.brand.value.name
    form.accentColor = project.brand.value.accentColor
    toasts.show(t('panel.toasts.projectSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="appearance">
    <div class="appearance__body">
      <figure class="appearance__preview" :style="previewStyle">
        <span class="appearance__preview-header">
          <ProjectBrand :brand="preview" />
        </span>
        <span class="appearance__preview-link">{{ t('panel.dashboard.title') }}</span>
        <figcaption class="appearance__caption">{{ t('panel.project.preview') }}</figcaption>
      </figure>

      <div class="appearance__images">
        <ProjectImageField image="logo" />
        <ProjectImageField image="logoDark" />
        <ProjectImageField image="icon" />
      </div>

      <form class="appearance__form" novalidate @submit.prevent="save">
        <p v-if="message" class="appearance__error" role="alert">{{ message }}</p>
        <FormField
          id="project-name"
          :label="t('panel.project.name')"
          :error="fieldError('name')"
          required
        >
          <template #default="{ describedBy }">
            <input
              id="project-name"
              v-model="form.name"
              :maxlength="NAME_MAX_LENGTH"
              autocomplete="off"
              :aria-describedby="describedBy"
              :aria-invalid="fieldError('name') !== undefined"
            />
          </template>
        </FormField>
        <FormField
          id="project-accent"
          :label="t('panel.project.accentColor')"
          :hint="t('panel.project.accentHint')"
          :error="fieldError('accentColor')"
        >
          <template #default="{ describedBy }">
            <div class="appearance__accent">
              <ColorInput
                id="project-accent"
                v-model="form.accentColor"
                :alpha="false"
                :described-by="describedBy"
                :invalid="fieldError('accentColor') !== undefined"
              />
              <AppButton v-if="form.accentColor" variant="ghost" @click="form.accentColor = null">
                {{ t('panel.project.defaultAccent') }}
              </AppButton>
            </div>
          </template>
        </FormField>
        <AppNotice v-if="accent && lowContrast(accent)" tone="warning" :icon="TriangleAlert">
          {{ t('panel.project.lowContrast') }}
        </AppNotice>
        <footer class="appearance__actions">
          <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
          <span v-if="dirty" class="appearance__unsaved">{{ t('panel.common.unsaved') }}</span>
        </footer>
      </form>
    </div>
    <ConfirmDialog
      v-model:open="asking"
      :title="t('panel.project.leave.title')"
      :action="t('panel.project.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.project.leave.text') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.appearance {
  display: grid;
  gap: var(--space-m);
  padding-bottom: var(--space-xl);

  &__body {
    display: grid;
    gap: var(--space-l);
    max-width: var(--form-width);
  }

  &__preview {
    display: grid;
    gap: 2px;
    width: min(100%, var(--sidebar-width));
    margin: 0;
    padding: var(--space-s) 0.625rem;
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__preview-header {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    padding: 0.375rem var(--space-xs) var(--space-s);
    font-weight: 600;
  }

  &__preview-link {
    padding: 0.3125rem var(--space-xs);
    font-size: 0.84375rem;
    font-weight: 500;
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: var(--radius-s);
  }

  &__caption {
    margin: 0;
    padding: var(--space-xs) var(--space-xs) 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__form {
    display: grid;
    gap: var(--space-m);
  }

  &__accent {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
  }

  // Apart from the form: each image saves as soon as it is chosen, without Save.
  &__images {
    display: grid;
    gap: var(--space-l);
    padding-bottom: var(--space-l);
    border-bottom: 1px solid var(--color-border);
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
