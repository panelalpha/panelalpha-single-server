<template>
  <svg
    fill="none"
    :height="height"
    viewBox="0 0 24 24"
    :width="width"
    xmlns="http://www.w3.org/2000/svg"
  >
    <!-- Line icon of a tool call that waits for approval (AI Console), same grid and stroke as `trash-line.vue`. -->
    <path
      d="M18 11V6C18 4.89543 17.1046 4 16 4C14.8954 4 14 4.89543 14 6M14 10V4C14 2.89543 13.1046 2 12 2C10.8954 2 10 2.89543 10 4V6M10 10.5V6C10 4.89543 9.10457 4 8 4C6.89543 4 6 4.89543 6 6V14M18 8C18 6.89543 18.8954 6 20 6C21.1046 6 22 6.89543 22 8V14C22 18.4183 18.4183 22 14 22H12C9.2 22 7.5 21.14 6.01 19.65L2.41 16.05C1.64 15.28 1.64 14.03 2.41 13.26C3.18 12.49 4.43 12.49 5.2 13.26L6 14"
      :stroke="iconColor"
      stroke-linecap="round"
      stroke-linejoin="round"
      stroke-width="2"
    />
  </svg>
</template>

<script lang="ts" setup>
  withDefaults(defineProps<{
    width?: number | string
    height?: number | string
    iconColor?: string
  }>(), {
    width: 24,
    height: 24,
    iconColor: 'currentColor',
  })
</script>
