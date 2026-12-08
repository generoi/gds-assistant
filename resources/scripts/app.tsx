import {
  Suspense,
  lazy,
  useCallback,
  useEffect,
  useRef,
  useState,
} from "@wordpress/element";

// Truly lazy-load the entire chat runtime + UI subtree (@assistant-ui/react,
// streamdown, Thread, Messages, Composer, SidePanels, ToolCallFallback, voice).
// While the chat panel has never been opened on this page, admin-chat.js only
// mounts the tiny floating ✦ trigger button + Cmd+K listener.
const AssistantShell = lazy(() =>
  import("./components/assistant-shell").then((m) => ({
    default: m.AssistantShell,
  })),
);

const OPEN_KEY = "gds-assistant-open";
const RESUME_KEY = "gds-assistant-resume";

function readInitialResume(): string | null {
  try {
    const uuid = localStorage.getItem(RESUME_KEY);
    if (uuid) {
      localStorage.removeItem(RESUME_KEY);
      return uuid;
    }
  } catch {
    // Ignore storage failures.
  }
  return null;
}

function readInitialOpen(hasResume: boolean): boolean {
  if (hasResume) {
    return true;
  }
  try {
    return localStorage.getItem(OPEN_KEY) === "1";
  } catch {
    return false;
  }
}

export function App(): JSX.Element {
  const [resumeUuid, setResumeUuid] = useState<string | null>(() =>
    readInitialResume(),
  );
  const [isOpen, setIsOpen] = useState<boolean>(() =>
    readInitialOpen(!!resumeUuid),
  );
  const [hasOpened, setHasOpened] = useState<boolean>(() => isOpen);
  const queuedMessagesRef = useRef<string[]>([]);

  const handleOpenChange = useCallback((nextOpen: boolean) => {
    setIsOpen(nextOpen);
    if (nextOpen) {
      setHasOpened(true);
    }
    try {
      localStorage.setItem(OPEN_KEY, nextOpen ? "1" : "0");
    } catch {
      // Ignore storage failures (private mode, quota).
    }
  }, []);

  const handleResumeHandled = useCallback(() => {
    setResumeUuid(null);
  }, []);

  // Keyboard shortcut (Cmd/Ctrl+K) and cross-component events (resume,
  // openChat, sendChatMessage from block-toolbar-actions / write-at-cursor).
  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setHasOpened(true);
        setIsOpen((prev) => {
          const next = !prev;
          try {
            localStorage.setItem(OPEN_KEY, next ? "1" : "0");
          } catch {
            // noop
          }
          return next;
        });
      }
    };

    const onResume = (e: Event) => {
      // Clear localStorage resume token so a subsequent page reload doesn't
      // re-resume the same conversation.
      try {
        localStorage.removeItem(RESUME_KEY);
      } catch {
        // noop
      }
      const detail = (e as CustomEvent<{ uuid?: string }>).detail;
      if (detail?.uuid) {
        setResumeUuid(detail.uuid);
      }
      // Explicitly open (never toggle closed if already open).
      handleOpenChange(true);
    };

    window.addEventListener("gds-assistant-resume", onResume);
    document.addEventListener("keydown", onKeyDown);

    // Register lightweight openChat / sendChatMessage stubs until
    // AssistantShell mounts and attaches the live runtime handler.
    window.gdsAssistant = window.gdsAssistant || {};
    window.gdsAssistant.openChat = () => {
      handleOpenChange(true);
    };
    const stubSend = (text: string) => {
      if (typeof text !== "string" || !text.trim()) {
        return;
      }
      queuedMessagesRef.current.push(text);
      handleOpenChange(true);
    };
    if (!window.gdsAssistant.sendChatMessage) {
      window.gdsAssistant.sendChatMessage = stubSend;
    }

    return () => {
      document.removeEventListener("keydown", onKeyDown);
      window.removeEventListener("gds-assistant-resume", onResume);
      if (window.gdsAssistant?.sendChatMessage === stubSend) {
        delete window.gdsAssistant.sendChatMessage;
      }
    };
  }, [handleOpenChange]);

  const triggerFallback = (
    <button
      type="button"
      className="gds-assistant gds-assistant__trigger"
      onClick={() => handleOpenChange(true)}
      aria-label="Open AI Assistant"
    >
      <span className="gds-assistant__trigger-icon">✦</span>
    </button>
  );

  if (!hasOpened) {
    return triggerFallback;
  }

  return (
    <Suspense fallback={triggerFallback}>
      <AssistantShell
        open={isOpen}
        onOpenChange={handleOpenChange}
        resumeUuid={resumeUuid}
        onResumeHandled={handleResumeHandled}
        queuedMessagesRef={queuedMessagesRef}
      />
    </Suspense>
  );
}
