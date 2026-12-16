import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PageBreadcrumbs from './PageBreadcrumbs.vue'
import { currentTestRouter } from '../../testing/router'

describe('PageBreadcrumbs', () => {
  it('links earlier crumbs and marks the last one as the current page', async () => {
    const wrapper = mount(PageBreadcrumbs, {
      props: { items: [{ label: 'Notes', to: { name: 'workspace' } }, { label: 'Settings' }, { label: 'Profile' }] },
    })
    await currentTestRouter().isReady()
    await flushPromises()

    const crumbs = wrapper.findAll('[data-testid="page-breadcrumb"]')
    expect(crumbs.map((crumb) => crumb.text())).toEqual(['Notes', 'Settings', 'Profile'])
    expect(crumbs[0].element.tagName).toBe('A')
    expect(crumbs[1].element.tagName).toBe('SPAN')
    expect(crumbs[1].attributes('aria-current')).toBeUndefined()
    expect(crumbs[2].attributes('aria-current')).toBe('page')
    expect(wrapper.get('nav').attributes('aria-label')).toBe('Breadcrumb')
  })

  it('renders nothing without items', () => {
    const wrapper = mount(PageBreadcrumbs)

    expect(wrapper.find('[data-testid="page-breadcrumbs"]').exists()).toBe(false)
  })
})
