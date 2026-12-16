import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import StatCard from './StatCard.vue'

describe('StatCard', () => {
  it('shows the label, the value and the hint', () => {
    const wrapper = mount(StatCard, { props: { label: 'Total activity', value: 42, hint: 'Last 30 days' } })

    expect(wrapper.text()).toContain('Total activity')
    expect(wrapper.get('[data-testid="stat-card-value"]').text()).toBe('42')
    expect(wrapper.text()).toContain('Last 30 days')
  })

  it('shows zero as zero', () => {
    const wrapper = mount(StatCard, { props: { label: 'Stale notes', value: 0 } })

    expect(wrapper.get('[data-testid="stat-card-value"]').text()).toBe('0')
  })

  it.each([null, undefined, ''])('shows a dash for a missing value (%s)', (value) => {
    const wrapper = mount(StatCard, { props: { label: 'Total activity', value } })

    expect(wrapper.get('[data-testid="stat-card-value"]').text()).toBe('—')
  })

  it('marks itself busy while loading', () => {
    const wrapper = mount(StatCard, { props: { label: 'Total activity', value: 3, loading: true } })

    expect(wrapper.attributes('aria-busy')).toBe('true')
    expect(wrapper.get('[data-testid="stat-card-value"]').text()).toBe('…')
  })
})
