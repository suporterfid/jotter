import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PageLayout from './PageLayout.vue'
import { currentTestRouter, withTestPageRoutes } from '../testing/router'

const Section = { template: '<div />' }

function setup() {
  window.history.replaceState({}, '', '/settings/one')
  withTestPageRoutes([
    { path: '/settings/one', name: 'section-one', component: Section, meta: { page: true } },
    { path: '/settings/two', name: 'section-two', component: Section, meta: { page: true } },
  ])
}

const sections = [
  { name: 'section-one', label: 'One' },
  { name: 'section-two', label: 'Two' },
]

describe('PageLayout (#480)', () => {
  it('focuses the heading and names the browser tab after the page', async () => {
    setup()
    const wrapper = mount(PageLayout, { props: { title: 'Settings', sections }, attachTo: document.body })
    await currentTestRouter().isReady()
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.get('[data-testid="page-title"]').element)
    expect(document.title).toBe('One · Settings · Jotter')
  })

  it('goes back to the workspace', async () => {
    setup()
    const wrapper = mount(PageLayout, { props: { title: 'Settings' } })
    await currentTestRouter().isReady()

    await wrapper.get('[data-testid="page-back"]').trigger('click')
    await flushPromises()

    expect(currentTestRouter().currentRoute.value.name).toBe('workspace')
  })

  it('switches section from the small-screen select and marks the current link', async () => {
    setup()
    const wrapper = mount(PageLayout, { props: { title: 'Settings', sections } })
    await currentTestRouter().isReady()
    await flushPromises()

    expect(wrapper.get('[data-testid="page-section-section-one"]').classes()).toContain('router-link-active')
    await wrapper.get('[data-testid="page-section-select"]').setValue('section-two')
    await flushPromises()

    expect(currentTestRouter().currentRoute.value.name).toBe('section-two')
    expect((wrapper.get('[data-testid="page-section-select"]').element as HTMLSelectElement).value).toBe('section-two')
  })
})
