import type { FmDirectory, FmFile } from '@/views/hosting/file-manager/file-manager.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import * as fmApi from '@/views/hosting/file-manager/file-manager.api'
import { formatBytes } from '@/shared/format/format-bytes'
import { formatDate } from '@/shared/time/date-format'
import { mountKit } from '@/test/mount-kit'
import FmPropertiesModal from './FmPropertiesModal.vue'

vi.mock('@/views/hosting/file-manager/file-manager.api', () => ({
  fileMode: vi.fn(),
}))

const notes: FmFile = {
  type: 'file',
  path: 'docs/notes.txt',
  basename: 'notes.txt',
  dirname: 'docs',
  filename: 'notes',
  extension: 'txt',
  size: 2048,
  timestamp: 1_700_000_000,
}

const folder: FmDirectory = { type: 'dir', path: 'docs', basename: 'docs', dirname: '', timestamp: 1_700_000_000 }

function field (key: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-testid="fm-properties-${CSS.escape(key)}"]`)
}

describe('FmPropertiesModal', () => {
  it('shows the name, the path, the size and the date of a file', async () => {
    const wrapper = await mountKit(FmPropertiesModal, { props: { item: notes }, global: { plugins: [createPinia()] } })
    await flushPromises()

    expect(field('name')?.textContent).toContain('notes.txt')
    expect(field('path')?.textContent).toContain('docs/notes.txt')
    expect(field('size')?.textContent).toContain(formatBytes(2048))
    expect(field('modified')?.textContent).toContain(formatDate(1_700_000_000_000, { time: true }))
    wrapper.unmount()
  })

  it('leaves out the size of a folder', async () => {
    const wrapper = await mountKit(FmPropertiesModal, { props: { item: folder }, global: { plugins: [createPinia()] } })
    await flushPromises()

    expect(field('name')?.textContent).toContain('docs')
    expect(field('size')).toBeNull()
    expect(field('modified')).not.toBeNull()
    wrapper.unmount()
  })

  it('shows the octal mode when the account is known', async () => {
    vi.mocked(fmApi.fileMode).mockResolvedValue('0644')
    const wrapper = await mountKit(FmPropertiesModal, { props: { item: notes, accountId: 5 }, global: { plugins: [createPinia()] } })
    await flushPromises()

    expect(fmApi.fileMode).toHaveBeenCalledWith(5, 'docs/notes.txt')
    expect(field('mode')?.textContent).toContain('0644')
    wrapper.unmount()
  })

  it('leaves the mode row out when the read fails', async () => {
    vi.mocked(fmApi.fileMode).mockRejectedValue(new Error('no'))
    const wrapper = await mountKit(FmPropertiesModal, { props: { item: notes, accountId: 5 }, global: { plugins: [createPinia()] } })
    await flushPromises()

    expect(field('mode')).toBeNull()
    expect(field('name')).not.toBeNull()
    wrapper.unmount()
  })
})
