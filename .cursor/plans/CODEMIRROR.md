## Cursor Prompt: CodeMirror Account Category Highlighting (Catppuccin)

Enhance CodeMirror hledger highlighting: color account names by category (assets/liabilities/equity/income/expenses) while keeping **Catppuccin Mocha** as the base theme.

### Requirements

#### 1) Tokenizer change (StreamLanguage)

- When tokenizing the **posting account name**, detect its prefix:
    - `assets:`, `liabilities:`, `equity:`, `income:`, `expenses:`
- Return different **legacy** token types so CodeMirror assigns distinct CSS classes:
    - `assets:` → return `"variable-2"` (=> `.cm-variable2`)
    - `liabilities:` → return `"variable-3"` (=> `.cm-variable3`)
    - `equity:` → return `"atom"` (=> `.cm-atom`)
    - `income:` → return `"string"` (=> `.cm-string`)
    - `expenses:` → return `"def"` (=> `.cm-def`)
- Keep amounts tokenized as `"number"` (=> `.cm-number`).
- Keep comments as `"comment"`, dates/directives as `"keyword"`.

#### 2) Styling (small override, not a replacement theme)

Add an `EditorView.theme` override that colors only these token classes:

- `.cm-variable2` (assets) = `#a6e3a1`
- `.cm-variable3` (liabilities) = `#f38ba8`
- `.cm-atom` (equity) = `#cba6f7`
- `.cm-string` (income) = `#94e2d5`
- `.cm-def` (expenses) = `#fab387`

Optional:

- `.cm-number` (amounts) = `#f9e2af`
- `.cm-keyword` (dates/directives) = `#89b4fa`

Guidelines:

- No background colors.
- Only text color (and optional bold for keywords).

#### 3) Integration

- Ensure extension order keeps `catppuccinMocha` first, then your small token-color override theme, then language/highlighting.
- No editor behavior changes—highlighting only.

### Deliverables

- Updated `JournalEditor.jsx` with prefix-based token mapping + the small theme override.
- Verify: posting account names show different colors by prefix and amounts still highlight.

#### 4) Future enhancements for next phases

Proper Lezer grammar (later)
