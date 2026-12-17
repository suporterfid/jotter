import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockConfirm } from './testing/confirm'
import { defineComponent, h } from 'vue'
import { RouterView } from 'vue-router'
import NotificationSettings from './pages/settings/NotificationSettings.vue'
import { getNotificationPreferences, updateNotificationPreference } from './services/api'
import { currentTestRouter } from './testing/router'

vi.mock('./services/api', () => ({
  getNotificationPreferences: vi.fn(),
  updateNotificationPreference: vi.fn(),
}))

const mockedGetPreferences = vi.mocked(getNotificationPreferences)
const mockedUpdatePreference = vi.mocked(updateNotificationPreference)

async function mountAt(url: string) {
  window.history.replaceState({}, '', url)
  // Rendered by the router, as in the app: the route is resolved before mount.
  const wrapper = mount(defineComponent({ render: () => h(RouterView) }))
  await currentTestRouter().isReady()
  await flushPromises()
  return wrapper.findComponent(NotificationSettings)
}

describe('Notification settings page (#481)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockedGetPreferences.mockResolvedValue([
      { type: 'mention', mode: 'immediate', explicit: false },
      { type: 'note_edited', mode: 'digest', explicit: false },
    ])
    mockedUpdatePreference.mockResolvedValue({ type: 'note_edited', mode: 'off', explicit: true })
  })

  it('loads on mount, labels each category and persists a changed delivery mode', async () => {
    const wrapper = await mountAt('/settings/notifications')

    expect(mockedGetPreferences).toHaveBeenCalledTimes(1)
    expect(wrapper.findAll('[data-testid="notification-preference-row"]')).toHaveLength(2)
    expect(wrapper.find('label[for="notification-preference-mention"]').text()).toBe('Mentions')

    await wrapper.get('[data-testid="notification-preference-note_edited"]').setValue('off')

    expect(mockedUpdatePreference).toHaveBeenCalledWith('note_edited', 'off')
  })

  it('confirms an unsubscribe request, turns the category off and drops the parameter', async () => {
    const confirm = mockConfirm().mockReturnValue(true)

    await mountAt('/settings/notifications?unsubscribe=mention')

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(mockedUpdatePreference).toHaveBeenCalledWith('mention', 'off')
    expect(currentTestRouter().currentRoute.value.query.unsubscribe).toBeUndefined()
  })

  it('ignores an unknown unsubscribe type', async () => {
    const confirm = mockConfirm().mockReturnValue(true)

    await mountAt('/settings/notifications?unsubscribe=nope')

    expect(confirm).not.toHaveBeenCalled()
    expect(mockedUpdatePreference).not.toHaveBeenCalled()
  })
})
