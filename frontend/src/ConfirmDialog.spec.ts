import { flushPromises, mount } from '@vue/test-utils'
import axe from 'axe-core'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import BaseDialog from './components/BaseDialog.vue'
import ConfirmDialog from './components/ConfirmDialog.vue'
import { confirmAction, pendingConfirm } from './composables/confirm'

describe('confirmAction + ConfirmDialog (#484)', () => {
  it('asks in the dialog and resolves with the answer', async () => {
    const wrapper = mount(ConfirmDialog, { attachTo: document.body })
    expect(wrapper.find('dialog').exists()).toBe(false)

    const answer = confirmAction('Delete this note?', { confirmLabel: 'Delete', danger: true })
    await flushPromises()
    const dialog = wrapper.get('[data-testid="confirm-dialog"]')
    expect(dialog.attributes('role')).toBe('alertdialog')
    expect(wrapper.get('[data-testid="confirm-message"]').text()).toBe('Delete this note?')
    expect(dialog.attributes('aria-describedby')).toBe(wrapper.get('[data-testid="confirm-message"]').attributes('id'))
    expect(wrapper.get('[data-testid="confirm-accept"]').text()).toBe('Delete')
    expect(wrapper.get('[data-testid="confirm-accept"]').classes()).toContain('btn-danger')
    // Cancel has the focus, so Enter alone never confirms.
    expect(document.activeElement).toBe(wrapper.get('[data-testid="confirm-cancel"]').element)

    await wrapper.get('[data-testid="confirm-accept"]').trigger('click')
    await expect(answer).resolves.toBe(true)
    await flushPromises()
    expect(wrapper.find('dialog').exists()).toBe(false)
    expect(pendingConfirm.value).toBeNull()
  })

  it('answers no on Cancel and on Esc, and a newer question answers the older one with no', async () => {
    const wrapper = mount(ConfirmDialog, { attachTo: document.body })

    const first = confirmAction('First?')
    await flushPromises()
    await wrapper.get('[data-testid="confirm-cancel"]').trigger('click')
    await expect(first).resolves.toBe(false)

    const second = confirmAction('Second?')
    await flushPromises()
    await wrapper.get('dialog').trigger('keydown', { key: 'Escape' })
    await expect(second).resolves.toBe(false)

    const older = confirmAction('Older?')
    const newer = confirmAction('Newer?')
    await expect(older).resolves.toBe(false)
    await flushPromises()
    expect(wrapper.get('[data-testid="confirm-message"]').text()).toBe('Newer?')
    await wrapper.get('[data-testid="confirm-accept"]').trigger('click')
    await expect(newer).resolves.toBe(true)
  })

  it('does not close on a backdrop click, and has no serious accessibility violations', async () => {
    const wrapper = mount(ConfirmDialog, { attachTo: document.body })
    const answer = confirmAction('Revoke the link?', { title: 'Revoke', confirmLabel: 'Revoke', danger: true })
    await flushPromises()
    await wrapper.get('dialog').trigger('click')
    expect(wrapper.find('dialog').exists()).toBe(true)

    const results = await axe.run(wrapper.get('dialog').element, { rules: { 'color-contrast': { enabled: false } } })
    expect(results.violations.filter(v => ['serious', 'critical'].includes(v.impact || ''))).toEqual([])
    await wrapper.get('[data-testid="confirm-cancel"]').trigger('click')
    await expect(answer).resolves.toBe(false)
  })
})

describe('BaseDialog (#484)', () => {
  it('opens as a modal, focuses inside and gives focus back when it closes', async () => {
    const opener = document.createElement('button')
    document.body.append(opener)
    opener.focus()

    const Host = defineComponent({
      setup() {
        const open = ref(true)
        return () => h('div', [
          open.value
            ? h(BaseDialog, { title: 'Rename', onClose: () => { open.value = false } }, { default: () => h('input', { 'data-testid': 'field' }) })
            : null,
        ])
      },
    })
    const wrapper = mount(Host, { attachTo: document.body })
    await flushPromises()

    const dialog = wrapper.get('dialog')
    expect(dialog.attributes('open')).toBeDefined()
    expect(document.getElementById(dialog.attributes('aria-labelledby')!)!.textContent).toBe('Rename')
    expect(document.activeElement).toBe(wrapper.get('[data-testid="field"]').element)

    await wrapper.get('[data-testid="dialog-close"]').trigger('click')
    expect(wrapper.find('dialog').exists()).toBe(false)
    expect(document.activeElement).toBe(opener)
    opener.remove()
  })
})
