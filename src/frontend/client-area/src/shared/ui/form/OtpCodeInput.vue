<template>
  <div class="otp-code-input">
    <v-otp-input
      ref="otp"
      v-model="code"
      :autofocus="autofocus"
      :disabled="disabled"
      :error="!!errorMessage"
      :label="ariaLabel"
      :length="length"
      type="number"
      variant="outlined"
      @finish="onFinish"
    />

    <div
      v-if="errorMessage"
      class="otp-code-input__error text-error"
      data-testid="otp-code-error"
      role="alert"
    >
      {{ errorMessage }}
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { nextTick, useTemplateRef } from 'vue'

  // The 6-digit authenticator code as cells: one owned wrapper around Vuetify `VOtpInput`, so every code dialog looks and
  // behaves the same. `VOtpInput` keeps digits only (typing and paste, `123 456` or `123-456` too) and fires `finish` when the
  // value reaches `length`; this wrapper turns that into `complete(code)`. The error text is ours (`VOtpInput` has no message slot).
  // Props-only: no api, session or entities. Colours come from the theme (`text-error`, the field error state).
  const code = defineModel<string>({ required: true })

  const props = withDefaults(defineProps<{
    length?: number
    disabled?: boolean
    errorMessage?: string
    autofocus?: boolean
    ariaLabel?: string
  }>(), {
    length: 6,
    disabled: false,
    errorMessage: undefined,
    autofocus: true,
    ariaLabel: undefined,
  })

  const emit = defineEmits<{
    complete: [code: string]
  }>()

  const otp = useTemplateRef<{ focus: () => void, reset?: () => void }>('otp')

  function onFinish (value: string) {
    if (/^\d+$/.test(value) && value.length === props.length) {
      emit('complete', value)
    }
  }

  // Empty the cells and put the caret in the first one (after a refused code).
  async function clear () {
    code.value = ''
    await nextTick()
    otp.value?.reset?.()
    otp.value?.focus()
  }

  defineExpose({ clear })
</script>

<style lang="scss" scoped>
.otp-code-input__error {
  margin-top: 8px;
  font-size: 0.875rem;
}
</style>
