import type { InvitationSuggestion } from '@/entities/project/share-instance.api'
import { computed, ref, watch } from 'vue'
import { getErrorMessage } from '@/shared/api/error-message'

export type InviteAddress = InvitationSuggestion | string

const UNPROCESSABLE = 422
const ADDRESS_ERROR_KEY = /^emails\.(\d+)$/

interface RefusalLike {
  response?: { status?: number, data?: { errors?: Record<string, unknown> } | null }
}

export function inviteAddressEmail (address: InviteAddress): string {
  return typeof address === 'object' ? address.email : address
}

/**
 * The addresses an invite refused, with the reason: the ones its validation names, or every address of the request when it names
 * none. A failure that is not a refusal (no answer, a server error) refuses no address, so the invite can be sent again.
 */
export function invitationRefusals (error: unknown, emails: readonly string[]): Record<string, string> {
  const response = (error as RefusalLike | null | undefined)?.response
  if (response?.status !== UNPROCESSABLE) {
    return {}
  }
  const named = Object.entries(response.data?.errors ?? {}).flatMap(([key, messages]) => {
    const email = emails[Number(ADDRESS_ERROR_KEY.exec(key)?.[1] ?? Number.NaN)]
    return email === undefined ? [] : [[email, String([messages].flat()[0])] as const]
  })
  if (named.length > 0) {
    return Object.fromEntries(named)
  }
  const reason = getErrorMessage(error)
  return Object.fromEntries(emails.map(email => [email, reason]))
}

/**
 * The addresses of the Share dialog's invite field: the chips and the text still being typed. An invite and Save send the
 * typed address too, so a typed address is never dropped without a word. A refused address stays as a chip with its reason
 * and is not sent again until it is removed and entered anew.
 */
export function useInviteAddresses () {
  const chips = ref<InviteAddress[]>([])
  const typing = ref('')
  const refusals = ref<Record<string, string>>({})

  const entered = computed<InviteAddress[]>(() => {
    const typed = typing.value.trim()
    const emails = chips.value.map(address => inviteAddressEmail(address))
    return typed.includes('@') && !emails.includes(typed) ? [...chips.value, typed] : chips.value
  })

  const sendable = computed(() => entered.value.filter(address => !(inviteAddressEmail(address) in refusals.value)))

  watch(chips, addresses => {
    const emails = new Set(addresses.map(address => inviteAddressEmail(address)))
    refusals.value = Object.fromEntries(Object.entries(refusals.value).filter(([email]) => emails.has(email)))
  })

  function takeTypedAddress (): void {
    if (entered.value.length > chips.value.length) {
      chips.value = entered.value
      typing.value = ''
    }
  }

  function refuse (refused: Record<string, string>): void {
    refusals.value = { ...refusals.value, ...refused }
  }

  function keepRefused (): void {
    chips.value = chips.value.filter(address => inviteAddressEmail(address) in refusals.value)
  }

  function clear (): void {
    chips.value = []
  }

  return { chips, typing, refusals, entered, sendable, takeTypedAddress, refuse, keepRefused, clear }
}
