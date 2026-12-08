import { cancelTts, cleanForSpeech, speakAppend } from "../use-tts";

describe("cleanForSpeech", () => {
  test("preserves snake_case identifiers while stripping italic markdown", () => {
    expect(cleanForSpeech("Check _important_ and my_var_name today")).toBe(
      "Check important and my_var_name today",
    );
    expect(cleanForSpeech("Use *emphasis* and **bold** text")).toBe(
      "Use emphasis and bold text",
    );
    expect(cleanForSpeech("foo_bar_baz and _wrapped_")).toBe(
      "foo_bar_baz and wrapped",
    );
  });
});

describe("cancelTts generation guard", () => {
  const originalSpeechSynthesis = window.speechSynthesis;
  const originalUtterance = window.SpeechSynthesisUtterance;

  afterEach(() => {
    Object.defineProperty(window, "speechSynthesis", {
      value: originalSpeechSynthesis,
      configurable: true,
    });
    Object.defineProperty(window, "SpeechSynthesisUtterance", {
      value: originalUtterance,
      configurable: true,
    });
  });

  test("cancelling while voices are still loading drops queued speakAppend calls", async () => {
    const speakMock = jest.fn();
    const cancelMock = jest.fn();
    let voicesChangedCb: (() => void) | null = null;
    const mockSynth = {
      speaking: false,
      pending: false,
      getVoices: jest.fn(() => []),
      speak: speakMock,
      cancel: cancelMock,
      addEventListener: jest.fn((event: string, cb: () => void) => {
        if (event === "voiceschanged") {
          voicesChangedCb = cb;
        }
      }),
      removeEventListener: jest.fn(),
    };

    class MockUtterance {
      text: string;
      lang = "";
      voice: unknown = null;
      rate = 1;
      onstart: (() => void) | null = null;
      onend: (() => void) | null = null;
      onerror: (() => void) | null = null;
      constructor(text: string) {
        this.text = text;
      }
    }

    Object.defineProperty(window, "speechSynthesis", {
      value: mockSynth,
      configurable: true,
    });
    Object.defineProperty(window, "SpeechSynthesisUtterance", {
      value: MockUtterance,
      configurable: true,
    });

    speakAppend("Hello world", "en-US");
    cancelTts();
    // Voices finish loading after cancelTts() was called.
    if (voicesChangedCb) {
      (voicesChangedCb as () => void)();
    }
    await Promise.resolve();
    await Promise.resolve();

    expect(cancelMock).toHaveBeenCalledTimes(1);
    expect(speakMock).not.toHaveBeenCalled();
  });
});
