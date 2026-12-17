import { inject, readonly, ref, type InjectionKey, type Ref } from 'vue'
import type { AuthUser } from '../services/types'

/**
 * The signed-in person, provided by App to routed pages (#481). Pages read
 * the user and the auth provider here instead of taking props from App, and
 * report changes (name, 2FA, deletion request) back through `updateUser`.
 */
export interface SessionContext {
  user: Readonly<Ref<AuthUser | null>>
  /** `local`, `saml`, `oidc`…; null until /auth/config answered. */
  authProvider: Readonly<Ref<string | null>>
  updateUser(patch: Partial<AuthUser>): void
  /** Reload the workspace switcher after Administration changed the list (#482). */
  refreshWorkspaces(): void
}

export const SESSION_KEY: InjectionKey<SessionContext> = Symbol('session')

/** A session context over plain refs, for App and for tests. */
export function createSessionContext(
  user: Ref<AuthUser | null>,
  authProvider: Ref<string | null>,
  refreshWorkspaces: () => void = () => {},
): SessionContext {
  return {
    refreshWorkspaces,
    user: readonly(user) as Readonly<Ref<AuthUser | null>>,
    authProvider: readonly(authProvider) as Readonly<Ref<string | null>>,
    updateUser(patch) {
      if (user.value) user.value = { ...user.value, ...patch }
    },
  }
}

export function useSession(): SessionContext {
  return inject(SESSION_KEY, () => createSessionContext(ref(null), ref(null)), true)
}
