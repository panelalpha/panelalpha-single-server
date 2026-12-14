<template>
  <v-card
    class="ai-skills-card"
    data-testid="ai-console-skills"
    elevation="4"
  >
    <v-card-text class="pa-6 pb-0">
      <settings-section :title="t('heading.aiConsole.skills.sections.skills')">
        <p class="ai-skills-hint p-3 mb-4">
          {{ t('heading.aiConsole.skills.hint') }}
        </p>

        <ul
          v-if="skills.length > 0"
          class="ai-skills-list"
          data-testid="ai-console-skills-list"
        >
          <li
            v-for="skill in skills"
            :key="skill.name"
            class="ai-skills-item"
            data-testid="ai-console-skill"
          >
            <div class="ai-skills-item__head">
              <span class="ai-skills-item__name font-weight-600">{{ skill.name }}</span>

              <StatusLabel
                class="ai-skills-item__source"
                data-testid="ai-console-skill-source"
                :status="sourceStatus(skillSource(skill))"
                :value="t(sourceLabelKey(skillSource(skill)))"
              />
            </div>

            <p class="ai-skills-item__desc p-3 mb-0">
              {{ skill.description }}
            </p>
          </li>
        </ul>

        <p
          v-else
          class="ai-skills-hint p-3 mb-0"
          data-testid="ai-console-skills-empty"
        >
          {{ t('heading.aiConsole.skills.none') }}
        </p>
      </settings-section>

      <settings-section
        v-if="updates"
        :divider="false"
        :title="t('heading.aiConsole.skills.sections.updates')"
      >
        <AppSwitch
          class="ai-skills-updates"
          data-testid="ai-console-skills-updates"
          :disabled="toggling || checking"
          kind="inset"
          :label="t('heading.aiConsole.skills.updates')"
          :loading="toggling"
          :model-value="updates.enabled"
          @update:model-value="toggle"
        />

        <p class="ai-skills-hint p-3 mb-4">
          {{ t('heading.aiConsole.skills.updatesHint', { ref: updates.ref }) }}

          <a
            class="ai-skills-source"
            data-testid="ai-console-skills-source"
            :href="updates.url"
            rel="noopener noreferrer"
            target="_blank"
          >{{ `${updates.repository}/${updates.path}` }}</a>
        </p>

        <dl
          class="ai-skills-status mb-4"
          data-testid="ai-console-skills-status"
        >
          <div class="ai-skills-status__row">
            <dt>{{ t('heading.aiConsole.skills.commit') }}</dt>

            <dd data-testid="ai-console-skills-commit">
              <a
                v-if="updates.commit && updates.commit_url"
                :href="updates.commit_url"
                rel="noopener noreferrer"
                target="_blank"
              >{{ shortCommit(updates.commit) }}</a>

              <template v-else>
                {{ t('heading.aiConsole.skills.noCommit') }}
              </template>
            </dd>
          </div>

          <div class="ai-skills-status__row">
            <dt>{{ t('heading.aiConsole.skills.syncedAt') }}</dt>

            <dd data-testid="ai-console-skills-synced">
              {{ updates.synced_at ? formatDate(updates.synced_at, { time: true }) : t('heading.aiConsole.skills.never') }}
            </dd>
          </div>

          <div class="ai-skills-status__row">
            <dt>{{ t('heading.aiConsole.skills.checkedAt') }}</dt>

            <dd data-testid="ai-console-skills-checked">
              {{ updates.checked_at ? formatDate(updates.checked_at, { time: true }) : t('heading.aiConsole.skills.never') }}
            </dd>
          </div>
        </dl>

        <div
          v-if="updates.error"
          class="settings-error text-error p-2 mb-4"
          data-testid="ai-console-skills-error"
        >
          {{ t('heading.aiConsole.skills.error', { error: updates.error }) }}
        </div>

        <div
          v-if="updates.rejected.length > 0"
          class="ai-skills-rejected mb-4"
          data-testid="ai-console-skills-rejected"
        >
          <p class="p-3 mb-1 font-weight-600">
            {{ t('heading.aiConsole.skills.rejected', { count: updates.rejected.length }) }}
          </p>

          <ul class="ai-skills-rejected__list">
            <li
              v-for="item in updates.rejected"
              :key="item.name"
              class="p-3"
            >
              <code>{{ item.name }}</code>: {{ item.reason }}
            </li>
          </ul>
        </div>

        <AppButton
          class="ai-skills-check mb-6"
          data-testid="ai-console-skills-check"
          :disabled="!updates.enabled || toggling"
          kind="field"
          :loading="checking"
          type="button"
          @click="check"
        >
          {{ t('heading.aiConsole.skills.check') }}
        </AppButton>
      </settings-section>
    </v-card-text>
  </v-card>
</template>

<script lang="ts" setup>
  // Settings > AI Console > Skills: the skills the agent has, each with its source (built-in, PanelAlpha on GitHub, the server's own),
  // and the updates from PanelAlpha's GitHub repository: the switch (`PUT /ai-console/skills`, at once, no Save), the commit in use,
  // when it was installed and last checked, why the last check changed nothing, and Check for updates (`POST /ai-console/skills/sync`).
  import type { Translate } from '@/shared/i18n/translate'
  import type { ConsoleSettingsState } from '@/entities/ai-console/ai-console-settings.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { shortCommit, skillSource, sourceLabelKey, sourceStatus } from '@/views/account/settings/ai-console/ai-console-skills'
  import { checkSkillUpdates, updateSkillUpdates } from '@/entities/ai-console/ai-console-settings.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import SettingsSection from '@/shared/ui/settings-section/SettingsSection.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'

  const props = defineProps<{
    state: ConsoleSettingsState
  }>()

  const emit = defineEmits<{
    updated: [state: ConsoleSettingsState]
  }>()

  const { t: translate } = useTranslation()
  const t = translate as Translate
  const alerts = useAlertsStore()
  const formatDate = useDateFormat()

  const skills = computed(() => props.state.skills ?? [])
  const updates = computed(() => props.state.skill_updates ?? null)
  const toggling = ref(false)
  const checking = ref(false)

  async function toggle (value: unknown): Promise<void> {
    if (toggling.value || !updates.value) {
      return
    }
    toggling.value = true
    try {
      emit('updated', await updateSkillUpdates(value === true))
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      toggling.value = false
    }
  }

  async function check (): Promise<void> {
    if (checking.value) {
      return
    }
    checking.value = true
    try {
      const { state, result } = await checkSkillUpdates()
      emit('updated', state)
      // A failed check shows its reason in the card (the error line); the others say how it ended.
      if (result.status !== 'failed') {
        alerts.addAlert({ success: true, successMessage: result.message })
      }
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      checking.value = false
    }
  }
</script>

<style lang="scss" scoped>
.ai-skills-hint,
.ai-skills-item__desc,
.ai-skills-status dt {
  color: var(--v-gray-darken1);
}

.ai-skills-list,
.ai-skills-rejected__list {
  list-style: none;
  padding: 0;
  margin: 0 0 24px;
}

.ai-skills-item {
  padding: 12px 0;
  border-bottom: 1px solid var(--v-gray-lighten5);

  &:first-child {
    padding-top: 0;
  }

  &:last-child {
    border-bottom: none;
  }
}

.ai-skills-item__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 4px;
}

.ai-skills-item__name {
  overflow-wrap: anywhere;
}

.ai-skills-source {
  overflow-wrap: anywhere;
}

.ai-skills-status {
  display: grid;
  gap: 4px;
  margin: 0;
}

.ai-skills-status__row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  dt {
    min-width: 120px;
  }

  dd {
    margin: 0;
  }
}

.ai-skills-rejected__list li {
  overflow-wrap: anywhere;
}
</style>
