<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import RelationInput from './RelationInput.vue'

type LinkKind = 'path' | 'url' | 'record'

interface LinkValue {
  type: LinkKind
  value: string
}

/**
 * Where a link goes: a path of the site, a web address, or, when `models`
 * names some, a record chosen as `RelationInput` chooses one. The value is
 * `{ type: 'path' | 'url' | 'record', value }`, or null. Changing the kind
 * clears the value, since a path means nothing as a record. The server
 * checks the value.
 */
const props = withDefaults(
  defineProps<{
    id: string
    describedBy?: string
    invalid?: boolean
    /** The name of what is linked, in the record picker's title and its cards' accessible name. */
    label: string
    /** The IDs of the models a link to a record may point to; none offers no record link. */
    models?: readonly string[]
  }>(),
  { describedBy: undefined, models: () => [] },
)

const model = defineModel<unknown>({ required: true })

const { t } = useI18n()

const link = computed(() => {
  const value = model.value as Partial<LinkValue> | null

  return typeof value?.type === 'string' && typeof value.value === 'string'
    ? (value as LinkValue)
    : null
})
const kind = ref<LinkKind | null>(link.value?.type ?? 'path')
const kinds = computed(() =>
  (['path', 'url', ...(props.models.length > 0 ? ['record'] : [])] as LinkKind[]).map((value) => ({
    value,
    label: t(`panel.linkField.${value}`),
  })),
)
const chosen = computed({
  get: () => kind.value,
  set: (value: LinkKind | null) => {
    kind.value = value
    model.value = null
  },
})
const recordId = computed({
  get: () => (link.value?.type === 'record' ? link.value.value : null),
  set: (value: unknown) => {
    model.value = typeof value === 'string' ? { type: 'record', value } : null
  },
})

// The value changes under the field with the language being edited.
watch(link, (value) => {
  if (value) kind.value = value.type
})

function setText(event: Event): void {
  const value = (event.target as HTMLInputElement).value.trim()

  model.value = value === '' ? null : { type: kind.value, value }
}
</script>

<template>
  <div class="link-input">
    <SegmentedControl
      v-model="chosen"
      :name="`${id}-kind`"
      :options="kinds"
      :label="t('panel.linkField.kind')"
    />
    <RelationInput
      v-if="kind === 'record'"
      :id="id"
      v-model="recordId"
      :label="label"
      :models="models"
      :described-by="describedBy"
    />
    <input
      v-else
      :id="id"
      class="link-input__text"
      :type="kind === 'url' ? 'url' : 'text'"
      :value="link?.type === kind ? link.value : ''"
      :placeholder="kind === 'url' ? 'https://example.com' : '/contact'"
      :aria-describedby="describedBy"
      :aria-invalid="invalid"
      maxlength="2048"
      autocomplete="off"
      spellcheck="false"
      @input="setText"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.link-input {
  display: grid;
  gap: var(--space-xs);
  min-width: 0;

  > :first-child {
    justify-self: start;
    max-width: 100%;
  }

  &__text {
    @include text-control;
  }
}
</style>
