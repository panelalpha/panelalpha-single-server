<template>
  <span
    class="pro-badge"
    :class="`pro-badge--${plan}`"
    data-testid="pro-badge"
  >
    <svg
      aria-hidden="true"
      class="pro-badge__icon"
      fill="none"
      height="9"
      stroke="currentColor"
      stroke-linecap="round"
      stroke-width="3"
      viewBox="0 0 24 24"
      width="9"
    >
      <rect
        height="11"
        rx="2"
        width="18"
        x="3"
        y="11"
      />

      <path d="M7 11V7a5 5 0 0 1 10 0v4" />
    </svg>

    {{ planLabel(plan) }}
  </span>
</template>

<script lang="ts" setup>
  import type { ProPlan } from '@/shared/pro-features/pro-features'
  import { planLabel } from '@/shared/pro-features/pro-features'

  // The small "PRO" pill with a lock, next to a control the Community panel does not have. Props only: no session, no store, no event.
  withDefaults(defineProps<{
    plan?: ProPlan
  }>(), {
    plan: 'pro',
  })
</script>

<style lang="scss" scoped>
.pro-badge {
  display: inline-flex;
  gap: 3px;
  align-items: center;
  height: 18px;
  padding: 0 6px;
  border-radius: 9px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.04em;
  line-height: 18px;
  text-transform: uppercase;
  vertical-align: middle;
  white-space: nowrap;
}

// The colours come from the license tags: Pro keeps the brand tint, Business is gray.
.pro-badge--pro {
  background: var(--v-license-tag-pro-bg);
  color: var(--v-license-tag-pro-text);
}

.pro-badge--business {
  background: var(--v-license-tag-business-bg);
  color: var(--v-license-tag-business-text);
}

.pro-badge__icon {
  display: block;
  flex: none;
}
</style>
