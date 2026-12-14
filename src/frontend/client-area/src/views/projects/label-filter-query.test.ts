import { describe, expect, it } from 'vitest'
import { labelFilterLocation, routeFilterLabel, withoutLabelFilter } from './label-filter-query'

describe('label filter link', () => {
  it('links to the list with the title and the colour of the label', () => {
    expect(labelFilterLocation('/instances', { title: 'Prod', color: '#ff0000' })).toEqual({ path: '/instances', query: { label: 'Prod', label_color: '#ff0000' } })
    expect(labelFilterLocation('/projects', { title: 'VIP' })).toEqual({ path: '/projects', query: { label: 'VIP' } })
  })

  it('reads the label back from the query, the first value of a repeated key', () => {
    expect(routeFilterLabel({ label: 'Prod', label_color: '#ff0000' })).toEqual({ title: 'Prod', color: '#ff0000' })
    expect(routeFilterLabel({ label: ['VIP', 'Other'] })).toEqual({ title: 'VIP' })
    expect(routeFilterLabel({ label: '' })).toBeUndefined()
    expect(routeFilterLabel({})).toBeUndefined()
  })

  it('drops only the label keys from the query', () => {
    expect(withoutLabelFilter({ label: 'Prod', label_color: '#fff', reload: '1' })).toEqual({ reload: '1' })
  })
})
