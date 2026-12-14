<template>
  <div>
    <div
      v-if="inputOpen || loading"
      class="info-panel__input"
      @keydown.esc.prevent="close"
    >
      <v-select
        ref="selectRef"
        v-model="editValue"
        :aria-label="ariaLabel"
        class="mt-0 mr-2 mb-0 editable-select__field"
        density="compact"
        :disabled="loading"
        hide-details
        :items="items"
        :loading="loading"
        variant="underlined"
      />

      <AppButton
        :aria-label="t('button.save')"
        class="ml-1 edit-icon edit-icon--submit"
        color="primary"
        :disabled="loading"
        kind="icon"
        @click="confirm"
      >
        <v-icon icon="$check" size="24" />
      </AppButton>

      <AppButton
        :aria-label="t('button.cancel')"
        class="edit-icon edit-icon--cancel"
        :disabled="loading"
        kind="icon"
        @click="close"
      >
        <v-icon icon="$close" size="24" />
      </AppButton>
    </div>

    <div
      v-else
      ref="valueRef"
      :aria-label="valueLabel"
      class="info-panel__data"
      role="button"
      tabindex="0"
      @click="inputOpen = true"
      @keydown.enter.prevent="inputOpen = true"
      @keydown.space.prevent="inputOpen = true"
    >
      <span class="p-2 heading--text dotted-underscore">
        {{ displayText }}
      </span>

      <v-icon
        class="info-panel__data-icon edit-icon edit-icon--edit"
        icon="$edit"
        size="16"
      />
    </div>
  </div>
</template>

<script lang="ts" setup>
  // A generic inline select editor next to `EditableHeader`: it shows the value, opens an underlined select with a check and a close
  // button, and follows the same life cycle (it stays open while `loading` is true and closes when the save ends).
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, ref, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = defineProps<{
    modelValue: string | null
    items: Array<{ title: string, value: string }>
    displayText: string
    loading: boolean
    ariaLabel?: string
  }>()

  // Kebab-case by lint (`vue/custom-event-name-casing`); the parent listens with `@update:model-value`.
  const emit = defineEmits<{
    'update:model-value': [value: string]
  }>()

  const { t } = useTranslation()

  const inputOpen = ref(false)
  const editValue = ref<string | null>(props.modelValue)
  const selectRef = ref<{ focus: () => void } | null>(null)
  const valueRef = ref<HTMLElement | null>(null)

  // The closed value reads as "Language: English" to a screen reader; a bare label would hide the current value.
  const valueLabel = computed(() => (props.ariaLabel ? `${props.ariaLabel}: ${props.displayText}` : undefined))

  // The editor closes when the save ends.
  watch(() => props.loading, loading => {
    if (!loading) {
      inputOpen.value = false
    }
  })

  // Every opening starts from the current value. The element the user used is replaced, so focus is moved on purpose: into the select
  // when the editor opens, and back to the value when it closes (unless the user already moved focus somewhere else, for example
  // while a slow save ran).
  watch(inputOpen, async open => {
    editValue.value = props.modelValue
    await nextTick()
    if (open) {
      selectRef.value?.focus()
    } else if (!document.activeElement || document.activeElement === document.body) {
      valueRef.value?.focus()
    }
  })

  function close (): void {
    inputOpen.value = false
  }

  /** Emits only a changed value; the same value just closes the editor. */
  function confirm (): void {
    if (editValue.value && editValue.value !== props.modelValue) {
      emit('update:model-value', editValue.value)
    } else {
      close()
    }
  }
</script>

<style lang="scss" scoped>
@use '@/app/styles/legacy/tokens/variables' as v;
@use './editable';

// Same 20px field as `EditableHeader`, adapted to a select: the arrow stays and the shown value is semibold.
.info-panel__input {
  display: flex;
  align-items: center;

  :deep(.v-input) {
    margin-bottom: 0 !important;

    .v-select__selection-text {
      color: var(--v-primary-darken1);
      font-size: v.$font-size-base !important;
      line-height: v.$line-height-base !important;
      font-weight: v.$font-weight-semibold !important;
    }

    .v-field {
      min-height: 20px;
      max-height: 20px;
      margin: 0;
      margin-top: -2px;

      .v-field__field {
        height: 20px;
      }

      .v-field__input {
        padding-top: 4px;
        padding-bottom: 2px;
        min-height: 20px;
      }

      .v-field__append-inner {
        padding-top: 0;
        align-items: center;
      }

      .v-field__outline {
        height: calc(100% + 5px);
      }
    }
  }
}
</style>
