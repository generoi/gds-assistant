import { AssistantModalPrimitive } from "@assistant-ui/react";
import {
  useState,
  useEffect,
  useCallback,
  useRef,
  useMemo,
} from "@wordpress/element";

import {
  applyPanelPosition,
  clearPanelPosition,
  getStoredPanelPosition,
  getStoredPanelSize,
} from "./panel-geometry";
import { Thread } from "./Thread";
import { UndoContext, type UndoableAction } from "./UndoContext";

/** A single pending tool approval bubbled up from the runtime adapter. */
export interface PendingApproval {
  toolUseId: string;
  toolName?: string;
  input?: unknown;
  /**
   * Optional hostname surfaced for the "Approve & trust" affordance. The
   * runtime adapter normalises empty values to `null` (rather than absent);
   * we accept both so the modal doesn't need its own coercion.
   */
  trustableHost?: string | null;
}

export interface AssistantModalProps {
  /** Controlled open state owned by App/AssistantShell. */
  open: boolean;
  /** Called whenever the modal opens or closes. */
  onOpenChange: (open: boolean) => void;
  /** Start a fresh conversation (clears the current thread state). */
  onNewChat: () => void;
  /** Resume a stored conversation by uuid. */
  onLoadConversation: (uuid: string) => void;
  /** Optional system context prepended to the first message. */
  systemContext?: string;
  /** Notified when the user edits the system context. */
  onSystemContextChange: (ctx: string) => void;
  /**
   * Approve pending tool call(s). When called without args, approves all
   * pending; with `{ trustHost: true }` also trusts the surfaced host.
   */
  onApproveToolCall: (opts?: { trustHost?: boolean }) => void;
  /** Deny pending tool call(s). */
  onDenyToolCall: () => void;
  /** Tool calls awaiting user approval. */
  pendingApprovals: PendingApproval[];
  /** Per-tool-call undoable state, keyed by tool-call id. */
  undoableActions?: Record<string, UndoableAction>;
  /** Issue an undo for the given tool-call + audit-log row id. */
  onUndo: ((toolCallId: string, auditId: number) => void) | null;
  /** Retry a failed tool call. */
  onRetry: ((toolCallId: string) => void) | null;
  /** Tool-call ids currently mid-retry; drives the spinner. */
  retryingIds?: Set<string>;
}

// Floating assistant modal for the WP admin.
// Uses assistant-ui primitives for full control over rendering — see
// AssistantModalProps for the wiring surface.
export function AssistantModal({
  open,
  onOpenChange,
  onNewChat,
  onLoadConversation,
  systemContext,
  onSystemContextChange,
  onApproveToolCall,
  onDenyToolCall,
  pendingApprovals,
  undoableActions,
  onUndo,
  onRetry,
  retryingIds,
}: AssistantModalProps): JSX.Element {
  const undoContextValue = useMemo(
    () => ({
      undoableActions: undoableActions || {},
      onUndo,
      onRetry,
      retryingIds: retryingIds || new Set<string>(),
      // Tool-call cards detect their "approval required" state by id — assistant-ui
      // doesn't surface requires-action status for external-store parts.
      pendingApprovalIds: new Set<string>(
        (pendingApprovals || []).map((p) => p.toolUseId),
      ),
    }),
    [undoableActions, onUndo, onRetry, retryingIds, pendingApprovals],
  );

  const panelRef = useRef<HTMLDivElement | null>(null);
  // Active drag/resize document-listener cleanup so unmounting mid-drag never leaks.
  const activeDragCleanupRef = useRef<(() => void) | null>(null);

  useEffect(() => {
    return () => {
      activeDragCleanupRef.current?.();
      activeDragCleanupRef.current = null;
    };
  }, []);

  // Track moved state in React so the --moved class is part of the
  // className prop — React strips DOM classes that aren't in the prop
  // on re-render, which was wiping our override class mid-drag.
  const [isMoved, setIsMoved] = useState<boolean>(
    () => !!getStoredPanelPosition(),
  );

  const panelClassName = useMemo(
    () =>
      `gds-assistant gds-assistant__panel${
        isMoved ? " gds-assistant__panel--moved" : ""
      }`,
    [isMoved],
  );

  // Callback ref: fires every time the panel element mounts (the modal
  // uses a portal + may unmount on close, so a plain useEffect only runs
  // once). Applies the stored size + position whenever a new panel node
  // appears.
  const setPanelRef = useCallback((node: HTMLDivElement | null) => {
    panelRef.current = node;
    if (!node) {
      return;
    }
    const size = getStoredPanelSize();
    if (size) {
      node.style.width = `${size.width}px`;
      node.style.height = `${size.height}px`;
    }
    const pos = getStoredPanelPosition();
    if (pos) {
      // applyPanelPosition sets CSS vars AND tags the wrapper — critical
      // because without the wrapper tag its transform forwards the
      // position: fixed panel off-screen on page reload.
      applyPanelPosition(node, pos.top, pos.left);
    }
  }, []);

  // Drag the panel around by its header. Starts a drag only on empty
  // header space — clicks on buttons inside the header still work
  // normally because they stop propagation naturally.
  const onHeaderMouseDown = useCallback(
    (e: React.MouseEvent<HTMLDivElement>) => {
      if (e.button !== 0) {
        return;
      }
      const target = e.target as HTMLElement;
      if (target.closest("button, input, textarea, select, a")) {
        return;
      }

      e.preventDefault();
      const panel = panelRef.current;
      if (!panel) {
        return;
      }

      // Snapshot initial rect + mouse pos, THEN lock our positioning
      // immediately so the panel stays put during the drag (no jump).
      const rect = panel.getBoundingClientRect();
      const startTop = rect.top;
      const startLeft = rect.left;
      const startX = e.clientX;
      const startY = e.clientY;

      // Pin the panel at its current visual location. Flip React state so
      // the --moved class is rendered via the className prop (React would
      // strip a DOM-only class on next render).
      setIsMoved(true);
      applyPanelPosition(panel, startTop, startLeft);

      const clamp = (top: number, left: number) => ({
        top: Math.max(0, Math.min(window.innerHeight - 40, top)),
        left: Math.max(0, Math.min(window.innerWidth - 40, left)),
      });

      const onMove = (ev: MouseEvent) => {
        const dx = ev.clientX - startX;
        const dy = ev.clientY - startY;
        const { top, left } = clamp(startTop + dy, startLeft + dx);
        applyPanelPosition(panel, top, left);
      };
      const cleanup = () => {
        document.removeEventListener("mousemove", onMove);
        document.removeEventListener("mouseup", onUp);
        if (activeDragCleanupRef.current === cleanup) {
          activeDragCleanupRef.current = null;
        }
      };
      const onUp = () => {
        cleanup();
        try {
          const r = panel.getBoundingClientRect();
          localStorage.setItem(
            "gds-assistant-panel-position",
            JSON.stringify({ top: r.top, left: r.left }),
          );
        } catch {
          // noop
        }
      };
      activeDragCleanupRef.current?.();
      activeDragCleanupRef.current = cleanup;
      document.addEventListener("mousemove", onMove);
      document.addEventListener("mouseup", onUp);
    },
    [],
  );

  // Reset position/size to defaults (clears both localStorage keys and
  // inline styles). Exposed via a button in the header context menu or
  // can be called from console.
  const resetPanelPosition = useCallback(() => {
    try {
      localStorage.removeItem("gds-assistant-panel-position");
      localStorage.removeItem("gds-assistant-panel-size");
    } catch {
      // noop
    }
    setIsMoved(false);
    const panel = panelRef.current;
    if (panel) {
      clearPanelPosition(panel);
      panel.style.width = "";
      panel.style.height = "";
    }
  }, []);

  // Resize handle drag logic. The handle sits in the TOP-LEFT corner of
  // the panel — when anchored bottom-right, growing width/height expands
  // up/left naturally; when moved (anchored top-left), shift top/left by
  // the delta so the bottom-right corner stays pinned in place.
  const onResizeStart = useCallback(
    (e: React.MouseEvent<HTMLDivElement>) => {
      e.preventDefault();
      const panel = panelRef.current;
      if (!panel) {
        return;
      }
      const startX = e.clientX;
      const startY = e.clientY;
      const rect = panel.getBoundingClientRect();
      const startW = rect.width;
      const startH = rect.height;
      const startTop = rect.top;
      const startLeft = rect.left;
      const moved = isMoved;

      const onMove = (ev: MouseEvent) => {
        const dx = startX - ev.clientX;
        const dy = startY - ev.clientY;
        const maxW = window.innerWidth - 48;
        const maxH = window.innerHeight - 120;
        const w = Math.max(320, Math.min(maxW, startW + dx));
        const h = Math.max(400, Math.min(maxH, startH + dy));
        panel.style.width = `${w}px`;
        panel.style.height = `${h}px`;
        if (moved) {
          const nextTop = Math.max(0, startTop - (h - startH));
          const nextLeft = Math.max(0, startLeft - (w - startW));
          applyPanelPosition(panel, nextTop, nextLeft);
        }
      };
      const cleanup = () => {
        document.removeEventListener("mousemove", onMove);
        document.removeEventListener("mouseup", onUp);
        if (activeDragCleanupRef.current === cleanup) {
          activeDragCleanupRef.current = null;
        }
      };
      const onUp = () => {
        cleanup();
        try {
          localStorage.setItem(
            "gds-assistant-panel-size",
            JSON.stringify({
              width: panel.offsetWidth,
              height: panel.offsetHeight,
            }),
          );
          if (moved) {
            const r = panel.getBoundingClientRect();
            localStorage.setItem(
              "gds-assistant-panel-position",
              JSON.stringify({ top: r.top, left: r.left }),
            );
          }
        } catch {
          // Private browsing etc. — non-fatal.
        }
      };
      activeDragCleanupRef.current?.();
      activeDragCleanupRef.current = cleanup;
      document.addEventListener("mousemove", onMove);
      document.addEventListener("mouseup", onUp);
    },
    [isMoved],
  );

  return (
    <AssistantModalPrimitive.Root open={open} onOpenChange={onOpenChange}>
      <AssistantModalPrimitive.Trigger className="gds-assistant gds-assistant__trigger">
        <span className="gds-assistant__trigger-icon">✦</span>
      </AssistantModalPrimitive.Trigger>

      <AssistantModalPrimitive.Content
        ref={setPanelRef}
        className={panelClassName}
        sideOffset={16}
      >
        {/* Resize is a mouse-only affordance for a pure-layout element; the
            panel has dedicated keyboard-reachable size controls in the
            header actions, so the static-interaction warning doesn't apply. */}
        {/* eslint-disable-next-line jsx-a11y/no-static-element-interactions */}
        <div
          className="gds-assistant__resize-handle"
          onMouseDown={onResizeStart}
          title="Drag to resize"
          aria-label="Resize chat panel"
        />
        <UndoContext.Provider value={undoContextValue}>
          <Thread
            onNewChat={onNewChat}
            onLoadConversation={onLoadConversation}
            systemContext={systemContext}
            onSystemContextChange={onSystemContextChange}
            onApproveToolCall={onApproveToolCall}
            onDenyToolCall={onDenyToolCall}
            pendingApprovals={pendingApprovals}
            onHeaderMouseDown={onHeaderMouseDown}
            resetPanelPosition={resetPanelPosition}
            onClose={() => onOpenChange(false)}
          />
        </UndoContext.Provider>
      </AssistantModalPrimitive.Content>
    </AssistantModalPrimitive.Root>
  );
}
