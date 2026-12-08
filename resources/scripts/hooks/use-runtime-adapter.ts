import { useExternalStoreRuntime } from "@assistant-ui/react";
import {
  useState,
  useRef,
  useCallback,
  useEffect,
  useMemo,
} from "@wordpress/element";
import { getEditorContext, executeClientTool } from "../editor/editor-bridge";
import { formatBlockIssues } from "../editor/block-validation";
import {
  buildValidationFollowUp,
  validateSavedPost,
  writtenPostIds,
} from "../editor/post-write-validation";
import { parseSSE } from "./parse-sse";
import type {
  SessionUsageSnapshot,
  UiContentPart,
  UiImagePart,
  UiMessage,
  UiTextPart,
  UiToolCallPart,
  WireContentBlock,
  WireMessage,
} from "../types/runtime";

// ── Globals + session state ────────────────────────────────
// `window.gdsAssistant` shape lives in `types/globals.d.ts` so every module
// sees the same merged declaration.

let currentConversationId: string | null = null;
let currentModel: string = localStorage.getItem("gds-assistant-model") || "";
let currentMaxTokens =
  parseInt(localStorage.getItem("gds-assistant-max-tokens") || "0", 10) || 0;
let currentSystemContext = "";

// Cap consecutive client-tool resumes (each is its own request, so the
// server's per-request iteration limit doesn't bound the chain). Stops a model
// that keeps calling editor tools without converging.
const MAX_CLIENT_TOOL_ROUNDTRIPS = 12;

// Post-write block validation (see editor/post-write-validation). Tool names
// by tool_use_id, so a result that arrives in a later stream (after an
// approval) can still be matched to its ability.
const toolNameById = new Map<string, string>();
// Posts written by server abilities since the last check → the tool calls
// that wrote them (their cards get the issues as warnings).
const postsToValidate = new Map<number, Set<string>>();
// Issues last reported per post: an unchanged list isn't re-sent, so a model
// that can't fix a block (or leaves pre-existing ones alone) doesn't loop.
const lastReportedIssues = new Map<number, string>();
// Automatic "fix these blocks" follow-ups allowed per user message.
const MAX_VALIDATION_ROUNDS = 2;

// Persist the active conversation across full-page wp-admin navigations so the
// chat can reopen on the same thread. Cleared by newChat().
const ACTIVE_CONVERSATION_KEY = "gds-assistant-active-conversation";

function persistConversationId(id: string | null): void {
  try {
    if (id) {
      localStorage.setItem(ACTIVE_CONVERSATION_KEY, id);
    } else {
      localStorage.removeItem(ACTIVE_CONVERSATION_KEY);
    }
  } catch {
    // Ignore storage failures (private mode, quota).
  }
}

export function getPersistedConversationId(): string | null {
  try {
    return localStorage.getItem(ACTIVE_CONVERSATION_KEY) || null;
  } catch {
    return null;
  }
}

// Stable, unique ids for messages so assistant-ui keys them consistently
// (prevents remounts on unrelated re-renders) and so a streaming turn can own
// its message by id rather than by position.
let messageIdSeq = 0;
function nextMessageId(): string {
  messageIdSeq += 1;
  return `gds-msg-${Date.now().toString(36)}-${messageIdSeq.toString(36)}`;
}

interface SessionUsageState extends SessionUsageSnapshot {
  listeners: Set<(snapshot: SessionUsageSnapshot) => void>;
}

const sessionUsage: SessionUsageState = {
  inputTokens: 0,
  outputTokens: 0,
  cost: 0,
  listeners: new Set(),
};

// What the assistant is doing right now, so the indicator can say more than
// "•••". Updated as SSE events arrive and while client tools run.
const runStatus: {
  text: string;
  listeners: Set<(text: string) => void>;
} = { text: "", listeners: new Set() };

function setRunStatus(text: string): void {
  if (runStatus.text === text) {
    return;
  }
  runStatus.text = text;
  for (const fn of runStatus.listeners) {
    fn(text);
  }
}

export function onRunStatus(callback: (text: string) => void): () => void {
  runStatus.listeners.add(callback);
  callback(runStatus.text);
  return () => {
    runStatus.listeners.delete(callback);
  };
}

// Human phase label for a tool name (either "editor__x" or "editor/x" form).
function toolStatusLabel(name: string | undefined): string {
  const key = (name || "").replace("/", "__");
  const map: Record<string, string> = {
    editor__read_selection: "Reading the editor",
    editor__replace_blocks: "Editing the document",
    editor__insert_blocks: "Inserting blocks",
    editor__update_block_attributes: "Updating a block",
    editor__update_post: "Updating the post",
    editor__recover_block: "Recovering blocks",
    editor__query_dom: "Inspecting the page",
    editor__focus: "Locating that",
    editor__open_sidebar: "Opening a panel",
  };
  return map[key] || `Running ${(name || "tool").replace("__", "/")}`;
}

// ── Public API ──────────────────────────────────────────────

const modelListeners = new Set<(model: string) => void>();

export function onModelChange(callback: (model: string) => void): () => void {
  modelListeners.add(callback);
  return () => {
    modelListeners.delete(callback);
  };
}

function notifyModelListeners(model: string): void {
  for (const fn of modelListeners) {
    fn(model);
  }
}

export function setModel(model: string): void {
  currentModel = model;
  try {
    localStorage.setItem("gds-assistant-model", model);
  } catch {
    // ignore
  }
  notifyModelListeners(model);
}
export function getModel(): string {
  return currentModel;
}
export function setMaxTokens(tokens: number): void {
  currentMaxTokens = tokens;
  localStorage.setItem("gds-assistant-max-tokens", String(tokens));
}
export function getMaxTokens(): number {
  return currentMaxTokens;
}

export function setSystemContext(ctx: string): void {
  currentSystemContext = ctx;
}

export function onUsageUpdate(
  callback: (snapshot: SessionUsageSnapshot) => void,
): () => void {
  sessionUsage.listeners.add(callback);
  callback({
    inputTokens: sessionUsage.inputTokens,
    outputTokens: sessionUsage.outputTokens,
    cost: sessionUsage.cost,
  });
  return () => {
    sessionUsage.listeners.delete(callback);
  };
}

/**
 * Emit usage update with cache-aware cost calculation.
 *
 * pricing array: [input, output, cache_read, cache_write] — all $/M tokens.
 * All providers now emit unified fields: input_tokens (total),
 * cache_read_tokens (subset), cache_write_tokens (subset).
 * @param input
 * @param output
 * @param cacheRead
 * @param cacheWrite
 */
function emitUsage(
  input: number,
  output: number,
  cacheRead = 0,
  cacheWrite = 0,
): void {
  sessionUsage.inputTokens += input;
  sessionUsage.outputTokens += output;

  // pricing: [input, output, cache_read, cache_write]
  // cache_read/cache_write default to input price when not specified.
  const pricing = window.gdsAssistant?.modelPricing?.[currentModel] || [3, 15];
  const inputPrice = pricing[0]!;
  const outputPrice = pricing[1]!;
  const cacheReadPrice = pricing[2] ?? inputPrice;
  const cacheWritePrice = pricing[3] ?? inputPrice;

  const uncached = Math.max(0, input - cacheRead - cacheWrite);
  const costDelta =
    (uncached / 1_000_000) * inputPrice +
    (cacheRead / 1_000_000) * cacheReadPrice +
    (cacheWrite / 1_000_000) * cacheWritePrice +
    (output / 1_000_000) * outputPrice;

  sessionUsage.cost += costDelta;
  for (const fn of sessionUsage.listeners) {
    fn({
      inputTokens: sessionUsage.inputTokens,
      outputTokens: sessionUsage.outputTokens,
      cost: sessionUsage.cost,
    });
  }
}

export function newChat(): void {
  currentConversationId = null;
  persistConversationId(null);
  postsToValidate.clear();
  lastReportedIssues.clear();
  sessionUsage.inputTokens = 0;
  sessionUsage.outputTokens = 0;
  sessionUsage.cost = 0;
  for (const fn of sessionUsage.listeners) {
    fn({ inputTokens: 0, outputTokens: 0, cost: 0 });
  }
}

/** A row from the `/conversations` list endpoint (shape unchanged). */
export interface ConversationSummary {
  uuid: string;
  title?: string;
  updated_at?: string;
  [key: string]: unknown;
}

/** Full conversation payload returned by `/conversations/{uuid}`. */
export interface ConversationDetail {
  uuid: string;
  messages?: WireMessage[];
  total_input_tokens?: number;
  total_output_tokens?: number;
  [key: string]: unknown;
}

/**
 * Fetch wrapper that automatically refreshes an expired WP REST cookie nonce
 * (HTTP 403 `rest_cookie_invalid_nonce`) via admin-ajax and retries once.
 * @param url
 * @param init
 */
async function refreshWpRestNonce(): Promise<string | null> {
  try {
    const ajaxUrl =
      (window as unknown as { ajaxurl?: string }).ajaxurl ||
      "/wp-admin/admin-ajax.php";
    const res = await fetch(`${ajaxUrl}?action=rest-nonce`, {
      credentials: "same-origin",
    });
    if (!res.ok) {
      return null;
    }
    const fresh = (await res.text()).trim();
    if (fresh && fresh !== "0" && fresh !== "-1") {
      window.gdsAssistant = window.gdsAssistant || {};
      window.gdsAssistant.nonce = fresh;
      return fresh;
    }
  } catch {
    // Non-fatal — fall through with original 403.
  }
  return null;
}

async function fetchWithNonceRefresh(
  url: string,
  init: RequestInit = {},
): Promise<Response> {
  const buildHeaders = (nonce: string): Headers => {
    const h = new Headers(init.headers);
    h.set("X-WP-Nonce", nonce);
    return h;
  };
  const currentNonce = window.gdsAssistant?.nonce || "";
  const response = await fetch(url, {
    ...init,
    headers: buildHeaders(currentNonce),
  });
  if (response.status !== 403) {
    return response;
  }
  // Peek at a clone to see whether WP rejected an expired nonce.
  const bodyText = await response
    .clone()
    .text()
    .catch(() => "");
  if (!bodyText.includes("rest_cookie_invalid_nonce")) {
    return response;
  }
  const freshNonce = await refreshWpRestNonce();
  if (!freshNonce) {
    return response;
  }
  return fetch(url, {
    ...init,
    headers: buildHeaders(freshNonce),
  });
}

/** Fetch conversation list from the REST API. */
export async function fetchConversations(): Promise<ConversationSummary[]> {
  const { restUrl } = window.gdsAssistant || {};
  const response = await fetchWithNonceRefresh(`${restUrl}conversations`);
  if (!response.ok) {
    return [];
  }
  return response.json();
}

/**
 * Fetch a single conversation's messages.
 * @param uuid
 */
export async function fetchConversation(
  uuid: string,
): Promise<ConversationDetail | null> {
  const { restUrl } = window.gdsAssistant || {};
  const response = await fetchWithNonceRefresh(
    `${restUrl}conversations/${uuid}`,
  );
  if (!response.ok) {
    return null;
  }
  return response.json();
}

// ── Runtime hook ────────────────────────────────────────────

/** Attachment shape the composer hands `onNew` (assistant-ui's adapter contract). */
interface ComposerAttachment {
  contentType?: string;
  content?: Array<{ image?: string; mediaId?: number }>;
}

/**
 * Payload `onNew` receives. The first member is what assistant-ui sends from
 * the composer; the others are our own control routes (approval/denial,
 * client-tool result resumes, programmatic retry from a text string).
 */
export interface OnNewMessage {
  content: string | UiContentPart[];
  attachments?: ComposerAttachment[];
  /** Structured approval/denial decision sent via dedicated `tool_approval` REST param. */
  toolApproval?: {
    tool_use_id: string;
    approved: boolean;
    trust_host?: string;
  };
  /** Tool results to resume after browser-side editor tools finish. */
  clientToolResults?: Array<{
    tool_use_id: string;
    result: unknown;
    is_error: boolean;
  }>;
  /** How many client-tool resumes deep we already are. */
  clientToolDepth?: number;
  /** How many block-validation follow-ups deep we already are. */
  validationRound?: number;
}

/** Tool-call awaiting an approval click in the chat UI. */
interface PendingApproval {
  toolUseId: string;
  toolName?: string;
  input?: Record<string, unknown>;
  trustableHost?: string | null;
}

interface UndoableActionState {
  auditId: number;
  label: string;
  undone: boolean;
  pending?: boolean;
  error?: string | null;
  caveats?: string[];
}

/** Public surface returned by {@link useAssistantRuntime}. */
export interface AssistantRuntimeHandle {
  runtime: ReturnType<typeof useExternalStoreRuntime>;
  loadConversation: (uuid: string) => Promise<void>;
  approveToolCall: (options?: { trustHost?: boolean }) => void;
  denyToolCall: () => void;
  pendingApprovals: PendingApproval[];
  undoableActions: Record<string, UndoableActionState>;
  undoAction: (toolCallId: string, auditId: number) => Promise<void>;
  retryToolCall: (toolCallId: string) => Promise<void>;
  retryingIds: Set<string>;
}

/**
 * Creates an ExternalStoreRuntime that we fully control.
 * Messages use structured content parts (text, tool-call, image)
 * so assistant-ui can render them with native components.
 */
export function useAssistantRuntime(): AssistantRuntimeHandle {
  const [messages, setMessages] = useState<UiMessage[]>([]);
  const messagesRef = useRef<UiMessage[]>([]);
  messagesRef.current = messages;
  const [isRunning, setIsRunning] = useState(false);
  // Queue of pending tool approvals. Each entry:
  //   {toolUseId, toolName, input, trustableHost}
  // Kept as state (not ref) so mutations trigger re-renders and the
  // Approve/Deny UI appears/disappears correctly. Ordered by arrival.
  const [pendingApprovals, setPendingApprovals] = useState<PendingApproval[]>(
    [],
  );
  const pendingApprovalsRef = useRef<PendingApproval[]>([]);
  pendingApprovalsRef.current = pendingApprovals;
  // Map of tool_use_id -> { auditId, label, undone, caveats?, error? } for
  // actions the server reported as reversible. Drives the per-tool Undo button.
  const [undoableActions, setUndoableActions] = useState<
    Record<string, UndoableActionState>
  >({});
  const abortRef = useRef<AbortController | null>(null);
  const requestSeqRef = useRef(0);
  const onNewRef = useRef<((m: OnNewMessage) => Promise<void>) | null>(null);

  // Abort any in-flight chat stream when the runtime unmounts.
  useEffect(() => {
    return () => {
      requestSeqRef.current += 1;
      abortRef.current?.abort();
      abortRef.current = null;
    };
  }, []);

  const onNew = useCallback(async (message: OnNewMessage) => {
    // Build content blocks from text + attachments
    const contentBlocks: WireContentBlock[] = [];

    const userText =
      typeof message.content === "string"
        ? message.content
        : message.content
            ?.map((p) => (p.type === "text" ? p.text : ""))
            .join("") || "";

    // Control messages use dedicated structured fields (toolApproval or
    // clientToolResults) — NEVER sniff user text prefixes so skills or pasted
    // prompts cannot spoof approvals.
    const clientToolResults = Array.isArray(message.clientToolResults)
      ? message.clientToolResults
      : null;
    const toolApproval = message.toolApproval || null;
    const isControlMsg = !!toolApproval || !!clientToolResults;

    if (userText && !isControlMsg) {
      contentBlocks.push({ type: "text", text: userText });
    }

    // Process image attachments — prefer URL (uploaded to media library) over base64
    if (message.attachments?.length) {
      for (const attachment of message.attachments) {
        const contentType = attachment.contentType || "";
        if (!contentType.startsWith("image/")) {
          continue;
        }

        const imageContent = attachment.content?.[0];
        if (!imageContent?.image) {
          continue;
        }

        const imageUrl = imageContent.image;
        const mediaId = imageContent.mediaId;

        if (mediaId || !imageUrl.startsWith("data:")) {
          // Uploaded to media library — use URL (saves context tokens)
          contentBlocks.push({
            type: "image",
            source: { type: "url", url: imageUrl },
          });
          if (mediaId) {
            contentBlocks.push({
              type: "text",
              text: `(Uploaded image — attachment ID: ${mediaId})`,
            });
          }
        } else {
          // Fallback: data URL → extract base64
          const match = imageUrl.match(/^data:([^;]+);base64,(.+)$/);
          if (match) {
            contentBlocks.push({
              type: "image",
              source: {
                type: "base64",
                media_type: match[1]!,
                data: match[2]!,
              },
            });
          }
        }
      }
    }

    if (!isControlMsg) {
      const userMsg: UiMessage = {
        id: nextMessageId(),
        role: "user",
        // Wire form goes out the door; the UI converts in `convertMessage`.
        content: contentBlocks as unknown as UiContentPart[],
        timestamp: Date.now(),
      };
      setMessages((prev) => [...prev, userMsg]);
    }

    // Abort any prior active stream before starting a new one so two streams
    // can never interleave into the same thread.
    abortRef.current?.abort();
    const reqSeq = ++requestSeqRef.current;

    setIsRunning(true);
    setRunStatus("Thinking…");
    const controller = new AbortController();
    abortRef.current = controller;
    // When we chain into a client-tool resume, the resume's own send owns the
    // running state — don't let this stream's finally clear it.
    let resuming = false;
    let rafId: number | null = null;

    try {
      const { restUrl } = window.gdsAssistant || {};
      const response = await fetchWithNonceRefresh(`${restUrl}chat`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
        },
        body: JSON.stringify({
          messages: isControlMsg
            ? []
            : [{ role: "user", content: contentBlocks }],
          conversation_id: currentConversationId || "",
          model: currentModel || "",
          max_tokens: currentMaxTokens || undefined,
          system_context: currentSystemContext || undefined,
          // Live block-editor state — enables the editor_* client tools.
          editor_context: getEditorContext(),
          // Structured approval decision (replaces legacy text-prefix control messages).
          tool_approval: toolApproval || undefined,
          // Present only when resuming after browser-executed editor tools.
          client_tool_results: clientToolResults || undefined,
        }),
        signal: controller.signal,
      });

      if (requestSeqRef.current !== reqSeq) {
        return;
      }

      if (!response.ok) {
        const error = await response.text();
        throw new Error(`Chat request failed: ${response.status} ${error}`);
      }

      // Build structured content parts from SSE events.
      // Each agentic turn gets its own assistant message. A "turn" here is
      // one LLM-response cycle: zero-or-more text deltas, zero-or-more tool
      // uses, all their results, then the turn is considered complete when
      // the LLM comes back with NEW text (meaning it's reasoning on the
      // results). We don't flush on every tool_result because the LLM may
      // be running multiple tools in parallel — we'd orphan later results.
      let turnParts: UiContentPart[] = [];
      let currentTextIdx = -1;
      let sawToolResultInTurn = false;
      // Editor tools the server asked the browser to run this stream. Executed
      // after the stream ends, then their results are POSTed back to resume.
      const pendingClientCalls: Array<{
        toolUseId: string;
        toolName: string;
        input: Record<string, unknown>;
      }> = [];
      // An approval is pending: the loop isn't finished, so post-write
      // validation waits for the stream that resolves it.
      let sawApprovalRequest = false;

      const ensureTextPart = (): number => {
        if (currentTextIdx < 0 || turnParts[currentTextIdx]?.type !== "text") {
          currentTextIdx = turnParts.length;
          turnParts.push({ type: "text", text: "" });
        }
        return currentTextIdx;
      };

      // Stable timestamp for the current turn — set when the first event
      // arrives so the embedded timestamp doesn't jitter as deltas stream in.
      let turnTimestamp: number | null = null;
      const touchTurnTimestamp = (): void => {
        if (turnTimestamp === null) {
          turnTimestamp = Date.now();
        }
      };

      // Whether the CURRENT turn already owns a message in `messages`. A fresh
      // stream (notably the follow-up after a tool approval) starts without
      // one, so its first content must PUSH a new message rather than overwrite
      // the previous turn's — otherwise the approval turn's tool-call card gets
      // wiped by the "Done"/result text that follows.
      // We key the turn's message by id (not "the last assistant message" or a
      // mutable flag): setMessages updaters run batched/deferred, so a flag they
      // read would be stale by the time React flushes them.
      let currentTurnMessageId: string | null = null;

      /** Seal the current turn so the next content starts a new message. */
      const flushTurn = (): void => {
        currentTurnMessageId = null;
        turnParts = [];
        currentTextIdx = -1;
        turnTimestamp = null;
      };

      /** Render the current turn's parts into its own assistant message. */
      const updateCurrentTurn = (): void => {
        if (!turnParts.length || requestSeqRef.current !== reqSeq) {
          return;
        }
        touchTurnTimestamp();
        const contentParts = turnParts.map((p) => ({
          ...p,
        })) as UiContentPart[];
        const timestamp = turnTimestamp;
        if (!currentTurnMessageId) {
          currentTurnMessageId = nextMessageId();
        }
        const msgId = currentTurnMessageId;
        setMessages((prev) => {
          const idx = prev.findIndex((m) => m.id === msgId);
          const assistantMessage: UiMessage = {
            id: msgId,
            role: "assistant",
            content: contentParts,
            timestamp:
              (idx >= 0 ? prev[idx]!.timestamp : null) ??
              timestamp ??
              undefined,
          };
          if (idx >= 0) {
            const updated = [...prev];
            updated[idx] = assistantMessage;
            return updated;
          }
          return [...prev, assistantMessage];
        });
      };

      // Coalesce rapid text_delta tokens to at most one React state update per
      // animation frame, while flushing synchronously on structural events.
      const flushScheduledUpdate = (): void => {
        if (rafId !== null) {
          cancelAnimationFrame(rafId);
          rafId = null;
          updateCurrentTurn();
        }
      };
      const scheduleTurnUpdate = (): void => {
        if (rafId !== null) {
          return;
        }
        rafId = requestAnimationFrame(() => {
          rafId = null;
          updateCurrentTurn();
        });
      };

      for await (const event of parseSSE(response.body!)) {
        if (requestSeqRef.current !== reqSeq) {
          break;
        }
        switch (event.type) {
          case "text_delta": {
            // If we saw tool results and now text is coming in, the LLM is
            // starting a new reasoning round. Flush the previous turn so the
            // next message is fresh.
            if (sawToolResultInTurn) {
              flushScheduledUpdate();
              flushTurn();
              sawToolResultInTurn = false;
            }
            // Text is streaming in and visible — the dots alone now mean
            // "responding", so drop the phase label.
            setRunStatus("");
            const idx = ensureTextPart();
            (turnParts[idx] as UiTextPart).text += event.data.text;
            scheduleTurnUpdate();
            break;
          }

          case "tool_use_start": {
            flushScheduledUpdate();
            // If the previous round already produced results and the LLM is
            // now invoking another tool (even without text in between), flush
            // so the new round is its own assistant message.
            if (sawToolResultInTurn) {
              flushTurn();
              sawToolResultInTurn = false;
            }
            const toolLabel = event.data.name?.replace("__", "/") || "unknown";
            const toolId = event.data.id || "";
            if (toolId) {
              toolNameById.set(toolId, toolLabel);
            }
            setRunStatus(toolStatusLabel(event.data.name));
            // Emit a real tool-call content part — assistant-ui renders it via
            // the ToolCallUI component (ToolCallFallback), which shows running/
            // done/error state and (when undoable) an Undo button.
            turnParts.push({
              type: "tool-call",
              toolCallId: toolId,
              toolName: toolLabel,
              args:
                event.data.input && typeof event.data.input === "object"
                  ? event.data.input
                  : {},
            });
            // Any text after this tool starts a fresh text part.
            currentTextIdx = -1;
            updateCurrentTurn();
            break;
          }

          case "tool_result": {
            flushScheduledUpdate();
            const toolId = event.data.tool_use_id || "";

            // Queue posts a content-writing ability saved for validation.
            if (toolId && !event.data.is_error) {
              for (const postId of writtenPostIds(
                toolNameById.get(toolId) || "",
                event.data.result,
              )) {
                const ids = postsToValidate.get(postId) || new Set<string>();
                ids.add(toolId);
                postsToValidate.set(postId, ids);
              }
            }

            // Attach the result to the matching tool-call part so it flips
            // from "Running" to Done/Error. Match the first part that's still
            // unfilled, so when a model reuses one id across calls each result
            // lands on its own card rather than all stacking on the first.
            const tc = toolId
              ? turnParts.find(
                  (p): p is UiToolCallPart =>
                    p.type === "tool-call" &&
                    p.toolCallId === toolId &&
                    p.result === undefined,
                ) ?? null
              : null;
            if (tc) {
              tc.result = event.data.result ?? {};
              tc.isError = !!event.data.is_error;
            } else if (toolId) {
              // Approval flow: the tool-call card lives in an earlier, already
              // rendered message (the approval turn), not this fresh turn.
              // Keep `patched` inside the updater so React StrictMode double
              // invocation never sees stale closure state.
              setMessages((prev) => {
                let patched = false;
                return prev.map((m) => {
                  if (
                    patched ||
                    m.role !== "assistant" ||
                    !Array.isArray(m.content)
                  ) {
                    return m;
                  }
                  let changed = false;
                  const content = m.content.map((p) => {
                    if (
                      !patched &&
                      p.type === "tool-call" &&
                      p.toolCallId === toolId &&
                      p.result === undefined
                    ) {
                      patched = true;
                      changed = true;
                      return {
                        ...p,
                        result: event.data.result ?? {},
                        isError: !!event.data.is_error,
                      };
                    }
                    return p;
                  });
                  return changed ? { ...m, content } : m;
                });
              });
            }

            // Record undo info (keyed by tool id) so ToolCallFallback can show
            // an Undo button. Only present when the action is reversible.
            if (event.data.undoable && event.data.audit_id && toolId) {
              const auditId = event.data.audit_id;
              const undoLabel = event.data.undo_label || "Undo this action";
              setUndoableActions((prev) => ({
                ...prev,
                [toolId]: {
                  auditId,
                  label: undoLabel,
                  undone: false,
                },
              }));
            }

            // Drop this tool from the pending-approval queue if it was
            // there (server resolves pending stubs into real results).
            if (toolId) {
              setPendingApprovals((q) =>
                q.filter((p) => p.toolUseId !== toolId),
              );
            }
            // Only advance the current turn when the result belonged to THIS
            // turn. In the approval flow the result patched an earlier message,
            // so touching the current (empty) turn would render a stray bubble.
            if (tc) {
              // Don't flush here — the LLM may be running multiple tools in
              // parallel. Flush only when the LLM continues with new text
              // (handled in `text_delta`) or when the whole response ends.
              sawToolResultInTurn = true;
              updateCurrentTurn();
            }
            break;
          }

          case "tool_approval_required": {
            flushScheduledUpdate();
            const toolLabel =
              event.data.tool_name?.replace("__", "/") || "unknown";
            const toolId = event.data.tool_use_id || "";
            sawApprovalRequest = true;
            if (toolId) {
              toolNameById.set(toolId, toolLabel);
            }
            // The provider already emitted tool_use_start for this tool, so a
            // card usually exists — approval just flags it (via pendingApprovals
            // → context). Only mint a card if one isn't there yet; pushing a
            // second would leave a duplicate stuck on "Running" after approval.
            const existingCard =
              toolId &&
              turnParts.find(
                (p): p is UiToolCallPart =>
                  p.type === "tool-call" && p.toolCallId === toolId,
              );
            const approvalInput =
              event.data.input && typeof event.data.input === "object"
                ? event.data.input
                : {};
            if (!existingCard) {
              turnParts.push({
                type: "tool-call",
                toolCallId: toolId,
                toolName: toolLabel,
                args: approvalInput,
              });
              currentTextIdx = -1;
              updateCurrentTurn();
            } else if (Object.keys(approvalInput).length > 0) {
              // tool_use_start may have carried empty input — fill the real args.
              existingCard.args = approvalInput;
              updateCurrentTurn();
            }
            // Enqueue unless we already have this id (dedupe on resurface).
            setPendingApprovals((q) => {
              if (q.some((p) => p.toolUseId === toolId)) {
                return q;
              }
              return [
                ...q,
                {
                  toolUseId: toolId,
                  toolName: event.data.tool_name,
                  input: event.data.input,
                  trustableHost: event.data.trustable_host || null,
                },
              ];
            });
            break;
          }

          case "ask_user": {
            flushScheduledUpdate();
            const idx = ensureTextPart();
            const textPart = turnParts[idx] as UiTextPart;
            textPart.text += `\n\n> **${event.data.question || "Confirm?"}**\n`;
            if (event.data.options?.length) {
              textPart.text += event.data.options
                .map((o) => `> - ${o}`)
                .join("\n");
            }
            textPart.text += "\n\n_Reply below to continue._\n";
            updateCurrentTurn();
            break;
          }

          case "error": {
            flushScheduledUpdate();
            const idx = ensureTextPart();
            (
              turnParts[idx] as UiTextPart
            ).text += `\n\n**Error:** ${event.data.message}\n`;
            updateCurrentTurn();
            break;
          }

          case "conversation_start":
            if (event.data.conversation_id) {
              currentConversationId = event.data.conversation_id;
              persistConversationId(currentConversationId);
            }
            if (event.data.model) {
              currentModel = event.data.model;
              notifyModelListeners(currentModel);
            }
            break;

          case "usage":
            emitUsage(
              event.data.input_tokens || 0,
              event.data.output_tokens || 0,
              event.data.cache_read_tokens || 0,
              event.data.cache_write_tokens || 0,
            );
            break;

          case "client_tool_call":
            // The server wants the browser to run an editor tool. The matching
            // tool-call card already exists (from tool_use_start); just queue
            // the op — we execute after the stream ends and POST results back.
            if (event.data.tool_use_id) {
              pendingClientCalls.push({
                toolUseId: event.data.tool_use_id,
                toolName: event.data.tool_name,
                input: event.data.input || {},
              });
            }
            break;

          case "message_stop":
            flushScheduledUpdate();
            break;
        }
      }

      // Ensure any final rAF-coalesced text_delta is rendered before resuming/finishing.
      flushScheduledUpdate();

      if (requestSeqRef.current !== reqSeq) {
        return;
      }

      // Run any editor tools the server delegated, then resume the loop by
      // POSTing their results (mirrors the human-approval round-trip). Each
      // resume is a fresh request, so cap the chain — otherwise a model that
      // keeps calling editor tools without finishing loops indefinitely.
      if (pendingClientCalls.length) {
        const depth = (message.clientToolDepth || 0) + 1;
        if (depth > MAX_CLIENT_TOOL_ROUNDTRIPS) {
          setMessages((prev) => [
            ...prev,
            {
              id: nextMessageId(),
              role: "assistant",
              content: [
                {
                  type: "text",
                  text: "⚠ Stopped: too many editor actions in a row without finishing. Please refine the request or select the block to edit.",
                },
              ],
              timestamp: Date.now(),
            },
          ]);
        } else {
          const results = [];
          for (const call of pendingClientCalls) {
            setRunStatus(toolStatusLabel(call.toolName));
            const result = await executeClientTool(call.toolName, call.input);
            results.push({
              tool_use_id: call.toolUseId,
              result,
              is_error: !!(result && result.error),
            });
          }
          resuming = true;
          await onNewRef.current?.({
            content: "__client_result__",
            clientToolResults: results,
            clientToolDepth: depth,
            validationRound: message.validationRound,
          });
        }
      } else if (!sawApprovalRequest && postsToValidate.size) {
        // The loop finished: check what server abilities saved against the
        // editor's block registry and, if blocks are invalid, ask the model
        // to fix them in a follow-up turn.
        setRunStatus("Checking blocks…");
        const round = message.validationRound || 0;
        const followUp = await validateWrittenPosts(
          round < MAX_VALIDATION_ROUNDS,
          (toolIds, lines) =>
            setMessages((prev) => attachToolWarnings(prev, toolIds, lines)),
        );
        if (followUp) {
          resuming = true;
          await onNewRef.current?.({
            content: followUp,
            validationRound: round + 1,
          });
        }
      }
    } catch (err) {
      if (
        (err as Error).name !== "AbortError" &&
        requestSeqRef.current === reqSeq
      ) {
        setMessages((prev) => [
          ...prev,
          {
            id: nextMessageId(),
            role: "assistant",
            content: [
              { type: "text", text: `**Error:** ${(err as Error).message}` },
            ],
          },
        ]);
      }
    } finally {
      if (rafId !== null) {
        cancelAnimationFrame(rafId);
        rafId = null;
      }
      // If we handed off to a client-tool resume or another request superseded
      // this one, let that request manage running state + abort controller.
      if (!resuming && requestSeqRef.current === reqSeq) {
        setIsRunning(false);
        setRunStatus("");
        abortRef.current = null;
      }
    }
  }, []);

  const onCancel = useCallback(async () => {
    abortRef.current?.abort();
  }, []);

  /** Load an old conversation's messages into the UI. */
  const loadConversation = useCallback(async (uuid: string): Promise<void> => {
    // Abort any in-flight stream and invalidate stale responses.
    const reqSeq = ++requestSeqRef.current;
    abortRef.current?.abort();
    abortRef.current = null;
    setIsRunning(false);
    setRunStatus("");
    setPendingApprovals([]);
    setUndoableActions({});
    postsToValidate.clear();
    lastReportedIssues.clear();

    currentConversationId = uuid || null;
    persistConversationId(uuid || null);

    if (!uuid) {
      setMessages([]);
      return;
    }

    const conv = await fetchConversation(uuid);
    if (requestSeqRef.current !== reqSeq) {
      return;
    }
    if (!conv?.messages?.length) {
      // The conversation is gone (e.g. deleted) — drop the stale pointer so we
      // don't keep trying to restore it on future page loads.
      currentConversationId = null;
      persistConversationId(null);
      setMessages([]);
      return;
    }

    // Restore token usage
    sessionUsage.inputTokens = Number(conv.total_input_tokens) || 0;
    sessionUsage.outputTokens = Number(conv.total_output_tokens) || 0;
    const pricing = window.gdsAssistant?.modelPricing?.[currentModel] || [
      3, 15,
    ];
    sessionUsage.cost =
      (sessionUsage.inputTokens / 1_000_000) * pricing[0]! +
      (sessionUsage.outputTokens / 1_000_000) * pricing[1]!;
    for (const fn of sessionUsage.listeners) {
      fn({
        inputTokens: sessionUsage.inputTokens,
        outputTokens: sessionUsage.outputTokens,
        cost: sessionUsage.cost,
      });
    }

    // Build a map of tool_use_id → parsed result (parse BEFORE any display
    // truncation so JSON > 800 chars isn't corrupted into broken strings).
    const toolResultMap: Record<
      string,
      { result: string | Record<string, unknown>; isError: boolean }
    > = {};
    for (const m of conv.messages) {
      if (m.role !== "user" || !Array.isArray(m.content)) {
        continue;
      }
      for (const block of m.content) {
        if (block.type === "tool_result" && block.tool_use_id) {
          const raw =
            typeof block.content === "string"
              ? block.content
              : JSON.stringify(block.content ?? "");
          let parsed: string | Record<string, unknown>;
          if (!raw) {
            parsed = {};
          } else {
            try {
              const decoded = JSON.parse(raw);
              if (
                decoded &&
                typeof decoded === "object" &&
                !Array.isArray(decoded)
              ) {
                parsed = decoded as Record<string, unknown>;
              } else if (typeof decoded === "string") {
                parsed =
                  decoded.length > 4000
                    ? `${decoded.slice(0, 4000)}…`
                    : decoded;
              } else {
                parsed = { result: decoded };
              }
            } catch {
              parsed = raw.length > 4000 ? `${raw.slice(0, 4000)}…` : raw;
            }
          }
          toolResultMap[block.tool_use_id] = {
            result: parsed,
            isError: !!(block as { is_error?: boolean }).is_error,
          };
        }
      }
    }

    // Convert stored messages to structured UI format (preserving user images).
    const uiMessages = conv.messages
      .filter((m) => m.role === "user" || m.role === "assistant")
      .reduce<UiMessage[]>((acc, m) => {
        if (m.role === "user") {
          const userParts: UiContentPart[] = [];
          if (typeof m.content === "string") {
            if (m.content) {
              userParts.push({ type: "text", text: m.content });
            }
          } else if (Array.isArray(m.content)) {
            for (const block of m.content) {
              if (block.type === "text" && block.text) {
                userParts.push({ type: "text", text: block.text });
              } else if (block.type === "image") {
                userParts.push(block as unknown as UiContentPart);
              }
            }
          }
          if (!userParts.length) {
            return acc;
          }
          acc.push({
            id: nextMessageId(),
            role: "user",
            content: userParts,
            timestamp: m.ts || undefined,
          });
          return acc;
        }

        // Assistant: build structured parts from stored content.
        const parts: UiContentPart[] = [];
        let blocks: WireContentBlock[];
        if (typeof m.content === "string") {
          blocks = [{ type: "text", text: m.content }];
        } else if (Array.isArray(m.content)) {
          blocks = m.content;
        } else {
          blocks = [];
        }

        for (const block of blocks) {
          if (block.type === "text" && block.text) {
            parts.push({ type: "text", text: block.text });
          } else if (block.type === "tool_use") {
            const entry = toolResultMap[block.id];
            parts.push({
              type: "tool-call",
              toolCallId: block.id,
              toolName: (block.name || "").replace("__", "/"),
              args: block.input || {},
              result: entry ? entry.result : {},
              isError: entry?.isError || false,
            });
          }
        }

        if (!parts.length) {
          return acc;
        }

        acc.push({
          id: nextMessageId(),
          role: "assistant",
          content: parts,
          timestamp: m.ts || undefined,
        });
        return acc;
      }, []);

    setMessages(uiMessages);

    const restored = restorePendingApprovalsFromHistory(conv.messages || []);
    setPendingApprovals(restored);
  }, []);

  const convertMessage = useCallback((msg: UiMessage) => {
    // assistant-ui keys content parts by toolCallId and throws "Duplicate key
    // … in tapResources" if two collide in one message. Some models/connectors
    // (seen with Gemini) reuse a single tool id across distinct calls in a
    // turn, so suffix repeats to keep React keys unique without dropping any.
    const seenToolIds = new Set<string>();
    const rawContent = Array.isArray(msg.content) ? msg.content : [];
    const content = rawContent.map((part) => {
      // Wire-form image blocks (from history) carry a `source` shape; convert
      // to the assistant-ui form with a single `image` URL string.
      if (
        part.type === "image" &&
        "source" in part &&
        typeof part.source === "object" &&
        part.source !== null
      ) {
        const src = part.source as
          | { type: "url"; url: string }
          | { type: "base64"; media_type: string; data: string };
        const url =
          src.type === "url"
            ? src.url
            : `data:${src.media_type};base64,${src.data}`;
        return { type: "image", image: url } as UiImagePart;
      }
      if (part.type === "tool-call") {
        let toolCallId = part.toolCallId || "";
        if (toolCallId && seenToolIds.has(toolCallId)) {
          let n = 2;
          while (seenToolIds.has(`${toolCallId}#${n}`)) {
            n++;
          }
          toolCallId = `${toolCallId}#${n}`;
        }
        seenToolIds.add(toolCallId);
        return {
          type: "tool-call",
          toolCallId,
          toolName: part.toolName,
          args: part.args || {},
          argsText: JSON.stringify(part.args || {}),
          result: part.result,
          isError: part.isError,
        };
      }
      return part;
    });
    return {
      id: msg.id,
      role: msg.role,
      content,
      // Pass a real Date when we have a timestamp; use epoch (`new Date(0)`)
      // as a sentinel for "unknown" so assistant-ui's internal
      // `createdAt ?? new Date()` fallback doesn't overwrite undefined with
      // the current time (that made every message render as "now").
      // MessageTimestamp treats epoch as "hide".
      createdAt: msg.timestamp ? new Date(msg.timestamp) : new Date(0),
    };
  }, []);

  // Edit: start from the edited message without diverging from server DB history.
  const onEdit = useCallback(
    (message: OnNewMessage & { parentId?: string }) => {
      const prev = messagesRef.current;
      const parentId = message.parentId;
      const idx = parentId ? prev.findIndex((m) => m.id === parentId) : -1;
      // Server conversation history is append-only; if truncating back to the
      // beginning, start a fresh conversation so client and DB stay in sync.
      if (idx === 0 || (!parentId && prev.length > 0)) {
        currentConversationId = null;
        persistConversationId(null);
      }
      if (idx >= 0) {
        setMessages(prev.slice(0, idx));
      }
      onNew(message);
    },
    [onNew],
  );

  // Reload: re-send from a parent message (retry) — side effects live outside setMessages.
  const onReload = useCallback(
    (parentId: string | undefined) => {
      const prev = messagesRef.current;
      if (!parentId) {
        currentConversationId = null;
        persistConversationId(null);
        setMessages([]);
        return;
      }
      const idx = prev.findIndex((m) => m.id === parentId);
      const truncated = idx >= 0 ? prev.slice(0, idx + 1) : prev;
      const lastUser = [...truncated].reverse().find((m) => m.role === "user");
      if (!lastUser) {
        setMessages(truncated);
        return;
      }
      const text = Array.isArray(lastUser.content)
        ? lastUser.content
            .map((p) => (p.type === "text" ? p.text : ""))
            .join("")
        : lastUser.content || "";
      if (truncated.length <= 1) {
        currentConversationId = null;
        persistConversationId(null);
      }
      // Drop the old trailing user copy so onNew re-appends it cleanly once.
      const beforeLastUser = truncated.filter((m) => m.id !== lastUser.id);
      setMessages(beforeLastUser);
      if (text) {
        onNew({ content: text });
      }
    },
    [onNew],
  );

  // Background upload promises & object URLs keyed by attachment ID
  const uploadPromises = useRef<
    Record<
      string,
      Promise<{
        source_url?: string;
        id?: number;
      }>
    >
  >({});
  const previewUrls = useRef<Record<string, string>>({});

  const revokePreviewUrl = useCallback((id: string) => {
    const url = previewUrls.current[id];
    if (url) {
      URL.revokeObjectURL(url);
      delete previewUrls.current[id];
    }
  }, []);

  const attachmentAdapter = useMemo(
    () => ({
      accept: "image/png,image/jpeg,image/gif,image/webp",
      async add({ file }: { file: File }) {
        const id = Math.random().toString(36).slice(2);
        const previewUrl = URL.createObjectURL(file);
        previewUrls.current[id] = previewUrl;

        // Start upload in background — don't await
        const { restBase } = window.gdsAssistant || {};
        const formData = new FormData();
        formData.append("file", file);
        uploadPromises.current[id] = fetchWithNonceRefresh(
          `${restBase}media?gds_assistant=1`,
          {
            method: "POST",
            body: formData,
          },
        ).then(async (r) => {
          if (!r.ok) {
            throw new Error(`Media upload failed (${r.status})`);
          }
          const media = (await r.json()) as {
            source_url?: string;
            id?: number;
          };
          if (!media?.source_url) {
            throw new Error("Media upload response missing source_url");
          }
          return media;
        });

        // Return immediately with local preview
        return {
          id,
          type: "image",
          name: file.name,
          contentType: file.type,
          file,
          status: { type: "requires-action", reason: "composer-send" },
          content: [{ type: "image", image: previewUrl }],
        };
      },
      async send(attachment: {
        id: string;
        file: File;
        contentType?: string;
        [key: string]: unknown;
      }) {
        // Wait for background upload to finish
        const uploadResult = uploadPromises.current[attachment.id];
        delete uploadPromises.current[attachment.id];
        revokePreviewUrl(attachment.id);

        if (uploadResult) {
          try {
            const media = await uploadResult;
            if (media?.source_url) {
              return {
                ...attachment,
                status: { type: "complete" },
                content: [
                  { type: "image", image: media.source_url, mediaId: media.id },
                ],
              };
            }
          } catch {
            // Fall through to base64
          }
        }

        // Fallback to base64
        const base64 = await fileToBase64(attachment.file);
        return {
          ...attachment,
          status: { type: "complete" },
          content: [
            {
              type: "image",
              image: `data:${attachment.contentType || ""};base64,${
                base64 || ""
              }`,
            },
          ],
        };
      },
      async remove(attachment: { id: string }) {
        delete uploadPromises.current[attachment.id];
        revokePreviewUrl(attachment.id);
      },
    }),
    [revokePreviewUrl],
  );

  const adapter = useMemo(
    () => ({
      messages,
      isRunning,
      onNew,
      onEdit,
      onReload,
      onCancel,
      convertMessage,
      adapters: {
        attachments: attachmentAdapter,
      },
    }),
    [
      messages,
      isRunning,
      onNew,
      onEdit,
      onReload,
      onCancel,
      convertMessage,
      attachmentAdapter,
    ],
  );

  // Keep ref to onNew for approval callbacks
  onNewRef.current = onNew;

  // Expose hooks for external integrations (e.g. the Gutenberg block toolbar)
  // to send a chat message as the user and open the chat panel. Attached to
  // window.gdsAssistant alongside the localized config — both keys are added,
  // the localized properties are preserved.
  useEffect(() => {
    if (typeof window === "undefined") {
      return undefined;
    }
    window.gdsAssistant = window.gdsAssistant || {};
    window.gdsAssistant.sendChatMessage = (text: string) => {
      if (typeof text !== "string" || !text.trim()) {
        return;
      }
      onNewRef.current?.({ content: text });
    };
    return () => {
      if (!window.gdsAssistant) {
        return;
      }
      delete window.gdsAssistant.sendChatMessage;
    };
  }, []);

  // Approve/Deny read from pendingApprovalsRef and issue the structured
  // `tool_approval` REST request OUTSIDE the React state updater (safe under
  // StrictMode/Concurrent rendering).
  const approveToolCall = useCallback(
    (options: { trustHost?: boolean } = {}) => {
      const queue = pendingApprovalsRef.current;
      if (!queue.length) {
        return;
      }
      const [first] = queue;
      // Only send trust_host when all pending approvals share the same host.
      const hosts = queue.map((p) => p.trustableHost).filter(Boolean);
      const uniformHost =
        hosts.length === queue.length && new Set(hosts).size === 1
          ? hosts[0] || undefined
          : undefined;
      setPendingApprovals([]);
      onNewRef.current?.({
        content: "",
        toolApproval: {
          tool_use_id: first!.toolUseId,
          approved: true,
          trust_host: options.trustHost ? uniformHost : undefined,
        },
      });
    },
    [],
  );

  const denyToolCall = useCallback(() => {
    const queue = pendingApprovalsRef.current;
    if (!queue.length) {
      return;
    }
    const [first] = queue;
    setPendingApprovals([]);
    onNewRef.current?.({
      content: "",
      toolApproval: {
        tool_use_id: first!.toolUseId,
        approved: false,
      },
    });
  }, []);

  const [retryingIds, setRetryingIds] = useState<Set<string>>(() => new Set());
  const retryToolCall = useCallback(async (toolCallId: string) => {
    if (!toolCallId) {
      return;
    }

    // Read from messagesRef so retryToolCall has [] deps and never invalidates
    // UndoContext on every streaming token.
    const currentMessages = messagesRef.current;
    let target: UiToolCallPart | null = null;
    let messageId: string | null = null;
    for (let i = currentMessages.length - 1; i >= 0; i--) {
      const m = currentMessages[i]!;
      const content = Array.isArray(m.content) ? m.content : [];
      const part = content.find(
        (p): p is UiToolCallPart =>
          p.type === "tool-call" && p.toolCallId === toolCallId,
      );
      if (part) {
        target = part;
        messageId = m.id;
        break;
      }
    }
    if (!target || !messageId) {
      return;
    }

    // UI normalizes `editor__x` to `editor/x`; convert back to wire name.
    const wireName = (target.toolName || "").replace("/", "__");
    if (!wireName.startsWith("editor__")) {
      // eslint-disable-next-line no-alert
      window.alert(
        `Retry is currently supported for client-side editor tools only.\n\n` +
          `For "${target.toolName}", please re-send the original prompt or ` +
          `edit your message and resend.`,
      );
      return;
    }

    setRetryingIds((s) => {
      const next = new Set(s);
      next.add(toolCallId);
      return next;
    });
    try {
      const newResult = await executeClientTool(wireName, target.args);
      const isError = !!(newResult && newResult.error);

      setMessages((prev) =>
        prev.map((m) => {
          if (m.id !== messageId) {
            return m;
          }
          const content = Array.isArray(m.content) ? m.content : [];
          return {
            ...m,
            content: content.map((p) =>
              p.type === "tool-call" && p.toolCallId === toolCallId
                ? { ...p, result: newResult, isError }
                : p,
            ),
          };
        }),
      );
    } catch (e) {
      setMessages((prev) =>
        prev.map((m) => {
          if (m.id !== messageId) {
            return m;
          }
          const content = Array.isArray(m.content) ? m.content : [];
          return {
            ...m,
            content: content.map((p) =>
              p.type === "tool-call" && p.toolCallId === toolCallId
                ? { ...p, result: { error: String(e) }, isError: true }
                : p,
            ),
          };
        }),
      );
    } finally {
      setRetryingIds((s) => {
        const next = new Set(s);
        next.delete(toolCallId);
        return next;
      });
    }
  }, []);

  // Undo a single past action by its audit-log id. Direct REST call (no chat
  // turn) — see Api\UndoEndpoint. Updates the per-tool undo state so the
  // button can show "Undone" / surface caveats.
  const undoAction = useCallback(
    async (toolCallId: string, auditId: number) => {
      const { restUrl } = window.gdsAssistant || {};
      setUndoableActions((prev) =>
        prev[toolCallId]
          ? {
              ...prev,
              [toolCallId]: {
                ...prev[toolCallId]!,
                pending: true,
                error: null,
              },
            }
          : prev,
      );
      try {
        const res = await fetchWithNonceRefresh(`${restUrl}undo`, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
          },
          body: JSON.stringify({ id: auditId }),
        });
        const data: {
          undone?: boolean;
          caveats?: string[];
          detail?: string;
          error?: string;
        } = await res.json().catch(() => ({}));
        setUndoableActions((prev) => {
          if (!prev[toolCallId]) {
            return prev;
          }
          const entry: UndoableActionState =
            res.ok && data.undone
              ? {
                  ...prev[toolCallId]!,
                  pending: false,
                  undone: true,
                  caveats: data.caveats || [],
                }
              : {
                  ...prev[toolCallId]!,
                  pending: false,
                  error: data.error || "Undo failed",
                };
          return { ...prev, [toolCallId]: entry };
        });
        // Show the reversal in the thread too (the server records the same note
        // in the conversation + audit log; see Api\UndoEndpoint).
        if (res.ok && data.undone) {
          const label = data.detail || "a previous action";
          const caveats = Array.isArray(data.caveats) ? data.caveats : [];
          const note = `↩ Reverted: ${label}${
            caveats.length ? ` — ${caveats.join(" ")}` : ""
          }`;
          setMessages((prev) => [
            ...prev,
            {
              id: nextMessageId(),
              role: "user",
              content: [{ type: "text", text: note }],
              timestamp: Date.now(),
            },
          ]);
        }
      } catch (e) {
        setUndoableActions((prev) =>
          prev[toolCallId]
            ? {
                ...prev,
                [toolCallId]: {
                  ...prev[toolCallId]!,
                  pending: false,
                  error: String(e),
                },
              }
            : prev,
        );
      }
    },
    [],
  );

  // assistant-ui's ExternalStoreAdapter types `onNew`/`onEdit` with its own
  // `AppendMessage` shape (readonly content tuples, narrower part union). We
  // accept a superset (control messages, client-tool-result resumes), so cast
  // at the boundary rather than weakening our internal `OnNewMessage` type.
  const runtime = useExternalStoreRuntime(
    adapter as unknown as Parameters<typeof useExternalStoreRuntime>[0],
  );

  return {
    runtime,
    loadConversation,
    approveToolCall,
    denyToolCall,
    pendingApprovals,
    undoableActions,
    undoAction,
    retryToolCall,
    retryingIds,
  };
}

// ── Helpers ─────────────────────────────────────────────────

/**
 * Validate the posts queued in {@link postsToValidate} and return the
 * follow-up message for the model, or null when there's nothing new to fix
 * (all valid, unchanged since last reported, no registry on this page, or
 * `sendFollowUp` is false because the round cap was hit).
 * @param sendFollowUp
 * @param onIssues     called per post with its issues, to show on the cards
 */
async function validateWrittenPosts(
  sendFollowUp: boolean,
  onIssues: (toolIds: Set<string>, lines: string[]) => void,
): Promise<string | null> {
  const queued = [...postsToValidate];
  postsToValidate.clear();

  const reports: Array<{
    postId: number;
    issues: NonNullable<Awaited<ReturnType<typeof validateSavedPost>>>;
  }> = [];

  // Validate written posts in parallel with bounded concurrency (5) so bulk
  // writes don't pay sequential network RTTs.
  const CONCURRENCY = 5;
  let cursor = 0;
  const worker = async (): Promise<void> => {
    while (cursor < queued.length) {
      const entry = queued[cursor++];
      if (!entry) {
        break;
      }
      const [postId, toolIds] = entry;
      const issues = await validateSavedPost(postId);
      if (!issues) {
        continue;
      }
      if (!issues.length) {
        lastReportedIssues.delete(postId);
        continue;
      }
      const lines = formatBlockIssues(issues);
      onIssues(toolIds, lines);
      const signature = lines.join("\n");
      if (lastReportedIssues.get(postId) === signature) {
        continue;
      }
      lastReportedIssues.set(postId, signature);
      reports.push({ postId, issues });
    }
  };
  await Promise.all(
    Array.from({ length: Math.min(CONCURRENCY, queued.length) }, worker),
  );

  return sendFollowUp && reports.length
    ? buildValidationFollowUp(reports)
    : null;
}

/**
 * Append block-validation lines to the `warnings` of these tool calls' results
 * (the UI copy only; gds-mcp's own warnings stay first), so the card shows
 * both in one list.
 * @param messages
 * @param toolIds
 * @param lines
 */
function attachToolWarnings(
  messages: UiMessage[],
  toolIds: Set<string>,
  lines: string[],
): UiMessage[] {
  return messages.map((m) => {
    if (m.role !== "assistant" || !Array.isArray(m.content)) {
      return m;
    }
    let changed = false;
    const content = m.content.map((p) => {
      if (p.type !== "tool-call" || !toolIds.has(p.toolCallId)) {
        return p;
      }
      const result =
        p.result && typeof p.result === "object" && !Array.isArray(p.result)
          ? (p.result as Record<string, unknown>)
          : {};
      const existing = Array.isArray(result.warnings) ? result.warnings : [];
      changed = true;
      return {
        ...p,
        result: {
          ...result,
          warnings: [
            ...existing,
            ...lines.filter((l) => !existing.includes(l)),
          ],
        },
      };
    });
    return changed ? { ...m, content } : m;
  });
}

/**
 * Format a timestamp for display in the message-time footer.
 * Same day: `HH:MM` (24h); different day: `MM-DD HH:MM`. sv-SE locale so
 * digits are always 24-hour and the date reads consistently regardless of
 * the browser UI language.
 * @param ts
 */
export function formatMessageTime(ts: number): string {
  const d = new Date(ts);
  const now = new Date();
  const sameDay =
    d.getFullYear() === now.getFullYear() &&
    d.getMonth() === now.getMonth() &&
    d.getDate() === now.getDate();
  const time = d.toLocaleTimeString("sv-SE", {
    hour: "2-digit",
    minute: "2-digit",
  });
  return sameDay
    ? time
    : `${d.toLocaleDateString("sv-SE", {
        month: "2-digit",
        day: "2-digit",
      })} ${time}`;
}

/**
 * Walk stored conversation messages and return pending-approval items so
 * the Approve/Deny UI can be restored on load.
 *
 * Pairs assistant tool_use blocks with the corresponding tool_result block
 * in the NEXT user message, then keeps only ones still in pending_approval
 * state.
 *
 * Exported for tests.
 * @param rawMessages
 */
export function restorePendingApprovalsFromHistory(
  rawMessages: WireMessage[] | unknown,
): PendingApproval[] {
  if (!Array.isArray(rawMessages)) {
    return [];
  }

  const out: PendingApproval[] = [];
  for (let i = 0; i < rawMessages.length; i++) {
    const msg = rawMessages[i] as WireMessage | undefined;
    if (msg?.role !== "assistant" || !Array.isArray(msg.content)) {
      continue;
    }

    // Collect tool_use blocks (id → {name, input}) from this assistant msg.
    const toolUses: Array<{
      id: string;
      name: string;
      input: Record<string, unknown>;
    }> = [];
    for (const block of msg.content) {
      if (block?.type === "tool_use" && block.id) {
        toolUses.push({
          id: block.id,
          name: block.name || "",
          input: block.input || {},
        });
      }
    }
    if (!toolUses.length) {
      continue;
    }

    // The corresponding tool_result blocks should be in the next user msg.
    const next = rawMessages[i + 1] as WireMessage | undefined;
    const nextBlocks =
      next?.role === "user" && Array.isArray(next.content) ? next.content : [];

    for (const tu of toolUses) {
      const resultBlock = nextBlocks.find(
        (b): b is WireContentBlock & { type: "tool_result" } =>
          b?.type === "tool_result" && b.tool_use_id === tu.id,
      );
      if (!resultBlock) {
        continue;
      }
      const contentStr =
        typeof resultBlock.content === "string" ? resultBlock.content : "";
      let parsed: { status?: string } | null;
      try {
        parsed = JSON.parse(contentStr);
      } catch {
        parsed = null;
      }
      if (parsed?.status === "pending_approval") {
        out.push({
          toolUseId: tu.id,
          toolName: tu.name.replace("__", "/"),
          input: tu.input,
        });
      }
    }
  }

  return out;
}

/**
 * Read a File object as base64 string (without the data: prefix).
 * @param file
 */
function fileToBase64(file: File): Promise<string | null> {
  return new Promise((resolve) => {
    const reader = new FileReader();
    reader.onload = () => {
      const dataUrl = reader.result;
      const base64 =
        (typeof dataUrl === "string" ? dataUrl.split(",")[1] : null) || null;
      resolve(base64);
    };
    reader.onerror = () => resolve(null);
    reader.readAsDataURL(file);
  });
}

// SSE parser lives in `./parse-sse.ts` so the bugfix-regression test can
// import it without dragging this whole module's WP-element imports into
// the Jest sandbox.
