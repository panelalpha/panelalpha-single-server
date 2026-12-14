import type { McpToken } from '@/entities/mcp/mcp.api'
import { createPinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { iconButtonsSnapshot } from '@/test/icon-buttons'
import { mountKit } from '@/test/mount-kit'
import McpTokensTableCell from './McpTokensTableCell.vue'

const header = { text: 'actions', value: 'actions' }
const active: McpToken = { id: 1, name: 'Cursor', last_used_at: null, revoked_at: null, created_at: '2026-10-01T10:00:00Z' }
const revoked: McpToken = { ...active, id: 2, revoked_at: '2026-10-05T10:00:00Z' }

function mountCell (item: McpToken, isMobile = false) {
  return mountKit(McpTokensTableCell, { props: { item, header, isMobile }, global: { plugins: [createPinia()] } })
}

// Characterization of the row actions: the markup, the tooltip text and its class stay as written by hand.
describe('McpTokensTableCell actions', () => {
  it('renders Revoke and Delete of an active token with their tooltips unchanged', async () => {
    const wrapper = await mountCell(active)

    expect(await iconButtonsSnapshot(wrapper)).toMatchInlineSnapshot(`
      [
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="button.connectAi.revoke" data-testid="connect-ai-token-revoke"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>button.connectAi.revoke</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="button.connectAi.delete" data-testid="connect-ai-token-delete"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>button.connectAi.delete</span>",
          },
        },
      ]
    `)
    wrapper.unmount()
  })

  it('renders only Delete of a revoked token on a mobile layout', async () => {
    const wrapper = await mountCell(revoked, true)

    expect(await iconButtonsSnapshot(wrapper)).toMatchInlineSnapshot(`
      [
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="button.connectAi.delete" data-testid="connect-ai-token-delete"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>button.connectAi.delete</span>",
          },
        },
      ]
    `)
    wrapper.unmount()
  })

  it('emits the token from Revoke and Delete', async () => {
    const wrapper = await mountCell(active)

    await wrapper.get('[data-testid="connect-ai-token-revoke"]').trigger('click')
    await wrapper.get('[data-testid="connect-ai-token-delete"]').trigger('click')

    expect(wrapper.emitted('action-button-revoke')).toEqual([[active]])
    expect(wrapper.emitted('action-button-delete')).toEqual([[active]])
    wrapper.unmount()
  })

  // An icon button has no text of its own: without the label a screen reader announces only "button", and the
  // tooltip is a description, not a name.
  it('names the Revoke and Delete buttons for a screen reader', async () => {
    const wrapper = await mountCell(active)

    expect(wrapper.get('[data-testid="connect-ai-token-revoke"]').attributes('aria-label')).toBe('button.connectAi.revoke')
    expect(wrapper.get('[data-testid="connect-ai-token-delete"]').attributes('aria-label')).toBe('button.connectAi.delete')
    wrapper.unmount()
  })

  it('names the Delete button of a revoked token on a mobile layout', async () => {
    const wrapper = await mountCell(revoked, true)

    expect(wrapper.get('[data-testid="connect-ai-token-delete"]').attributes('aria-label')).toBe('button.connectAi.delete')
    wrapper.unmount()
  })
})

describe('McpTokensTableCell status', () => {
  const status = { text: 'status', value: 'status' }

  // In the kit t(key) === key, so the labels are asserted by their keys.
  it('shows an expired token as Expired, not Active (PA-760 F10)', async () => {
    const expired: McpToken = { ...active, id: 3, expires_at: '2020-01-01T00:00:00Z' }
    const wrapper = await mountKit(McpTokensTableCell, { props: { item: expired, header: status }, global: { plugins: [createPinia()] } })

    expect(wrapper.text()).toContain('settings.api.tokens.status.expired')
    expect(wrapper.text()).not.toContain('heading.connectAi.statusActive')
    wrapper.unmount()
  })

  it('keeps Active for a token that has not expired and Revoked for a revoked one', async () => {
    const live = await mountKit(McpTokensTableCell, { props: { item: { ...active, expires_at: '2999-01-01T00:00:00Z' }, header: status }, global: { plugins: [createPinia()] } })
    expect(live.text()).toContain('heading.connectAi.statusActive')
    live.unmount()

    const gone = await mountKit(McpTokensTableCell, { props: { item: revoked, header: status }, global: { plugins: [createPinia()] } })
    expect(gone.text()).toContain('heading.connectAi.statusRevoked')
    gone.unmount()
  })
})
