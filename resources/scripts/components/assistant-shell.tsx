import { AssistantRuntimeProvider } from "@assistant-ui/react";
import { useCallback, useEffect, useRef, useState } from "@wordpress/element";

import {
  getPersistedConversationId,
  newChat,
  setSystemContext,
  useAssistantRuntime,
} from "../hooks/use-runtime-adapter";
import { AssistantModal } from "./assistant-modal";

export interface AssistantShellProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Conversation UUID requested via resume before or after mount. */
  resumeUuid: string | null;
  onResumeHandled: () => void;
  /** Messages queued via window.gdsAssistant.sendChatMessage before mount. */
  queuedMessagesRef: React.MutableRefObject<string[]>;
}

const OPEN_KEY = "gds-assistant-open";

export function AssistantShell({
  open,
  onOpenChange,
  resumeUuid,
  onResumeHandled,
  queuedMessagesRef,
}: AssistantShellProps): JSX.Element {
  const {
    runtime,
    loadConversation,
    approveToolCall,
    denyToolCall,
    pendingApprovals,
    undoableActions,
    undoAction,
    retryToolCall,
    retryingIds,
  } = useAssistantRuntime();
  const [context, setContext] = useState("");
  const initializedRef = useRef(false);

  const handleNewChat = useCallback(() => {
    newChat();
    loadConversation("");
  }, [loadConversation]);

  const handleContextChange = useCallback((val: string) => {
    setContext(val);
    setSystemContext(val);
  }, []);

  // On initial mount, restore either an explicit resume request OR the active
  // conversation left open from the previous wp-admin page — never both.
  useEffect(() => {
    if (initializedRef.current) {
      return;
    }
    initializedRef.current = true;

    if (resumeUuid) {
      loadConversation(resumeUuid);
      onResumeHandled();
      return;
    }

    try {
      if (localStorage.getItem(OPEN_KEY) === "1") {
        const activeUuid = getPersistedConversationId();
        if (activeUuid) {
          loadConversation(activeUuid);
        }
      }
    } catch {
      // Ignore storage failures.
    }
  }, [loadConversation, resumeUuid, onResumeHandled]);

  // Handle subsequent resume requests while already mounted.
  useEffect(() => {
    if (!initializedRef.current || !resumeUuid) {
      return;
    }
    loadConversation(resumeUuid);
    onResumeHandled();
  }, [resumeUuid, loadConversation, onResumeHandled]);

  // Flush any messages queued before this lazy chunk mounted.
  useEffect(() => {
    const queued = queuedMessagesRef.current;
    if (!queued.length) {
      return;
    }
    const toSend = queued.splice(0, queued.length);
    for (const msg of toSend) {
      window.gdsAssistant?.sendChatMessage?.(msg);
    }
  }, [queuedMessagesRef]);

  return (
    <AssistantRuntimeProvider runtime={runtime}>
      <AssistantModal
        open={open}
        onOpenChange={onOpenChange}
        onNewChat={handleNewChat}
        onLoadConversation={loadConversation}
        systemContext={context}
        onSystemContextChange={handleContextChange}
        onApproveToolCall={approveToolCall}
        onDenyToolCall={denyToolCall}
        pendingApprovals={pendingApprovals}
        undoableActions={undoableActions}
        onUndo={undoAction}
        onRetry={retryToolCall}
        retryingIds={retryingIds}
      />
    </AssistantRuntimeProvider>
  );
}
