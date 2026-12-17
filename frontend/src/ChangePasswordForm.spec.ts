import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import ChangePasswordForm from './pages/settings/ChangePasswordForm.vue'

const changePassword = vi.fn()

vi.mock('./services/api', () => ({
  changePassword: (...args: unknown[]) => changePassword(...args),
}))

async function fill(wrapper: ReturnType<typeof mount>, current: string, next: string, confirmation: string) {
  await wrapper.find('[data-testid="change-password-current"]').setValue(current)
  await wrapper.find('[data-testid="change-password-new"]').setValue(next)
  await wrapper.find('[data-testid="change-password-confirm"]').setValue(confirmation)
}

describe('ChangePasswordForm (#481)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    changePassword.mockResolvedValue(undefined)
  })

  it('labels every field and tells password managers which is which', () => {
    const wrapper = mount(ChangePasswordForm)
    for (const [id, autocomplete] of [['change-password-current', 'current-password'], ['change-password-new', 'new-password'], ['change-password-confirm', 'new-password']]) {
      expect(wrapper.find(`label[for="${id}"]`).exists()).toBe(true)
      expect(wrapper.find(`#${id}`).attributes('autocomplete')).toBe(autocomplete)
    }
  })

  it('blocks submission when new password and confirmation do not match', async () => {
    const wrapper = mount(ChangePasswordForm)
    await fill(wrapper, 'old-pass', 'new-pass-1', 'new-pass-2')
    await wrapper.find('form').trigger('submit')

    expect(changePassword).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="change-password-error"]').text()).toContain('do not match')
  })

  it('submits, clears the fields and keeps the confirmation on screen', async () => {
    vi.useFakeTimers()
    const wrapper = mount(ChangePasswordForm)
    await fill(wrapper, 'old-pass', 'new-pass-1', 'new-pass-1')
    expect((wrapper.vm as unknown as { dirty: boolean }).dirty).toBe(true)
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(changePassword).toHaveBeenCalledWith('old-pass', 'new-pass-1')
    expect((wrapper.vm as unknown as { dirty: boolean }).dirty).toBe(false)
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(wrapper.find('[data-testid="change-password-success"]').exists()).toBe(true)
    vi.useRealTimers()
  })

  it('shows the server error message when the API call fails', async () => {
    changePassword.mockRejectedValue({ response: { data: { message: 'Current password does not match.' } } })
    const wrapper = mount(ChangePasswordForm)
    await fill(wrapper, 'wrong-pass', 'new-pass-1', 'new-pass-1')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-testid="change-password-error"]').text()).toContain('Current password does not match.')
  })
})
