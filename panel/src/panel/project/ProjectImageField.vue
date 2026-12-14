<script setup lang="ts">
import { ImageUp, Trash2 } from '@lucide/vue'
import { computed, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import ProjectBrand from '../components/ProjectBrand.vue'
import { useToasts } from '../toasts'
import { tabIcon, useProject, type ProjectImage } from './useProject'

/**
 * One of the images that brand the panel in Settings › General: the logo,
 * the logo for the dark theme, or the tab's icon, each shown as it looks
 * where it is used (a logo on the sidebar's colour in its theme, the icon
 * at a tab's size) and uploaded as soon as it is chosen, apart from the
 * form and its Save. The type and size are checked here to answer at once;
 * the server checks them again, with the dimensions each image needs.
 */
const props = defineProps<{ image: ProjectImage }>()

const TYPES = ['image/png', 'image/jpeg', 'image/webp']
const MAX_BYTES = 1_048_576
/** Croon's own icon, which `index.html` links, beside the panel's files. */
const CROON_ICON = 'favicon.svg'

const { t, te } = useI18n()
const project = useProject()
const toasts = useToasts()
const busy = ref<'upload' | 'remove' | null>(null)
const error = ref('')
const confirming = ref(false)
const fileInput = useTemplateRef<HTMLInputElement>('file')

const current = computed(() => project.brand.value[props.image])
const id = computed(() => `project-${props.image}`)
const icon = computed(() => tabIcon(project.brand.value) ?? CROON_ICON)

function text(key: string): string {
  return t(`panel.project.images.${props.image}.${key}`)
}

function message(failure: unknown): string {
  // The web server refused the request before Croon saw it (nginx's `client_max_body_size`).
  if (failure instanceof ApiError && failure.status === 413)
    return t('panel.project.imageErrors.serverLimit')

  const code = failure instanceof ApiError ? Object.values(failure.errors)[0] : undefined

  return code && te(`panel.project.imageErrors.${code}`)
    ? t(`panel.project.imageErrors.${code}`)
    : t('panel.errors.unexpected')
}

async function upload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  error.value = ''

  if (!file) return

  if (!TYPES.includes(file.type)) {
    error.value = t('panel.project.imageErrors.unsupported_type')

    return
  }

  if (file.size > MAX_BYTES) {
    error.value = t('panel.project.imageErrors.too_large')

    return
  }

  busy.value = 'upload'

  try {
    await project.uploadImage(props.image, file)
    toasts.show(text('uploaded'))
  } catch (failure) {
    error.value = message(failure)
  } finally {
    busy.value = null
  }
}

async function remove(): Promise<void> {
  busy.value = 'remove'
  error.value = ''

  try {
    await project.removeImage(props.image)
    toasts.show(text('removed'))
  } catch (failure) {
    error.value = message(failure)
  } finally {
    busy.value = null
    confirming.value = false
  }
}
</script>

<template>
  <section class="project-image" :aria-labelledby="`${id}-heading`">
    <h2 :id="`${id}-heading`" class="project-image__heading">{{ text('label') }}</h2>
    <p class="project-image__hint">{{ text('hint') }}</p>
    <div class="project-image__row">
      <span
        class="project-image__frame"
        :class="{
          'project-image__frame--dark': image === 'logoDark',
          'project-image__frame--icon': image === 'icon',
        }"
      >
        <img
          v-if="image === 'icon'"
          class="project-image__icon"
          :src="icon"
          width="32"
          height="32"
          alt=""
        />
        <ProjectBrand
          v-else
          :brand="project.brand.value"
          size="l"
          :with-name="false"
          :theme="image === 'logoDark' ? 'dark' : 'light'"
        />
      </span>
      <input
        :id="`${id}-file`"
        ref="file"
        class="visually-hidden"
        type="file"
        tabindex="-1"
        aria-hidden="true"
        :accept="TYPES.join(',')"
        @change="upload"
      />
      <AppButton variant="secondary" :busy="busy === 'upload'" @click="fileInput?.click()">
        <AppIcon :icon="ImageUp" />
        {{ text(current ? 'replace' : 'upload') }}
      </AppButton>
      <AppButton v-if="current" variant="ghost" @click="confirming = true">
        <AppIcon :icon="Trash2" />
        {{ text('remove') }}
      </AppButton>
    </div>
    <p v-if="error" :id="`${id}-error`" class="project-image__error" role="alert">
      {{ error }}
    </p>
    <ConfirmDialog
      v-model:open="confirming"
      :title="text('removeTitle')"
      :action="text('remove')"
      :busy="busy === 'remove'"
      @confirm="remove"
    >
      <p>{{ text('removeText') }}</p>
    </ConfirmDialog>
  </section>
</template>

<style lang="scss" scoped>
.project-image {
  display: grid;
  gap: var(--space-xs);

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__row {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  // Each logo on the sidebar's colour in the theme it is for, whatever the
  // panel's theme, so both can be judged from either: the text, surface, and
  // border tokens of each theme in `styles/main.scss`.
  &__frame {
    display: grid;
    place-items: center;
    min-width: 4rem;
    height: 3.5rem;
    margin-right: var(--space-xs);
    padding: var(--space-xs);
    color: #17181c;
    background: #f4f4f6;
    border: 1px solid #e8e9ec;
    border-radius: var(--radius-m);

    &--dark {
      color: #ececee;
      background: #0e0e10;
      border-color: #2f3035;
    }

    &--icon {
      min-width: 3.5rem;
      background: var(--color-surface);
      border-color: var(--color-border);
    }
  }

  &__icon {
    display: block;
    width: 2rem;
    height: 2rem;
    object-fit: contain;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }
}
</style>
