import { useState, useCallback } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import JournalEditor from '@/Components/JournalEditor';
import BalancePanel from '@/Components/BalancePanel';
import JournalTabs from '@/Components/JournalTabs';

export default function Show({
    journalFile,
    content: initialContent,
    balances: initialBalances,
    ok: initialOk,
    stderr: initialStderr,
}) {
    const [content, setContent]           = useState(initialContent ?? '');
    const [balances, setBalances]         = useState(initialBalances ?? []);
    const [balanceError, setBalanceError] = useState(
        initialOk === false ? (initialStderr || 'Balance fetch failed.') : null,
    );
    const [saving, setSaving]             = useState(false);
    const [error, setError]               = useState(null);
    const [saved, setSaved]               = useState(false);

    const handleChange = useCallback((value) => {
        setContent(value);
        setSaved(false);
    }, []);

    async function handleSave() {
        setSaving(true);
        setError(null);
        setSaved(false);

        try {
            const res = await fetch(route('journals.update', journalFile.id), {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    Accept: 'application/json',
                },
                body: JSON.stringify({ content }),
            });

            const json = await res.json();

            if (json.ok) {
                setBalances(json.balances ?? []);
                setBalanceError(
                    json.stderr ? json.stderr : null,
                );
                setSaved(true);
            } else {
                setError(json.stderr ?? 'Unknown error.');
            }
        } catch (e) {
            setError(e.message);
        } finally {
            setSaving(false);
        }
    }

    return (
        <>
            <Head title={journalFile.name} />

            {/* Top bar */}
            <div className="flex h-10 items-center justify-between border-b border-gray-700 bg-gray-900 px-4">
                <div className="flex items-center gap-3">
                    <Link
                        href={route('journals.index')}
                        className="text-sm text-gray-400 hover:text-gray-200"
                    >
                        ← Journals
                    </Link>
                    <span className="text-sm font-medium text-gray-100">{journalFile.name}</span>
                </div>

                <div className="flex items-center gap-4">
                    <JournalTabs journalId={journalFile.id} active="editor" />
                    <div className="flex items-center gap-3">
                        {saved && (
                            <span className="text-xs text-green-400">Saved</span>
                        )}
                        <button
                            onClick={handleSave}
                            disabled={saving}
                            className="rounded bg-indigo-600 px-3 py-1 text-xs font-medium text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            {saving ? 'Saving…' : 'Save'}
                        </button>
                    </div>
                </div>
            </div>

            {/* hledger error banner */}
            {error && (
                <div className="border-b border-red-800 bg-red-950 px-4 py-2">
                    <p className="mb-1 text-xs font-semibold text-red-400">
                        hledger error — journal not saved:
                    </p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{error}</pre>
                </div>
            )}

            {/* Dual-pane layout */}
            <div className="flex" style={{ height: 'calc(100vh - 2.5rem)' }}>
                {/* Left: Balances */}
                <div className="w-[28rem] min-w-[20rem] shrink-0 overflow-auto border-r border-gray-700 bg-gray-900 text-gray-100">
                    <BalancePanel balances={balances} error={balanceError} />
                </div>

                {/* Right: Editor */}
                <div className="flex-1 overflow-hidden bg-[#1e1e1e]">
                    <JournalEditor content={content} onChange={handleChange} />
                </div>
            </div>
        </>
    );
}
