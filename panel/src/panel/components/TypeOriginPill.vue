<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { originLabel, PRO_ORIGIN } from '../schema/typeOrigin'
import { useSchema } from '../schema/useSchema'

/**
 * Where a field type comes from, for those who build models: `Pro` for
 * Croon Pro's types, the extension's name for an extension's, and nothing
 * for the core's. The server says which package registered each type
 * (`schema.get` › `typeOrigins`). Only the model builder and its type
 * picker show it, never what editors see. `id` lets the picker add it to
 * an option's description.
 */
const props = defineProps<{ type: string; id?: string }>()

const { t } = useI18n()
const schema = useSchema()

const origin = computed(() => schema.typeOrigin(props.type))
const description = computed(() =>
  origin.value === PRO_ORIGIN
    ? t('panel.fields.fromPro')
    : t('panel.fields.fromExtension', { name: origin.value }),
)
</script>

<template>
  <AppTooltip v-if="origin" :text="description">
    <span :id="id" class="type-origin">
      <span aria-hidden="true">{{ originLabel(origin) }}</span>
      <span class="visually-hidden">{{ description }}</span>
    </span>
  </AppTooltip>
</template>

<style lang="scss" scoped>
.type-origin {
  flex-shrink: 0;
  padding: 0.0625rem 0.4375rem;
  font-size: var(--text-xs);
  font-weight: 500;
  color: var(--color-accent);
  white-space: nowrap;
  background: var(--color-accent-soft);
  border-radius: 999px;
}
</style>
