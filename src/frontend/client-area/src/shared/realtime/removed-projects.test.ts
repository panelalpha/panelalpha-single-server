import { afterEach, describe, expect, it } from 'vitest'
import { isNotificationOfRemovedProject, isProjectRemoved, markProjectRemoved, resetRemovedProjects } from './removed-projects'

afterEach(() => resetRemovedProjects())

describe('removed projects (PA-628 F3)', () => {
  const failed = (id: unknown) => ({ type: 'user.instance.installation_failed', instance: { id } })

  it('knows a project this tab removed, by number or string id', () => {
    markProjectRemoved(7, 1000)
    expect(isNotificationOfRemovedProject(failed(7), 2000)).toBe(true)
    expect(isNotificationOfRemovedProject(failed('7'), 2000)).toBe(true)
    expect(isNotificationOfRemovedProject(failed(8), 2000)).toBe(false)
  })

  it('forgets it after five minutes, and ignores a notification without a project', () => {
    markProjectRemoved(7, 0)
    expect(isNotificationOfRemovedProject(failed(7), 5 * 60 * 1000)).toBe(false)
    expect(isNotificationOfRemovedProject({ type: 'user.system.new_device_login' }, 1)).toBe(false)
  })

  it('answers for a project id, and not for a missing one', () => {
    markProjectRemoved(7, 1000)
    expect(isProjectRemoved(7, 2000)).toBe(true)
    expect(isProjectRemoved('7', 2000)).toBe(true)
    expect(isProjectRemoved(8, 2000)).toBe(false)
    expect(isProjectRemoved(undefined, 2000)).toBe(false)
    expect(isProjectRemoved('', 2000)).toBe(false)
  })
})
