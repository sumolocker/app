import { useState, useCallback, useEffect } from "react";
import { Head, usePage } from "@inertiajs/react";
import JournalEditor from "@/Components/JournalEditor";
import BalancePanel from "@/Components/BalancePanel";
import JournalPageHeader from "@/Components/JournalPageHeader";

export default function Show({
    journalFile,
    content: initialContent,
    balances: initialBalances,
    ok: initialOk,
    stderr: initialStderr,
}) {
    const flash = usePage().props.flash;
    const [flashMsg, setFlashMsg] = useState(flash?.success ?? null);
    const [content, setContent] = useState(initialContent ?? "");
    const [balances, setBalances] = useState(initialBalances ?? []);
    const [balanceError, setBalanceError] = useState(
        initialOk === false ? initialStderr || "Balance fetch failed." : null,
    );
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [saved, setSaved] = useState(false);

    useEffect(() => {
        if (!flashMsg) return;
        const timer = setTimeout(() => setFlashMsg(null), 5000);
        return () => clearTimeout(timer);
    }, [flashMsg]);

    const handleChange = useCallback((value) => {
        setContent(value);
        setSaved(false);
    }, []);

    async function handleSave() {
        setSaving(true);
        setError(null);
        setSaved(false);

        try {
            const res = await fetch(route("journals.update", journalFile.id), {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector('meta[name="csrf-token"]')
                            ?.content ?? "",
                    Accept: "application/json",
                },
                body: JSON.stringify({ content }),
            });

            const json = await res.json();

            if (json.ok) {
                setBalances(json.balances ?? []);
                setBalanceError(json.stderr ? json.stderr : null);
                setSaved(true);
            } else {
                setError(json.stderr ?? "Unknown error.");
            }
        } catch (e) {
            setError(e.message);
        } finally {
            setSaving(false);
        }
    }

    const saveActions = (
        <div className="flex items-center gap-3">
            <span
                className={`text-xs text-green-600 dark:text-green-400 transition-opacity ${saved ? "opacity-100" : "opacity-0"}`}
            >
                Saved
            </span>
            <button
                onClick={handleSave}
                disabled={saving}
                className="rounded bg-indigo-600 px-3 py-1 text-xs font-medium text-white hover:bg-indigo-500 disabled:opacity-50"
            >
                {saving ? "Saving…" : "Save"}
            </button>
        </div>
    );

    return (
        <>
            <Head title={journalFile.name} />
            <JournalPageHeader
                journalFile={journalFile}
                active="editor"
                actions={saveActions}
            />

            {flashMsg && (
                <div className="flex items-center justify-between border-b border-green-300 bg-green-50 px-4 py-2 dark:border-green-800 dark:bg-green-950">
                    <p className="text-xs font-medium text-green-700 dark:text-green-300">{flashMsg}</p>
                    <button onClick={() => setFlashMsg(null)} className="text-xs text-green-600 hover:text-green-800 dark:text-green-400 dark:hover:text-green-200">&times;</button>
                </div>
            )}

            {error && (
                <div className="border-b border-red-300 bg-red-50 px-4 py-2 dark:border-red-800 dark:bg-red-950">
                    <p className="mb-1 text-xs font-semibold text-red-600 dark:text-red-400">
                        hledger error — journal not saved:
                    </p>
                    <pre className="whitespace-pre-wrap tabular-nums text-xs text-red-500 dark:text-red-300">
                        {error}
                    </pre>
                </div>
            )}

            <div className="flex" style={{ height: "calc(100vh - 2.5rem)" }}>
                <div className="w-[28rem] min-w-[20rem] shrink-0 overflow-auto border-r border-gray-200 bg-white text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                    <BalancePanel balances={balances} error={balanceError} />
                </div>

                <div className="flex-1 overflow-hidden bg-[#1e1e1e]">
                    <JournalEditor content={content} onChange={handleChange} />
                </div>
            </div>
        </>
    );
}
