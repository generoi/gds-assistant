/**
 * React hook returning the current single-block text-range selection in the
 * live Gutenberg editor (or `null` when nothing relevant is selected). Drives
 * the composer chip + the inline context attached to outgoing messages.
 *
 * `wp.data.subscribe` fires on every store mutation, which is very frequent
 * during typing. We dedupe by shallow-comparing the relevant fields so the
 * composer doesn't re-render on each keystroke when the selection hasn't
 * meaningfully changed.
 */

import { useEffect, useState } from "@wordpress/element";
import {
  getCurrentSelectionContext,
  type SelectionContext,
} from "../editor/selection";

function sameSelection(
  a: SelectionContext | null,
  b: SelectionContext | null,
): boolean {
  if (a === b) {
    return true;
  }
  if (!a || !b) {
    return false;
  }
  if (a.mode !== b.mode) {
    return false;
  }
  if (a.mode === "text-range" && b.mode === "text-range") {
    return (
      a.clientId === b.clientId &&
      a.selectedText === b.selectedText &&
      a.blockText === b.blockText
    );
  }
  if (a.mode === "whole-block" && b.mode === "whole-block") {
    return (
      a.clientId === b.clientId &&
      a.blockName === b.blockName &&
      a.blockText === b.blockText
    );
  }
  if (a.mode === "multi-block" && b.mode === "multi-block") {
    return (
      a.count === b.count &&
      (a.clientIds || []).join("|") === (b.clientIds || []).join("|")
    );
  }
  return false;
}

const SELECTION_DEBOUNCE_MS = 120;

export function useEditorSelection(): SelectionContext | null {
  const [selection, setSelection] = useState<SelectionContext | null>(() =>
    getCurrentSelectionContext(),
  );

  useEffect(() => {
    // `wp.data` is typed elsewhere with the narrow surface we use; the
    // top-level `subscribe` is the generic store-event hook, not on those
    // narrowed select-key overloads.
    const data = (
      window.wp as { data?: { subscribe?: (cb: () => void) => () => void } }
    )?.data;
    if (!data?.subscribe) {
      return undefined;
    }

    let prev = getCurrentSelectionContext();
    let timer: ReturnType<typeof setTimeout> | null = null;
    setSelection(prev);

    const flush = (): void => {
      timer = null;
      const next = getCurrentSelectionContext();
      if (!sameSelection(prev, next)) {
        prev = next;
        setSelection(next);
      }
    };

    const unsub = data.subscribe(() => {
      if (timer) {
        clearTimeout(timer);
      }
      timer = setTimeout(flush, SELECTION_DEBOUNCE_MS);
    });
    return () => {
      if (timer) {
        clearTimeout(timer);
      }
      unsub();
    };
  }, []);

  return selection;
}
