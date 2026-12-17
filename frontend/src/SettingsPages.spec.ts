import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockConfirm } from './testing/confirm'
import { defineComponent, h, ref } from 'vue'
import { RouterView } from 'vue-router'
import { SESSION_KEY, createSessionContext } from './composables/session'
import { getNotificationPreferences, regenerateRecoveryCodes } from './services/api'
import type { AuthUser, TwoFactorStatus } from './services/types'
import { currentTestRouter } from './testing/router'

vi.mock('qrcode', () => ({ default: { toString: vi.fn().mockResolvedValue('<svg xmlns="http://www.w3.org/2000/svg"></svg>') } }))
vi.mock('./services/api', () => ({
  api: { get: vi.fn().mockResolvedValue({ data: { data: [] } }), delete: vi.fn() },
  updateProfile: vi.fn(),
  changePassword: vi.fn(),
  getNotificationPreferences: vi.fn().mockResolvedValue([]),
  updateNotificationPreference: vi.fn(),
  startTwoFactor: vi.fn(),
  confirmTwoFactor: vi.fn(),
  disableTwoFactor: vi.fn(),
  regenerateRecoveryCodes: vi.fn(),
  requestAccountDeletion: vi.fn(),
  cancelAccountDeletion: vi.fn(),
  USER_DATA_EXPORT_URL: '/api/user/data-export',
}))

const on: TwoFactorStatus = { available: true, enabled: true, required: false, recovery_codes_left: 10 }
const Root = defineComponent({ render: () => h(RouterView) })

async function mountAt(url: string, provider: string | null = 'local') {
  window.history.replaceState({}, '', url)
  const user = ref<AuthUser | null>({ subject_id: 's-1', name: 'Joe', email: 'joe@acme.test', is_admin: false, locale: 'en', two_factor: on })
  const wrapper = mount(Root, {
    attachTo: document.body,
    global: { provide: { [SESSION_KEY as symbol]: createSessionContext(user, ref(provider)) } },
  })
  const router = currentTestRouter()
  await router.isReady()
  await flushPromises()
  return { wrapper, router }
}

describe('Settings pages (#481)', () => {
  beforeEach(() => vi.clearAllMocks())

  it('opens Notifications for /settings and lists the four sections', async () => {
    const { wrapper, router } = await mountAt('/settings')

    expect(router.currentRoute.value.name).toBe('settings-notifications')
    expect(wrapper.find('[data-testid="settings-notifications"]').exists()).toBe(true)
    expect(wrapper.findAll('.page-section-link').map(link => link.text())).toEqual(['Profile', 'Security', 'Connected apps', 'Notifications'])
  })

  it('redirects the e-mail link to the notifications page, keeping unsubscribe', async () => {
    // Still loading, so the page has not consumed `unsubscribe` yet.
    vi.mocked(getNotificationPreferences).mockReturnValueOnce(new Promise(() => {}))
    const { router } = await mountAt('/?notification-preferences=1&unsubscribe=note_edited')

    expect(router.currentRoute.value.name).toBe('settings-notifications')
    expect(router.currentRoute.value.query).toEqual({ unsubscribe: 'note_edited' })
  })

  it('hides Profile and Security for single sign-on accounts and leaves them if opened', async () => {
    const { wrapper, router } = await mountAt('/settings/profile', 'saml')

    expect(router.currentRoute.value.name).toBe('settings-notifications')
    expect(wrapper.findAll('.page-section-link').map(link => link.text())).toEqual(['Connected apps', 'Notifications'])
  })

  it('reloads /settings/security on its own section', async () => {
    const { wrapper } = await mountAt('/settings/security')

    expect(wrapper.find('[data-testid="settings-security"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="change-password-form"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="two-factor"]').exists()).toBe(true)
  })

  it('asks before leaving while recovery codes are on screen', async () => {
    vi.mocked(regenerateRecoveryCodes).mockResolvedValue({ recovery_codes: ['aaaaa-bbbbb'], two_factor: on })
    const { wrapper, router } = await mountAt('/settings/security')

    await wrapper.find('[data-testid="two-factor-regenerate"]').trigger('click')
    await wrapper.find('[data-testid="two-factor-password"]').setValue('minha-senha')
    await wrapper.find('[data-testid="two-factor"] form').trigger('submit.prevent')
    await flushPromises()
    expect(wrapper.find('[data-testid="two-factor-codes"]').exists()).toBe(true)

    const confirm = mockConfirm().mockReturnValue(false)
    await router.push({ name: 'workspace' })
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('recovery codes'), expect.anything())
    expect(router.currentRoute.value.name).toBe('settings-security')

    await router.push({ name: 'settings-notifications' })
    expect(router.currentRoute.value.name).toBe('settings-security')

    confirm.mockReturnValue(true)
    await router.push({ name: 'workspace' })
    expect(router.currentRoute.value.name).toBe('workspace')
  })

  it('leaves without asking once the codes are saved', async () => {
    vi.mocked(regenerateRecoveryCodes).mockResolvedValue({ recovery_codes: ['aaaaa-bbbbb'], two_factor: on })
    const { wrapper, router } = await mountAt('/settings/security')
    await wrapper.find('[data-testid="two-factor-regenerate"]').trigger('click')
    await wrapper.find('[data-testid="two-factor-password"]').setValue('minha-senha')
    await wrapper.find('[data-testid="two-factor"] form').trigger('submit.prevent')
    await flushPromises()
    await wrapper.find('[data-testid="two-factor-codes-done"]').trigger('click')

    const confirm = mockConfirm()
    await router.push({ name: 'workspace' })
    expect(confirm).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('workspace')
  })

  it('asks before leaving a typed but unsaved name', async () => {
    const { wrapper, router } = await mountAt('/settings/profile')
    await wrapper.find('[data-testid="profile-name"]').setValue('Joana')

    const confirm = mockConfirm().mockReturnValue(false)
    await router.push({ name: 'workspace' })
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('not saved'), expect.anything())
    expect(router.currentRoute.value.name).toBe('settings-profile')
  })
})
