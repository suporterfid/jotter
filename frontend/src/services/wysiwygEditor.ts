import { Editor, commandsCtx, defaultValueCtx, editorViewCtx, parserCtx, remarkCtx, rootCtx, serializerCtx } from '@milkdown/kit/core'
import type { CmdKey } from '@milkdown/kit/core'
import { TextSelection } from '@milkdown/kit/prose/state'
import type { MarkType, Node as ProseNode } from '@milkdown/kit/prose/model'
import {
  commonmark,
  emphasisSchema,
  inlineCodeSchema,
  strongSchema,
  toggleEmphasisCommand,
  toggleInlineCodeCommand,
  toggleStrongCommand,
} from '@milkdown/kit/preset/commonmark'
import { gfm, strikethroughSchema, toggleStrikethroughCommand } from '@milkdown/kit/preset/gfm'
import { listener, listenerCtx } from '@milkdown/kit/plugin/listener'
import { replaceAll, insert } from '@milkdown/kit/utils'
import { wikilinkNode } from './wysiwygNodes/wikilink'
import { embedNode } from './wysiwygNodes/embed'
import { calloutNode } from './wysiwygNodes/callout'
import { toggleNode } from './wysiwygNodes/toggle'
import { externalEmbedNode } from './wysiwygNodes/externalEmbed'
import { applyMarkdownStyle, changedBlocks, spliceBlocks, type BlockRange } from './wysiwygSourceSplice'

export type ToggleableMark = 'bold' | 'italic' | 'strike' | 'code'

export interface SelectionFormat {
  top: number
  left: number
  bold: boolean
  italic: boolean
  strike: boolean
  code: boolean
}

export interface SlashQuery {
  /** Text typed after the triggering `/`, for filtering blockRegistry.ts entries. */
  query: string
  /** Viewport coordinates to position SlashMenu.vue at, mirroring NoteEditor.vue's textarea trigger. */
  top: number
  left: number
}

export interface WysiwygEditorHandle {
  /** Pushes external markdown into the editor (e.g. switching notes). */
  setMarkdown(markdown: string): void
  /** Inserts a raw markdown snippet at the current selection (slash menu). */
  insertMarkdown(markdown: string): void
  /** Replaces the `/query` text that triggered the slash menu with a block. */
  insertBlockReplacingSlashQuery(markdown: string): void
  /**
   * The 1-based markdown line the current selection's containing top-level
   * block starts on (the same "line N" convention NoteComment.anchor_line
   * already uses), or null if the selection is collapsed. Computed by
   * serializing only the doc's preceding sibling blocks and counting
   * newlines — an exact document-structure mapping, not a coordinate
   * heuristic (WY.4, #324).
   */
  getSelectionAnchorLine(): number | null
  /** Toggles a mark (bold/italic/strike/inline code) over the current selection. */
  toggleMark(mark: ToggleableMark): void
  /** Test-only: programmatically sets the selection (mouse selection can't be simulated under jsdom). */
  selectTextRange(from: number, to: number): void
  destroy(): Promise<void>
}

/**
 * Creates a Milkdown editor mounted on `root`, wired so every content change
 * (typing, paste, or an external setMarkdown() call) invokes onMarkdownChanged
 * with the new markdown. That markdown is the loaded source with only the
 * changed top-level blocks re-serialized (wysiwygSourceSplice.ts), so an
 * edit does not reformat the rest of the note, and a change that leaves the
 * document as loaded hands back the source unchanged.
 *
 * CommonMark+GFM plus WY.3's (#323) native nodes for [[wikilink]], ![[embed]], > [!NOTE] callouts, and
 * <details>/<summary> toggles — each proven against the round-trip harness
 * in its own wysiwygNodes/__tests__ spec before being wired in here.
 *
 * `onSlashQuery` re-points NoteEditor.vue's existing SlashMenu.vue (#256) at
 * this editor: fired with the text typed after a triggering `/` (same
 * "start of line, or after a space" rule the textarea's own trigger uses),
 * or `null` once that context is no longer active. blockRegistry.ts stays
 * the single source of truth for filtering/insertion either way.
 *
 * `onSelectionFormat` powers a Notion-style floating formatting toolbar:
 * fired with the active bold/italic/strike/code state plus coordinates
 * whenever the selection changes to a non-collapsed range, or `null` once
 * it collapses.
 */
export async function createWysiwygEditor(
  root: HTMLElement,
  initialMarkdown: string,
  onMarkdownChanged: (markdown: string) => void,
  onSlashQuery?: (state: SlashQuery | null) => void,
  onSelectionFormat?: (state: SelectionFormat | null) => void
): Promise<WysiwygEditorHandle> {
  const editor = Editor.make()
    .config((ctx) => {
      ctx.set(rootCtx, root)
      ctx.set(defaultValueCtx, initialMarkdown)
      applyMarkdownStyle(ctx)
      ctx.get(listenerCtx).markdownUpdated((_ctx, markdown, prevMarkdown) => {
        if (markdown !== prevMarkdown) {
          onMarkdownChanged(preserveSource())
        }
      })
    })
    .use(commonmark)
    .use(gfm)
    .use(listener)
    .use(wikilinkNode)
    .use(embedNode)
    .use(calloutNode)
    .use(toggleNode)
    .use(externalEmbedNode)

  await editor.create()

  const view = editor.ctx.get(editorViewCtx)
  let slashStartPos = -1

  const serialize = (doc: ProseNode) => editor.ctx.get(serializerCtx)(doc)

  // The markdown the editor's document was last loaded from or saved as,
  // that document, and where each of its top-level blocks sits in the text
  // (null when the blocks cannot be mapped one to one: then a change is
  // saved as the full serialization).
  let baseText: string
  let baseDoc: ProseNode
  let baseSerialized: string
  let baseRanges: BlockRange[] | null

  function blockRanges(text: string, doc: ProseNode): BlockRange[] | null {
    try {
      const remark = editor.ctx.get(remarkCtx)
      // Some remark plugins read the source text from the file argument.
      const tree = remark.runSync(remark.parse(text), text) as unknown as {
        children: { position?: { start: { offset?: number }; end: { offset?: number } } }[]
      }
      if (tree.children.length !== doc.childCount) return null
      const ranges: BlockRange[] = []
      for (const child of tree.children) {
        const start = child.position?.start.offset
        const end = child.position?.end.offset
        if (start === undefined || end === undefined) return null
        ranges.push({ start, end })
      }
      return ranges
    } catch {
      return null
    }
  }

  function rebase(text: string) {
    baseText = text
    baseDoc = view.state.doc
    baseSerialized = serialize(baseDoc)
    baseRanges = blockRanges(text, baseDoc)
  }

  rebase(initialMarkdown)

  function splice(doc: ProseNode, serialized: string): string | null {
    if (!baseRanges) return null
    const change = changedBlocks(baseDoc, doc)
    const blocks: ProseNode[] = []
    for (let i = change.from; i < change.newTo; i++) blocks.push(doc.child(i))
    const inserted = blocks.length > 0 ? serialize(doc.type.create(null, blocks)).replace(/\n+$/, '') : ''
    const candidate = spliceBlocks(baseText, baseRanges, change, inserted)
    try {
      // Only keep the splice if it reads back as the edited document.
      return serialize(editor.ctx.get(parserCtx)(candidate)) === serialized ? candidate : null
    } catch {
      return null
    }
  }

  function preserveSource(): string {
    const doc = view.state.doc
    const serialized = serialize(doc)
    if (doc.eq(baseDoc) || serialized === baseSerialized) return baseText
    const markdown = splice(doc, serialized) ?? serialized
    rebase(markdown)
    return markdown
  }

  function checkSlashTrigger() {
    if (!onSlashQuery) return
    const { $from } = view.state.selection
    const textBefore = $from.parent.textBetween(0, $from.parentOffset, undefined, '￼')
    const lastSlash = textBefore.lastIndexOf('/')

    if (lastSlash === -1) {
      slashStartPos = -1
      onSlashQuery(null)
      return
    }

    const charBefore = textBefore[lastSlash - 1]
    const isTriggerPosition = lastSlash === 0 || charBefore === ' ' || charBefore === '\n'
    const query = textBefore.slice(lastSlash + 1)

    if (!isTriggerPosition || query.includes(' ')) {
      slashStartPos = -1
      onSlashQuery(null)
      return
    }

    slashStartPos = $from.pos - (textBefore.length - lastSlash)
    // coordsAtPos needs real layout (getClientRects), unavailable under
    // jsdom in tests — fall back to the origin there rather than throw.
    let top = 0
    let left = 0
    try {
      const coords = view.coordsAtPos($from.pos)
      top = coords.bottom
      left = coords.left
    } catch {
      /* jsdom has no layout engine; production browsers always support this. */
    }
    onSlashQuery({ query, top, left })
  }

  root.addEventListener('keyup', checkSlashTrigger)

  function isMarkActive(type: MarkType): boolean {
    const { from, to, empty } = view.state.selection
    if (empty) {
      const marks = view.state.storedMarks ?? view.state.selection.$from.marks()
      return !!type.isInSet(marks)
    }
    return view.state.doc.rangeHasMark(from, to, type)
  }

  function checkSelectionFormat() {
    if (!onSelectionFormat) return
    const { selection } = view.state
    if (selection.empty) {
      onSelectionFormat(null)
      return
    }

    let top = 0
    let left = 0
    try {
      const coords = view.coordsAtPos(selection.from)
      top = coords.top
      left = coords.left
    } catch {
      /* jsdom has no layout engine; production browsers always support this. */
    }

    onSelectionFormat({
      top,
      left,
      bold: isMarkActive(strongSchema.type(editor.ctx)),
      italic: isMarkActive(emphasisSchema.type(editor.ctx)),
      strike: isMarkActive(strikethroughSchema.type(editor.ctx)),
      code: isMarkActive(inlineCodeSchema.type(editor.ctx)),
    })
  }

  root.addEventListener('mouseup', checkSelectionFormat)
  root.addEventListener('keyup', checkSelectionFormat)

  const markCommands: Record<ToggleableMark, CmdKey<unknown>> = {
    bold: toggleStrongCommand.key,
    italic: toggleEmphasisCommand.key,
    strike: toggleStrikethroughCommand.key,
    code: toggleInlineCodeCommand.key,
  }

  return {
    setMarkdown(markdown: string) {
      editor.action(replaceAll(markdown))
      rebase(markdown)
    },
    insertMarkdown(markdown: string) {
      editor.action(insert(markdown))
    },
    insertBlockReplacingSlashQuery(markdown: string) {
      if (slashStartPos === -1) return
      const { from } = view.state.selection
      view.dispatch(view.state.tr.delete(slashStartPos, from))
      editor.action(insert(markdown))
      slashStartPos = -1
      onSlashQuery?.(null)
    },
    getSelectionAnchorLine() {
      const { selection } = view.state
      if (selection.empty) return null

      const $from = selection.$from
      const prefixFragment = view.state.doc.content.cut(0, $from.before(1))
      if (prefixFragment.size === 0) return 1

      const prefixDoc = view.state.schema.topNodeType.create(null, prefixFragment)
      const serializer = editor.ctx.get(serializerCtx)
      // Serializing the prefix as its own standalone doc always ends with
      // exactly one trailing newline, but the full document has a blank
      // line separating this prefix from the block the selection is in —
      // that separator line is what the selection's block actually starts
      // after, so it must be added back.
      return serializer(prefixDoc).split('\n').length + 1
    },
    toggleMark(mark: ToggleableMark) {
      editor.ctx.get(commandsCtx).call(markCommands[mark])
      checkSelectionFormat()
    },
    selectTextRange(from: number, to: number) {
      const size = view.state.doc.content.size
      const clampedTo = Math.max(0, Math.min(to, size - 1))
      let clampedFrom = Math.max(0, Math.min(from, size - 1))
      // A caller-requested non-collapsed range (from !== to) that both
      // clamp to the same ceiling would otherwise silently collapse.
      if (clampedFrom === clampedTo && from !== to && clampedTo > 0) {
        clampedFrom = clampedTo - 1
      }
      const selection = TextSelection.create(view.state.doc, clampedFrom, clampedTo)
      view.dispatch(view.state.tr.setSelection(selection))
    },
    async destroy() {
      root.removeEventListener('keyup', checkSlashTrigger)
      root.removeEventListener('mouseup', checkSelectionFormat)
      root.removeEventListener('keyup', checkSelectionFormat)
      await editor.destroy()
    },
  }
}
