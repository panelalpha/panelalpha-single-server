<template>
  <ul
    v-if="reasons.length > 0"
    v-bind="$attrs"
    class="failure-reasons"
    :class="{ 'failure-reasons--clamped': clamped }"
  >
    <li
      v-for="reason in reasons"
      :key="reason"
      class="failure-reasons__item"
      :title="reason"
    >
      {{ reason }}
    </li>
  </ul>
</template>

<script lang="ts" setup>
  // Why a project or a staging copy failed (`statusWarnings` of a `failed` project: the server's sentences), shown next to
  // the failed state wherever it appears: the card, its hover overlay, the list's failed tooltip and the staging menus. A
  // failed project never opens its page, so these are the places a client reads the reason. Nothing without a reason.
  // `clamped` keeps a long reason to a few lines where space is fixed (the card overlay); the full text is its title.
  // `class` and `data-testid` land on the list (`inheritAttrs: false`, so nothing renders without a reason).
  defineOptions({ inheritAttrs: false })

  withDefaults(defineProps<{
    reasons: string[]
    clamped?: boolean
  }>(), {
    clamped: false,
  })
</script>

<style lang="scss" scoped>
.failure-reasons {
  list-style: none;
  margin: 0;
  padding: 0;
  font-size: 12px;
  line-height: 16px;
  color: var(--v-error-base);
  white-space: normal;
}

.failure-reasons__item {
  white-space: pre-line;
  overflow-wrap: anywhere;
  word-break: normal;

  & + & {
    margin-top: 4px;
  }
}

.failure-reasons--clamped .failure-reasons__item {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 3;
  line-clamp: 3;
  overflow: hidden;
}
</style>
