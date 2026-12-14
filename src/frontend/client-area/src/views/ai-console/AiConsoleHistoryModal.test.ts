import type { ConversationSummary } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import AiConsoleHistoryModal from './AiConsoleHistoryModal.vue'

const rows: ConversationSummary[] = [
  { id: 'a', title: 'Bean There Coffee Shop Website', status: 'idle', created_at: '2026-11-27T10:00:00Z', updated_at: '2026-11-27T10:00:00Z' },
]

function dialog (): HTMLElement | null {
  return document.body.querySelector<HTMLElement>('[data-testid="ai-console-modal-history"]')
}

async function mountModal () {
  const host = document.createElement('div')
  document.body.append(host)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/ai-console/:id?', component: { template: '<div />' } }] })
  await router.push('/ai-console')
  const wrapper = await mountKit(AiConsoleHistoryModal, { props: { conversations: rows, activeId: null }, attachTo: host, global: { plugins: [router] } })
  ;(wrapper.vm as unknown as { open: () => void }).open()
  await flushPromises()
  return wrapper
}

describe('AiConsoleHistoryModal', () => {
  afterEach(() => {
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  it('"See all chats": every conversation in a dialog, a row opens it', async () => {
    const wrapper = await mountModal()

    expect(dialog()).not.toBeNull()
    expect(dialog()!.querySelector('[data-testid="ai-console-history"]')).not.toBeNull()
    dialog()!.querySelector<HTMLElement>('[data-testid="ai-console-row-a"] a')!.click()
    await flushPromises()
    expect(wrapper.emitted('open')).toEqual([['a']])
  })
})
