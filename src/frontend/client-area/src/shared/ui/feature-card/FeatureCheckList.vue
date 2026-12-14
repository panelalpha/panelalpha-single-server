<template>
  <ul
    class="feature-checks"
    :class="{ 'feature-checks--row': row, 'feature-checks--wide': layout === 'wide' }"
  >
    <li
      v-for="(item, index) in items"
      :key="index"
      :data-testid="itemTestid"
    >
      <svg
        aria-hidden="true"
        fill="none"
        height="18"
        stroke="currentColor"
        stroke-linecap="round"
        stroke-linejoin="round"
        stroke-width="2.4"
        viewBox="0 0 24 24"
        width="18"
      >
        <path d="M5 12l5 5L20 7" />
      </svg>

      <span v-if="typeof item === 'string'">{{ item }}</span>

      <span v-else-if="'hint' in item">
        {{ splitLastWord(item.text).head }}<span class="feature-checks__hint-tail">{{ splitLastWord(item.text).last }}<button
          :aria-label="item.hint"
          class="feature-checks__hint"
          type="button"
        >
          <svg
            aria-hidden="true"
            fill="none"
            height="16"
            stroke="currentColor"
            stroke-linecap="round"
            stroke-linejoin="round"
            stroke-width="2"
            viewBox="0 0 24 24"
            width="16"
          >
            <circle
              cx="12"
              cy="12"
              r="10"
            />

            <path d="M12 16v-4" />
            <path d="M12 8h.01" />
          </svg>

          <!-- The button name is already the hint (`aria-label`), so the tooltip does not add it again as `aria-describedby`. -->
          <v-tooltip
            activator="parent"
            :activator-props="{ 'aria-describedby': undefined }"
            content-class="dropdown-top"
            location="top"
            :offset="6"
            open-delay="100"
            open-on-click
            :text="item.hint"
            transition="custom-tooltip"
          />
        </button></span>
      </span>

      <span v-else-if="'plan' in item">{{ item.text }} <span
        class="feature-checks__tag"
        :class="`feature-checks__tag--${item.plan}`"
      >{{ planLabel(item.plan) }}</span></span>

      <span v-else-if="'title' in item"><b>{{ item.title }}</b> · {{ item.text }}</span>
    </li>
  </ul>
</template>

<script lang="ts" setup>
  import type { FeatureCheckItem } from './feature-check'
  import { planLabel } from '@/shared/pro-features/pro-features'
  import { splitLastWord } from './feature-check'

  // The lines with a check of the feature cards: the benefits of the Hub card (wizard step 1, Settings), the Connect AI card (step 3,
  // both through `FeatureCard.vue`) and "Included with PanelAlpha Hub" on Summary. `row` puts the lines side by side from the rail width
  // up (`wide`: from `xl`, the card of Settings has a picture beside the lines).
  defineProps<{
    /** The lines, translated: a text, a bold title and a text (`<b>title</b> · text`), or a text with a hint (an (i) button and a tooltip), or a text with a plan tag (`Pro`, `Business`) after it. */
    items: FeatureCheckItem[]
    row?: boolean
    layout?: 'wizard' | 'wide'
    itemTestid?: string
  }>()
</script>

<style lang="scss" scoped>
  @use 'sass:map';
  @use '@/app/styles/legacy/tokens/variables' as v;

  $lg: map.get(v.$grid-breakpoints, lg);
  $xl: map.get(v.$grid-breakpoints, xl);

  // The lines of the benefits (`.benefit span`, 13.5px in `gray-darken1`) with a `primary` check.
  .feature-checks {
    display: grid;
    gap: 10px;
    margin: 0;
    padding: 0;
    color: var(--v-feature-card-checks-text);
    font-size: 14.5px;
    line-height: 1.5;
    list-style: none;

    li {
      display: flex;
      gap: 10px;
      align-items: flex-start;
    }

    > li > svg {
      flex: none;
      margin-top: 2px;
      color: var(--v-feature-card-accent);
    }

    b {
      color: var(--v-feature-card-title);
      font-weight: v.$font-weight-bold;
    }
  }

  // The (i) button after a line with a hint: no frame, the hint shows in a tooltip on hover, focus or click.
  .feature-checks__hint {
    // A 24px box for the touch target. `vertical-align: top` ties its margin box to the top of the line box, and the block margin
    // (half of line height minus 24px) makes that margin box exactly one line high. So the line keeps the height of plain text and
    // the icon centre is the line centre at any font size. `line-height` must stay inherited: `1lh` is read on this element.
    // The first margin is the fallback for browsers without the `lh` unit (the lists use a line height of 1.5).
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
    width: 24px;
    height: 24px;
    margin-block: calc((1.5em - 24px) / 2);
    margin-block: calc((1lh - 24px) / 2);
    margin-inline: 0;
    padding: 0;
    border: 0;
    background: none;
    color: var(--v-gray-lighten1);
    line-height: inherit;
    vertical-align: top;
    cursor: help;

    &:hover,
    &:focus-visible {
      color: var(--v-feature-card-accent);
    }

    &:focus-visible {
      outline: 2px solid var(--v-feature-card-accent);
      outline-offset: 2px;
    }
  }

  // The last word and the (i) button stay together, so the icon never wraps alone onto a new line.
  .feature-checks__hint-tail {
    white-space: nowrap;
  }

  // The plan after a License point: a small pill, `Pro` in the brand tint and `Business` in grey.
  .feature-checks__tag {
    display: inline-block;
    padding: 0 6px;
    border-radius: 9px;
    background: var(--v-license-tag-business-bg);
    color: var(--v-license-tag-business-text);
    font-size: 10px;
    font-weight: v.$font-weight-bold;
    letter-spacing: 0.04em;
    line-height: 18px;
    text-transform: uppercase;
    vertical-align: middle;
  }

  .feature-checks__tag--pro {
    background: var(--v-license-tag-pro-bg);
    color: var(--v-license-tag-pro-text);
  }

  // Side by side in equal columns, one under the other below the rail width.
  .feature-checks--row {
    @media (min-width: $lg) {
      grid-auto-columns: minmax(0, 1fr);
      grid-auto-flow: column;
      gap: 24px;
    }
  }

  // The card of Settings: the lines of the mock-up (`.fc__checks`), 14px with an 8px gap.
  .feature-checks--wide {
    gap: 8px;
    font-size: 14px;

    li {
      gap: 8px;
    }

    > li > svg {
      margin-top: 3px;
    }
  }

  // The card of Settings keeps a column for the picture, so the lines wait for `xl`.
  .feature-checks--wide.feature-checks--row {
    @media (max-width: $xl - 0.02px) {
      grid-auto-flow: row;
      gap: 8px;
    }
  }
</style>
