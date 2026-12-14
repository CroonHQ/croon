<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import {
  DATE_FORMATS,
  formatCalendarDate,
  formatDateTime,
  type DateFormat,
} from '../../shared/format'
import { i18n, isLocale, localeName, LOCALES } from '../../shared/i18n'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import TimeZonePicker from '../components/TimeZonePicker.vue'
import {
  browserTimeZone,
  isTimeZone,
  regionUses24Hours,
  useDateFormat,
  usePreferences,
  type PreferenceChanges,
} from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { THEME_ICONS, THEMES, type Theme } from '../useTheme'

/**
 * The signed-in person's preferences: theme, panel language, how dates and
 * times are written (format, 24-hour clock, time zone), each previewed with
 * the current moment. They are stored on the server and follow the person
 * to every device. The theme and the language apply and save as soon as
 * they are chosen, like the sidebar's quick switch; the rest saves with the
 * form.
 */
const { t } = useI18n()
const preferences = usePreferences()
const dates = useDateFormat()
const toasts = useToasts()
const { message, capture, clear, fieldError } = useFormErrors(['dateFormat', 'timeZone'])

const form = reactive({
  dateFormat: 'system' as DateFormat,
  clock24: false,
  timeZone: '',
})
const saving = ref(false)
const now = new Date()
const today = now.toISOString().slice(0, 10)

// Only the form's own preferences: saving the theme keeps unsaved edits here.
watch(
  [
    () => preferences.preferences.value.dateFormat,
    () => preferences.preferences.value.clock24,
    () => preferences.preferences.value.timeZone,
  ],
  ([dateFormat, clock24, timeZone]) => {
    Object.assign(form, {
      dateFormat,
      clock24: clock24 ?? regionUses24Hours(),
      timeZone: timeZone ?? browserTimeZone(),
    })
  },
  { immediate: true },
)

/** Shows the chosen theme at once and saves it; a refused save brings back the one before. */
const theme = computed<Theme>({
  get: () => preferences.preferences.value.theme,
  set: (value) => {
    preferences.update({ theme: value }).catch(() => {
      toasts.show(t('panel.toasts.preferencesFailed'), 'error')
    })
  },
})

const themes = computed(() =>
  THEMES.map((value) => ({ value, label: t(`panel.preferences.themes.${value}`) })),
)

/** Shows the panel in the chosen language at once and saves it; a refused save brings back the one before. */
const language = computed<string>({
  get: () => preferences.preferences.value.language ?? i18n.global.locale.value,
  set: (value) => {
    if (!isLocale(value)) return

    preferences.update({ language: value }).catch(() => {
      toasts.show(t('panel.toasts.preferencesFailed'), 'error')
    })
  },
})
// Each language in its own name, so people find theirs whatever the panel shows.
const languages = LOCALES.map((code) => ({ code, name: localeName(code) }))

/** How the form's choices write this moment, before they are saved. */
const display = computed(() => ({
  ...dates.display.value,
  dateFormat: form.dateFormat,
  clock24: form.clock24,
  timeZone: isTimeZone(form.timeZone) ? form.timeZone : dates.display.value.timeZone,
}))
const preview = computed(() => formatDateTime(now.toISOString(), display.value))

function dateFormatLabel(format: DateFormat): string {
  return t('panel.preferences.dateFormats.' + format, {
    example: formatCalendarDate(today, { ...display.value, dateFormat: format }),
  })
}

async function save(): Promise<void> {
  const current = preferences.preferences.value
  const changes: PreferenceChanges = {
    dateFormat: form.dateFormat,
    timeZone: form.timeZone,
  }

  // A clock left as the region has it keeps following the region.
  if (current.clock24 !== null || form.clock24 !== regionUses24Hours()) {
    changes.clock24 = form.clock24
  }

  saving.value = true
  clear()

  try {
    await preferences.update(changes)
    toasts.show(t('panel.toasts.preferencesSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageColumn class="preferences">
    <PageHeader
      :title="t('panel.preferences.title')"
      :description="t('panel.preferences.description')"
    />
    <form class="preferences__form" novalidate @submit.prevent="save">
      <p v-if="message" class="preferences__error" role="alert">{{ message }}</p>

      <fieldset class="preferences__group">
        <legend class="preferences__legend">{{ t('panel.preferences.appearance') }}</legend>
        <FormField
          id="preferences-theme"
          :label="t('panel.preferences.theme')"
          :hint="t('panel.preferences.themeHint')"
        >
          <template #default="{ describedBy }">
            <SegmentedControl
              v-model="theme"
              name="preferences-theme"
              :options="themes"
              labelledby="preferences-theme-label"
              :described-by="describedBy"
            >
              <template #option="{ option }">
                <AppIcon :icon="THEME_ICONS[option.value]" :size="14" />
                {{ option.label }}
              </template>
            </SegmentedControl>
          </template>
        </FormField>
        <FormField
          id="preferences-language"
          :label="t('panel.preferences.language')"
          :hint="t('panel.preferences.languageHint')"
        >
          <template #default="{ describedBy }">
            <select id="preferences-language" v-model="language" :aria-describedby="describedBy">
              <option
                v-for="option in languages"
                :key="option.code"
                :value="option.code"
                :lang="option.code"
              >
                {{ option.name }}
              </option>
            </select>
          </template>
        </FormField>
      </fieldset>

      <fieldset class="preferences__group">
        <legend class="preferences__legend">{{ t('panel.preferences.dates') }}</legend>
        <FormField
          id="preferences-date-format"
          :label="t('panel.preferences.dateFormat')"
          :error="fieldError('dateFormat')"
        >
          <select id="preferences-date-format" v-model="form.dateFormat">
            <option v-for="format in DATE_FORMATS" :key="format" :value="format">
              {{ dateFormatLabel(format) }}
            </option>
          </select>
        </FormField>
        <label class="preferences__switch">
          <AppSwitch v-model="form.clock24" />
          {{ t('panel.preferences.clock24') }}
        </label>
        <FormField
          id="preferences-time-zone"
          :label="t('panel.preferences.timeZone')"
          :hint="t('panel.preferences.timeZoneHint')"
          :error="fieldError('timeZone')"
        >
          <template #default="{ describedBy }">
            <TimeZonePicker
              id="preferences-time-zone"
              v-model="form.timeZone"
              :described-by="describedBy"
              :invalid="Boolean(fieldError('timeZone'))"
            />
          </template>
        </FormField>
        <p class="preferences__preview" aria-live="polite">
          {{ t('panel.preferences.preview', { moment: preview }) }}
        </p>
      </fieldset>

      <footer class="preferences__actions">
        <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
      </footer>
    </form>
  </PageColumn>
</template>

<style lang="scss" scoped>
.preferences {
  padding-bottom: var(--space-xl);

  &__form {
    display: grid;
    gap: var(--space-l);
    max-width: var(--form-width);
  }

  &__group {
    display: grid;
    gap: var(--space-m);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__legend {
    margin-bottom: var(--space-s);
    padding: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
  }

  &__switch {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__preview {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
  }
}
</style>
