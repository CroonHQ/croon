<script setup lang="ts">
/**
 * The column every screen sits in: centred, one width for every screen
 * (`--page-width`), with the same side gutter everywhere, so moving between
 * screens never shifts their edges. The page header goes inside it, so its
 * actions line up with the content's right edge. Beside a side panel (the
 * record editor, the model builder) it starts where it starts on every
 * other screen and gives up width on the right when the panel needs it.
 */
withDefaults(defineProps<{ besidePanel?: boolean }>(), { besidePanel: false })
</script>

<template>
  <div class="page-column" :class="{ 'page-column--beside-panel': besidePanel }">
    <slot />
  </div>
</template>

<style lang="scss" scoped>
.page-column {
  --page-column-width: calc(var(--page-width) + 2 * var(--page-gutter));

  width: 100%;
  max-width: var(--page-column-width);
  margin-inline: auto;
  padding-inline: var(--page-gutter);

  // `cqw` is the width of the panel's content area (`AppShell`), where a
  // centred column would start.
  &--beside-panel {
    width: auto;
    margin-right: 0;
    margin-left: max(0px, (100cqw - var(--page-column-width)) / 2);
  }
}
</style>
