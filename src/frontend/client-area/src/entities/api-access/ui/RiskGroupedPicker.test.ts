import type { McpCommand } from '@/entities/api-access/api-access.api'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { commandItems } from '@/entities/api-access/api-access'
import { mountKit } from '@/test/mount-kit'
import RiskGroupedPicker from './RiskGroupedPicker.vue'

const COMMANDS: McpCommand[] = [
  { name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true, method: 'GET', summary: 'List the projects' },
  { name: 'project_get', toolset: 'projects', access: 'read', deletes: false, project_scoped: true },
  { name: 'project_create', toolset: 'projects', access: 'write', deletes: false, project_scoped: true },
  { name: 'project_update', toolset: 'projects', access: 'write', deletes: false, project_scoped: true, method: 'PUT' },
  { name: 'project_delete', toolset: 'projects', access: 'write', deletes: true, project_scoped: true, summary: 'Delete a project' },
  { name: 'secret_get', toolset: 'secrets', access: 'secret', deletes: false, project_scoped: true },
  { name: 'project_suspend', toolset: 'projects', access: 'write', deletes: false, project_scoped: true },
]

const ITEMS = commandItems(COMMANDS)

async function mountPicker (selected: string[], items = ITEMS) {
  const model = ref(selected)
  const Host = defineComponent({
    setup: () => () => h(RiskGroupedPicker, {
      items,
      'kind': 'mcp',
      'testid': 'pick',
      'modelValue': model.value,
      'onUpdate:modelValue': (value: string[]) => {
        model.value = value
      },
    }),
  })
  const wrapper = await mountKit(Host)
  return { wrapper, model }
}

function groups (wrapper: Awaited<ReturnType<typeof mountPicker>>['wrapper']): string[] {
  return wrapper.findAll('.risk-group').map(group => group.attributes('data-testid')!)
}

describe('RiskGroupedPicker', () => {
  it('shows the title, the total, the summary and the risk groups in their order, collapsed', async () => {
    const { wrapper } = await mountPicker(['project_list', 'project_delete'])

    expect(wrapper.text()).toContain('apiAccess.picker.title.mcp')
    expect(wrapper.get('[data-testid="pick-total"]').text()).toBe('7')
    expect(wrapper.get('[data-testid="pick-count"]').text()).toBe('apiAccess.picker.enabled.mcp')
    expect(groups(wrapper)).toEqual(['pick-group-read', 'pick-group-create', 'pick-group-update', 'pick-group-delete', 'pick-group-secret', 'pick-group-other'])
    expect(wrapper.get('[data-testid="pick-group-delete-level"]').text()).toBe('apiAccess.risk.level.high')
    expect(wrapper.get('[data-testid="pick-group-read-level"]').text()).toBe('apiAccess.risk.level.safe')
    expect(wrapper.get('[data-testid="pick-group-other-level"]').text()).toBe('apiAccess.risk.level.unclassified')
    expect(wrapper.find('[data-testid="pick-item-project_list"]').exists()).toBe(false)
  })

  it('counts per group and labels the group switch Partial, All on or All off', async () => {
    const { wrapper } = await mountPicker(['project_list', 'project_create'])

    expect(wrapper.get('[data-testid="pick-group-read-count"]').text()).toBe('apiAccess.picker.groupCount')
    expect(wrapper.get('[data-testid="pick-group-read-state"]').text()).toBe('apiAccess.picker.state.some')
    expect(wrapper.get('[data-testid="pick-group-create-state"]').text()).toBe('apiAccess.picker.state.all')
    expect(wrapper.get('[data-testid="pick-group-delete-state"]').text()).toBe('apiAccess.picker.state.none')
    expect(wrapper.get('[data-testid="pick-group-read-switch"]').classes()).toContain('v-switch--indeterminate')
    expect(wrapper.get('[data-testid="pick-group-create-switch"]').classes()).not.toContain('v-switch--indeterminate')
  })

  it('turns a whole group on and off with its switch', async () => {
    const { wrapper, model } = await mountPicker(['project_list', 'secret_get'])

    await wrapper.get('[data-testid="pick-group-read-switch"] input').setValue(true)
    expect(model.value).toEqual(['project_list', 'secret_get', 'project_get'])
    expect(wrapper.get('[data-testid="pick-group-read-state"]').text()).toBe('apiAccess.picker.state.all')

    await wrapper.get('[data-testid="pick-group-read-switch"] input').setValue(false)
    expect(model.value).toEqual(['secret_get'])
  })

  it('opens a group with each row\'s label, raw name and summary', async () => {
    const { wrapper, model } = await mountPicker([])

    await wrapper.get('[data-testid="pick-group-read-toggle"]').trigger('click')
    expect(wrapper.get('[data-testid="pick-group-read-toggle"]').attributes('aria-expanded')).toBe('true')

    const listed = wrapper.get('[data-testid="pick-row-project_list"]')
    expect(listed.get('[data-testid="picker-label"]').text()).toBe('List the projects')
    expect(listed.get('[data-testid="picker-key"]').text()).toBe('project_list')
    expect(listed.find('[data-testid="picker-summary"]').exists()).toBe(false)
    const plain = wrapper.get('[data-testid="pick-row-project_get"]')
    expect(plain.get('[data-testid="picker-label"]').text()).toBe('Project get')

    await wrapper.get('[data-testid="pick-item-project_get"] input').setValue(true)
    expect(model.value).toEqual(['project_get'])
  })

  it('searches the name and the description, opening the groups that match', async () => {
    const { wrapper, model } = await mountPicker([])

    await wrapper.get('[data-testid="pick-search"] input').setValue('a project')
    expect(groups(wrapper)).toEqual(['pick-group-delete'])
    expect(wrapper.find('[data-testid="pick-item-project_delete"]').exists()).toBe(true)

    await wrapper.get('[data-testid="pick-search"] input').setValue('project_')
    expect(groups(wrapper)).toEqual(['pick-group-read', 'pick-group-create', 'pick-group-update', 'pick-group-delete', 'pick-group-other'])

    await wrapper.get('[data-testid="pick-search"] input').setValue('List the')
    await wrapper.get('[data-testid="pick-group-read-switch"] input').setValue(true)
    expect(model.value).toEqual(['project_list'])

    await wrapper.get('[data-testid="pick-search"] input').setValue('nothing-like-this')
    expect(wrapper.get('[data-testid="pick-empty"]').text()).toBe('apiAccess.picker.noMatches')
  })

  it('shows one alphabetical list with a risk badge per row in the flat view', async () => {
    const { wrapper, model } = await mountPicker(['secret_get'])

    await wrapper.get('[data-testid="pick-mode-flat"]').trigger('click')
    expect(wrapper.get('[data-testid="pick-mode-flat"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('.risk-group').exists()).toBe(false)

    const rows = wrapper.get('[data-testid="pick-flat"]').findAll('li')
    expect(rows.map(row => row.get('[data-testid="picker-label"]').text())).toEqual([
      'Delete a project', 'List the projects', 'Project create', 'Project get', 'Project suspend', 'Project update', 'Secret get',
    ])
    expect(rows.map(row => row.get('[data-testid="picker-risk"]').text())).toEqual([
      'apiAccess.risk.group.delete', 'apiAccess.risk.group.read', 'apiAccess.risk.group.create', 'apiAccess.risk.group.read',
      'apiAccess.risk.group.other', 'apiAccess.risk.group.update', 'apiAccess.risk.group.secret',
    ])

    await wrapper.get('[data-testid="pick-item-secret_get"] input').setValue(false)
    expect(model.value).toEqual([])

    await wrapper.get('[data-testid="pick-mode-groups"]').trigger('click')
    expect(groups(wrapper)).toHaveLength(6)
  })

  it('keeps Enter in the search from submitting the form around it', async () => {
    const { wrapper } = await mountPicker([])

    const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })
    wrapper.get('[data-testid="pick-search"] input').element.dispatchEvent(event)
    expect(event.defaultPrevented).toBe(true)
  })

  it('says when nothing is offered', async () => {
    const { wrapper } = await mountPicker([], [])

    expect(wrapper.get('[data-testid="pick-total"]').text()).toBe('0')
    expect(wrapper.get('[data-testid="pick-empty"]').text()).toBe('apiAccess.picker.nothingOffered')
  })
})
