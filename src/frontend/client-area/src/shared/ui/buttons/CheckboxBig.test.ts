import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import CheckboxBig from './CheckboxBig.vue'

describe('CheckboxBig', () => {
  it('renders the title and the checked modifier', async () => {
    const wrapper = await mountKit(CheckboxBig, { props: { checked: true, name: 'group', title: 'Daily' } })
    expect(wrapper.get('.checkbox-big__title').text()).toBe('Daily')
    expect(wrapper.get('.checkbox-big').classes()).toContain('checkbox-big--checked')
    wrapper.unmount()
  })

  it('is a radio button of its named group, checked from the prop', async () => {
    const wrapper = await mountKit(CheckboxBig, { props: { checked: true, name: 'frequency', title: 'Daily', value: 'daily' } })
    const input = wrapper.get('input[type=radio]')
    expect(input.attributes('name')).toBe('frequency')
    expect(input.attributes('value')).toBe('daily')
    expect((input.element as HTMLInputElement).checked).toBe(true)
    wrapper.unmount()
  })

  it('keeps the radio focusable through the keyboard instead of dropping it from the tab order', async () => {
    const wrapper = await mountKit(CheckboxBig, { props: { name: 'group', title: 'Weekly' } })
    const input = wrapper.get('input[type=radio]').element as HTMLInputElement
    expect(input.tabIndex).toBe(0)
    expect(input.disabled).toBe(false)
    expect(input.getAttribute('tabindex')).toBeNull()
    wrapper.unmount()
  })

  it('names the radio after the card (the label wraps the control)', async () => {
    const wrapper = await mountKit(CheckboxBig, { props: { name: 'group', title: 'Monthly' } })
    expect(wrapper.element.tagName).toBe('LABEL')
    expect(wrapper.element.contains(wrapper.get('input[type=radio]').element)).toBe(true)
    wrapper.unmount()
  })

  it('emits check once with the inverted state when the card is clicked', async () => {
    const host = document.createElement('div')
    document.body.append(host)
    const wrapper = await mountKit(CheckboxBig, { props: { checked: false, name: 'group', title: 'Weekly' }, attachTo: host })
    ;(wrapper.get('.checkbox-big').element as HTMLElement).click()
    await wrapper.vm.$nextTick()
    expect(wrapper.emitted('check')).toEqual([[true]])
    wrapper.unmount()
    host.remove()
  })

  it('emits check once when the radio itself is activated (keyboard Space)', async () => {
    const host = document.createElement('div')
    document.body.append(host)
    const wrapper = await mountKit(CheckboxBig, { props: { checked: false, name: 'group', title: 'Weekly' }, attachTo: host })
    ;(wrapper.get('input[type=radio]').element as HTMLInputElement).click()
    await wrapper.vm.$nextTick()
    expect(wrapper.emitted('check')).toEqual([[true]])
    wrapper.unmount()
    host.remove()
  })

  it('renders the default slot as the icon area', async () => {
    const wrapper = await mountKit(CheckboxBig, {
      props: { name: 'group', title: 'Monthly' },
      slots: { default: '<span class="probe-icon">icon</span>' },
    })
    expect(wrapper.get('.checkbox-big__icon .probe-icon').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps the click handler of a parent listener on the root, once (backups usage before the radio)', async () => {
    let clicks = 0
    const wrapper = await mountKit(CheckboxBig, {
      props: { name: 'group', title: 'Mon', onClick: () => {
        clicks += 1
      } },
    })
    await wrapper.get('.checkbox-big').trigger('click')
    expect(clicks).toBe(1)
    wrapper.unmount()
  })

  it('draws the hover and checked ring as one real 2px border with 1px less padding and no shadow', () => {
    const source = readFileSync(resolve(__dirname, 'CheckboxBig.vue'), 'utf8')
    const style = source.slice(source.indexOf('<style'))
    expect(style).not.toContain('box-shadow')
    expect(style).toMatch(/padding: var\(--checkbox-big-padding-y, 16px\) var\(--checkbox-big-padding-x, 16px\);\s*flex-direction/)
    const ring = style.slice(style.indexOf('&:hover,'), style.indexOf('&--disabled'))
    expect(ring).toContain('border-width: 2px')
    expect(ring).toContain('border-color: rgb(var(--v-theme-primary))')
    expect(ring).toContain('calc(var(--checkbox-big-padding-y, 16px) - 1px)')
    expect(ring).toContain('calc(var(--checkbox-big-padding-x, 16px) - 1px)')
    // The disabled card keeps the 1px gray border and the base padding on hover.
    const disabled = style.slice(style.indexOf('&--disabled'), style.indexOf('/* Visually hidden'))
    expect(disabled).toContain('border-width: 1px')
    expect(disabled).toContain('padding: var(--checkbox-big-padding-y, 16px) var(--checkbox-big-padding-x, 16px)')
    // The check icon sits 3px from the corner.
    const icon = style.slice(style.indexOf('.v-icon {'))
    expect(icon).toMatch(/top: 3px;\s*right: 3px;/)
    // In RTL the corner mark sits flush with the padding box too; 1px would leave a white line next to the 2px border.
    const rtl = style.slice(style.indexOf('[dir=rtl] .checkbox-big__check'))
    expect(rtl).toMatch(/left: 0;\s*top: 0;/)
    // The card only reads the padding properties; a declaration here would compete with the parent's class.
    expect(style).not.toMatch(/--checkbox-big-padding-[xy]:/)
    expect(style).not.toMatch(/&::after\s*\{[^}]*calc\(100% \+ 2px\)/)
  })

  it('keeps parents from setting the card padding themselves (it would bring the 1px shift back)', () => {
    const modals = [
      'OnboardingChooseInstallationTypeModal.vue',
      'OnboardingChooseCreationTypeModal.vue',
      'OnboardingChooseImportMethodModal.vue',
      'OnboardingChooseBackupModal.vue',
    ]
    for (const file of modals) {
      const source = readFileSync(resolve(__dirname, '../../../views/onboarding/modals', file), 'utf8')
      const tags = source.match(/<CheckboxBig\b(?:"[^"]*"|'[^']*'|[^>"'])*>/g) ?? []
      expect(tags.length).toBeGreaterThan(0)
      for (const tag of tags) {
        expect(tag).not.toMatch(/\b(?:pa|px|py|pt|pb|ps|pe)-\d/)
      }
    }
    const tiles = readFileSync(resolve(__dirname, '../../../entities/mcp/ui/AiToolTiles.vue'), 'utf8')
    const rule = tiles.slice(tiles.indexOf('.ai-tiles__card.checkbox-big {'))
    expect(rule.slice(0, rule.indexOf('}'))).not.toMatch(/(^|[\s;])padding:/)
  })
})
