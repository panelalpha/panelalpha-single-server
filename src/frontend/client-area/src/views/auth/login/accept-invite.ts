import { acceptInvitation } from '@/shared/session/session.api'

export type InviteAcceptOutcome = 'none' | 'accepted' | 'refused'

/**
 * Read a string invite_token from a route query value (ignore arrays / absent).
 */
export function inviteTokenFromQuery (value: unknown): string | null {
  if (typeof value === 'string' && value.length > 0) {
    return value
  }
  return null
}

/**
 * POST /accept-invitation when a string invite_token is present.
 * A refusal never blocks the sign-in; it is reported so the caller can say the invitation was not accepted.
 */
export async function acceptInviteIfPresent (
  inviteToken: unknown,
  accept: (token: string) => Promise<unknown> = acceptInvitation,
): Promise<InviteAcceptOutcome> {
  const token = inviteTokenFromQuery(inviteToken)
  if (!token) {
    return 'none'
  }
  try {
    await accept(token)
  } catch {
    return 'refused'
  }
  return 'accepted'
}
