/**
 * Tiny SSE (Server-Sent Events) parser for the chat stream.
 *
 * Lives in its own module so it can be unit-tested without dragging the
 * runtime adapter's `@wordpress/element` imports into the test sandbox.
 */

import type { RuntimeEvent } from "../types/runtime";

export async function* parseSSE(
  body: ReadableStream<Uint8Array>,
): AsyncGenerator<RuntimeEvent> {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";
  let eventType: string | null = null;

  const parseLine = (rawLine: string): RuntimeEvent | null => {
    const line = rawLine.endsWith("\r") ? rawLine.slice(0, -1) : rawLine;
    if (line.startsWith("event:")) {
      eventType = line.slice(6).trim();
      return null;
    }
    if (line.startsWith("data:")) {
      let data = line.slice(5);
      if (data.startsWith(" ")) {
        data = data.slice(1);
      }
      const currentType = eventType;
      eventType = null;
      if (currentType && data) {
        try {
          return {
            type: currentType,
            data: JSON.parse(data),
          } as RuntimeEvent;
        } catch {
          // Skip malformed JSON
        }
      }
      return null;
    }
    if (line.trim() === "") {
      eventType = null;
    }
    return null;
  };

  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) {
        break;
      }

      buffer += decoder.decode(value, { stream: true });

      const lines = buffer.split("\n");
      buffer = lines.pop() || "";

      for (const line of lines) {
        const evt = parseLine(line);
        if (evt) {
          yield evt;
        }
      }
    }

    // Flush any remaining multi-byte UTF-8 bytes and trailing non-newline line.
    buffer += decoder.decode();
    if (buffer) {
      for (const line of buffer.split("\n")) {
        const evt = parseLine(line);
        if (evt) {
          yield evt;
        }
      }
    }
  } finally {
    reader.releaseLock();
  }
}
