import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import ShareCustomPrivileges from './ShareCustomPrivileges.vue'

// Flat list with test ids. Keep every selector in these helpers, so a markup change touches one place.
const bodyAll = (selector: string) => [...document.body.querySelectorAll<HTMLElement>(selector)]
const PREFIX = 'share-privileges-group-'
const byId = (id: string) => bodyAll('[data-testid]').find(node => node.dataset.testid === id) ?? null

async function mountScreen (customPrivileges: string[], showWordpress?: boolean) {
  const host = document.createElement('div')
  document.body.append(host)
  const user = { customPrivileges }
  const props: Record<string, unknown> = { customPrivilegesUser: user }
  if (showWordpress !== undefined) {
    props.showWordpress = showWordpress
  }
  const wrapper = await mountKit(ShareCustomPrivileges, { props, attachTo: host })
  await flushPromises()
  return { wrapper, user }
}

/** The group keys on screen (general, hosting, wordpress), read from the group rows. */
function groupKeys (): string[] {
  return bodyAll(`li[data-testid^="${PREFIX}"]`).map(node => node.dataset.testid!.replace(PREFIX, ''))
}

async function expandGroup (group: string): Promise<void> {
  byId(`${PREFIX}${group}-toggle`)!.click()
  await flushPromises()
}

/** Keys of the items on screen, read from the test id (`share-privileges-item-<key>`). */
function itemKeys (): string[] {
  return bodyAll('[data-testid^="share-privileges-item-"]').map(node => node.dataset.testid!.replace('share-privileges-item-', ''))
}

function itemInput (key: string): HTMLInputElement {
  return byId(`share-privileges-item-${key}`)!.querySelector<HTMLInputElement>('input')!
}

const WORDPRESS_GROUP = 'wordpress'

describe('ShareCustomPrivileges', () => {
  it('shows no WordPress item and no WordPress group title when showWordpress is false and none is saved', async () => {
    const { wrapper } = await mountScreen(['general.manage_labels'], false)

    expect(groupKeys()).toEqual(['general', 'hosting'])
    await expandGroup('general')
    expect(itemKeys()).toContain('general.manage_labels')
    expect(itemKeys().some(key => key.startsWith('wordpress.'))).toBe(false)
    await expandGroup('hosting')
    expect(itemKeys().some(key => key.startsWith('hosting.'))).toBe(true)
    expect(itemKeys().some(key => key.startsWith('wordpress.'))).toBe(false)
    wrapper.unmount()
  })

  it('shows the WordPress group and its items when showWordpress is true, and by default', async () => {
    const explicit = await mountScreen([], true)
    expect(groupKeys()).toContain(WORDPRESS_GROUP)
    await expandGroup('wordpress')
    expect(itemKeys().filter(key => key.startsWith('wordpress.')).length).toBeGreaterThan(1)
    expect(itemKeys()).toContain('wordpress.manage_backups')
    explicit.wrapper.unmount()

    const byDefault = await mountScreen([])
    expect(groupKeys()).toContain(WORDPRESS_GROUP)
    await expandGroup('wordpress')
    expect(itemKeys()).toContain('wordpress.manage_backups')
    byDefault.wrapper.unmount()
  })

  it('with showWordpress false, a saved WordPress key shows the group with only that item, ticked', async () => {
    const { wrapper } = await mountScreen(['wordpress.manage_backups'], false)

    expect(groupKeys()).toContain(WORDPRESS_GROUP)
    await expandGroup('wordpress')
    expect(itemKeys().filter(key => key.startsWith('wordpress.'))).toEqual(['wordpress.manage_backups'])
    expect(itemInput('wordpress.manage_backups').checked).toBe(true)
    wrapper.unmount()
  })

  it('keeps an unticked saved WordPress item on screen and removes its key from customPrivileges', async () => {
    const { wrapper, user } = await mountScreen(['general.manage_labels', 'wordpress.manage_backups'], false)
    await expandGroup('wordpress')

    itemInput('wordpress.manage_backups').click()
    await flushPromises()

    expect(user.customPrivileges).toEqual(['general.manage_labels'])
    // The item stays (a snapshot of the saved keys at open), now unticked.
    expect(itemKeys().filter(key => key.startsWith('wordpress.'))).toEqual(['wordpress.manage_backups'])
    expect(itemInput('wordpress.manage_backups').checked).toBe(false)
    expect(groupKeys()).toContain(WORDPRESS_GROUP)
    wrapper.unmount()
  })

  it('keeps a saved key that is not in the list when a General privilege is toggled', async () => {
    const { wrapper, user } = await mountScreen(['wordpress.manage_edge_cache'], false)
    await expandGroup('general')
    expect(itemKeys()).not.toContain('wordpress.manage_edge_cache')

    itemInput('general.manage_labels').click()
    await flushPromises()
    expect(user.customPrivileges).toEqual(['wordpress.manage_edge_cache', 'general.manage_labels'])

    itemInput('general.manage_labels').click()
    await flushPromises()
    expect(user.customPrivileges).toEqual(['wordpress.manage_edge_cache'])
    wrapper.unmount()
  })

  it('starts with every group closed and no item rendered', async () => {
    const { wrapper } = await mountScreen([], true)

    expect(groupKeys()).toEqual(['general', 'wordpress', 'hosting'])
    for (const group of groupKeys()) {
      expect(byId(`${PREFIX}${group}-toggle`)!.getAttribute('aria-expanded')).toBe('false')
    }
    expect(itemKeys()).toEqual([])
    wrapper.unmount()
  })

  it('opens one group with its toggle and leaves the others closed', async () => {
    const { wrapper } = await mountScreen([], true)

    await expandGroup('general')
    expect(byId(`${PREFIX}general-toggle`)!.getAttribute('aria-expanded')).toBe('true')
    expect(itemKeys()).toContain('general.manage_labels')
    expect(byId(`${PREFIX}hosting-toggle`)!.getAttribute('aria-expanded')).toBe('false')

    // An accordion: a second group closes the first.
    await expandGroup('hosting')
    expect(byId(`${PREFIX}general-toggle`)!.getAttribute('aria-expanded')).toBe('false')
    expect(byId(`${PREFIX}hosting-toggle`)!.getAttribute('aria-expanded')).toBe('true')
    expect(itemKeys().some(key => key.startsWith('general.'))).toBe(false)
    expect(itemKeys().some(key => key.startsWith('hosting.'))).toBe(true)

    // Clicking the open group closes it.
    await expandGroup('hosting')
    expect(byId(`${PREFIX}hosting-toggle`)!.getAttribute('aria-expanded')).toBe('false')
    expect(itemKeys()).toEqual([])
    wrapper.unmount()
  })

  it('checks every shown item from the group checkbox without opening the group', async () => {
    const { wrapper, user } = await mountScreen([], false)

    byId(`${PREFIX}general-check`)!.querySelector<HTMLInputElement>('input')!.click()
    await flushPromises()

    expect(byId(`${PREFIX}general-toggle`)!.getAttribute('aria-expanded')).toBe('false')
    expect(itemKeys()).toEqual([])
    expect(user.customPrivileges).toContain('general.manage_labels')
    expect(user.customPrivileges.every(key => key.startsWith('general.'))).toBe(true)

    await expandGroup('general')
    expect(itemKeys().length).toBe(user.customPrivileges.length)
    for (const key of itemKeys()) {
      expect(itemInput(key).checked).toBe(true)
    }
    wrapper.unmount()
  })

  it('shows the description of the hosting group', async () => {
    const { wrapper } = await mountScreen([], false)

    expect(byId(`${PREFIX}hosting`)!.textContent).toContain('privileges.group.hosting.description')
    wrapper.unmount()
  })

  it('uses no expansion panel, shows the hint in the error colour and the name as an h6 with one chevron after it', async () => {
    const { wrapper } = await mountScreen([], true)
    await expandGroup('general')

    const dialog = byId('share-custom-privileges')!
    expect(dialog.querySelector('.v-expansion-panel')).toBeNull()
    expect(byId(`${PREFIX}hosting`)!.querySelector('.text-error')!.textContent).toContain('privileges.group.hosting.description')
    expect(dialog.querySelectorAll('.text-error').length).toBe(1)
    for (const group of groupKeys()) {
      // The toggle button sits inside the h6 (accordion pattern): the heading keeps its role, the button name is the group name.
      const toggle = byId(`${PREFIX}${group}-toggle`)!
      const name = toggle.closest('h6')!
      expect(name.textContent).toContain(`privileges.group.${group}`)
      expect(byId(`${PREFIX}${group}`)!.querySelectorAll('.privileges__chevron').length).toBe(1)
      const chevrons = toggle.querySelectorAll('.privileges__chevron')
      expect(chevrons.length).toBe(1)
      expect(toggle.firstElementChild!.compareDocumentPosition(chevrons[0]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    }
    wrapper.unmount()
  })

  it('keeps the hint outside the toggle button and links it with aria-describedby', async () => {
    const { wrapper } = await mountScreen([], true)

    const hint = byId(`${PREFIX}hosting`)!.querySelector<HTMLElement>('.text-error')!
    const toggle = byId(`${PREFIX}hosting-toggle`)!
    expect(toggle.contains(hint)).toBe(false)
    expect(hint.id).not.toBe('')
    expect(toggle.getAttribute('aria-describedby')).toBe(hint.id)
    expect(byId(`${PREFIX}general-toggle`)!.hasAttribute('aria-describedby')).toBe(false)
    wrapper.unmount()
  })

  // jsdom has no layout; the checkbox lines up with the first line of the name, also when the name wraps (legacy).
  it('aligns the group checkbox to the start of the title row', async () => {
    const { wrapper } = await mountScreen([], true)

    for (const group of ['general', 'wordpress', 'hosting']) {
      const header = byId(`${PREFIX}${group}-toggle`)!.closest('.privileges__header')!
      expect(header.classList.contains('align-start')).toBe(true)
      expect(header.classList.contains('align-center')).toBe(false)
    }
    wrapper.unmount()
  })
})

// jsdom does not evaluate scoped SCSS. These rules were measured in Chromium; the pins stop them from
// being dropped or weakened. `div:not(.status-indicator) .v-icon` (_icons.scss:10, 0,2,1) sets the icon colour, so a lone
// `.privileges__chevron` (0,2,0) lost and the closed chevron was not gray.
describe('ShareCustomPrivileges style', () => {
  const style = readFileSync(join(import.meta.dirname, 'ShareCustomPrivileges.vue'), 'utf8').split('<style', 2)[1]!
  const escaped = (selector: string) => selector.replaceAll('.', String.raw`\.`)
  const ruleOf = (selector: string) => style.match(new RegExp(String.raw`${escaped(selector)}\s*\{([^}]*)\}`))?.[1] ?? ''

  it('colours the closed chevron gray with a selector above the legacy icon rule', () => {
    expect(ruleOf('.privileges__header .privileges__chevron')).toContain('color: var(--v-gray-lighten1);')
  })

  it('keeps the group checkbox at its size and level with the first title line', () => {
    const rule = ruleOf('.privileges__check')
    expect(rule).toContain('flex: none;')
    expect(rule).toContain('margin-top: 3px;')
    expect(style).toMatch(/\.privileges__check\s*\{[\s\S]*?:deep\(\.v-label\)\s*\{\s*display: none;/)
  })

  it('makes the whole title row the toggle', () => {
    const rule = ruleOf('.privileges__toggle')
    expect(rule).toContain('display: block;')
    expect(rule).toContain('width: 100%;')
  })
})
