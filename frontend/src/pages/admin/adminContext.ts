import { inject, ref, type InjectionKey, type Ref } from 'vue'

/**
 * Shared by the Administration pages (#482). AdminPage provides it: the
 * storage configuration (decides whether the Storage section exists) and the
 * count of users waiting for a decision (the badge on Users). Each section
 * page loads its own data; these two live here because the navigation needs
 * them before the section opens.
 */
export interface StorageConfig {
  enabled: boolean
  drivers: string[]
}

export interface AdminContext {
  storageConfig: Ref<StorageConfig>
  /** False until /admin/vault-stores/config answered. */
  storageConfigLoaded: Ref<boolean>
  pendingCount: Ref<number>
  /** Tell the app a workspace was created, renamed, archived or adopted. */
  workspacesChanged(): void
}

export const ADMIN_CONTEXT_KEY: InjectionKey<AdminContext> = Symbol('adminContext')

export function useAdminContext(): AdminContext {
  return inject(ADMIN_CONTEXT_KEY, () => ({
    storageConfig: ref({ enabled: false, drivers: [] }),
    storageConfigLoaded: ref(true),
    pendingCount: ref(0),
    workspacesChanged: () => {},
  }), true)
}

export function extractErrorMessage(e: unknown, fallback: string): string {
  const axiosError = e as { response?: { data?: { message?: string } } }
  return axiosError.response?.data?.message || fallback
}

export function formatDate(iso: string): string {
  return new Date(iso).toLocaleString()
}

export interface AdminUserRow {
  id: number
  name: string
  email: string
  subject_id?: string
  is_admin?: boolean
  is_active?: boolean
  signup_status?: string | null
  signup_requested_at?: string | null
  deletion_requested_at?: string | null
}

/** Users waiting for a decision: sign-up requests and deletion requests. */
export function countPending(users: AdminUserRow[]): number {
  return users.filter(u => u.signup_status === 'pending').length + users.filter(u => !!u.deletion_requested_at).length
}
