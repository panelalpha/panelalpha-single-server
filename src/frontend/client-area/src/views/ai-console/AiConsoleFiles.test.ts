import type { ConversationFile } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiConsoleFiles from './AiConsoleFiles.vue'

const files: ConversationFile[] = [
  { name: 'tool-1.png', url: '/api/ai-console/conversations/c1/files/tool-1.png', source: 'tool', tool: 'panel_site_preview', message_id: 'm2', tool_call_id: 'call_1', created_at: '2026-11-27T10:00:00Z' },
  { name: 'upload-1.png', url: '/api/ai-console/conversations/c1/files/upload-1.png', source: 'upload', tool: null, message_id: 'm1', tool_call_id: null, created_at: '2026-11-27T09:00:00Z' },
]

describe('AiConsoleFiles', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('shows each image with where it came from and a download, and opens it large', async () => {
    const wrapper = await mountKit(AiConsoleFiles, { props: { files } })
    await flushPromises()

    expect(wrapper.findAll('[data-testid="ai-console-file-source"]').map(node => node.text()))
      .toEqual(['heading.aiConsole.files.source.sitePreview', 'heading.aiConsole.files.source.upload'])
    const download = wrapper.get('[data-testid="ai-console-file-tool-1.png"] [data-testid="ai-console-file-download"]')
    expect(download.attributes('href')).toBe(files[0]!.url)
    expect(download.attributes('download')).toBe('tool-1.png')

    await wrapper.get('[data-testid="ai-console-file-upload-1.png"] .ai-files__thumb').trigger('click')
    expect(wrapper.emitted('open-image')).toEqual([[files[1]!.url]])
  })

  it('says when the chat has no files', async () => {
    const wrapper = await mountKit(AiConsoleFiles, { props: { files: [] } })

    expect(wrapper.get('[data-testid="ai-console-files-empty"]').text()).toBe('heading.aiConsole.files.empty')
  })
})
