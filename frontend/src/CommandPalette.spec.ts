import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import CommandPalette from './components/CommandPalette.vue'

describe('CommandPalette Component', () => {
  it('renders command palette items when opened', async () => {
    const notes = [
      { id: 1, path: 'project.md', title: 'Project Plan', frontmatter: null, sort_position: null, updated_at: '2026-07-27' }
    ]
    const wrapper = mount(CommandPalette, {
      props: { notes },
      attachTo: document.body
    })

    const vm = wrapper.vm as any
    vm.open()
    await wrapper.vm.$nextTick()

    const modal = document.querySelector('.command-palette-modal')
    expect(modal).not.toBeNull()
    expect(document.body.textContent).toContain('Create New Note')
    expect(document.body.textContent).toContain('Project Plan')
  })

  it('is a labelled dialog whose input names the active option (#484)', async () => {
    const notes = [
      { id: 1, path: 'project.md', title: 'Project Plan', frontmatter: null, sort_position: null, updated_at: '2026-07-27' }
    ]
    const wrapper = mount(CommandPalette, { props: { notes }, attachTo: document.body })
    ;(wrapper.vm as any).open()
    await wrapper.vm.$nextTick()

    const dialog = document.querySelector('[data-testid="command-palette"]')!
    expect(dialog.getAttribute('role')).toBe('dialog')
    expect(dialog.getAttribute('aria-label')).toBe('Command palette')
    const input = document.querySelector<HTMLInputElement>('[data-testid="command-palette-input"]')!
    expect(document.querySelector(`label[for="${input.id}"]`)!.textContent).toBe('Command or note')
    expect(input.getAttribute('role')).toBe('combobox')

    const options = document.querySelectorAll('[role="option"]')
    expect(options.length).toBe(5)
    expect(input.getAttribute('aria-activedescendant')).toBe(options[0].id)
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown' }))
    await wrapper.vm.$nextTick()
    expect(input.getAttribute('aria-activedescendant')).toBe(options[1].id)
    expect(options[1].getAttribute('aria-selected')).toBe('true')
    wrapper.unmount()
  })
})
