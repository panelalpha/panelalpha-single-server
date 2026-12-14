import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import McpCodeWell from './McpCodeWell.vue'

describe('McpCodeWell', () => {
  it('draws a one-line value as the URL well: inline code and the copy icon centred on one line', async () => {
    const wrapper = await mountKit(McpCodeWell, { props: { code: 'claude mcp add --transport http panelalpha https://p.test/mcp', codeTestid: 'code', copyTestid: 'copy' } })

    expect([...wrapper.classes()]).toEqual(expect.arrayContaining(['well', 'well--gray', 'd-flex', 'align-center', 'py-2', 'px-4']))
    expect(wrapper.classes()).not.toContain('mcp-code-well--block')
    expect(wrapper.get('[data-testid="code"]').element.tagName).toBe('CODE')
    expect(wrapper.get('[data-testid="code"]').text()).toBe('claude mcp add --transport http panelalpha https://p.test/mcp')
    expect(wrapper.get('[data-testid="copy"]').attributes('aria-label')).toBe('button.copy')
    wrapper.unmount()
  })

  it('keeps a value of several lines a block with the copy icon at its top, the placeholder highlighted', async () => {
    const wrapper = await mountKit(McpCodeWell, { props: { code: '{\n  "Authorization": "Bearer YOUR_TOKEN"\n}', codeTestid: 'code', copyLabel: 'Copy config' } })

    expect([...wrapper.classes()]).toEqual(expect.arrayContaining(['well', 'well--gray', 'd-flex', 'align-start', 'mcp-code-well--block']))
    const code = wrapper.get('[data-testid="code"]')
    expect(code.element.tagName).toBe('PRE')
    expect(code.get('.tok-ph').text()).toBe('YOUR_TOKEN')
    expect(wrapper.get('button').attributes('aria-label')).toBe('Copy config')
    wrapper.unmount()
  })

  it('escapes the value instead of rendering it as markup', async () => {
    const wrapper = await mountKit(McpCodeWell, { props: { code: '<b>x</b>', codeTestid: 'code' } })

    expect(wrapper.get('[data-testid="code"]').text()).toBe('<b>x</b>')
    expect(wrapper.find('b').exists()).toBe(false)
    wrapper.unmount()
  })
})
