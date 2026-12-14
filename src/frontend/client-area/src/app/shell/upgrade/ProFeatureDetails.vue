<template>
  <div class="pro-feature-details">
    <img
      v-if="feature.highlights && preview"
      :alt="text(feature.highlights.previewAltKey)"
      class="pro-feature-details__preview"
      data-testid="pro-feature-preview"
      height="220"
      :src="preview"
      width="640"
    >

    <p class="pro-feature-details__text">
      {{ text(feature.textKey) }}
    </p>

    <template v-if="feature.highlights">
      <h6 class="pro-feature-details__heading">
        {{ text(feature.highlights.titleKey) }}
      </h6>

      <ul
        class="pro-feature-details__grid"
        data-testid="pro-feature-highlights"
      >
        <li
          v-for="item in feature.highlights.items"
          :key="item.nameKey"
          class="pro-feature-details__item"
        >
          <v-icon
            color="primary"
            :icon="item.icon"
            size="20"
          />

          <div>
            <p class="pro-feature-details__name">
              {{ text(item.nameKey) }}

              <ProBadge :plan="item.plan" />
            </p>

            <p class="pro-feature-details__desc">
              {{ text(item.textKey) }}
            </p>
          </div>
        </li>
      </ul>
    </template>

    <div
      v-else
      class="well well--gray pro-feature-details__box"
    >
      <p class="pro-feature-details__plan">
        <ProBadge :plan="feature.plan" />

        <span>{{ includedIn }}</span>
      </p>

      <FeatureCheckList
        :items="points"
        layout="wide"
      />
    </div>

    <p class="pro-feature-details__note">
      {{ t('proFeature.keepsWorking', { defaultValue: 'Everything you use in Community keeps working.' }) }}
      <a
        :href="PRICING_URL"
        rel="noopener noreferrer"
        target="_blank"
      >{{ t('proFeature.comparePlans', { defaultValue: 'Compare Plans' }) }}</a>
    </p>
  </div>
</template>

<script lang="ts" setup>
  import type { ProFeature } from '@/shared/pro-features/pro-features'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { PRICING_URL } from '@/shared/pro-features/pro-features'
  import FeatureCheckList from '@/shared/ui/feature-card/FeatureCheckList.vue'
  import ProBadge from '@/shared/ui/pro-badge/ProBadge.vue'

  // The body of the teaser modal: what the feature is, the plan it comes with, its points and the way to the plans page.
  const props = defineProps<{
    feature: ProFeature
    /** URL of the screenshot shown on top of a teaser with highlights. */
    preview?: string
  }>()

  const { t: translate } = useTranslation()
  const t = translate as (key: string, options?: Record<string, unknown>) => string

  /** The registry keeps the English text next to each key. */
  function text (key: string): string {
    return t(key, { defaultValue: props.feature.defaults[key] })
  }

  const points = computed(() => props.feature.pointKeys.map(key => text(key)))

  const includedIn = computed(() => props.feature.plan === 'business'
    ? t('proFeature.includedIn.business', { defaultValue: 'Included in Business' })
    : t('proFeature.includedIn.pro', { defaultValue: 'Included in Pro and Business' }))
</script>

<style lang="scss" scoped>
.pro-feature-details {
  text-align: start;
}

.pro-feature-details__text {
  margin-bottom: 16px;
  color: var(--v-text-darken2);
}

.pro-feature-details__preview {
  display: block;
  width: 100%;
  height: auto;
  margin-bottom: 16px;
  border: 1px solid var(--v-gray-lighten2);
  border-radius: 8px;
}

.pro-feature-details__heading {
  margin-bottom: 12px;
  color: var(--v-text-darken2);
  font-size: 16px;
  font-weight: 700;
}

.pro-feature-details__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 24px;
  margin: 0 0 16px;
  padding: 0;
  list-style: none;

  @media (max-width: 599px) {
    grid-template-columns: minmax(0, 1fr);
  }
}

.pro-feature-details__item {
  display: flex;
  gap: 10px;
  align-items: flex-start;
}

.pro-feature-details__name {
  margin: 0 0 2px;
  color: var(--v-text-darken2);
  font-size: 14px;
  font-weight: 700;
}

.pro-feature-details__desc {
  margin: 0;
  color: var(--v-gray-darken1);
  font-size: 13px;
}

.pro-feature-details__box {
  margin-bottom: 16px;
  padding: 16px 20px;
}

.pro-feature-details__plan {
  display: flex;
  gap: 8px;
  align-items: center;
  margin-bottom: 12px;
  color: var(--v-text-darken2);
  font-size: 14px;
  font-weight: 700;
}

.pro-feature-details__note {
  margin-bottom: 0;
  color: var(--v-gray-darken1);
  font-size: 13px;

  a {
    color: var(--v-primary-text);
    font-weight: 700;
    text-decoration: none;

    &:hover,
    &:focus-visible {
      text-decoration: underline;
    }
  }
}
</style>
