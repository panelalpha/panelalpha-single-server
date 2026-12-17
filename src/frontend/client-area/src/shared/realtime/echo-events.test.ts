import { describe, expect, it, vi } from 'vitest'
import {
  AI_CONSOLE_EVENT_NAMES,
  aiConsoleListener,
  dispatchDeployLogUpdated,
  dispatchDiagnosticModeEnabled,
  dispatchImportStatusChanged,
  dispatchNotification,
  dispatchSslCertificateInstalled,
  failureAlertOfNotification,
  NOTIFICATION_RULES,
  restoreNoteOfNotification,
} from './echo-events'

const entity = { id: 7 }
const body = { instance: entity, backup: { b: 1 }, plugin: { p: 1 }, theme: { t: 1 } }

function run (type: string) {
  const emit = vi.fn()
  const result = dispatchNotification({ type, ...body }, emit)
  return { emit, result }
}

describe('dispatchNotification', () => {
  it.each([
    ['user.instance.installation_finished', [['instance-installation-finished', entity], ['instance-item-changed', entity]]],
    ['user.instance.installation_failed', [['instance-installation-failed', entity], ['instance-item-changed', entity]]],
    ['user.instance.import_finished', [['instance-installation-finished', entity], ['instance-item-changed', entity]]],
    ['user.instance.import_failed', [['instance-installation-failed', entity], ['instance-item-changed', entity]]],
    ['user.instance.redeploy_finished', [['instance-redeploy-finished', entity], ['instance-item-changed', entity]]],
    ['user.instance.redeploy_failed', [['instance-redeploy-failed', entity], ['instance-item-changed', entity]]],
    ['user.instance.create_staging_finished', [['staging-install-finished', entity]]],
    ['user.instance.create_staging_failed', [['staging-install-failed', entity]]],
    ['user.instance.push_to_live_finished', [['push-to-live-finished', entity]]],
    ['user.instance.push_to_live_failed', [['push-to-live-failed', entity]]],
    ['user.instance.update_wordpress_finished', [['instance-update-finished', entity]]],
    ['user.instance.update_wordpress_failed', [['instance-update-failed', entity]]],
    ['user.instance.backup.create_finished', [['backup-item-changed', body.backup]]],
    ['user.instance.backup.create_failed', [['backup-item-changed', body.backup]]],
    ['user.instance.backup.restore_finished', [['backup-item-changed', body.backup]]],
    ['user.instance.backup.restore_failed', [['backup-item-changed', body.backup]]],
    ['user.instance.backup.delete_failed', [['backup-item-changed', body.backup]]],
    ['user.instance.backup.delete_finished', [['backup-item-deleted', body.backup]]],
    ['user.instance.automatic_backup.create_finished', [['backup-item-changed', body.backup]]],
    ['user.instance.automatic_backup.create_failed', [['backup-item-changed', body.backup]]],
    ['user.instance.plugin.install_finished', [['plugin-item-changed', body.plugin]]],
    ['user.instance.plugin.install_failed', [['plugin-install-failed', body.plugin], ['plugin-item-changed', body.plugin]]],
    ['user.instance.plugin.update_finished', [['plugin-item-changed', body.plugin]]],
    ['user.instance.plugin.update_failed', [['plugin-item-changed', body.plugin]]],
    ['user.instance.theme.install_finished', [['theme-item-changed', body.theme]]],
    ['user.instance.theme.install_failed', [['theme-item-changed', body.theme]]],
    ['user.instance.theme.update_finished', [['theme-item-changed', body.theme]]],
    ['user.instance.theme.update_failed', [['theme-item-changed', body.theme]]],
    ['user.instance.push_to_staging_finished', [['push-to-staging-finished', entity]]],
    ['user.instance.push_to_staging_failed', [['push-to-staging-failed', entity]]],
    ['user.instance.wordpress_mcp.enable_finished', [['wordpress-mcp-status-changed', entity]]],
    ['user.instance.wordpress_mcp.enable_failed', [['wordpress-mcp-status-changed', entity]]],
    ['user.instance.wordpress_mcp.disable_finished', [['wordpress-mcp-status-changed', entity]]],
    ['user.instance.wordpress_mcp.disable_failed', [['wordpress-mcp-status-changed', entity]]],
    ['user.service.sync_hosting_account.failed', [['service-sync-hosting-account-failed']]],
    ['user.service.sync_hosting_account.finished', [['service-sync-hosting-account-finished', undefined]]],
  ] as Array<[string, unknown[][]]>)('%s emits the legacy events with the legacy payloads', (type, calls) => {
    const { emit } = run(type)
    expect(emit.mock.calls).toEqual(calls)
  })

  it('passes the panel\'s note of a finished sync', () => {
    const emit = vi.fn()
    dispatchNotification({ type: 'user.service.sync_hosting_account.finished', message: 'Added later.' }, emit)
    expect(emit.mock.calls).toEqual([['service-sync-hosting-account-finished', 'Added later.']])
  })

  it('covers every rule in the table', () => {
    expect(Object.keys(NOTIFICATION_RULES)).toHaveLength(36)
  })

  it('asks for a /home refresh only when a new project is ready (installation or import)', () => {
    for (const type of Object.keys(NOTIFICATION_RULES)) {
      expect(run(type).result.refreshHome).toBe(type === 'user.instance.installation_finished' || type === 'user.instance.import_finished')
    }
  })

  it('ignores unknown types, including inherited object keys', () => {
    for (const type of ['user.unknown', 'constructor', 'toString']) {
      const { emit, result } = run(type)
      expect(emit).not.toHaveBeenCalled()
      expect(result.refreshHome).toBe(false)
    }
  })
})

describe('listen channels', () => {
  it('DiagnosticModeEnabled emits one event per application', () => {
    const emit = vi.fn()
    dispatchDiagnosticModeEnabled({ applications: [{ id: 1 }, { id: 2 }] }, emit)
    expect(emit.mock.calls).toEqual([['diagnostic-mode-enabled', { id: 1 }], ['diagnostic-mode-enabled', { id: 2 }]])
  })

  it('SslCertificateInstalled and ImportStatusChanged emit only with an application', () => {
    const emit = vi.fn()
    dispatchSslCertificateInstalled({}, emit)
    dispatchImportStatusChanged({}, emit)
    expect(emit).not.toHaveBeenCalled()

    dispatchSslCertificateInstalled({ application: { id: 3 } }, emit)
    dispatchImportStatusChanged({ application: { id: 4 } }, emit)
    expect(emit.mock.calls).toEqual([['ssl-certificate-installed', { id: 3 }], ['import-status-changed', { id: 4 }]])
  })

  it('DeployLogUpdated emits the whole body', () => {
    const emit = vi.fn()
    dispatchDeployLogUpdated({ log: 'x' }, emit)
    expect(emit).toHaveBeenCalledWith('deploy-log-updated', { log: 'x' })
  })
})

describe('AI Console events', () => {
  it('lists the laravel/ai stream names and the console names', () => {
    expect(AI_CONSOLE_EVENT_NAMES).toContain('text_delta')
    expect(AI_CONSOLE_EVENT_NAMES).toContain('stream_failed')
    expect(AI_CONSOLE_EVENT_NAMES).toContain('ai_console.turn_finished')
    expect(AI_CONSOLE_EVENT_NAMES).toContain('ai_console.conversation_updated')
    expect(new Set(AI_CONSOLE_EVENT_NAMES).size).toBe(AI_CONSOLE_EVENT_NAMES.length)
  })

  it('emits the broadcast name with the body', () => {
    const emit = vi.fn()
    aiConsoleListener('text_delta', emit)({ type: 'text_delta', invocation_id: 'i1', delta: 'Hi' })
    expect(emit).toHaveBeenCalledWith('ai-console-event', { name: 'text_delta', event: { type: 'text_delta', invocation_id: 'i1', delta: 'Hi' } })
  })

  it('drops a body that is not an object', () => {
    const emit = vi.fn()
    aiConsoleListener('text_delta', emit)(null)
    aiConsoleListener('text_delta', emit)('x')
    aiConsoleListener('text_delta', emit)([1])
    expect(emit).not.toHaveBeenCalled()
  })
})

describe('restoreNoteOfNotification', () => {
  it('reads the note of a finished installation restored or copied onto another server', () => {
    expect(restoreNoteOfNotification({ type: 'user.instance.installation_finished', restore_note: 'Cron jobs were not restored.', not_restored: ['cron_jobs'] }))
      .toBe('Cron jobs were not restored.')
  })

  it('is null without a note, for an empty one and for any other notification', () => {
    expect(restoreNoteOfNotification({ type: 'user.instance.installation_finished' })).toBeNull()
    expect(restoreNoteOfNotification({ type: 'user.instance.installation_finished', restore_note: ' ' })).toBeNull()
    expect(restoreNoteOfNotification({ type: 'user.instance.installation_finished', restore_note: ['x'] })).toBeNull()
    expect(restoreNoteOfNotification({ type: 'user.instance.installation_failed', restore_note: 'Cron jobs were not restored.' })).toBeNull()
  })
})

describe('failureAlertOfNotification', () => {
  it('reads the text of a failed catalogue install or update (pitest18-44 O1)', () => {
    for (const type of ['user.instance.plugin.install_failed', 'user.instance.plugin.update_failed', 'user.instance.theme.install_failed', 'user.instance.theme.update_failed']) {
      expect(failureAlertOfNotification({ type, is_error: true, html_text: 'Plugin <b>Hello Dolly</b> could not be installed: it is installed already.' }))
        .toBe('Plugin <b>Hello Dolly</b> could not be installed: it is installed already.')
    }
  })

  it('reads the reason of a failed installation, which its card does not show', () => {
    const text = 'Installation of shop failed. Container shop is not running.'
    expect(failureAlertOfNotification({ type: 'user.instance.installation_failed', is_error: true, html_text: text })).toBe(text)
  })

  it('is null for anything else, and for a failure without text', () => {
    expect(failureAlertOfNotification({ type: 'user.instance.plugin.install_finished', html_text: 'Installed.' })).toBeNull()
    expect(failureAlertOfNotification({ type: 'user.instance.backup.create_failed', html_text: 'Failed.' })).toBeNull()
    expect(failureAlertOfNotification({ type: 'user.instance.plugin.install_failed', html_text: '  ' })).toBeNull()
    expect(failureAlertOfNotification({ type: 'user.instance.plugin.install_failed' })).toBeNull()
    // A deploy the user cancelled ends with the failure type for the card, but it is no failure to announce.
    expect(failureAlertOfNotification({ type: 'user.instance.installation_failed', is_error: true, cancelled: true, html_text: 'Installation of <b>app</b> failed.' })).toBeNull()
  })
})
