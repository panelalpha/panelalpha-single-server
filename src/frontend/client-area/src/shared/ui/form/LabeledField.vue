<template>
  <div
    ref="root"
    class="labeled-field"
  >
    <label
      :id="labelId"
      class="labeled-field__label base--text p-3"
      :for="controlId"
      v-bind="labelTestid ? { 'data-testid': labelTestid } : {}"
    >{{ label }}<template v-if="$slots['label-append']">{{ ' ' }}<slot name="label-append" /></template></label>

    <slot />
  </div>
</template>

<script lang="ts" setup>
  // Label above a form control: settings, account, services and reseller forms. One look for every consumer: the label in
  // `base--text p-3` on its own line, 10px above the control. The control (text field, select, switch, dropdown, skeleton) is the default slot;
  // `label-append` holds an icon after the text (2FA code help).
  import { onMounted, onUpdated, ref, useTemplateRef } from 'vue'

  defineProps<{
    label: string
    labelTestid?: string
  }>()

  const root = useTemplateRef<HTMLElement>('root')
  const labelId = ref<string>()
  const controlId = ref<string>()

  // A Vuetify field without its own `label` still points `aria-labelledby` at `<input id>-label`, an element it renders only with that
  // `label`, so the control had no accessible name. This label takes that id: the reference resolves and a click on the label focuses the control.
  function linkControl (): void {
    const control = root.value?.querySelector<HTMLElement>('.v-field--no-label [aria-labelledby]')
    labelId.value = control?.getAttribute('aria-labelledby') ?? undefined
    controlId.value = labelId.value && control?.id ? control.id : undefined
  }

  onMounted(linkControl)
  onUpdated(linkControl)
</script>

<style lang="scss" scoped>
.labeled-field__label {
  display: block;
  margin-bottom: 10px;
}
</style>
