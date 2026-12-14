<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { brandInitial, logoUrl, type ProjectBrand } from '../project/useProject'
import { useDarkTheme } from '../useTheme'

/**
 * The project's brand: its logo alone, which carries the name in its text
 * alternative, or else its initial on the accent colour followed by the
 * name. In the dark theme the logo for it shows, if there is one. `theme`
 * shows one theme's logo whatever the panel's, as previews need.
 * `withName: false` leaves the name to the surrounding text, such as the
 * sign-in heading. Wide logos keep their proportions: they are limited in
 * height (32 px in the sidebar, 48 px on the sign-in screen) and width. A
 * logo that cannot be loaded gives way to the initial and the name.
 */
const props = withDefaults(
  defineProps<{
    brand: ProjectBrand
    size?: 's' | 'l'
    withName?: boolean
    theme?: 'light' | 'dark'
  }>(),
  { size: 's', withName: true, theme: undefined },
)

const panelDark = useDarkTheme()
const initial = computed(() => brandInitial(props.brand.name))
const logo = computed(() => {
  const dark = props.theme === undefined ? panelDark.value : props.theme === 'dark'

  return (dark && props.brand.logoDark) || props.brand.logo
})
/** The logo file that failed to load, if any; a new one is tried again. */
const failed = ref<string | null>(null)
const showLogo = computed(() => logo.value && logo.value.file !== failed.value)

watch(
  () => logo.value?.file,
  () => {
    failed.value = null
  },
)
</script>

<template>
  <span class="project-brand" :class="`project-brand--${size}`">
    <img
      v-if="showLogo && logo"
      class="project-brand__logo"
      :src="logoUrl(logo)"
      :width="logo.width"
      :height="logo.height"
      :alt="withName ? brand.name : ''"
      @error="failed = logo?.file ?? null"
    />
    <template v-else>
      <span class="project-brand__mark" aria-hidden="true">{{ initial }}</span>
      <span v-if="withName" class="project-brand__name">{{ brand.name }}</span>
    </template>
  </span>
</template>

<style lang="scss" scoped>
.project-brand {
  display: flex;
  gap: 0.625rem;
  align-items: center;
  min-width: 0;

  &__logo {
    display: block;
    width: auto;
    max-width: 10rem;
    height: auto;
    max-height: 2rem;
    object-fit: contain;
  }

  &--l &__logo {
    max-width: 16rem;
    max-height: 3rem;
  }

  &__mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.5rem;
    height: 1.5rem;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-on-accent);
    background: var(--color-accent);
    border-radius: var(--radius-s);
  }

  &--l &__mark {
    width: 2rem;
    height: 2rem;
    font-size: var(--text-m);
    border-radius: var(--radius-m);
  }

  &__name {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
