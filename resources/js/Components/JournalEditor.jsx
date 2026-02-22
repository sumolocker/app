import { useEffect, useRef } from "react";
import {
    EditorView,
    keymap,
    lineNumbers,
    highlightActiveLine,
} from "@codemirror/view";
import { EditorState } from "@codemirror/state";
import { catppuccinMocha } from "@catppuccin/codemirror";
import { defaultKeymap, history, historyKeymap } from "@codemirror/commands";
import {
    HighlightStyle,
    StreamLanguage,
    syntaxHighlighting,
} from "@codemirror/language";
import { tags, Tag } from "@lezer/highlight";

/* ── Custom tags for account-category highlighting ─────────────── */

const hTag = {
    date: Tag.define(),
    desc: Tag.define(),
    directive: Tag.define(),
    accountKw: Tag.define(),
    acctAssets: Tag.define(),
    acctLiabilities: Tag.define(),
    acctEquity: Tag.define(),
    acctIncome: Tag.define(),
    acctExpenses: Tag.define(),
};

const ACCT_TOKEN = {
    assets: "acct-assets",
    liabilities: "acct-liabilities",
    equity: "acct-equity",
    income: "acct-income",
    expenses: "acct-expenses",
};

function accountToken(name) {
    return ACCT_TOKEN[name.split(":")[0]] || "variable";
}

/* ── StreamLanguage tokenizer ──────────────────────────────────── */

const hledgerLanguage = StreamLanguage.define({
    name: "hledger",
    tokenTable: {
        "h-date": hTag.date,
        "h-desc": hTag.desc,
        "h-directive": hTag.directive,
        "h-account-kw": hTag.accountKw,
        "acct-assets": hTag.acctAssets,
        "acct-liabilities": hTag.acctLiabilities,
        "acct-equity": hTag.acctEquity,
        "acct-income": hTag.acctIncome,
        "acct-expenses": hTag.acctExpenses,
    },
    startState: () => ({ phase: "line", acctType: null }),
    token(stream, state) {
        if (stream.sol()) {
            state.phase = "line";
            state.acctType = null;
        }

        switch (state.phase) {
            case "line": {
                if (stream.match(/^[;#]/)) {
                    stream.skipToEnd();
                    state.phase = "done";
                    return "comment";
                }
                if (stream.match(/^(?:commodity|D)\b/)) {
                    stream.skipToEnd();
                    state.phase = "done";
                    return "h-directive";
                }
                if (stream.match(/^account\b/)) {
                    state.phase = "acct-name";
                    return "h-account-kw";
                }
                if (stream.match(/^\d{4}[-/.]\d{2}[-/.]\d{2}/)) {
                    state.phase = "desc";
                    return "h-date";
                }
                if (stream.match(/^\s+/)) {
                    if (stream.peek() === ";" || stream.peek() === "#") {
                        stream.skipToEnd();
                        state.phase = "done";
                        return "comment";
                    }
                    const m = stream.match(/\S(?:.*?\S)?(?=\s{2,}|$)/);
                    if (m) {
                        const tok = accountToken(m[0]);
                        state.phase = "amount";
                        state.acctType = tok;
                        return tok;
                    }
                    stream.skipToEnd();
                    state.phase = "done";
                    return null;
                }
                stream.skipToEnd();
                state.phase = "done";
                return null;
            }

            case "acct-name": {
                if (stream.eatSpace()) return null;
                const a = stream.match(/\S+/);
                state.phase = "done";
                return a ? accountToken(a[0]) : null;
            }

            case "desc":
                stream.skipToEnd();
                state.phase = "done";
                return "h-desc";

            case "amount":
                if (stream.eatSpace()) return null;
                if (stream.peek() === ";" || stream.peek() === "#") {
                    stream.skipToEnd();
                    state.phase = "done";
                    return "comment";
                }
                if (stream.match(/^[^;#]+/)) {
                    state.phase = "done";
                    return state.acctType || "number";
                }
                stream.next();
                state.phase = "done";
                return null;

            case "done":
                stream.skipToEnd();
                return null;

            default:
                stream.next();
                return null;
        }
    },
    blankLine(state) {
        state.phase = "line";
    },
});

/* ── Catppuccin Mocha token-color overrides ────────────────────── */

const hledgerHighlight = syntaxHighlighting(
    HighlightStyle.define([
        { tag: hTag.date, color: "#89b4fa", fontWeight: "bold" },
        { tag: hTag.desc, color: "#cdd6f4" },
        { tag: hTag.directive, color: "#89b4fa", fontWeight: "bold" },
        { tag: hTag.accountKw, color: "#cdd6f4" },
        { tag: hTag.acctAssets, color: "#a6e3a1" },
        { tag: hTag.acctLiabilities, color: "#f38ba8" },
        { tag: hTag.acctEquity, color: "#cba6f7" },
        { tag: hTag.acctIncome, color: "#94e2d5" },
        { tag: hTag.acctExpenses, color: "#fab387" },
        { tag: tags.number, color: "#f9e2af" },
        { tag: tags.lineComment, fontStyle: "italic" },
    ]),
);

/* ── Editor chrome ─────────────────────────────────────────────── */

const editorLayout = EditorView.theme(
    {
        "&": {
            height: "100%",
            fontSize: "13px",
            fontFamily:
                '"JetBrains Mono", "Fira Code", "Cascadia Code", monospace',
            backgroundColor: "#172034 !important",
        },
        ".cm-content": { padding: "8px 0" },
        ".cm-line": { padding: "0 12px" },
    },
    { dark: true },
);

/* ── Component ─────────────────────────────────────────────────── */

export default function JournalEditor({ content, onChange }) {
    const containerRef = useRef(null);
    const viewRef = useRef(null);

    useEffect(() => {
        if (!containerRef.current) return;

        const startState = EditorState.create({
            doc: content ?? "",
            extensions: [
                catppuccinMocha,
                hledgerLanguage,
                hledgerHighlight,
                editorLayout,
                lineNumbers(),
                history(),
                highlightActiveLine(),
                keymap.of([...defaultKeymap, ...historyKeymap]),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged && onChange) {
                        onChange(update.state.doc.toString());
                    }
                }),
                EditorView.lineWrapping,
            ],
        });

        const view = new EditorView({
            state: startState,
            parent: containerRef.current,
        });
        viewRef.current = view;

        return () => {
            view.destroy();
            viewRef.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        const view = viewRef.current;
        if (!view) return;
        const current = view.state.doc.toString();
        if (current !== content) {
            view.dispatch({
                changes: { from: 0, to: current.length, insert: content ?? "" },
            });
        }
    }, [content]);

    return <div ref={containerRef} className="h-full w-full overflow-hidden" />;
}
