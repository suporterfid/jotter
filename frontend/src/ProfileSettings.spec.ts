import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import ProfileSettings from './pages/settings/ProfileSettings.vue'
import { SESSION_KEY, createSessionContext } from './composables/session'
import { updateProfile } from './services/api'
import type { AuthUser } from './services/types'

vi.mock('./services/api', () => ({ updateProfile: vi.fn(), USER_DATA_EXPORT_URL: '/api/user/data-export', requestAccountDeletion: vi.fn(), cancelAccountDeletion: vi.fn() }))

function mountWith(name: string) {
  const user = ref<AuthUser | null>({ subject_id: 's-1', name, email: 'joe@acme.test', is_admin: false, locale: 'en' })
  const wrapper = mount(ProfileSettings, {
    global: { provide: { [SESSION_KEY as symbol]: createSessionContext(user, ref('local')) } },
  })
  return { wrapper, user }
}

describe('Profile settings page (#390 name correction, #481)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('saves the trimmed name, updates the session and keeps the confirmation on the page', async () => {
    vi.useFakeTimers()
    vi.mocked(updateProfile).mockResolvedValue('Joana Doe')
    const { wrapper, user } = mountWith('Joe Doe')

    expect((wrapper.find('[data-testid="profile-name"]').element as HTMLInputElement).value).toBe('Joe Doe')
    expect(wrapper.text()).toContain('joe@acme.test')
    expect(wrapper.find('label[for="profile-name"]').exists()).toBe(true)

    await wrapper.find('[data-testid="profile-name"]').setValue('  Joana Doe ')
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    expect(updateProfile).toHaveBeenCalledWith('Joana Doe')
    expect(user.value?.name).toBe('Joana Doe')
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(wrapper.find('[data-testid="profile-success"]').exists()).toBe(true)
    vi.useRealTimers()
  })

  it('shows the server message when the provider manages the name', async () => {
    vi.mocked(updateProfile).mockRejectedValue({ response: { status: 409, data: { message: 'Your name comes from your sign-in provider; change it there.' } } })
    const { wrapper, user } = mountWith('Joe')

    await wrapper.find('[data-testid="profile-name"]').setValue('Joana')
    await wrapper.find('form').trigger('submit.prevent')
    await flushPromises()

    expect(wrapper.find('[data-testid="profile-error"]').text()).toContain('sign-in provider')
    expect(user.value?.name).toBe('Joe')
  })

  it('keeps Save disabled until the name changes', async () => {
    const { wrapper } = mountWith('Joe')
    expect(wrapper.find('[data-testid="profile-submit"]').attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="profile-name"]').setValue('Joana')
    expect(wrapper.find('[data-testid="profile-submit"]').attributes('disabled')).toBeUndefined()
  })
})
