import { vi } from 'vitest'
import { setConfirmInterceptor, type ConfirmOptions } from '../composables/confirm'

/**
 * Answer confirmAction() questions without the dialog (#484). Returns a
 * vi.fn, so `.mockReturnValue(false)` / `.mockReturnValueOnce(…)` work and
 * the calls (message, options) can be asserted. Answers yes by default.
 * test-setup.ts removes it after each test.
 */
export function mockConfirm() {
  const fn = vi.fn<(message: string, options: ConfirmOptions) => boolean>(() => true)
  setConfirmInterceptor(fn)
  return fn
}
