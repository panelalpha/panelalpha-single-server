import type { LocationQuery } from 'vue-router'
import type { McpOAuthAccess, McpOAuthArea, McpOAuthAuthorization, McpOAuthChoice, McpOAuthCommand } from '@/entities/mcp/mcp.api'

/** Passport's authorize endpoint: the request's own URL, the approve (`POST`) and the deny (`DELETE`) form. */
export const AUTHORIZE_PATH = '/oauth/authorize'

export type ConsentState
  = | { kind: 'loading' }
    | { kind: 'invalid' }
    | { kind: 'ready', request: McpOAuthAuthorization, failed?: boolean }
    | { kind: 'leaving' }

/**
 * The authorize URL a guest is sent back to after signing in (`?resume=`, `OAuthGuestToSignIn`), or null.
 * Only a path of Passport's authorize endpoint on this origin is accepted.
 */
export function resumeTarget (query: LocationQuery): string | null {
  const value = query.resume
  return typeof value === 'string' && value.startsWith(`${AUTHORIZE_PATH}?`) ? value : null
}

/** A form the browser submits itself: Passport answers with a redirect to the MCP client. */
export interface ConsentForm {
  action: string
  fields: Record<string, string>
}

/** Passport's approve (`POST`) or deny (`DELETE`, spoofed with `_method`) form for the request. */
export function consentForm (request: McpOAuthAuthorization, answer: 'approve' | 'deny'): ConsentForm {
  const fields: Record<string, string> = { _token: request.csrf_token, auth_token: request.auth_token }
  if (answer === 'deny') {
    fields._method = 'DELETE'
  }
  return { action: AUTHORIZE_PATH, fields }
}

/** Build the form in `doc` and submit it. */
export function submitForm (form: ConsentForm, doc: Document = document): void {
  const element = doc.createElement('form')
  element.method = 'post'
  element.action = form.action
  for (const [name, value] of Object.entries(form.fields)) {
    const input = doc.createElement('input')
    input.type = 'hidden'
    input.name = name
    input.value = value
    element.append(input)
  }
  doc.body.append(element)
  element.submit()
}

/**
 * The choice the page starts from: what the user allowed this client last time, else everything, without a project or
 * an area the server no longer offers. A limit that kept nothing falls back to everything.
 */
export function initialChoice (request: McpOAuthAuthorization): McpOAuthChoice {
  const usernames = new Set(request.projects.map(project => project.username))
  const projects = request.chosen.projects?.filter(name => usernames.has(name)) ?? null
  const offered = request.permissions?.areas.map(area => area.key) ?? null
  const areas = offered === null ? null : (request.chosen.areas?.filter(key => offered.includes(key)) ?? offered)
  const choice: McpOAuthChoice = {
    projects: projects !== null && projects.length > 0 ? projects : null,
    access: offered === null ? 'full' : request.chosen.access,
    areas: areas !== null && areas.length === 0 ? offered : areas,
  }
  const names = new Set((request.commands ?? []).map(command => command.name))
  const commands = choice.areas === null ? [] : (request.chosen.commands ?? []).filter(name => names.has(name))
  if (commands.length > 0) {
    choice.commands = commands
  }
  return choice
}

/** The areas worth a checkbox: an area the Engine serves no tool in is not offered. */
export function offeredAreas (request: McpOAuthAuthorization): McpOAuthArea[] {
  return request.permissions?.areas.filter(area => area.tools.full > 0) ?? []
}

/** Whether an access level lets a tool through; a secret is not a read, as on the panel and in the Engine's readonly mode. */
export function accessAllows (access: McpOAuthAccess, command: McpOAuthCommand): boolean {
  switch (access) {
    case 'full': {
      return true
    }
    case 'no_delete': {
      return !command.deletes
    }
    default: {
      return command.access === 'read'
    }
  }
}

/** The single tools the access level and the areas leave, in the panel's order. */
export function commandsLeft (request: McpOAuthAuthorization, access: McpOAuthAccess, areas: readonly string[]): McpOAuthCommand[] {
  return (request.commands ?? []).filter(command => areas.includes(command.area) && accessAllows(access, command))
}

/** How many tools the choice leaves; null when the Engine offers no tool choice. */
export function toolCount (request: McpOAuthAuthorization, choice: McpOAuthChoice): number | null {
  if (request.permissions === null || choice.areas === null) {
    return null
  }
  if (Array.isArray(choice.commands)) {
    const left = new Set(commandsLeft(request, choice.access, choice.areas).map(command => command.name))
    return choice.commands.filter(name => left.has(name)).length
  }
  return request.permissions.areas
    .filter(area => choice.areas?.includes(area.key))
    .reduce((sum, area) => sum + area.tools[choice.access], 0)
}

/** Whether the choice can be approved: at least one project when limited, and at least one tool. */
export function canApprove (request: McpOAuthAuthorization, choice: McpOAuthChoice): boolean {
  return request.mcp_enabled !== false && (choice.projects === null || choice.projects.length > 0) && toolCount(request, choice) !== 0
}

export interface ConsentDeps {
  load: () => Promise<McpOAuthAuthorization>
  save: (authToken: string, choice: McpOAuthChoice) => Promise<void>
  navigate: (url: string) => void
  submit: (form: ConsentForm) => void
  setState: (state: ConsentState) => void
}

/** Resume a request after sign-in, or show the one waiting in the session (none: invalid). */
export async function openConsent (query: LocationQuery, deps: ConsentDeps): Promise<void> {
  const resume = resumeTarget(query)
  if (resume !== null) {
    deps.setState({ kind: 'leaving' })
    deps.navigate(resume)
    return
  }

  deps.setState({ kind: 'loading' })
  try {
    deps.setState({ kind: 'ready', request: await deps.load() })
  } catch {
    deps.setState({ kind: 'invalid' })
  }
}

/**
 * Answer the request; the page stays on the loader until the browser leaves. Approving keeps the choice first, so the
 * connection is never approved wider than chosen: when that fails the page stays, with the request, to try again.
 */
export async function answerConsent (request: McpOAuthAuthorization, answer: 'approve' | 'deny', choice: McpOAuthChoice, deps: ConsentDeps): Promise<void> {
  deps.setState({ kind: 'leaving' })
  if (answer === 'approve') {
    try {
      await deps.save(request.auth_token, choice)
    } catch {
      deps.setState({ kind: 'ready', request, failed: true })
      return
    }
  }
  deps.submit(consentForm(request, answer))
}
