<template>
  <!-- The Public URLs of one container, for the table cell and the mobile field. The reason of an empty cell is in its text. -->
  <span
    v-if="cell.kind === 'unknown'"
    class="text-gray"
    data-kind="unknown"
    data-testid="containers-urls-cell"
    :title="copy.portsUnknownHint"
  >{{ copy.portsUnknown }}</span>

  <span
    v-else-if="cell.kind === 'none'"
    data-kind="none"
    data-testid="containers-urls-cell"
    :title="copy.noPublishedPorts"
  >—</span>

  <span
    v-else-if="cell.kind === 'ports'"
    data-kind="ports"
    data-testid="containers-urls-cell"
  >{{ copy.portsWithoutUrl(cell.ports) }}</span>

  <!-- An address can be as long as the table: the cell shows how many there are, the tooltip lists them. -->
  <v-tooltip
    v-else
    location="bottom"
    max-width="min(90vw, 560px)"
    open-delay="150"
    transition="custom-tooltip"
  >
    <template #activator="{ props: activatorProps }">
      <span
        v-bind="activatorProps"
        data-kind="urls"
        data-testid="containers-urls-cell"
      >
        <AppButton
          class="px-0 containers-urls-count"
          data-testid="containers-urls-count"
          kind="text"
          size="small"
          @click="emit('open')"
        >
          {{ copy.urlCount(cell.urls.length) }}
        </AppButton>
      </span>
    </template>

    <div class="p-3 containers-urls-list">
      <div
        v-for="(url, index) in cell.urls"
        :key="index"
        data-testid="containers-urls-address"
      >
        {{ url }}
      </div>
    </div>
  </v-tooltip>
</template>

<script lang="ts" setup>
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { CONTAINERS_COPY, type PublicUrlsCell } from './containers'

  defineProps<{ cell: PublicUrlsCell }>()

  const emit = defineEmits<{ open: [] }>()

  const copy = CONTAINERS_COPY
</script>

<style lang="scss" scoped>
.containers-urls-count {
  min-width: 0;
}

.containers-urls-list {
  overflow-wrap: anywhere;
}
</style>
