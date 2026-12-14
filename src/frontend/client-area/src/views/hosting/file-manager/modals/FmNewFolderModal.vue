<template>
  <FmNewItemModal
    kind="folder"
    @close="emit('close')"
  />
</template>

<script lang="ts" setup>
  import FmNewItemModal from './FmNewItemModal.vue'

  const emit = defineEmits<{
    close: []
  }>()
</script>
