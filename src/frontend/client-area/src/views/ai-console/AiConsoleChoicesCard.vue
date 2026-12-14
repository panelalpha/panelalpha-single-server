<template>
  <section
    :aria-label="t('heading.aiConsole.choices.label')"
    class="ai-choices"
    data-testid="ai-console-choices"
  >
    <div class="ai-choices__head">
      <p
        class="ai-choices__question"
        data-testid="ai-console-choices-question"
      >
        {{ current.question }}
      </p>

      <span
        v-if="questions.length > 1"
        class="ai-choices__step"
        data-testid="ai-console-choices-step"
      >{{ t('heading.aiConsole.choices.step', { current: index + 1, total: questions.length }) }}</span>
    </div>

    <p
      v-if="current.multiSelect"
      class="ai-choices__hint"
    >
      {{ t('heading.aiConsole.choices.multiHint') }}
    </p>

    <div
      :aria-label="current.question"
      class="ai-choices__options"
      role="group"
    >
      <button
        v-for="(option, optionIndex) in current.options"
        :key="`${index}-${optionIndex}`"
        :aria-pressed="current.multiSelect ? isPicked(option.value) : undefined"
        class="ai-choices__chip"
        :class="{ 'ai-choices__chip--picked': isPicked(option.value) }"
        data-testid="ai-console-choice"
        :disabled="disabled"
        :title="option.description || undefined"
        type="button"
        @click="pick(option.value)"
      >
        <span class="ai-choices__chip-label">{{ option.label }}</span>

        <span
          v-if="option.description"
          class="ai-choices__chip-desc"
        >{{ option.description }}</span>
      </button>

      <button
        v-if="current.allowOther"
        :aria-expanded="otherOpen"
        class="ai-choices__chip ai-choices__chip--other"
        :class="{ 'ai-choices__chip--picked': otherOpen }"
        data-testid="ai-console-choice-other"
        :disabled="disabled"
        type="button"
        @click="toggleOther"
      >
        <span class="ai-choices__chip-label">{{ t('heading.aiConsole.choices.other') }}</span>
      </button>
    </div>

    <form
      v-if="otherOpen"
      class="ai-choices__other"
      @submit.prevent="next"
    >
      <input
        ref="otherInput"
        v-model="otherText"
        :aria-label="t('heading.aiConsole.choices.otherPlaceholder')"
        class="ai-choices__input"
        data-testid="ai-console-choice-other-input"
        :disabled="disabled"
        maxlength="1000"
        :placeholder="t('heading.aiConsole.choices.otherPlaceholder')"
        type="text"
      >
    </form>

    <div
      v-if="index > 0 || needsNext"
      class="ai-choices__actions"
    >
      <AppButton
        v-if="index > 0"
        data-testid="ai-console-choices-back"
        :disabled="disabled"
        kind="text"
        size="small"
        @click="back"
      >
        {{ t('button.back') }}
      </AppButton>

      <AppButton
        v-if="needsNext"
        data-testid="ai-console-choices-next"
        :disabled="disabled || !answered"
        kind="primary"
        size="small"
        @click="next"
      >
        {{ last ? t('button.send') : t('button.aiConsole.next') }}
      </AppButton>
    </div>
  </section>
</template>

<script lang="ts" setup>
  // The questions of the agent's `ask_user` call under its answer, one at a time ("2 of 3"): a single-select question answers with one
  // click and goes on, a multi-select one toggles its chips and goes on with Next; "Other…" takes a typed answer. Back returns to the
  // previous question with its answer kept. After the last one the answers go out as one user message (`answer`).
  import type { ChoiceQuestion } from './ai-console-timeline'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { composeChoiceAnswer } from './ai-console-timeline'

  const props = withDefaults(defineProps<{
    questions: ChoiceQuestion[]
    disabled?: boolean
  }>(), {
    disabled: false,
  })

  const emit = defineEmits<{
    answer: [text: string]
  }>()

  const { t } = useTranslation()

  const index = ref(0)
  // Per question: the picked option values, and the typed answer when "Other…" is open.
  const picks = ref<string[][]>([])
  const others = ref<string[]>([])
  const othersOpen = ref<boolean[]>([])
  const otherInput = useTemplateRef<HTMLInputElement>('otherInput')

  const current = computed<ChoiceQuestion>(() => props.questions[index.value] ?? props.questions[0]!)
  const last = computed(() => index.value >= props.questions.length - 1)
  const otherOpen = computed(() => othersOpen.value[index.value] === true)
  const otherText = computed({
    get: () => others.value[index.value] ?? '',
    set: (value: string) => {
      const next = [...others.value]
      next[index.value] = value
      others.value = next
    },
  })
  // A click on a single-select option answers it at once; Next is for several picks or a typed answer.
  const needsNext = computed(() => current.value.multiSelect || otherOpen.value)

  function answerOf (questionIndex: number): string[] {
    const picked = picks.value[questionIndex] ?? []
    const typed = othersOpen.value[questionIndex] === true ? (others.value[questionIndex] ?? '').trim() : ''
    return typed === '' ? picked : [...picked, typed]
  }

  const answered = computed(() => answerOf(index.value).length > 0)

  // New questions (another answer of the agent): start over.
  watch(() => props.questions, () => {
    index.value = 0
    picks.value = []
    others.value = []
    othersOpen.value = []
  })

  function isPicked (value: string): boolean {
    return (picks.value[index.value] ?? []).includes(value)
  }

  function setPicks (values: string[]): void {
    const next = [...picks.value]
    next[index.value] = values
    picks.value = next
  }

  function setOtherOpen (open: boolean): void {
    const next = [...othersOpen.value]
    next[index.value] = open
    othersOpen.value = next
  }

  function pick (value: string): void {
    if (props.disabled) {
      return
    }
    if (current.value.multiSelect) {
      const picked = picks.value[index.value] ?? []
      setPicks(picked.includes(value) ? picked.filter(item => item !== value) : [...picked, value])
      return
    }
    setPicks([value])
    setOtherOpen(false)
    advance()
  }

  function toggleOther (): void {
    const open = !otherOpen.value
    setOtherOpen(open)
    if (open) {
      if (!current.value.multiSelect) {
        setPicks([])
      }
      void nextTick(() => otherInput.value?.focus())
    }
  }

  function next (): void {
    if (!props.disabled && answered.value) {
      advance()
    }
  }

  function back (): void {
    if (index.value > 0) {
      index.value -= 1
    }
  }

  function advance (): void {
    if (!last.value) {
      index.value += 1
      return
    }
    const answers = props.questions.map((_, questionIndex) => answerOf(questionIndex))
    const text = composeChoiceAnswer(props.questions, answers)
    if (text.trim() !== '') {
      emit('answer', text)
    }
  }
</script>

<style lang="scss" scoped>
.ai-choices {
  margin: 4px 0 24px var(--ai-gutter, 0);
  padding: 14px 16px 16px;
  border: 1px solid var(--v-gray-lighten4);
  border-inline-start: 4px solid var(--v-primary-base);
  border-radius: 14px;
  background: var(--v-sheet-surface);
}

.ai-choices__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}

.ai-choices__question {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 15px;
  font-weight: 700;
  line-height: 22px;
  overflow-wrap: anywhere;
}

.ai-choices__step {
  flex-shrink: 0;
  padding: 1px 8px;
  border-radius: 999px;
  background: var(--v-gray-lighten5);
  color: var(--v-gray-darken1);
  font-size: 12px;
  font-weight: 600;
  line-height: 20px;
  white-space: nowrap;
}

.ai-choices__hint {
  margin: 2px 0 0;
  color: var(--v-gray-darken1);
  font-size: 13px;
  line-height: 18px;
}

.ai-choices__options {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}

.ai-choices__chip {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
  max-width: 100%;
  padding: 6px 14px;
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 18px;
  background: var(--v-sheet-surface);
  color: var(--v-text-darken1);
  font: inherit;
  text-align: start;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;

  &:hover:not(:disabled),
  &:focus-visible {
    border-color: var(--v-primary-base);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-lighten2);
    outline-offset: 1px;
  }

  &:disabled {
    cursor: default;
    opacity: 0.55;
  }

  &--picked {
    border-color: var(--v-primary-base);
    background: var(--v-primary-lighten4);
    color: var(--v-primary-darken1);
  }

  &--other {
    border-style: dashed;
  }
}

.ai-choices__chip-label {
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  overflow-wrap: anywhere;
}

.ai-choices__chip-desc {
  color: var(--v-gray-darken1);
  font-size: 12px;
  line-height: 16px;
  overflow-wrap: anywhere;
}

.ai-choices__other {
  margin-top: 10px;
}

.ai-choices__input {
  width: 100%;
  height: 36px;
  padding: 0 12px;
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 10px;
  background: var(--v-sheet-surface);
  color: var(--v-text-darken1);
  font: inherit;
  font-size: 14px;

  &:focus {
    border-color: var(--v-primary-base);
    outline: none;
  }
}

.ai-choices__actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 12px;
}
</style>
