import type { McpOAuthAuthorization, McpOAuthChoice } from '@/entities/mcp/mcp.api'
import { describe, expect, it, vi } from 'vitest'
import {
  accessAllows,
  answerConsent,
  canApprove,
  commandsLeft,
  type ConsentDeps,
  consentForm,
  type ConsentState,
  initialChoice,
  offeredAreas,
  openConsent,
  resumeTarget,
  submitForm,
  toolCount,
} from './mcp-oauth-consent'

const request: McpOAuthAuthorization = {
  client_name: 'Claude',
  redirect_uri: 'https://claude.ai/api/mcp/auth_callback',
  redirect_host: 'claude.ai',
  scopes: ['mcp:use'],
  auth_token: 'auth-token',
  csrf_token: 'csrf-token',
  projects: [
    { username: 'shop', name: 'Shop', domain: 'shop.example.com' },
    { username: 'blog', name: null, domain: null },
  ],
  permissions: {
    access: ['full', 'no_delete', 'read'],
    areas: [
      { key: 'projects', tools: { full: 10, no_delete: 8, read: 4 } },
      { key: 'wordpress', tools: { full: 3, no_delete: 3, read: 0 } },
    ],
  },
  chosen: { projects: null, access: 'full', areas: ['projects', 'wordpress'] },
}

const everything: McpOAuthChoice = { projects: null, access: 'full', areas: ['projects', 'wordpress'] }

function deps (overrides: Partial<ConsentDeps> = {}): ConsentDeps & { states: ConsentState[] } {
  const states: ConsentState[] = []
  return {
    states,
    load: vi.fn().mockResolvedValue(request),
    save: vi.fn().mockResolvedValue(undefined),
    navigate: vi.fn(),
    submit: vi.fn(),
    setState: state => states.push(state),
    ...overrides,
  }
}

describe('resumeTarget', () => {
  it('takes a path of Passport\'s authorize endpoint', () => {
    expect(resumeTarget({ resume: '/oauth/authorize?client_id=c&state=s' })).toBe('/oauth/authorize?client_id=c&state=s')
  })

  it('refuses anything else: another path, another origin, a list', () => {
    expect(resumeTarget({})).toBeNull()
    expect(resumeTarget({ resume: '/connect-ai' })).toBeNull()
    expect(resumeTarget({ resume: 'https://evil.example/oauth/authorize?x' })).toBeNull()
    expect(resumeTarget({ resume: '//evil.example/oauth/authorize?x' })).toBeNull()
    expect(resumeTarget({ resume: ['/oauth/authorize?x'] })).toBeNull()
  })
})

describe('consentForm', () => {
  it('approves with POST and denies with a spoofed DELETE, both with the tokens', () => {
    expect(consentForm(request, 'approve')).toEqual({ action: '/oauth/authorize', fields: { _token: 'csrf-token', auth_token: 'auth-token' } })
    expect(consentForm(request, 'deny')).toEqual({ action: '/oauth/authorize', fields: { _token: 'csrf-token', auth_token: 'auth-token', _method: 'DELETE' } })
  })
})

describe('submitForm', () => {
  it('submits a POST form with hidden fields', () => {
    const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})
    submitForm({ action: '/oauth/authorize', fields: { _token: 'c', auth_token: 'a' } })

    const form = document.body.querySelector('form')
    expect(form?.getAttribute('method')).toBe('post')
    expect(form?.getAttribute('action')).toBe('/oauth/authorize')
    expect([...form?.querySelectorAll('input') ?? []].map(input => [input.type, input.name, input.value])).toEqual([
      ['hidden', '_token', 'c'],
      ['hidden', 'auth_token', 'a'],
    ])
    expect(submit).toHaveBeenCalledOnce()
    form?.remove()
    submit.mockRestore()
  })
})

describe('openConsent', () => {
  it('resumes the authorize URL after sign-in, without a call', async () => {
    const d = deps()
    await openConsent({ resume: '/oauth/authorize?client_id=c' }, d)
    expect(d.navigate).toHaveBeenCalledExactlyOnceWith('/oauth/authorize?client_id=c')
    expect(d.load).not.toHaveBeenCalled()
    expect(d.states).toEqual([{ kind: 'leaving' }])
  })

  it('shows the request waiting in the session', async () => {
    const d = deps()
    await openConsent({}, d)
    expect(d.states).toEqual([{ kind: 'loading' }, { kind: 'ready', request }])
  })

  it('shows invalid when there is no request', async () => {
    const d = deps({ load: vi.fn().mockRejectedValue(new Error('404')) })
    await openConsent({}, d)
    expect(d.states.at(-1)).toEqual({ kind: 'invalid' })
  })
})

describe('initialChoice', () => {
  it('starts from everything', () => {
    expect(initialChoice(request)).toEqual(everything)
  })

  it('starts from the last choice, without what is no longer offered', () => {
    expect(initialChoice({ ...request, chosen: { projects: ['blog', 'gone'], access: 'read', areas: ['wordpress', 'gone'] } }))
      .toEqual({ projects: ['blog'], access: 'read', areas: ['wordpress'] })
  })

  it('falls back to everything when nothing of a limit is left', () => {
    expect(initialChoice({ ...request, chosen: { projects: ['gone'], access: 'full', areas: ['gone'] } })).toEqual(everything)
  })

  it('offers full access only on an Engine without the tool choice', () => {
    expect(initialChoice({ ...request, permissions: null, chosen: { projects: null, access: 'read', areas: null } }))
      .toEqual({ projects: null, access: 'full', areas: null })
  })
})

describe('toolCount and canApprove', () => {
  it('counts the tools the access level leaves in the picked areas', () => {
    expect(toolCount(request, everything)).toBe(13)
    expect(toolCount(request, { ...everything, access: 'read' })).toBe(4)
    expect(toolCount(request, { ...everything, access: 'no_delete', areas: ['wordpress'] })).toBe(3)
    expect(toolCount({ ...request, permissions: null }, { ...everything, areas: null })).toBeNull()
  })

  it('needs a project when limited and a tool', () => {
    expect(canApprove(request, everything)).toBe(true)
    expect(canApprove(request, { ...everything, projects: [] })).toBe(false)
    expect(canApprove(request, { ...everything, areas: [] })).toBe(false)
    expect(canApprove(request, { ...everything, access: 'read', areas: ['wordpress'] })).toBe(false)
    expect(canApprove({ ...request, permissions: null }, { ...everything, areas: null })).toBe(true)
  })

  it('never approves while MCP is turned off', () => {
    expect(canApprove({ ...request, permissions: null, mcp_enabled: false }, { ...everything, areas: null })).toBe(false)
    expect(canApprove({ ...request, mcp_enabled: true }, everything)).toBe(true)
  })
})

// The single tools the panel offers within its allowed methods.
const withCommands: McpOAuthAuthorization = {
  ...request,
  commands: [
    { name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true, area: 'projects' },
    { name: 'project_delete', toolset: 'projects', access: 'write', deletes: true, project_scoped: true, area: 'projects' },
    { name: 'secret_get', toolset: 'secretvault', access: 'secret', deletes: false, project_scoped: true, area: 'projects' },
    { name: 'wp_plugin_install', toolset: 'wpcli', access: 'write', deletes: false, project_scoped: true, area: 'wordpress' },
  ],
}

describe('single commands', () => {
  it('accessAllows: everything, everything but deletes, reads only (a secret is not a read)', () => {
    const [read, deletes, secret] = withCommands.commands!
    expect([read, deletes, secret].map(command => accessAllows('full', command!))).toEqual([true, true, true])
    expect([read, deletes, secret].map(command => accessAllows('no_delete', command!))).toEqual([true, false, true])
    expect([read, deletes, secret].map(command => accessAllows('read', command!))).toEqual([true, false, false])
  })

  it('commandsLeft keeps the picked areas and the access level', () => {
    expect(commandsLeft(withCommands, 'no_delete', ['projects']).map(command => command.name)).toEqual(['project_list', 'secret_get'])
    expect(commandsLeft(withCommands, 'full', ['wordpress']).map(command => command.name)).toEqual(['wp_plugin_install'])
    expect(commandsLeft(request, 'full', ['projects'])).toEqual([])
  })

  it('toolCount counts the picked commands still left by the access level and areas', () => {
    expect(toolCount(withCommands, { ...everything, commands: ['project_list', 'project_delete'] })).toBe(2)
    expect(toolCount(withCommands, { ...everything, access: 'read', commands: ['project_list', 'project_delete'] })).toBe(1)
    expect(canApprove(withCommands, { ...everything, commands: [] })).toBe(false)
  })

  it('initialChoice keeps the commands chosen last time that are still offered', () => {
    const chosen = { ...withCommands, chosen: { ...withCommands.chosen, commands: ['project_list', 'gone'] } }
    expect(initialChoice(chosen).commands).toEqual(['project_list'])
    expect('commands' in initialChoice(withCommands)).toBe(false)
    expect('commands' in initialChoice({ ...withCommands, chosen: { ...withCommands.chosen, commands: ['gone'] } })).toBe(false)
  })

  it('offeredAreas drops an area the allowed methods leave without a tool', () => {
    const narrowed = { ...request, permissions: { ...request.permissions!, areas: [...request.permissions!.areas, { key: 'backups', tools: { full: 0, no_delete: 0, read: 0 } }] } }
    expect(offeredAreas(narrowed).map(area => area.key)).toEqual(['projects', 'wordpress'])
    expect(offeredAreas({ ...request, permissions: null })).toEqual([])
  })
})

describe('answerConsent', () => {
  it('keeps the choice, then submits the approval and leaves', async () => {
    const d = deps()
    const choice: McpOAuthChoice = { projects: ['shop'], access: 'read', areas: ['projects'] }
    await answerConsent(request, 'approve', choice, d)
    expect(d.save).toHaveBeenCalledExactlyOnceWith('auth-token', choice)
    expect(d.submit).toHaveBeenCalledExactlyOnceWith(consentForm(request, 'approve'))
    expect(d.states).toEqual([{ kind: 'leaving' }])
  })

  it('never approves when the choice was not kept', async () => {
    const d = deps({ save: vi.fn().mockRejectedValue(new Error('422')) })
    await answerConsent(request, 'approve', everything, d)
    expect(d.submit).not.toHaveBeenCalled()
    expect(d.states).toEqual([{ kind: 'leaving' }, { kind: 'ready', request, failed: true }])
  })

  it('denies without keeping a choice', async () => {
    const d = deps()
    await answerConsent(request, 'deny', everything, d)
    expect(d.save).not.toHaveBeenCalled()
    expect(d.submit).toHaveBeenCalledExactlyOnceWith(consentForm(request, 'deny'))
  })
})
