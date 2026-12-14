import { onScopeDispose, ref, watch } from 'vue'

// A screen asks the project top bar to open its Change Domain dialog (the SSL dialog's way to a domain of the customer's own,
// for a name that cannot get a trusted certificate). The top bar owns the dialog; the request only names the project.

const pending = ref<{ instanceId: number, seq: number } | null>(null)
let seq = 0

/** Asks the open project page to show Change Domain for this project. */
export function requestChangeDomain (instanceId: number): void {
  seq += 1
  pending.value = { instanceId, seq }
}

/** Runs `open` when a screen asks for Change Domain of the project `instanceId()` names; the request is used up. */
export function onChangeDomainRequested (instanceId: () => number, open: () => void): void {
  const stop = watch(pending, request => {
    if (request && request.instanceId === instanceId()) {
      pending.value = null
      open()
    }
  })
  onScopeDispose(stop)
}
