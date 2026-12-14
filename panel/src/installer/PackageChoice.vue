<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { packageDate } from './restore'
import { choiceOf, EXAMPLE_CHOICE, startOf } from './startChoice'
import type { InstallPackage } from './types'

/**
 * The packages found in `storage/packages/` as a list of radio buttons,
 * optionally after starting empty (`emptyLabel`) and starting with the
 * example project (`exampleLabel`). The example is disabled, saying why,
 * when the server cannot take it (`exampleRefusal`); so is a package that
 * cannot start an installation, so a file uploaded by mistake is explained.
 */
defineProps<{
  legend: string
  name: string
  packages: readonly InstallPackage[]
  emptyLabel?: string
  emptyHelp?: string
  exampleLabel?: string
  exampleHelp?: string
  exampleRefusal?: string
}>()

const model = defineModel<string | null>({ required: true })
const example = defineModel<boolean>('example', { default: false })
/** The one value of the radio group: the example, or the package file chosen, or null for empty. */
const choice = computed({
  get: () => choiceOf(example.value, model.value),
  set: (value) => {
    const start = startOf(value)

    example.value = start.example
    model.value = start.file
  },
})
const { t, te, locale } = useI18n()

function environment(name: string): string {
  const key = `install.account.environments.${name}.label`

  // Named mid-sentence: "from production".
  return (te(key) ? t(key) : name).toLocaleLowerCase(locale.value)
}

function refusal(item: InstallPackage): string {
  const reason = item.refusal?.reason ?? 'package_invalid'
  const details = item.refusal?.details ?? {}
  const extensions = Array.isArray(details.extensions) ? details.extensions.join(', ') : ''

  return t(`install.package.refusals.${reason}`, {
    php: typeof details.php === 'string' ? details.php : '',
    version: typeof details.version === 'string' ? details.version : '',
    extensions,
  })
}
</script>

<template>
  <fieldset class="package-choice">
    <legend class="package-choice__legend">{{ legend }}</legend>
    <label v-if="emptyLabel" class="package-choice__option">
      <input
        v-model="choice"
        class="package-choice__input"
        type="radio"
        :name="name"
        :value="null"
      />
      <span class="package-choice__text">
        <span class="package-choice__label">{{ emptyLabel }}</span>
        <span class="package-choice__help">{{ emptyHelp }}</span>
      </span>
    </label>
    <label
      v-if="exampleLabel"
      class="package-choice__option"
      :class="{ 'package-choice__option--refused': exampleRefusal }"
    >
      <input
        v-model="choice"
        class="package-choice__input"
        type="radio"
        :name="name"
        :value="EXAMPLE_CHOICE"
        :disabled="Boolean(exampleRefusal)"
      />
      <span class="package-choice__text">
        <span class="package-choice__label">{{ exampleLabel }}</span>
        <span class="package-choice__help">{{ exampleHelp }}</span>
        <span v-if="exampleRefusal" class="package-choice__refusal">{{ exampleRefusal }}</span>
      </span>
    </label>
    <label
      v-for="item in packages"
      :key="item.file"
      class="package-choice__option"
      :class="{ 'package-choice__option--refused': item.refusal !== null }"
    >
      <input
        v-model="choice"
        class="package-choice__input"
        type="radio"
        :name="name"
        :value="item.file"
        :disabled="item.refusal !== null"
      />
      <span class="package-choice__text">
        <span class="package-choice__label">{{ item.package?.origin.name || item.file }}</span>
        <span v-if="item.package" class="package-choice__help">
          {{
            t('install.package.made', {
              environment: environment(item.package.origin.environment),
              date: packageDate(item.package.createdAt, locale),
              version: item.package.croonVersion,
            })
          }}
          {{
            t('install.package.holds', {
              records: item.package.counts.records ?? 0,
              assets: item.package.counts.assets ?? 0,
            })
          }}
          <template v-if="item.package.sealed">{{ t('install.package.sealed') }}</template>
        </span>
        <span v-if="item.refusal" class="package-choice__refusal">{{ refusal(item) }}</span>
        <span class="package-choice__file">{{ item.file }}</span>
      </span>
    </label>
  </fieldset>
</template>

<style lang="scss" scoped>
.package-choice {
  display: grid;
  gap: var(--space-xs);
  margin: 0;
  padding: 0;
  border: 0;

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__option {
    display: flex;
    gap: var(--space-s);
    align-items: flex-start;
    padding: var(--space-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
    cursor: pointer;

    &:hover {
      border-color: var(--color-border-strong);
    }

    &:has(:checked) {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }

    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }

    &--refused {
      cursor: default;
      opacity: 0.75;

      &:hover {
        border-color: var(--color-border);
      }
    }
  }

  &__input {
    margin: 0.3rem 0 0;
    accent-color: var(--color-accent);
  }

  &__text {
    display: grid;
    gap: 0.125rem;
    min-width: 0;
  }

  &__label {
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__help,
  &__refusal,
  &__file {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__refusal {
    color: var(--color-danger);
  }

  &__file {
    overflow-wrap: anywhere;
    font-family: var(--font-mono);
  }
}
</style>
