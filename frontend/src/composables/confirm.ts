import { shallowRef } from 'vue'

/**
 * In-app confirmation (#484), in place of window.confirm(). Call
 * `confirmAction(message)` and await the answer; `ConfirmDialog`, mounted once
 * by App, shows the question. Only one question is open at a time: a new one
 * answers the previous one with "no".
 */
export interface ConfirmOptions {
  /** Dialog heading. Defaults to a generic "Confirm". */
  title?: string
  /** Label of the button that says yes. Defaults to "Confirm". */
  confirmLabel?: string
  /** Style the yes button as destructive (delete, revoke, overwrite). */
  danger?: boolean
}

export interface ConfirmRequest extends ConfirmOptions {
  message: string
  resolve: (answer: boolean) => void
}

export const pendingConfirm = shallowRef<ConfirmRequest | null>(null)

type Interceptor = (message: string, options: ConfirmOptions) => boolean | Promise<boolean>
let interceptor: Interceptor | null = null

export function confirmAction(message: string, options: ConfirmOptions = {}): Promise<boolean> {
  if (interceptor) return Promise.resolve(interceptor(message, options))
  pendingConfirm.value?.resolve(false)
  return new Promise<boolean>((resolve) => {
    const request: ConfirmRequest = {
      ...options,
      message,
      resolve: (answer) => {
        if (pendingConfirm.value === request) pendingConfirm.value = null
        resolve(answer)
      },
    }
    pendingConfirm.value = request
  })
}

/** Answer the open question, if any (the dialog's buttons, Esc, tests). */
export function answerConfirm(answer: boolean): void {
  pendingConfirm.value?.resolve(answer)
}

/**
 * Tests only: answer every question at once, without the dialog. Pass null to
 * go back to the dialog.
 */
export function setConfirmInterceptor(next: Interceptor | null): void {
  interceptor = next
}
