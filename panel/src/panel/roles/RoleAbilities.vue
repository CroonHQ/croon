<script setup lang="ts">
import { computed } from 'vue'
import { useRoles } from '../auth/useRoles'
import { useSchema } from '../schema/useSchema'
import { describeRole, roleDescription } from './describe'

/**
 * What the role chosen in a role picker lets people do, under the picker,
 * so whoever hands out a role (to a person or an API token) sees what it
 * means without leaving for Team › Roles: its description and the same
 * summary that screen shows.
 */
const props = defineProps<{
  /** The element id, for the picker's `aria-describedby`. */
  id: string
  roleId: string
}>()

const roleList = useRoles()
const schema = useSchema()

const role = computed(() => roleList.roles.value.find((item) => item.id === props.roleId))
const description = computed(() => (role.value ? roleDescription(role.value) : ''))
const sentences = computed(() =>
  role.value
    ? describeRole(role.value, schema.contentModels.value, schema.schema.value?.locales ?? [])
    : [],
)
</script>

<template>
  <div :id="id" class="role-abilities" :hidden="!role">
    <p v-if="description" class="role-abilities__description">{{ description }}</p>
    <p v-for="(sentence, index) in sentences" :key="index" class="role-abilities__sentence">
      {{ sentence }}
    </p>
  </div>
</template>

<style lang="scss" scoped>
.role-abilities {
  display: grid;
  gap: var(--space-2xs);
  padding: var(--space-s);
  font-size: var(--text-s);
  color: var(--color-muted);
  background: var(--color-neutral-soft);
  border-radius: var(--radius-m);

  &[hidden] {
    display: none;
  }

  &__description {
    margin: 0;
    font-weight: 500;
    color: var(--color-text);
  }

  &__sentence {
    margin: 0;
  }
}
</style>
