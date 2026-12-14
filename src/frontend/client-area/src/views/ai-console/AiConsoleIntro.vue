<template>
  <div
    class="ai-intro"
    data-testid="ai-console-intro"
  >
    <div class="ai-intro__inner">
      <div
        aria-hidden="true"
        class="ai-intro__mark"
      >
        <v-icon
          icon="$sparkles"
          size="26"
        />
      </div>

      <h2
        class="ai-intro__title"
        data-testid="ai-console-intro-title"
      >
        {{ name ? t('heading.aiConsole.empty.greeting', { name }) : t('heading.aiConsole.empty.title') }}
      </h2>

      <p class="ai-intro__desc">
        {{ t('heading.aiConsole.empty.desc') }}
      </p>

      <div
        v-if="!configured"
        class="ai-intro__setup"
        data-testid="ai-console-not-configured"
      >
        <span class="ai-intro__setup-icon">
          <v-icon
            icon="$settings"
            size="20"
          />
        </span>

        <div class="ai-intro__setup-text">
          <h3 class="ai-intro__setup-title">
            {{ t('heading.aiConsole.notConfigured.title') }}
          </h3>

          <p class="ai-intro__setup-desc">
            {{ canConfigure ? t('heading.aiConsole.notConfigured.canConfigure') : t('heading.aiConsole.notConfigured.admin') }}
          </p>
        </div>

        <AppButton
          v-if="canConfigure"
          class="ai-intro__setup-button"
          data-testid="ai-console-set-up"
          kind="primary"
          :to="AI_CONSOLE_SETTINGS"
        >
          {{ t('button.aiConsole.setUpModel') }}
        </AppButton>
      </div>

      <div
        v-else
        class="ai-intro__grid"
      >
        <button
          v-for="card in cards"
          :key="card.key"
          class="ai-intro__card"
          data-testid="ai-console-suggestion"
          :disabled="disabled"
          type="button"
          @click="emit('suggest', card.prompt)"
        >
          <span class="ai-intro__card-icon">
            <v-icon
              :icon="card.icon"
              size="18"
            />
          </span>

          <span class="ai-intro__card-text">
            <span class="ai-intro__card-title">{{ card.title }}</span>
            <span class="ai-intro__card-desc">{{ card.desc }}</span>
          </span>
        </button>
      </div>

      <div
        v-if="skills.length > 0"
        class="ai-intro__skills"
        data-testid="ai-console-skills"
      >
        <span class="ai-intro__skills-label">{{ t('heading.aiConsole.empty.skillsTitle') }}</span>

        <span
          v-for="skill in skills"
          :key="skill.name"
          class="ai-intro__skill"
          :title="skill.description"
        >{{ skillName(skill) }}</span>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // A conversation with no messages yet: a greeting, what the console does, four things to ask as cards (a click sends the prompt) and
  // the skills it has. Without a language model, a card that says so (and links to Settings > AI Console, for whoever may set it).
  import type { ConsoleSkill } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { skillLabel } from '@/entities/ai-console/skill-label'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { AI_CONSOLE_SETTINGS } from './ai-console-layout'

  withDefaults(defineProps<{
    skills: ConsoleSkill[]
    disabled: boolean
    /** The first name of the user, for the greeting (empty: none). */
    name?: string
    configured?: boolean
    canConfigure?: boolean
  }>(), {
    name: '',
    configured: true,
    canConfigure: false,
  })

  const emit = defineEmits<{
    suggest: [text: string]
  }>()

  const { t } = useTranslation()

  const ICONS: Record<string, string> = {
    sitesDown: '$checkcircle',
    listProjects: '$list',
    staging: '$copy',
    addDomain: '$globe',
  }

  /** The words of the skill id, its acronyms uppercase ("Domains and SSL", not "Domains and ssl"). */
  function skillName (skill: ConsoleSkill): string {
    return skillLabel(skill.name)
  }

  const cards = computed(() => Object.entries(ICONS).map(([key, icon]) => ({
    key,
    icon,
    title: t(`heading.aiConsole.empty.cards.${key}.title`),
    desc: t(`heading.aiConsole.empty.cards.${key}.desc`),
    prompt: t(`heading.aiConsole.empty.suggestions.${key}`),
  })))
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-intro :deep(.v-icon) {
  color: inherit;
}

.ai-intro {
  display: flex;
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  padding: 24px 16px;
}

// `margin: auto` centres the column and still lets a short window scroll to its top.
.ai-intro__inner {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 100%;
  max-width: 720px;
  margin: auto;
  text-align: center;
}

.ai-intro__mark {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 52px;
  height: 52px;
  margin-bottom: 20px;
  border-radius: 16px;
  background: var(--v-primary-lighten4);
  color: var(--v-primary-base);
}

.ai-intro__title {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 30px;
  font-weight: 800;
  letter-spacing: -0.01em;
  line-height: 1.25;
}

.ai-intro__desc {
  max-width: 520px;
  margin: 10px 0 0;
  color: var(--v-gray-darken1);
  font-size: 16px;
  line-height: 1.55;
}

.ai-intro__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
  width: 100%;
  margin-top: 32px;
}

.ai-intro__card {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  min-width: 0;
  padding: 14px 16px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 14px;
  background: var(--v-sheet-surface);
  color: var(--v-text-base);
  text-align: start;
  transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.15s ease;

  &:hover:not(:disabled) {
    border-color: var(--v-primary-base);
    box-shadow: var(--v-ai-console-composer-shadow);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 2px;
  }

  &:disabled {
    cursor: default;
    opacity: 0.55;
  }
}

.ai-intro__card-icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: var(--v-primary-lighten4);
  color: var(--v-primary-base);
}

.ai-intro__card-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.ai-intro__card-title {
  color: var(--v-text-darken1);
  font-size: 15px;
  font-weight: 700;
  line-height: 20px;
}

.ai-intro__card-desc {
  color: var(--v-gray-darken1);
  font-size: 13px;
  line-height: 18px;
}

.ai-intro__setup {
  display: flex;
  align-items: center;
  gap: 16px;
  width: 100%;
  margin-top: 32px;
  padding: 18px 20px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 16px;
  background: var(--v-sheet-surface);
  box-shadow: var(--v-ai-console-composer-shadow);
  text-align: start;
}

.ai-intro__setup-icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: var(--v-primary-lighten4);
  color: var(--v-primary-base);
}

.ai-intro__setup-text {
  flex: 1 1 auto;
  min-width: 0;
}

.ai-intro__setup-title {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 15px;
  font-weight: 700;
  line-height: 22px;
}

.ai-intro__setup-desc {
  margin: 2px 0 0;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;
}

.ai-intro__setup-button {
  flex-shrink: 0;
}

.ai-intro__skills {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 6px;
  margin-top: 24px;
}

.ai-intro__skills-label {
  margin-inline-end: 4px;
  color: var(--v-gray-darken1);
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.ai-intro__skill {
  padding: 3px 10px;
  border-radius: 999px;
  background: var(--v-gray-lighten5);
  color: var(--v-text-base);
  font-size: 12px;
  line-height: 18px;
}

@media (max-width: 575px) {
  .ai-intro__title {
    font-size: 24px;
  }

  .ai-intro__grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .ai-intro__setup {
    flex-wrap: wrap;
  }
}
</style>
