import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mountKit } from '@/test/mount-kit'
import ApiDocsReference from './ApiDocsReference.vue'

const mounted = vi.hoisted(() => ({ count: 0 }))

vi.mock('@scalar/api-reference', () => ({
  ApiReference: defineComponent({
    name: 'ApiReference',
    props: { configuration: { type: Object, required: true } },
    setup: (props, { slots }) => {
      mounted.count++
      return () => h('div', { 'data-testid': 'scalar', 'data-mode': (props.configuration as { forceDarkModeState: string }).forceDarkModeState }, [
        h('aside', { 'data-testid': 'scalar-sidebar-start' }, slots['sidebar-start']?.()),
      ])
    },
  }),
}))

vi.mock('@scalar/api-reference/style.css', () => ({}))

const DOCUMENT = { openapi: '3.0.0', info: { title: 'PanelAlpha REST API', version: '2.4.0' }, paths: { '/projects': {} } }

describe('ApiDocsReference', () => {
  it('hands Scalar the document itself in the panel\'s mode, and draws it again when the mode changes', async () => {
    mounted.count = 0
    const wrapper = await mountKit(ApiDocsReference, { props: { document: DOCUMENT, dark: false } })

    const scalar = wrapper.getComponent({ name: 'ApiReference' })
    expect(scalar.props('configuration')).toMatchObject({ content: DOCUMENT, layout: 'modern', forceDarkModeState: 'light', telemetry: false, hideDarkModeToggle: true })
    expect(wrapper.get('[data-testid="scalar"]').attributes('data-mode')).toBe('light')
    expect(mounted.count).toBe(1)

    await wrapper.setProps({ dark: true })
    expect(wrapper.get('[data-testid="scalar"]').attributes('data-mode')).toBe('dark')
    expect(mounted.count).toBe(2)
    wrapper.unmount()
  })

  it('puts the page\'s sidebar-start content into the head of Scalar\'s sidebar', async () => {
    const wrapper = await mountKit(ApiDocsReference, {
      props: { document: DOCUMENT, dark: false },
      slots: { 'sidebar-start': () => h('a', { 'data-testid': 'back' }, 'Back') },
    })

    expect(wrapper.get('[data-testid="scalar-sidebar-start"] [data-testid="back"]').text()).toBe('Back')
    wrapper.unmount()
  })
})
