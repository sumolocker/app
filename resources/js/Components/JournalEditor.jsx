import { useEffect, useRef } from 'react';
import { EditorView, keymap, lineNumbers, highlightActiveLine } from '@codemirror/view';
import { EditorState } from '@codemirror/state';
import { defaultKeymap, history, historyKeymap } from '@codemirror/commands';
import {
    HighlightStyle,
    StreamLanguage,
    syntaxHighlighting,
} from '@codemirror/language';
import { tags } from '@lezer/highlight';

/**
 * Minimal hledger journal StreamLanguage tokenizer.
 * Highlights: comment lines, date tokens, account names, and amounts.
 */
const hledgerLanguage = StreamLanguage.define({
    name: 'hledger',
    startState: () => ({ inTransaction: false }),
    token(stream, state) {
        // Comment lines (starting with ; or #)
        if (stream.sol()) {
            if (stream.match(/^[;#]/)) {
                stream.skipToEnd();
                return 'comment';
            }
            // Transaction date line: YYYY[-/.]MM[-/.]DD
            if (stream.match(/^\d{4}[-/.]\d{2}[-/.]\d{2}/)) {
                state.inTransaction = true;
                return 'keyword'; // date
            }
            // Posting line (indented)
            if (stream.match(/^\s+/)) {
                // Amount: currency symbol or number
                if (stream.match(/[A-Z$€£¥₹]+\s*[-\d]|[-\d]/, false)) {
                    stream.match(/\S+/);
                    return 'number';
                }
                // Account name
                stream.match(/\S[\S ]*/);
                return 'variableName';
            }
            state.inTransaction = false;
        }
        stream.skipToEnd();
        return null;
    },
    blankLine(state) {
        state.inTransaction = false;
    },
});

const hledgerHighlight = syntaxHighlighting(
    HighlightStyle.define([
        { tag: tags.comment,      color: '#6a9955', fontStyle: 'italic' },
        { tag: tags.keyword,      color: '#569cd6', fontWeight: 'bold' },  // dates
        { tag: tags.variableName, color: '#9cdcfe' },                      // account names
        { tag: tags.number,       color: '#b5cea8' },                      // amounts
    ]),
);

const editorTheme = EditorView.theme({
    '&': {
        height: '100%',
        fontSize: '13px',
        fontFamily: '"JetBrains Mono", "Fira Code", "Cascadia Code", monospace',
        backgroundColor: '#1e1e1e',
        color: '#d4d4d4',
    },
    '.cm-content': { caretColor: '#d4d4d4', padding: '8px 0' },
    '.cm-line': { padding: '0 12px' },
    '.cm-gutters': { backgroundColor: '#1e1e1e', color: '#858585', border: 'none' },
    '.cm-activeLineGutter': { backgroundColor: '#2a2d2e' },
    '.cm-activeLine': { backgroundColor: '#2a2d2e' },
    '.cm-cursor': { borderLeftColor: '#d4d4d4' },
    '.cm-selectionBackground': { backgroundColor: '#264f78' },
    '&.cm-focused .cm-selectionBackground': { backgroundColor: '#264f78' },
    '.cm-scroller': { overflow: 'auto' },
}, { dark: true });

export default function JournalEditor({ content, onChange }) {
    const containerRef = useRef(null);
    const viewRef = useRef(null);

    useEffect(() => {
        if (!containerRef.current) return;

        const startState = EditorState.create({
            doc: content ?? '',
            extensions: [
                lineNumbers(),
                history(),
                highlightActiveLine(),
                hledgerLanguage,
                hledgerHighlight,
                editorTheme,
                keymap.of([...defaultKeymap, ...historyKeymap]),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged && onChange) {
                        onChange(update.state.doc.toString());
                    }
                }),
                EditorView.lineWrapping,
            ],
        });

        const view = new EditorView({ state: startState, parent: containerRef.current });
        viewRef.current = view;

        return () => {
            view.destroy();
            viewRef.current = null;
        };
        // Only run on mount — external content changes are handled below.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Sync external content changes without re-mounting.
    useEffect(() => {
        const view = viewRef.current;
        if (!view) return;
        const current = view.state.doc.toString();
        if (current !== content) {
            view.dispatch({
                changes: { from: 0, to: current.length, insert: content ?? '' },
            });
        }
    }, [content]);

    return <div ref={containerRef} className="h-full w-full overflow-hidden" />;
}
