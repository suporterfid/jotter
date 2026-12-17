import { onBeforeUnmount, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { confirmAction } from './confirm'
import i18n from '../i18n'

/**
 * Ask before leaving a page that holds something the person would lose:
 * an unsaved form, 2FA recovery codes on screen, a freshly issued token
 * (modals-to-pages §5). Covers in-app navigation, including a switch to
 * another section of the same page, and closing or reloading the tab.
 *
 * Registered as a router guard rather than onBeforeRouteLeave so it also
 * works for components that are not the RouterView's own route record.
 */
export function useLeaveGuard(shouldWarn: () => boolean, message: () => string): void {
  const router = useRouter()
  let removeGuard: (() => void) | null = null

  function onBeforeUnload(event: BeforeUnloadEvent) {
    if (!shouldWarn()) return
    event.preventDefault()
    // Older browsers show the dialog only when returnValue is set.
    event.returnValue = ''
  }

  onMounted(() => {
    removeGuard = router.beforeEach((to, from) => {
      if (to.path === from.path || !shouldWarn()) return true
      // In-app dialog (#484); closing the tab still gets the browser's own.
      return confirmAction(message(), { title: i18n.global.t('dialog.leaveTitle'), confirmLabel: i18n.global.t('dialog.leave'), danger: true })
    })
    window.addEventListener('beforeunload', onBeforeUnload)
  })

  onBeforeUnmount(() => {
    removeGuard?.()
    window.removeEventListener('beforeunload', onBeforeUnload)
  })
}
