import { useState, useCallback, useEffect } from "react";
import { Head, usePage } from "@inertiajs/react";
import JournalEditor from "@/Components/JournalEditor";
import BalancePanel from "@/Components/BalancePanel";
import JournalPageHeader from "@/Components/JournalPageHeader";
import Modal from "@/Components/Modal";

export default function Show({
    journalFile,
    content: initialContent,
    contentHash,
    balances: initialBalances,
    ok: initialOk,
    stderr: initialStderr,
}) {
    const flash = usePage().props.flash;
    const [flashMsg, setFlashMsg] = useState(flash?.success ?? null);
    const [content, setContent] = useState(initialContent ?? "");
    const [baseHash, setBaseHash] = useState(contentHash ?? null);
    const [balances, setBalances] = useState(initialBalances ?? []);
    const [balanceError, setBalanceError] = useState(
        initialOk === false ? initialStderr || "Balance fetch failed." : null,
    );
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [saved, setSaved] = useState(false);
    const [conflict, setConflict] = useState(false);
    const [copied, setCopied] = useState(false);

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
                body: JSON.stringify({ content, base_hash: baseHash }),
            });

            const json = await res.json();

            if (res.status === 409 && json.conflict) {
                setConflict(true);
                return;
            }

            if (json.ok) {
                setBalances(json.balances ?? []);
                setBalanceError(json.stderr ? json.stderr : null);
                setBaseHash(json.contentHash ?? baseHash);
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

    async function handleCopyChanges() {
        try {
            await navigator.clipboard.writeText(content);
            setCopied(true);
            setTimeout(() => setCopied(false), 3000);
        } catch {
            const ta = document.createElement("textarea");
            ta.value = content;
            ta.style.cssText = "position:fixed;left:-9999px";
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            setCopied(true);
            setTimeout(() => {
                document.body.removeChild(ta);
                setCopied(false);
            }, 5000);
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

            <Modal show={conflict} maxWidth="sm" panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <div className="p-6">
                    <h2 className="mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100">Conflict</h2>
                    <p className="mb-4 text-xs text-gray-600 dark:text-gray-400">
                        This journal was changed in another tab or session. Your unsaved changes are still in the editor.
                    </p>
                    <div className="flex items-center justify-end gap-2">
                        <button
                            onClick={handleCopyChanges}
                            className="rounded px-3 py-1.5 text-xs font-medium text-gray-500 transition-colors hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200"
                        >
                            {copied ? "Copied!" : "Copy my changes"}
                        </button>
                        <button
                            onClick={() => window.location.reload()}
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500"
                        >
                            Reload latest
                        </button>
                    </div>
                </div>
            </Modal>
        </>
    );
}
