import type { InstalledPlugin } from '@/entities/project/instance-plugins.api'
import { flushPromises } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import PluginsSelectSnackbar from './PluginsSelectSnackbar.vue'

const WIDE = 1400
const NARROW = 900

function setWidth (width: number): void {
  Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: width })
}

function plugin (name: string, status: InstalledPlugin['status']): InstalledPlugin {
  return { name, title: name, description: '', version: '1.0.0', status, update: null }
}

function bodyText (): string {
  return document.body.textContent ?? ''
}

async function mountBar (checkedPlugins: InstalledPlugin[], width: number) {
  setWidth(width)
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(PluginsSelectSnackbar, {
    props: { checkedPlugins, count: checkedPlugins.length, allSelected: false },
    attachTo: host,
  })
  await flushPromises()
  return wrapper
}

async function openMenu (): Promise<void> {
  document.body.querySelector<HTMLElement>('[data-testid="select-snackbar-more"]')?.click()
  await flushPromises()
}

// A mass Disable or Remove leaves must-use plugins out, so with only must-use plugins selected a click did nothing at all:
// no dialog, no request, no message. The bar hides both then, as the plugin's own card does.
describe('PluginsSelectSnackbar', () => {
  afterEach(() => {
    setWidth(1024)
  })

  it('offers no Disable or Remove in the wide row when only must-use plugins are selected', async () => {
    const wrapper = await mountBar([plugin('controlpanel-connector', 'must-use')], WIDE)

    expect(bodyText()).toContain('button.activate')
    expect(bodyText()).not.toContain('button.disable')
    expect(bodyText()).not.toContain('button.remove')
    wrapper.unmount()
  })

  it('offers no Disable or Delete in the menu when only must-use plugins are selected', async () => {
    const wrapper = await mountBar([plugin('controlpanel-connector', 'must-use')], NARROW)
    await openMenu()

    expect(bodyText()).toContain('button.activate')
    expect(bodyText()).not.toContain('button.disable')
    expect(bodyText()).not.toContain('button.delete')
    wrapper.unmount()
  })

  it('keeps Disable and Remove for a selection with a plugin they can change', async () => {
    const wrapper = await mountBar([plugin('controlpanel-connector', 'must-use'), plugin('akismet', 'active')], WIDE)

    expect(bodyText()).toContain('button.disable')
    expect(bodyText()).toContain('button.remove')
    wrapper.unmount()
  })

  it('keeps Disable and Delete in the menu for a selection with a plugin they can change', async () => {
    const wrapper = await mountBar([plugin('akismet', 'inactive')], NARROW)
    await openMenu()

    expect(bodyText()).toContain('button.disable')
    expect(bodyText()).toContain('button.delete')
    wrapper.unmount()
  })
})
