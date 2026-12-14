<template>
  <li class="address-list__row">
    <div class="address-list__main">
      <div class="address-list__name">
        <a
          v-if="safeHref"
          class="address-list__address"
          :href="safeHref"
          rel="noopener noreferrer"
          target="_blank"
          :title="address"
        >{{ address }}</a>

        <span
          v-else
          class="address-list__address"
        >{{ address }}</span>

        <CopyTextButton
          :aria-label="`${copyLabel}: ${address}`"
          :data-testid="copyTestId"
          :text="copyText"
        />
      </div>

      <div
        class="address-list__meta"
        :data-testid="metaTestId"
        :title="metaTitle"
      >
        <slot name="meta" />
      </div>

      <slot name="extra" />
    </div>

    <div
      v-if="$slots.actions"
      class="address-list__actions"
    >
      <slot name="actions" />
    </div>
  </li>
</template>

<script lang="ts" setup>
  // One address of a dialog list (Public address, Public URLs): the address as a link (or plain text without `href`), a copy button, a
  // meta line, and buttons on the right. Texts and aria labels come in as props, so the kit stays free of translations.
  import { computed } from 'vue'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'

  const props = defineProps<{
    /** The shown text. */
    address: string
    /** A link target. Without it, or when it is not an http(s) URL, the address is plain text. */
    href?: string
    /** What the copy button copies. */
    copyText: string
    /** The aria label of the copy button; the address is added after it, so each row has its own name. */
    copyLabel: string
    copyTestId?: string
    metaTestId?: string
    metaTitle?: string
  }>()

  // A `javascript:` or `data:` value would become a clickable link, so only http(s) makes one.
  const safeHref = computed(() => (props.href && /^https?:\/\//i.test(props.href) ? props.href : undefined))
</script>

<style lang="scss" scoped>
.address-list__row {
  display: flex;
  padding: 12px 0;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  border-top: 1px solid var(--v-gray-lighten2);

  &:first-child {
    border-top: 0;
  }
}

.address-list__main {
  min-width: 0;
  flex: 1 1 auto;
}

.address-list__name {
  display: flex;
  align-items: center;
}

.address-list__address {
  min-width: 0;
  overflow-wrap: anywhere;
}

.address-list__meta {
  margin-top: 2px;
  display: flex;
  align-items: center;
  color: var(--v-text-darken1);
  font-size: 13px;
}

.address-list__actions {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 4px;
}
</style>
