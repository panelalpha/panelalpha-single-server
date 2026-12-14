import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { backupFitsService, backupGoesToOtherServer, NOT_CARRIED_KEYS, notCarriedLabelKey, onOtherServer, restoreNoteOf, serviceOfProject, showRestoreNote } from './other-server-restore'

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('backupFitsService', () => {
  it('takes any backup when the server of the service is unknown', () => {
    expect(backupFitsService({ server_id: 1, other_server_ids: [] }, {})).toBe(true)
    expect(backupFitsService({ server_id: 1, other_server_ids: [] }, { server_id: null })).toBe(true)
    expect(backupFitsService({ server_id: 1 }, undefined)).toBe(true)
  })

  it('takes a backup of its own server and one that can be restored on its server', () => {
    expect(backupFitsService({ server_id: 1, other_server_ids: [] }, { server_id: 1 })).toBe(true)
    expect(backupFitsService({ server_id: 1, other_server_ids: [2, 3] }, { server_id: 3 })).toBe(true)
  })

  it('refuses a backup that cannot be restored on its server', () => {
    expect(backupFitsService({ server_id: 1, other_server_ids: [] }, { server_id: 2 })).toBe(false)
    expect(backupFitsService({ server_id: 1 }, { server_id: 2 })).toBe(false)
    expect(backupFitsService({ server_id: 1, other_server_ids: [3] }, { server_id: 2 })).toBe(false)
  })
})

describe('backupGoesToOtherServer', () => {
  it('is true only for a service on one of the other servers of the backup', () => {
    const backup = { server_id: 1, other_server_ids: [2] }
    expect(backupGoesToOtherServer(backup, { server_id: 2 })).toBe(true)
    expect(backupGoesToOtherServer(backup, { server_id: 1 })).toBe(false)
    expect(backupGoesToOtherServer(backup, { server_id: 3 })).toBe(false)
    expect(backupGoesToOtherServer(backup, { server_id: null })).toBe(false)
    expect(backupGoesToOtherServer(null, { server_id: 2 })).toBe(false)
  })
})

describe('onOtherServer', () => {
  it('needs both servers known and different', () => {
    expect(onOtherServer({ server_id: 1 }, { server_id: 2 })).toBe(true)
    expect(onOtherServer({ server_id: 1 }, { server_id: 1 })).toBe(false)
    expect(onOtherServer({ server_id: null }, { server_id: 2 })).toBe(false)
    expect(onOtherServer(undefined, { server_id: 2 })).toBe(false)
    expect(onOtherServer({ server_id: 1 }, null)).toBe(false)
  })
})

describe('serviceOfProject', () => {
  it('finds the service by id, as a number or a string', () => {
    const services = [{ id: 7, server_id: 1 }, { id: 8, server_id: 2 }]
    expect(serviceOfProject(services, 8)).toBe(services[1])
    expect(serviceOfProject(services, '7')).toBe(services[0])
    expect(serviceOfProject(services, 9)).toBeUndefined()
    expect(serviceOfProject(services, null)).toBeUndefined()
  })
})

describe('the note', () => {
  it('names the seven things that are not carried', () => {
    expect(NOT_CARRIED_KEYS).toEqual(['extra_domains', 'certificates', 'cron_jobs', 'ftp_logins', 'php', 'site_password', 'access_rules'])
    expect(notCarriedLabelKey('php')).toBe('heading.instance.otherServerRestore.items.php')
  })

  it('is read only from a non-empty string', () => {
    expect(restoreNoteOf('Not restored: cron jobs.')).toBe('Not restored: cron jobs.')
    expect(restoreNoteOf('  ')).toBeNull()
    expect(restoreNoteOf(undefined)).toBeNull()
    expect(restoreNoteOf(['x'])).toBeNull()
  })

  it('is shown as an alert that stays, once while it is on screen', () => {
    showRestoreNote('Not restored: cron jobs.')
    showRestoreNote('Not restored: cron jobs.')

    const alerts = useAlertsStore()
    expect(alerts.activeAlerts).toHaveLength(1)
    expect(alerts.activeAlerts[0]).toMatchObject({ success: true, successMessage: 'Not restored: cron jobs.', sticky: true })
  })
})
