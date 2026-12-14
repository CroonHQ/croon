<script setup lang="ts">
import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import ModelBuilder from '../builder/ModelBuilder.vue'
import PageColumn from '../components/PageColumn.vue'
import { builderRoute, inArea, type SchemaArea } from '../schema/modelKinds'
import { useSchema } from '../schema/useSchema'

/**
 * The page of one model, block, or form in the Schema area: its
 * builder, or a notice when it does not exist. A model opened under
 * another area's address moves to its own.
 */
const props = defineProps<{
  area: SchemaArea
}>()

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const schema = useSchema()

const found = computed(() => schema.modelById(String(route.params.id)))
const model = computed(() =>
  found.value && inArea(found.value, props.area) ? found.value : undefined,
)

watch(
  found,
  (value) => {
    if (value && !inArea(value, props.area)) void router.replace(builderRoute(value))
  },
  { immediate: true },
)
</script>

<template>
  <ModelBuilder v-if="model" :model="model" />
  <PageColumn v-else-if="!found">
    <p class="model-view__missing">{{ t(`panel.${area}.missing`) }}</p>
  </PageColumn>
</template>

<style lang="scss" scoped>
.model-view__missing {
  margin: 0;
  padding: var(--space-l) 0;
  color: var(--color-muted);
}
</style>
