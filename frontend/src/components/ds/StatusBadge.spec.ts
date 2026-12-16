import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import StatusBadge from './StatusBadge.vue'

describe('StatusBadge', () => {
  it('renders its label with the status class', () => {
    const wrapper = mount(StatusBadge, { props: { status: 'success' }, slots: { default: 'working' } })

    expect(wrapper.text()).toBe('working')
    expect(wrapper.classes()).toEqual(expect.arrayContaining(['status-badge', 'status-badge-success']))
  })

  it('defaults to neutral', () => {
    const wrapper = mount(StatusBadge, { slots: { default: 'not tested' } })

    expect(wrapper.classes()).toContain('status-badge-neutral')
  })

  it('lets the caller add a class and its own test id', () => {
    const wrapper = mount(StatusBadge, {
      props: { status: 'danger' },
      attrs: { class: 'store-status-failed', 'data-testid': 'vault-store-status-7' },
      slots: { default: 'failing' },
    })

    expect(wrapper.classes()).toEqual(expect.arrayContaining(['status-badge-danger', 'store-status-failed']))
    expect(wrapper.attributes('data-testid')).toBe('vault-store-status-7')
  })
})
