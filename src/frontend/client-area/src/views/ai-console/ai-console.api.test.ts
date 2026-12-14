import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import {
  compactConversation,
  createConversation,
  deleteConversation,
  getActivity,
  getConsole,
  getConversation,
  getMessages,
  getToolCall,
  listConversations,
  listFiles,
  renameConversation,
  sendApprovals,
  sendMessage,
  stopConversation,
  updateAllowedTools,
  updatePreferences,
} from './ai-console.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}))

function formOf (call: unknown[]): FormData {
  const body = call[1]
  expect(body).toBeInstanceOf(FormData)
  return body as FormData
}

describe('ai-console.api', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('getConsole GETs /ai-console and unwraps data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { enabled: true } } })
    await expect(getConsole()).resolves.toEqual({ enabled: true })
    expect(api.get).toHaveBeenCalledWith('/ai-console')
  })

  it('updatePreferences PUTs /ai-console/preferences and unwraps the preferences', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { auto_approve: true } } })
    await expect(updatePreferences({ auto_approve: true })).resolves.toEqual({ auto_approve: true })
    expect(api.put).toHaveBeenCalledWith('/ai-console/preferences', { auto_approve: true })
  })

  it('getMessages GETs the page before a cursor', async () => {
    const page = { messages: [], has_more: false, cursor: null, compactions: [] }
    vi.mocked(api.get).mockResolvedValue({ data: { data: page } })
    await expect(getMessages('c 1', 'm1', 30)).resolves.toEqual(page)
    expect(api.get).toHaveBeenCalledWith('/ai-console/conversations/c%201/messages', { params: { before: 'm1', limit: 30 } })
    await getMessages('c1', 'm2')
    expect(api.get).toHaveBeenLastCalledWith('/ai-console/conversations/c1/messages', { params: { before: 'm2' } })
  })

  it('getToolCall GETs one call\'s whole result with the ids encoded', async () => {
    const call = { id: 'call|1', tool: 'file_read', result: 'all', result_truncated: false, images: [] }
    vi.mocked(api.get).mockResolvedValue({ data: { data: call } })
    await expect(getToolCall('c1', 'm1', 'call|1')).resolves.toEqual(call)
    expect(api.get).toHaveBeenCalledWith('/ai-console/conversations/c1/messages/m1/tool-calls/call%7C1')
  })

  it('listConversations GETs the list and tolerates a missing array', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [{ id: 'a' }] } })
    await expect(listConversations()).resolves.toEqual([{ id: 'a' }])
    expect(api.get).toHaveBeenCalledWith('/ai-console/conversations')
    vi.mocked(api.get).mockResolvedValueOnce({ data: {} })
    await expect(listConversations()).resolves.toEqual([])
  })

  it('createConversation POSTs a multipart message with its images', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 'c1' } } })
    const image = new File(['x'], 'shot.png', { type: 'image/png' })
    await expect(createConversation({ message: 'Hi', images: [image] })).resolves.toEqual({ id: 'c1' })
    const call = vi.mocked(api.post).mock.calls[0]!
    expect(call[0]).toBe('/ai-console/conversations')
    const form = formOf(call)
    expect(form.get('message')).toBe('Hi')
    expect(form.getAll('images[]')).toHaveLength(1)
    expect((form.getAll('images[]')[0] as File).name).toBe('shot.png')
  })

  it('createConversation without a message POSTs no body', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 'c2' } } })
    await createConversation()
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations')
  })

  it('getConversation GETs one conversation', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { id: 'c1', messages: [] } } })
    await expect(getConversation('c1')).resolves.toEqual({ id: 'c1', messages: [] })
    expect(api.get).toHaveBeenCalledWith('/ai-console/conversations/c1')
  })

  it('renameConversation PATCHes the trimmed title', async () => {
    vi.mocked(api.patch).mockResolvedValue({ data: { data: { id: 'c1', title: 'New' } } })
    await expect(renameConversation('c1', '  New ')).resolves.toEqual({ id: 'c1', title: 'New' })
    expect(api.patch).toHaveBeenCalledWith('/ai-console/conversations/c1', { title: 'New' })
  })

  it('updateAllowedTools PATCHes the remaining allowed tools', async () => {
    vi.mocked(api.patch).mockResolvedValue({ data: { data: { id: 'c1', allowed_tools: ['app_health_check'] } } })
    await expect(updateAllowedTools('c1', ['app_health_check'])).resolves.toEqual({ id: 'c1', allowed_tools: ['app_health_check'] })
    expect(api.patch).toHaveBeenCalledWith('/ai-console/conversations/c1', { allowed_tools: ['app_health_check'] })
  })

  it('sendApprovals sends the approved calls to allow for the conversation', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { invocation_id: 'inv5' } } })
    await sendApprovals('c1', { t1: true, t2: false, t3: true }, { t2: 'No' }, ['t1', 't2', 't1'])
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/approvals', {
      decisions: { t1: true, t2: false, t3: true },
      reasons: { t2: 'No' },
      allow: ['t1'],
    })
  })

  it('deleteConversation DELETEs it', async () => {
    vi.mocked(api.delete).mockResolvedValue({})
    await deleteConversation('c1')
    expect(api.delete).toHaveBeenCalledWith('/ai-console/conversations/c1')
  })

  it('sendMessage POSTs multipart to /messages and returns the invocation id', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { invocation_id: 'inv' } } })
    await expect(sendMessage('c1', { message: 'Go' })).resolves.toBe('inv')
    const call = vi.mocked(api.post).mock.calls[0]!
    expect(call[0]).toBe('/ai-console/conversations/c1/messages')
    const form = formOf(call)
    expect(form.get('message')).toBe('Go')
    expect(form.getAll('images[]')).toEqual([])
  })

  it('sendApprovals POSTs the decisions and returns the invocation id', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { invocation_id: 'inv2' } } })
    await expect(sendApprovals('c1', { t1: true, t2: false })).resolves.toBe('inv2')
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/approvals', { decisions: { t1: true, t2: false } })
  })

  it('sendApprovals sends the trimmed reasons of the rejected calls only', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { invocation_id: 'inv3' } } })
    const long = 'x'.repeat(2100)
    await sendApprovals('c1', { t1: true, t2: false, t3: false, t4: false }, { t1: 'ignored', t2: '  Use the staging copy  ', t3: ' '.repeat(3), t4: long })
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/approvals', {
      decisions: { t1: true, t2: false, t3: false, t4: false },
      reasons: { t2: 'Use the staging copy', t4: 'x'.repeat(2000) },
    })
  })

  it('sendApprovals without a usable reason sends the decisions alone', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { invocation_id: 'inv4' } } })
    await sendApprovals('c1', { t1: false }, { t1: '  ' })
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/approvals', { decisions: { t1: false } })
  })

  it('stopConversation POSTs /stop and returns the summary', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 'c1', status: 'idle' } } })
    await expect(stopConversation('c1')).resolves.toEqual({ id: 'c1', status: 'idle' })
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/stop')
  })

  it('compactConversation POSTs /compact (an answer without an invocation gives null)', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: '' })
    await expect(compactConversation('c1')).resolves.toBeNull()
    expect(api.post).toHaveBeenCalledWith('/ai-console/conversations/c1/compact')
  })

  it('getActivity GETs a page of the calls with its search, listFiles the images', async () => {
    const page = { data: [], meta: { current_page: 2, last_page: 3, per_page: 10, total: 25 } }
    vi.mocked(api.get).mockResolvedValue({ data: page })
    await expect(getActivity('c 1', { page: 2, perPage: 10, search: ' ssh ' })).resolves.toEqual(page)
    expect(api.get).toHaveBeenCalledWith('/ai-console/conversations/c%201/activity', { params: { page: 2, per_page: 10, search: 'ssh' } })
    await getActivity('c1')
    expect(api.get).toHaveBeenLastCalledWith('/ai-console/conversations/c1/activity', { params: {} })

    vi.mocked(api.get).mockResolvedValue({ data: { data: [{ name: 'tool-1.png' }] } })
    await expect(listFiles('c1')).resolves.toEqual([{ name: 'tool-1.png' }])
    expect(api.get).toHaveBeenLastCalledWith('/ai-console/conversations/c1/files')
  })
})
