import { describe, expect, it } from 'vitest'
import {
  groupByRisk,
  humanise,
  labelSlug,
  operationLabelKey,
  RISK_GROUPS,
  riskGroup,
  riskLevel,
  riskStatus,
  toolLabelKey,
} from './risk-groups'

describe('riskGroup with a method', () => {
  it('files by the method, a delete flag and a secret first', () => {
    expect(riskGroup({ name: 'x', method: 'GET', access: 'read', deletes: false })).toBe('read')
    expect(riskGroup({ name: 'x', method: 'head', access: 'read', deletes: false })).toBe('read')
    expect(riskGroup({ name: 'x', method: 'POST', access: 'write', deletes: false })).toBe('create')
    expect(riskGroup({ name: 'x', method: 'put', access: 'write', deletes: false })).toBe('update')
    expect(riskGroup({ name: 'x', method: 'PATCH', access: 'write', deletes: false })).toBe('update')
    expect(riskGroup({ name: 'x', method: 'DELETE', access: 'write', deletes: false })).toBe('delete')
    expect(riskGroup({ name: 'x', method: 'POST', access: 'write', deletes: true })).toBe('delete')
    expect(riskGroup({ name: 'x', method: 'GET', access: 'secret', deletes: false })).toBe('secret')
    expect(riskGroup({ name: 'x', method: 'DELETE', access: 'secret', deletes: false })).toBe('delete')
  })

  it('trusts the method over the name', () => {
    expect(riskGroup({ name: 'project_delete_preview', method: 'GET', access: 'read', deletes: false })).toBe('read')
    expect(riskGroup({ name: 'project_create', method: 'PUT', access: 'write', deletes: false })).toBe('update')
  })

  it('leaves an unknown method with write access unclassified', () => {
    expect(riskGroup({ name: 'x', method: 'OPTIONS', access: 'write', deletes: false })).toBe('other')
  })
})

describe('riskGroup without a method (older Engine)', () => {
  it('reads the verbs in the name', () => {
    expect(riskGroup({ name: 'project_delete', access: 'write', deletes: false })).toBe('delete')
    expect(riskGroup({ name: 'domain_remove', access: 'write', deletes: false })).toBe('delete')
    expect(riskGroup({ name: 'project_password_unset', access: 'write', deletes: false })).toBe('delete')
    expect(riskGroup({ name: 'project_create', access: 'write', deletes: false })).toBe('create')
    expect(riskGroup({ name: 'project_create_sync', access: 'write', deletes: false })).toBe('create')
    expect(riskGroup({ name: 'domain_add', access: 'write', deletes: false })).toBe('create')
    expect(riskGroup({ name: 'project_clone', access: 'write', deletes: false })).toBe('create')
    expect(riskGroup({ name: 'project_update', access: 'write', deletes: false })).toBe('update')
    expect(riskGroup({ name: 'project_password_set', access: 'write', deletes: false })).toBe('update')
    expect(riskGroup({ name: 'ssl_enable', access: 'write', deletes: false })).toBe('update')
  })

  it('puts a delete before a create, and the delete flag and a secret before the name', () => {
    expect(riskGroup({ name: 'user_add_remove', access: 'write', deletes: false })).toBe('delete')
    expect(riskGroup({ name: 'project_suspend', access: 'write', deletes: true })).toBe('delete')
    expect(riskGroup({ name: 'secret_create', access: 'secret', deletes: false })).toBe('secret')
  })

  it('falls back to the access level, else unclassified', () => {
    expect(riskGroup({ name: 'project_list', access: 'read', deletes: false })).toBe('read')
    expect(riskGroup({ name: 'project_suspend', access: 'write', deletes: false })).toBe('other')
    expect(riskGroup({ name: 'project_deploy_archive', access: 'write', deletes: false, method: null })).toBe('other')
  })

  it('matches whole words only', () => {
    expect(riskGroup({ name: 'address_book', access: 'write', deletes: false })).toBe('other')
    expect(riskGroup({ name: 'preset_list', access: 'write', deletes: false })).toBe('other')
  })
})

describe('risk levels and colours', () => {
  it('has one level and status colour per group', () => {
    expect(RISK_GROUPS.map(group => riskLevel(group))).toEqual(['safe', 'medium', 'medium', 'high', 'high', 'unclassified'])
    expect(RISK_GROUPS.map(group => riskStatus(group))).toEqual(['success', 'info', 'warning', 'error', 'error', 'gray'])
  })

  it('groups items in the fixed order, keeping their order and leaving empty groups out', () => {
    const items = [
      { key: 'a', risk: 'delete' as const },
      { key: 'b', risk: 'read' as const },
      { key: 'c', risk: 'other' as const },
      { key: 'd', risk: 'read' as const },
    ]
    expect(groupByRisk(items)).toEqual([
      { risk: 'read', items: [items[1], items[3]] },
      { risk: 'delete', items: [items[0]] },
      { risk: 'other', items: [items[2]] },
    ])
  })
})

describe('label keys', () => {
  it('slugs a command name and an operation key', () => {
    expect(labelSlug('project_list')).toBe('project_list')
    expect(labelSlug('GET /projects/{username}/domains')).toBe('get_projects_username_domains')
    expect(labelSlug('POST /projects/verify-new-username')).toBe('post_projects_verify_new_username')
    expect(toolLabelKey('mysql.database_get')).toBe('apiAccess.tools.mysql_database_get')
    expect(operationLabelKey('DELETE /projects/{username}')).toBe('apiAccess.operations.delete_projects_username')
  })

  it('humanises a name or a key', () => {
    expect(humanise('project_list')).toBe('Project list')
    expect(humanise('GET /projects/{username}/domains')).toBe('Get projects domains')
    expect(humanise('___')).toBe('___')
  })
})
