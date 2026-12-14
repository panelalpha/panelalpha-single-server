import type * as BackupsApi from '@/entities/project/instance-backups.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { saveAutomaticBackupSettings } from '@/entities/project/instance-backups.api'
import AutomaticBackupsModal from '@/entities/project/ui/backups/AutomaticBackupsModal.vue'
import { mountKit } from '@/test/mount-kit'

vi.mock('@/entities/project/instance-backups.api', async importOriginal => {
  const actual: typeof BackupsApi = await importOriginal()
  return { ...actual, saveAutomaticBackupSettings: vi.fn() }
})

/** Mounts the modal on the body (the dialog is teleported) so the label of a card activates its radio, as in the browser. */
async function mountModal (settings?: Record<string, unknown>) {
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(AutomaticBackupsModal, {
    props: { instanceId: 1, open: true, settings: settings ?? { frequency: 'daily' } },
    attachTo: host,
    global: { plugins: [createPinia()] },
  })
  await flushPromises()
  return { wrapper, host }
}

function radiosOf (group: HTMLElement | null): HTMLInputElement[] {
  return [...(group?.querySelectorAll<HTMLInputElement>('input[type=radio]') ?? [])]
}

describe('AutomaticBackupsModal schedule choices', () => {
  it('offers the frequency as the radios of one named group, labelled by its field label', async () => {
    const { wrapper, host } = await mountModal()

    const group = document.body.querySelector<HTMLElement>('[aria-labelledby="automatic-backups-frequency-label"]')
    expect(group?.getAttribute('role')).toBe('radiogroup')
    expect(document.querySelector('#automatic-backups-frequency-label')?.textContent).toContain('form.label.howOften')

    const radios = radiosOf(group)
    expect(radios.map(radio => radio.value)).toEqual(['daily', 'weekly', 'monthly'])
    expect(new Set(radios.map(radio => radio.name))).toEqual(new Set(['automatic-backups-frequency']))
    expect(radios[0]?.checked).toBe(true)

    wrapper.unmount()
    host.remove()
  })

  it('selects a frequency from the radio and shows the weekday group as radios of its own name', async () => {
    const { wrapper, host } = await mountModal()

    // What Space or an arrow key does on a native radio group: activate the radio itself.
    const frequencies = document.body.querySelector<HTMLElement>('[aria-labelledby="automatic-backups-frequency-label"]')
    radiosOf(frequencies)[1]?.click()
    await flushPromises()

    const checked = [...(frequencies?.querySelectorAll<HTMLElement>('.checkbox-big--checked') ?? [])]
    expect(checked).toHaveLength(1)
    expect(checked[0]?.textContent).toContain('form.option.frequency.weekly')

    const days = document.body.querySelector<HTMLElement>('[aria-labelledby="automatic-backups-weekday-label"]')
    expect(days?.getAttribute('role')).toBe('radiogroup')
    const dayRadios = radiosOf(days)
    expect(dayRadios.map(radio => radio.value)).toEqual([
      'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
    ])
    expect(new Set(dayRadios.map(radio => radio.name))).toEqual(new Set(['automatic-backups-weekday']))

    dayRadios[4]?.click()
    await flushPromises()
    const fridays = [...(days?.querySelectorAll<HTMLElement>('.checkbox-big--checked') ?? [])]
    expect(fridays).toHaveLength(1)
    expect(fridays[0]?.textContent).toContain('form.option.days.friday')

    wrapper.unmount()
    host.remove()
  })

  it('picks a day when the schedule turns weekly, and saves the day it shows', async () => {
    // A daily schedule as the panel answers it: no weekday of its own.
    const { wrapper, host } = await mountModal({ frequency: 'daily', cron_hour: '3', cron_minute: '0', cron_day_of_week: '*', cron_day_of_month: '*' })

    radiosOf(document.body.querySelector('[aria-labelledby="automatic-backups-frequency-label"]'))[1]?.click()
    await flushPromises()

    const days = document.body.querySelector<HTMLElement>('[aria-labelledby="automatic-backups-weekday-label"]')
    expect(days?.querySelectorAll('.checkbox-big--checked')).toHaveLength(1)

    const save = [...document.body.querySelectorAll<HTMLButtonElement>('button')].find(button => button.textContent?.includes('button.automaticBackup.'))
    save?.click()
    await flushPromises()

    expect(saveAutomaticBackupSettings).toHaveBeenCalledWith(1, expect.objectContaining({ frequency: 'weekly', cron_day_of_week: 1 }))

    wrapper.unmount()
    host.remove()
  })
})

describe('AutomaticBackupsModal monthly day list', () => {
  it('shows each day once in a row of the open list', async () => {
    // The item slot prints the day itself; the list item must not print it a second time (base#411 note 616780).
    const { wrapper, host } = await mountModal({ frequency: 'monthly', cron_hour: '3', cron_minute: '0', cron_day_of_week: '*', cron_day_of_month: '5' })

    const day = wrapper.findAllComponents({ name: 'VAutocomplete' })[0]
    await day?.find('.v-field').trigger('mousedown')
    await flushPromises()

    const rows = [...document.body.querySelectorAll<HTMLElement>('.v-autocomplete__content .v-list-item')]
    expect(rows.length).toBeGreaterThan(0)
    expect(rows[0]?.textContent?.trim()).toBe('1')
    for (const row of rows) {
      expect(row.querySelector('.v-list-item-title')).toBeNull()
    }

    wrapper.unmount()
    host.remove()
  })
})
