import { inject, ref, type InjectionKey, type Ref } from 'vue'

/**
 * Provided by App for the note pages (history and import, #483): what a page
 * needs from the workspace view that stays mounted behind it.
 */
export interface WorkspaceBridge {
  /** The workspace open in the editor, or null before one loads. */
  activeWorkspaceId: Readonly<Ref<number | null>>
  /** Resolves once every note save already sent from the editor has answered. */
  waitForPendingSaves(): Promise<void>
  /** Reload the note list (and the open note) after the vault changed. */
  refreshNotes(): Promise<void>
  /**
   * A revision of `noteId` was restored: go back to the note and reload the
   * editor with the server's content, dropping any edit still pending.
   */
  revisionRestored(workspaceId: number, noteId: number): Promise<void>
}

export const WORKSPACE_BRIDGE_KEY: InjectionKey<WorkspaceBridge> = Symbol('workspaceBridge')

/** Used when no App provides the bridge (unit tests of a single page). */
function detachedBridge(): WorkspaceBridge {
  return {
    activeWorkspaceId: ref(null),
    waitForPendingSaves: async () => {},
    refreshNotes: async () => {},
    revisionRestored: async () => {},
  }
}

export function useWorkspaceBridge(): WorkspaceBridge {
  return inject(WORKSPACE_BRIDGE_KEY, detachedBridge, true)
}
