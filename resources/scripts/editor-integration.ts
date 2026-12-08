// Block-editor-only entry point enqueued exclusively via
// `enqueue_block_editor_assets` so non-editor wp-admin pages never download
// wp-block-editor / wp-editor bundles.

// Side-effect import: registers the `editor.BlockEdit` filter that adds an "AI
// assistant" dropdown to the default Gutenberg block toolbar.
import "./editor/block-toolbar-actions";
// Side-effect import: registers Cmd/Ctrl+J inside the editor canvas to jump
// into the chat composer.
import "./editor/write-at-cursor";
