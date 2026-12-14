<template>
  <svg
    fill="none"
    :height="height"
    viewBox="0 0 24 24"
    :width="width"
    xmlns="http://www.w3.org/2000/svg"
  >
    <!-- Line icon of the AI Console composer (attach images), same grid and stroke as `trash-line.vue`. -->
    <path
      d="M21.44 11.05L12.25 20.24C10.13 22.36 6.7 22.36 4.58 20.24C2.46 18.12 2.46 14.69 4.58 12.57L13.77 3.38C15.18 1.97 17.47 1.97 18.88 3.38C20.29 4.79 20.29 7.08 18.88 8.49L9.68 17.68C8.97 18.39 7.83 18.39 7.12 17.68C6.41 16.97 6.41 15.83 7.12 15.12L15.61 6.63"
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
