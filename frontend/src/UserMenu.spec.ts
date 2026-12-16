import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import UserMenu from './components/UserMenu.vue'
import Sidebar from './components/Sidebar.vue'
import i18n from './i18n'

const user = { subject_id: '1', email: 'ana@example.com', name: 'Ana', is_admin: false, locale: 'pt-BR' as const }

function mountMenu(authProvider: string | null = 'local') {
  return mount(UserMenu, { props: { user, authProvider }, attachTo: document.body })
}

describe('UserMenu (#479)', () => {
  it('shows the name and e-mail on the trigger and keeps the menu closed', () => {
    const wrapper = mountMenu()
    const trigger = wrapper.find('[data-testid="user-menu-btn"]')
    expect(trigger.text()).toContain('Ana')
    expect(trigger.text()).toContain('ana@example.com')
    expect(trigger.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('[data-testid="user-menu"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it.each([
    ['profile-btn', 'open-profile'],
    ['change-password-btn', 'open-change-password'],
    ['connected-apps-btn', 'open-connected-apps'],
    ['notification-preferences-btn', 'open-notification-preferences'],
    ['logout-btn', 'logout'],
  ])('clicking %s emits %s and closes the menu', async (testId, event) => {
    const wrapper = mountMenu()
    await wrapper.find('[data-testid="user-menu-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="user-menu-btn"]').attributes('aria-expanded')).toBe('true')

    await wrapper.find(`[data-testid="${testId}"]`).trigger('click')

    expect(wrapper.emitted(event)).toHaveLength(1)
    expect(wrapper.find('[data-testid="user-menu"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('lists the items in order and hides the password items for a non-local provider', async () => {
    const local = mountMenu('local')
    await local.find('[data-testid="user-menu-btn"]').trigger('click')
    expect(local.findAll('[role="menuitem"]').map((item) => item.attributes('data-testid'))).toEqual([
      'profile-btn', 'change-password-btn', 'connected-apps-btn', 'notification-preferences-btn', 'logout-btn',
    ])
    local.unmount()

    const sso = mountMenu('grandpasson')
    await sso.find('[data-testid="user-menu-btn"]').trigger('click')
    expect(sso.findAll('[role="menuitem"]').map((item) => item.attributes('data-testid'))).toEqual([
      'connected-apps-btn', 'notification-preferences-btn', 'logout-btn',
    ])
    sso.unmount()
  })

  it('uses translated labels in pt-BR and en', async () => {
    const wrapper = mountMenu()
    await wrapper.find('[data-testid="user-menu-btn"]').trigger('click')
    const labels = () => wrapper.findAll('[role="menuitem"]').map((item) => item.text())

    i18n.global.locale.value = 'pt-BR'
    await wrapper.vm.$nextTick()
    expect(labels()).toEqual(['Perfil', 'Alterar senha', 'Apps conectados', 'Notificações', 'Sair'])

    i18n.global.locale.value = 'en'
    await wrapper.vm.$nextTick()
    expect(labels()).toEqual(['Profile', 'Change password', 'Connected apps', 'Notifications', 'Sign out'])
    wrapper.unmount()
  })

  it('closes on Escape and returns focus to the trigger', async () => {
    const wrapper = mountMenu()
    await wrapper.find('[data-testid="user-menu-btn"]').trigger('keydown', { key: 'ArrowDown' })
    await wrapper.vm.$nextTick()
    expect(document.activeElement?.getAttribute('data-testid')).toBe('profile-btn')

    await wrapper.find('[data-testid="user-menu"]').trigger('keydown', { key: 'ArrowDown' })
    expect(document.activeElement?.getAttribute('data-testid')).toBe('change-password-btn')

    await wrapper.find('[data-testid="user-menu"]').trigger('keydown', { key: 'Escape' })
    expect(wrapper.find('[data-testid="user-menu"]').exists()).toBe(false)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('user-menu-btn')
    wrapper.unmount()
  })

  it('closes when the pointer goes down outside it', async () => {
    const wrapper = mountMenu()
    await wrapper.find('[data-testid="user-menu-btn"]').trigger('click')
    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="user-menu"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('Sidebar footer (#479)', () => {
  it('keeps theme and language visible next to the user menu, with no loose account icons', () => {
    const wrapper = mount(Sidebar, {
      props: {
        notes: [], selectedNoteId: null, workspaceId: 1, folderPositions: [], workspaces: [], frontendVersion: 'dev',
        currentUser: user, authProvider: 'local',
      },
    })
    const footer = wrapper.find('.sidebar-footer')
    expect(footer.find('[data-testid="user-menu-btn"]').exists()).toBe(true)
    expect(footer.findComponent({ name: 'ThemeToggle' }).exists()).toBe(true)
    expect(footer.findComponent({ name: 'LocaleToggle' }).exists()).toBe(true)
    expect(footer.find('[data-testid="logout-btn"]').exists()).toBe(false)
  })
})
