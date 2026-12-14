<template>
  <div>
    <v-form
      v-if="inputOpen || loading"
      ref="formRef"
      class="info-panel__input"
    >
      <v-text-field
        v-model="editInput"
        class="mt-0 mr-2 mb-0"
        density="compact"
        :disabled="loading"
        hide-details="auto"
        :loading="loading"
        :rules="fieldRules"
        variant="underlined"
        @keydown.enter.prevent="changeInput"
        @keydown.esc.prevent="inputOpen = false"
      />

      <AppButton
        :aria-label="t('button.save')"
        class="ml-1 edit-icon edit-icon--submit"
        color="primary"
        :disabled="loading"
        kind="icon"
        @click="changeInput"
      >
        <v-icon icon="$check" size="24" />
      </AppButton>

      <AppButton
        :aria-label="t('button.cancel')"
        class="edit-icon edit-icon--cancel"
        :disabled="loading"
        kind="icon"
        @click="inputOpen = false"
      >
        <v-icon icon="$close" size="24" />
      </AppButton>
    </v-form>

    <!-- The check matches TopBarEditableTitle.vue on purpose, unlike legacy. -->
    <div
      v-else-if="instance.hasUpdateSiteNamePrivilege()"
      class="info-panel__data info-panel__data--name"
      @click="inputOpen = !inputOpen"
    >
      <span class="p-2 heading--text dotted-underscore">
        {{ inputValue }}
      </span>

      <v-icon
        class="info-panel__data-icon edit-icon edit-icon--edit"
        icon="$edit"
        size="16"
      />
    </div>

    <div v-else>
      <span class="p-2 heading--text dotted-underscore">
        {{ inputValue }}
      </span>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { FormRule } from '@/shared/ui/form/use-form-rules'
  // Legacy validated the field through the
  // parent's ref chain; here the component validates its own form before it emits, with the same rules and the same outcome.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = defineProps<{
    instance: InstanceResource
    inputValue: string
    loading: boolean
    rules: FormRule[]
  }>()

  // Kebab-case by lint (`vue/custom-event-name-casing`); the parent listens with `@update:input-value`.
  const emit = defineEmits<{
    'update:input-value': [value: string]
  }>()

  const { t } = useTranslation()

  const inputOpen = ref(false)
  const editInput = ref(props.inputValue)
  const formRef = ref<{ validate: () => Promise<{ valid: boolean }> } | null>(null)
  // The server trims the name, so a name of spaces only is an empty one there: the rules read it trimmed and refuse it here, as an empty one.
  const fieldRules = computed<FormRule[]>(() => props.rules.map(rule => (value: unknown) => rule(typeof value === 'string' ? value.trim() : value)))

  // The editor closes when the save ends.
  watch(() => props.loading, loading => {
    if (!loading) {
      inputOpen.value = false
    }
  })

  // Every opening starts from the current value.
  watch(inputOpen, () => {
    editInput.value = props.inputValue
  })

  /** Emits only after the form is valid; an empty or too long name stays in the editor. */
  async function changeInput (): Promise<void> {
    const result = await formRef.value?.validate()
    if (result?.valid) {
      emit('update:input-value', editInput.value)
    }
  }
</script>

<style lang="scss" scoped>
@use '@/app/styles/legacy/tokens/variables' as v;
@use './editable';

// V2 `.v-input__slot` is `.v-field` in V4; the underline is the Vuetify `variant="underlined"` line, not a custom one.
.info-panel__input {
  display: flex;
  align-items: center;

  :deep(.v-input) {
    margin-bottom: 0 !important;

    input {
      color: var(--v-primary-darken1);
      // The field typography has to beat the global input type scale.
      font-size: v.$font-size-base !important;
      line-height: v.$line-height-base !important;
      font-weight: v.$font-weight-semibold !important;
    }

    .v-field {
      min-height: 20px;
      max-height: 20px;
      margin: 0;
      margin-top: -2px;

      // V2 slot is 20px high and centres the 30px input (it overflows 5px each way); V4 stretched the field row to the input.
      .v-field__field {
        height: 20px;
      }

      // V2 `.v-text-field input` is `padding: 4px 0 2px`; the global `_inputs.scss` gives `.v-field__input` 8px (`.v-input__control .v-field`).
      .v-field__input {
        padding-top: 4px;
        padding-bottom: 2px;
      }

      // The Vuetify underline sits at the bottom of the outline; the outline is absolute, so 5px more height moves the line 5px down (where the old line was) without growing the row.
      .v-field__outline {
        height: calc(100% + 5px);
      }
    }

    // The global `.v-input__details` pulls the message 10px up (`legacy/_inputs.scss`), which put it on the lowered line. 3px puts it 4px under the line, as in the top bar editor.
    .v-input__details {
      margin-top: 3px;
    }
  }
}
</style>
