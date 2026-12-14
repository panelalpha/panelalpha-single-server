<template>
  <svg
    :aria-label="label"
    class="hub-illustration"
    fill="none"
    focusable="false"
    height="320"
    role="img"
    viewBox="0 0 520 320"
    width="520"
    xmlns="http://www.w3.org/2000/svg"
  >
    <!-- Ground lines (dashed, as on the start page). -->
    <path
      d="M24 306H496"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <path
      d="M260 14V26"
      stroke="var(--v-hub-illustration-link-faint)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <!-- Links from the side tiles to the account. -->
    <path
      d="M140 90H186"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <path
      d="M334 90H380"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <!-- Links from the account to the servers. -->
    <path
      d="M260 140V172"
      stroke="var(--v-hub-illustration-accent)"
      stroke-linecap="round"
      stroke-width="2.5"
    />

    <path
      d="M110 172H410"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <path
      d="M110 172V204"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <path
      d="M410 172V204"
      stroke="var(--v-hub-illustration-link)"
      stroke-dasharray="6 6"
      stroke-linecap="round"
      stroke-width="2"
    />

    <path
      d="M260 172V204"
      stroke="var(--v-hub-illustration-accent)"
      stroke-linecap="round"
      stroke-width="2.5"
    />

    <!-- Account card. -->
    <rect
      fill="var(--v-hub-illustration-card)"
      height="100"
      rx="14"
      stroke="var(--v-hub-illustration-outline)"
      stroke-width="2.5"
      width="144"
      x="188"
      y="40"
    />

    <circle
      cx="226"
      cy="80"
      fill="var(--v-hub-illustration-accent-soft)"
      r="18"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2.5"
    />

    <circle
      cx="226"
      cy="75"
      r="6"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2.5"
    />

    <path
      d="M214 92C215.5 86.5 220.2 84 226 84C231.8 84 236.5 86.5 238 92"
      stroke="var(--v-hub-illustration-accent)"
      stroke-linecap="round"
      stroke-width="2.5"
    />

    <path
      d="M254 72H312"
      stroke="var(--v-hub-illustration-detail)"
      stroke-linecap="round"
      stroke-width="3"
    />

    <path
      d="M254 86H292"
      stroke="var(--v-hub-illustration-line)"
      stroke-linecap="round"
      stroke-width="3"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="12"
      rx="6"
      stroke="var(--v-hub-illustration-line)"
      stroke-width="2"
      width="34"
      x="206"
      y="112"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="12"
      rx="6"
      stroke="var(--v-hub-illustration-line)"
      stroke-width="2"
      width="34"
      x="246"
      y="112"
    />

    <rect
      fill="var(--v-hub-illustration-accent-soft)"
      height="12"
      rx="6"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2"
      width="28"
      x="286"
      y="112"
    />

    <!-- Shield on the account card. -->
    <path
      d="M330 24L344 29.5V40C344 49 338 54.5 330 58C322 54.5 316 49 316 40V29.5L330 24Z"
      fill="var(--v-hub-illustration-accent)"
      stroke="var(--v-hub-illustration-card)"
      stroke-linejoin="round"
      stroke-width="2.5"
    />

    <path
      d="M324 40.5L328.5 45L336.5 36.5"
      stroke="var(--v-hub-illustration-on-accent)"
      stroke-linecap="round"
      stroke-linejoin="round"
      stroke-width="2.5"
    />

    <!-- Sign-in tile (left). -->
    <rect
      fill="var(--v-hub-illustration-card)"
      height="68"
      rx="12"
      stroke="var(--v-hub-illustration-outline)"
      stroke-width="2.5"
      width="100"
      x="40"
      y="56"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="12"
      rx="4"
      stroke="var(--v-hub-illustration-line)"
      stroke-width="2"
      width="72"
      x="54"
      y="68"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="12"
      rx="4"
      stroke="var(--v-hub-illustration-line)"
      stroke-width="2"
      width="72"
      x="54"
      y="86"
    />

    <rect
      fill="var(--v-hub-illustration-accent)"
      height="10"
      rx="5"
      width="72"
      x="54"
      y="104"
    />

    <circle
      cx="62"
      cy="74"
      fill="var(--v-hub-illustration-detail)"
      r="2.5"
    />

    <circle
      cx="62"
      cy="92"
      fill="var(--v-hub-illustration-detail)"
      r="2.5"
    />

    <!-- App catalog tile (right). -->
    <rect
      fill="var(--v-hub-illustration-card)"
      height="68"
      rx="12"
      stroke="var(--v-hub-illustration-outline)"
      stroke-width="2.5"
      width="100"
      x="380"
      y="56"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="20"
      x="394"
      y="68"
    />

    <rect
      fill="var(--v-hub-illustration-accent-soft)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2"
      width="20"
      x="420"
      y="68"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="20"
      x="446"
      y="68"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="20"
      x="394"
      y="94"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="20"
      x="420"
      y="94"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="20"
      rx="5"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="20"
      x="446"
      y="94"
    />

    <path
      d="M425 78L428.5 81.5L435 74.5"
      stroke="var(--v-hub-illustration-accent)"
      stroke-linecap="round"
      stroke-linejoin="round"
      stroke-width="2"
    />

    <!-- Server, left. -->
    <rect
      fill="var(--v-hub-illustration-card)"
      height="86"
      rx="12"
      stroke="var(--v-hub-illustration-outline)"
      stroke-width="2.5"
      width="108"
      x="56"
      y="204"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="84"
      x="68"
      y="216"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="84"
      x="68"
      y="252"
    />

    <circle
      cx="80"
      cy="229"
      fill="var(--v-hub-illustration-detail)"
      r="3"
    />

    <circle
      cx="80"
      cy="265"
      fill="var(--v-hub-illustration-detail)"
      r="3"
    />

    <path
      d="M110 229H140M110 265H140"
      stroke="var(--v-hub-illustration-line)"
      stroke-linecap="round"
      stroke-width="3"
    />

    <!-- Server, middle (this server). -->
    <rect
      fill="var(--v-hub-illustration-accent-soft)"
      height="86"
      rx="12"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2.5"
      width="108"
      x="206"
      y="204"
    />

    <rect
      fill="var(--v-hub-illustration-card)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2"
      width="84"
      x="218"
      y="216"
    />

    <rect
      fill="var(--v-hub-illustration-card)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-accent)"
      stroke-width="2"
      width="84"
      x="218"
      y="252"
    />

    <circle
      cx="230"
      cy="229"
      fill="var(--v-hub-illustration-accent)"
      r="3"
    />

    <circle
      cx="230"
      cy="265"
      fill="var(--v-hub-illustration-accent)"
      r="3"
    />

    <path
      d="M260 229H290M260 265H290"
      stroke="var(--v-hub-illustration-link)"
      stroke-linecap="round"
      stroke-width="3"
    />

    <!-- Server, right. -->
    <rect
      fill="var(--v-hub-illustration-card)"
      height="86"
      rx="12"
      stroke="var(--v-hub-illustration-outline)"
      stroke-width="2.5"
      width="108"
      x="356"
      y="204"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="84"
      x="368"
      y="216"
    />

    <rect
      fill="var(--v-hub-illustration-field)"
      height="26"
      rx="6"
      stroke="var(--v-hub-illustration-detail)"
      stroke-width="2"
      width="84"
      x="368"
      y="252"
    />

    <circle
      cx="380"
      cy="229"
      fill="var(--v-hub-illustration-detail)"
      r="3"
    />

    <circle
      cx="380"
      cy="265"
      fill="var(--v-hub-illustration-detail)"
      r="3"
    />

    <path
      d="M410 229H440M410 265H440"
      stroke="var(--v-hub-illustration-line)"
      stroke-linecap="round"
      stroke-width="3"
    />
  </svg>
</template>

<script lang="ts" setup>
  // The picture of the PanelAlpha Hub: the account in the middle, the sign-in and app catalog tiles at its sides and three servers below.
  // It has no text of its own. The colours are theme tokens (`--v-hub-illustration-*`), so one drawing serves light and dark.
  defineProps<{
    label: string
  }>()
</script>
