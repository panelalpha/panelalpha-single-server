<template>
  <BasicModal
    :buttons="buttons"
    data-testid="share-custom-privileges"
    icon="$settings"
    :title="t('heading.instance.modal.sharedAccess.privileges.title')"
    @button-click="onButton"
    @modal-close="emit('cancel')"
  >
    <template #custom>
      <ul class="privileges">
        <li
          v-for="group in groups"
          :key="group.key"
          class="privileges__group"
          :class="{ 'is-open': isOpen(group.key) }"
          :data-testid="`share-privileges-group-${group.key}`"
        >
          <div class="d-flex align-start ga-3 privileges__header">
            <checkbox
              :aria-label="group.text"
              class="privileges__check"
              color="primary"
              :data-testid="`share-privileges-group-${group.key}-check`"
              :indeterminate="groupIndeterminate(group.key)"
              :model-value="groupChecked(group.key)"
              @update:model-value="toggleGroup(group.key)"
            />

            <div class="privileges__heading">
              <h6 class="privileges__title">
                <button
                  :aria-describedby="group.description ? `share-privileges-group-${group.key}-hint` : undefined"
                  :aria-expanded="isOpen(group.key) ? 'true' : 'false'"
                  class="privileges__toggle"
                  :data-testid="`share-privileges-group-${group.key}-toggle`"
                  type="button"
                  @click="toggleOpen(group.key)"
                >
                  <span>{{ group.text }}</span>

                  <v-icon
                    class="privileges__chevron ml-1 mb-1"
                    icon="$chevrondown"
                    :size="16"
                  />
                </button>
              </h6>

              <p
                v-if="group.description"
                :id="`share-privileges-group-${group.key}-hint`"
                class="p-5 text-error"
              >
                {{ group.description }}
              </p>
            </div>
          </div>

          <ul
            v-if="isOpen(group.key)"
            class="privileges__items"
          >
            <li
              v-for="item in groupPrivileges(group.key)"
              :key="item.key"
            >
              <checkbox
                v-if="customPrivilegesUser"
                color="primary"
                :data-testid="`share-privileges-item-${item.key}`"
                :label="item.text"
                :model-value="customPrivilegesUser.customPrivileges.includes(item.key)"
                @update:model-value="togglePrivilege(item.key)"
              />
            </li>
          </ul>
        </li>
      </ul>
    </template>
  </BasicModal>
</template>

<script lang="ts" setup>
  // The custom privileges screen of the share
  // dialog. Like legacy it edits `customPrivilegesUser.customPrivileges` in place. The unused `instance` / `multiInstances` props and
  // `currentPrivileges` of legacy are not ported, nor is the `item.color` class no privilege sets. Unlike legacy, the list is
  // filtered by project type: the WordPress items show only for a WordPress project (`showWordpress`), plus the WordPress keys
  // the user already has saved. Keys that are hidden or not in the list stay in `customPrivileges` and are sent again on Save.
  import type { ShareUser } from './share-instance'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { listPrivileges, listPrivilegesGroup, visiblePrivileges } from '@/entities/privileges/list-privileges'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const props = withDefaults(defineProps<{
    customPrivilegesUser: Pick<ShareUser, 'customPrivileges'> | null
    showWordpress?: boolean
  }>(), {
    showWordpress: true,
  })

  const emit = defineEmits<{
    save: []
    cancel: []
  }>()

  const { t } = useTranslation()

  // The screen is a kit `BasicModal` (X and Cancel cancel, Save keeps the choice); legacy drew its own card and footer.
  const buttons = computed<ModalButton[]>(() => [
    { id: 'save', label: t('button.save'), color: 'primary', testId: 'share-privileges-save' },
    { ...cancelButton(key => t(key)), testId: 'share-privileges-cancel' },
  ])

  function onButton (id: string): void {
    if (id === 'save') {
      emit('save')
    } else {
      emit('cancel')
    }
  }

  // A snapshot taken once: unticking a saved WordPress key must not make its item vanish while the screen is open.
  const savedAtOpen: string[] = [...(props.customPrivilegesUser?.customPrivileges ?? [])]

  const privileges = computed(() => visiblePrivileges(listPrivileges(key => t(key)), props.showWordpress, savedAtOpen))

  const groups = computed(() => listPrivilegesGroup(key => t(key)).filter(group => groupPrivileges(group.key).length > 0))

  // The open group, none at start. An accordion like legacy: opening a group closes the open one.
  const opened = ref<string | null>(null)

  function isOpen (group: string): boolean {
    return opened.value === group
  }

  function toggleOpen (group: string): void {
    opened.value = isOpen(group) ? null : group
  }

  function groupPrivileges (group: string) {
    return privileges.value.filter(privilege => privilege.group === group)
  }

  function selected (): string[] {
    return props.customPrivilegesUser!.customPrivileges
  }

  function groupChecked (group: string): boolean {
    return groupPrivileges(group).every(privilege => selected().includes(privilege.key))
  }

  function groupIndeterminate (group: string): boolean {
    if (groupChecked(group)) {
      return false
    }
    return groupPrivileges(group).some(privilege => selected().includes(privilege.key))
  }

  function checkPrivilege (key: string): void {
    if (!selected().includes(key)) {
      selected().push(key)
    }
  }

  function uncheckPrivilege (key: string): void {
    const index = selected().indexOf(key)
    if (index !== -1) {
      selected().splice(index, 1)
    }
  }

  function toggleGroup (group: string): void {
    const checked = groupChecked(group)
    for (const privilege of groupPrivileges(group)) {
      if (checked) {
        uncheckPrivilege(privilege.key)
      } else {
        checkPrivilege(privilege.key)
      }
    }
  }

  function togglePrivilege (key: string): void {
    if (!selected().includes(key)) {
      checkPrivilege(key)
      return
    }
    uncheckPrivilege(key)
  }
</script>

<style lang="scss" scoped>
@use '@/app/styles/legacy/tokens/variables' as v;

// Legacy look: the groups of ShareCustomPrivileges.vue before 4ab1e587 (a `v-expansion-panels` list, rules in
// ShareInstanceModal.scss). There is no panel here: the group checkbox must not sit inside the panel title button
// (an input inside a button), so the header is a checkbox beside a heading and the items list is rendered by hand.
// The toggle button sits inside the `h6` (the heading keeps its role, the button name is the group name) and the
// hint is outside the button, linked with `aria-describedby`.
.privileges,
.privileges__items {
  list-style: none;
  margin: 0;
  padding: 0;
}

.privileges__group:not(:last-child) {
  margin-bottom: 32px;
}

.privileges__header {
  min-height: unset;
  padding: 0;
}

// `flex: none`: with the default shrink the box was squeezed to 16-27px at 375px when a group name wrapped, and the titles
// started at different x positions. `margin-top`: the 22px box is 3px above the centre of the first 28px title line.
// The group box has no visible label (it has an `aria-label`), but the kit renders an empty `.v-label` with a 16px margin that
// widened the gap to 28px and left the title only 149px at 375px; hidden, the gap is the 12px of `ga-3`.
.privileges__check {
  flex: none;
  margin-top: 3px;

  :deep(.v-selection-control) {
    min-height: unset;
  }

  :deep(.v-label) {
    display: none;
  }
}

.privileges__heading {
  flex: 1 1 auto;
  min-width: 0;
}

// The whole title row toggles the group, as the legacy panel header did.
.privileges__toggle {
  background: transparent;
  border: 0;
  border-radius: 4px;
  color: inherit;
  cursor: pointer;
  display: block;
  font: inherit;
  padding: 0;
  text-align: start;
  width: 100%;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 2px;
  }
}

.privileges__title {
  margin: 0;
  overflow-wrap: anywhere;
}

// Under `.privileges__header`: the legacy icon rule `div:not(.status-indicator) .v-icon` (_icons.scss:10, 0,2,1) sets the
// icon colour and beats a lone `.privileges__chevron` (0,2,0), so the closed chevron was not gray.
.privileges__header .privileges__chevron {
  color: var(--v-gray-lighten1);
  transition: color 0.24s ease, transform 0.24s ease;
}

.privileges__group.is-open .privileges__chevron {
  color: var(--v-primary-base);
  transform: rotate(180deg);
}

.privileges__items {
  margin-top: 32px;
  padding-left: 24px;

  > li:not(:last-child) {
    margin-bottom: 16px;
  }

  :deep(.checkbox) label {
    color: var(--v-gray-darken2);
    font-size: v.$font-size-base;
    font-weight: v.$font-weight-light;
    line-height: v.$line-height-base;
    overflow-wrap: anywhere;
  }
}
</style>
