import { useState, useCallback, useEffect, useRef } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import JournalEditor from "@/Components/JournalEditor";
import BalancePanel from "@/Components/BalancePanel";
import JournalPageHeader from "@/Components/JournalPageHeader";
import Modal from "@/Components/Modal";
import NewTransactionModal from "@/Components/NewTransactionModal";
import NewAccountModal from "@/Components/NewAccountModal";
import BackfillTxIdModal from "@/Components/BackfillTxIdModal";
import { copyToClipboard } from "@/Utils/clipboard";

function FlashBanner({ message, onDismiss }) {
    return (
        <div className="flex items-center justify-between border-b border-green-300 bg-green-50 px-4 py-2 dark:border-green-800 dark:bg-green-950">
            <p className="text-xs font-medium text-green-700 dark:text-green-300">
                {message}
            </p>
            <button
                onClick={onDismiss}
                className="text-xs text-green-600 hover:text-green-800 dark:text-green-400 dark:hover:text-green-200"
            >
                &times;
            </button>
        </div>
    );
}

function HledgerErrorBanner({ stderr }) {
    return (
        <div className="border-b border-red-300 bg-red-50 px-4 py-2 dark:border-red-800 dark:bg-red-950">
            <p className="mb-1 text-xs font-semibold text-red-600 dark:text-red-400">
                hledger error — journal not saved:
            </p>
            <pre className="whitespace-pre-wrap tabular-nums text-xs text-red-500 dark:text-red-300">
                {stderr}
            </pre>
        </div>
    );
}

export default function Show({
    journalFile,
    content: initialContent,
    contentHash,
    balances: initialBalances,
    ok: initialOk,
    stderr: initialStderr,
    accounts = [],
    commodity = "",
}) {
    const flash = usePage().props.flash;
    const [flashMsg, setFlashMsg] = useState(flash?.success ?? null);
    const [flashErr, setFlashErr] = useState(flash?.error ?? null);
    const [normaliseSummary, setNormaliseSummary] = useState(
        flash?.normaliseSummary ?? null,
    );
    const [normaliseDetailsOpen, setNormaliseDetailsOpen] = useState(false);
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
    const [showTxModal, setShowTxModal] = useState(false);
    const [showAcctModal, setShowAcctModal] = useState(false);
    const [showBackfillModal, setShowBackfillModal] = useState(false);
    const [dirty, setDirty] = useState(false);
    const [pendingAction, setPendingAction] = useState(null);
    const [pendingServerUpdate, setPendingServerUpdate] = useState(null);
    const [toolsOpen, setToolsOpen] = useState(false);
    const toolsRef = useRef(null);
    const lastAppliedHash = useRef(contentHash ?? null);

    useEffect(() => {
        if (!flashMsg) return;
        const timer = setTimeout(() => setFlashMsg(null), 5000);
        return () => clearTimeout(timer);
    }, [flashMsg]);

    useEffect(() => {
        if (!flashErr) return;
        const timer = setTimeout(() => setFlashErr(null), 7000);
        return () => clearTimeout(timer);
    }, [flashErr]);

    useEffect(() => {
        setFlashMsg(flash?.success ?? null);
    }, [flash?.success]);

    useEffect(() => {
        setFlashErr(flash?.error ?? null);
    }, [flash?.error]);

    useEffect(() => {
        setNormaliseSummary(flash?.normaliseSummary ?? null);
        setNormaliseDetailsOpen(false);
    }, [flash?.normaliseSummary]);

    useEffect(() => {
        if (!toolsOpen) return;
        function handleClick(e) {
            if (toolsRef.current && !toolsRef.current.contains(e.target))
                setToolsOpen(false);
        }
        document.addEventListener("mousedown", handleClick);
        return () => document.removeEventListener("mousedown", handleClick);
    }, [toolsOpen]);

    function guardedOpen(openFn) {
        setToolsOpen(false);
        if (dirty) {
            setPendingAction(() => openFn);
        } else {
            openFn();
        }
    }

    function applyServerProps(props) {
        setContent(props.content ?? "");
        setBaseHash(props.contentHash ?? null);
        setBalances(props.balances ?? []);
        setBalanceError(
            props.ok === false ? props.stderr || "Balance fetch failed." : null,
        );
        lastAppliedHash.current = props.contentHash;
        setPendingServerUpdate(null);
        setDirty(false);
        setSaved(false);
        setError(null);
    }

    useEffect(() => {
        if (contentHash === lastAppliedHash.current) return;

        if (!dirty) {
            applyServerProps({
                content: initialContent,
                contentHash,
                balances: initialBalances,
                ok: initialOk,
                stderr: initialStderr,
            });
        } else {
            setPendingServerUpdate({
                content: initialContent,
                contentHash,
                balances: initialBalances,
                ok: initialOk,
                stderr: initialStderr,
            });
        }
    }, [
        initialContent,
        contentHash,
        initialBalances,
        initialOk,
        initialStderr,
    ]);

    const handleChange = useCallback((value) => {
        setContent(value);
        setSaved(false);
        setDirty(true);
    }, []);

    async function handleSave() {
        setSaving(true);
        setError(null);
        setSaved(false);

        try {
            const { data: json, status } = await window.axios.put(
                route("journals.update", journalFile.id),
                { content, base_hash: baseHash },
            );

            if (json.ok) {
                setBalances(json.balances ?? []);
                setBalanceError(
                    json.balanceOk === false
                        ? json.stderr || "Balance fetch failed."
                        : null,
                );
                setBaseHash(json.contentHash ?? baseHash);
                lastAppliedHash.current = json.contentHash ?? baseHash;
                setPendingServerUpdate(null);
                setSaved(true);
                setDirty(false);
            } else {
                setError(json.stderr ?? "Unknown error.");
            }
        } catch (e) {
            if (e.response?.status === 409 && e.response?.data?.conflict) {
                setConflict(true);
            } else {
                const resp = e.response?.data;
                setError(resp?.stderr ?? resp?.message ?? e.message);
            }
        } finally {
            setSaving(false);
        }
    }

    async function handleCopyChanges() {
        await copyToClipboard(content);
        setCopied(true);
        setTimeout(() => setCopied(false), 3000);
    }

    function handleNormalise() {
        const confirmed = window.confirm(
            "Normalise account names now? This rewrites account directives and posting account names to canonical lowercase-dash format.",
        );
        if (!confirmed) return;

        router.post(
            route("journals.normaliseAccounts", journalFile.id),
            {},
            {
                preserveScroll: true,
            },
        );
    }

    const saveActions = (
        <div className="flex items-center gap-3 whitespace-nowrap">
            <button
                onClick={handleSave}
                disabled={saving}
                className="rounded bg-indigo-600 px-3 py-1 text-xs font-medium text-white hover:bg-indigo-500 disabled:opacity-50"
            >
                {saving ? "Saving…" : "Save"}
            </button>
            <div className="relative" ref={toolsRef}>
                <button
                    type="button"
                    onClick={() => setToolsOpen((o) => !o)}
                    className="rounded border border-indigo-500 px-3 py-1 text-xs font-medium text-indigo-600 hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-indigo-950"
                >
                    Tools ▾
                </button>
                {toolsOpen && (
                    <div className="absolute left-0 z-50 mt-1 w-44 rounded border border-gray-200 bg-white py-1 shadow-lg dark:border-gray-700 dark:bg-gray-800">
                        <button
                            type="button"
                            onClick={() =>
                                guardedOpen(() => setShowTxModal(true))
                            }
                            className="block w-full px-4 py-1.5 text-left text-xs text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            + Transaction
                        </button>
                        <button
                            type="button"
                            onClick={() =>
                                guardedOpen(() => setShowAcctModal(true))
                            }
                            className="block w-full px-4 py-1.5 text-left text-xs text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            + Account
                        </button>
                        <hr className="my-1 border-gray-200 dark:border-gray-700" />
                        <button
                            type="button"
                            onClick={() =>
                                guardedOpen(() => setShowBackfillModal(true))
                            }
                            className="block w-full px-4 py-1.5 text-left text-xs text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            Backfill tx-id
                        </button>
                        <button
                            type="button"
                            onClick={() => guardedOpen(handleNormalise)}
                            className="block w-full px-4 py-1.5 text-left text-xs text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            Normalise Accounts
                        </button>
                    </div>
                )}
            </div>
            {saved && (
                <span className="text-xs text-green-600 dark:text-green-400">
                    Saved
                </span>
            )}
        </div>
    );

    return (
        <>
            <Head title={journalFile.name} />
            <JournalPageHeader journalFile={journalFile} active="editor" />

            {flashMsg && (
                <FlashBanner
                    message={flashMsg}
                    onDismiss={() => setFlashMsg(null)}
                />
            )}

            {flashErr && (
                <div className="flex items-center justify-between border-b border-red-300 bg-red-50 px-4 py-2 dark:border-red-800 dark:bg-red-950">
                    <p className="text-xs font-medium text-red-700 dark:text-red-300">
                        {flashErr}
                    </p>
                    <button
                        onClick={() => setFlashErr(null)}
                        className="text-xs text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-200"
                    >
                        &times;
                    </button>
                </div>
            )}

            {error && <HledgerErrorBanner stderr={error} />}

            {normaliseSummary && (
                <div className="border-b border-gray-200 bg-white px-4 py-2 dark:border-gray-700 dark:bg-gray-900">
                    <div className="flex items-center justify-between gap-4">
                        <p className="text-xs text-gray-600 dark:text-gray-300">
                            Normalise summary:{" "}
                            {normaliseSummary.replacements ?? 0} replacement(s),{" "}
                            {normaliseSummary.collisions?.length ?? 0} collision
                            group(s), {normaliseSummary.skipped?.length ?? 0}{" "}
                            skipped line(s).
                        </p>
                        <button
                            type="button"
                            onClick={() =>
                                setNormaliseDetailsOpen((open) => !open)
                            }
                            className="text-xs font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                        >
                            {normaliseDetailsOpen
                                ? "Hide details"
                                : "View details"}
                        </button>
                    </div>
                    {normaliseDetailsOpen && (
                        <div className="mt-2 space-y-2 text-xs text-gray-600 dark:text-gray-300">
                            <p>
                                directivesChanged:{" "}
                                {normaliseSummary.directivesChanged ?? 0} |
                                postingsChanged:{" "}
                                {normaliseSummary.postingsChanged ?? 0}
                            </p>
                            {normaliseSummary.renames?.length > 0 && (
                                <div>
                                    <p className="font-medium text-gray-800 dark:text-gray-200">
                                        Renames
                                    </p>
                                    <div className="max-h-24 overflow-auto rounded border border-gray-200 p-2 dark:border-gray-700">
                                        {normaliseSummary.renames
                                            .slice(0, 20)
                                            .map((row, idx) => (
                                                <p key={idx}>
                                                    {row.from} {"->"} {row.to} (
                                                    {row.count}))
                                                </p>
                                            ))}
                                    </div>
                                </div>
                            )}
                            {normaliseSummary.collisions?.length > 0 && (
                                <div>
                                    <p className="font-medium text-gray-800 dark:text-gray-200">
                                        Collisions
                                    </p>
                                    <div className="max-h-24 overflow-auto rounded border border-gray-200 p-2 dark:border-gray-700">
                                        {normaliseSummary.collisions
                                            .slice(0, 20)
                                            .map((row, idx) => (
                                                <p key={idx}>
                                                    {row.canonical}:{" "}
                                                    {row.originals.join(", ")}
                                                </p>
                                            ))}
                                    </div>
                                </div>
                            )}
                            {normaliseSummary.skipped?.length > 0 && (
                                <div>
                                    <p className="font-medium text-gray-800 dark:text-gray-200">
                                        Skipped
                                    </p>
                                    <div className="max-h-24 overflow-auto rounded border border-gray-200 p-2 dark:border-gray-700">
                                        {normaliseSummary.skipped
                                            .slice(0, 20)
                                            .map((row, idx) => (
                                                <p key={idx}>
                                                    line {row.line} [{row.type}]{" "}
                                                    {row.value} ({row.reason})
                                                </p>
                                            ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}

            {pendingServerUpdate && (
                <div className="flex items-center justify-between border-b border-amber-300 bg-amber-50 px-4 py-2 dark:border-amber-700 dark:bg-amber-950">
                    <p className="text-xs font-medium text-amber-700 dark:text-amber-300">
                        Journal changed elsewhere. Reload to update (discards
                        unsaved edits).
                        <span className="ml-1 font-normal text-amber-600 dark:text-amber-400">
                            This can happen if you created a transaction,
                            account, or edited in another tab.
                        </span>
                    </p>
                    <div className="flex gap-2">
                        <button
                            onClick={() => setPendingServerUpdate(null)}
                            className="text-xs text-amber-600 transition-colors hover:text-amber-800 dark:text-amber-400 dark:hover:text-amber-200"
                        >
                            Dismiss
                        </button>
                        <button
                            onClick={() =>
                                applyServerProps(pendingServerUpdate)
                            }
                            className="text-xs font-semibold text-amber-700 transition-colors hover:text-amber-900 dark:text-amber-300 dark:hover:text-amber-100"
                        >
                            Reload
                        </button>
                    </div>
                </div>
            )}

            <div className="flex" style={{ height: "calc(100vh - 2.5rem)" }}>
                <div className="w-[28rem] min-w-[20rem] shrink-0 overflow-auto border-r border-gray-200 bg-white text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                    <BalancePanel balances={balances} error={balanceError} />
                </div>

                <div className="flex flex-1 flex-col overflow-hidden bg-[#eff1f5] dark:bg-[#172034]">
                    <div className="flex items-center gap-3 border-b border-gray-200 bg-[#e6e9ef] py-1.5 pl-3 pr-3 dark:border-gray-700 dark:bg-[#111827]">
                        {saveActions}
                    </div>
                    <div className="flex-1 overflow-hidden">
                        <JournalEditor
                            content={content}
                            onChange={handleChange}
                        />
                    </div>
                </div>
            </div>

            <Modal
                show={conflict}
                maxWidth="sm"
                panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="p-6">
                    <h2 className="mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100">
                        Conflict
                    </h2>
                    <p className="mb-4 text-xs text-gray-600 dark:text-gray-400">
                        This journal was changed in another tab or session. Your
                        unsaved changes are still in the editor.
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

            <Modal
                show={!!pendingAction}
                maxWidth="sm"
                panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800"
            >
                <div className="p-6">
                    <h2 className="mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100">
                        Unsaved changes
                    </h2>
                    <p className="mb-4 text-xs text-gray-600 dark:text-gray-400">
                        You have unsaved edits. This action will refresh the
                        journal and overwrite your unsaved text.
                    </p>
                    <div className="flex items-center justify-end gap-2">
                        <button
                            onClick={() => setPendingAction(null)}
                            className="rounded px-3 py-1.5 text-xs font-medium text-gray-500 transition-colors hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200"
                        >
                            Cancel
                        </button>
                        <button
                            onClick={() => {
                                const fn = pendingAction;
                                setPendingAction(null);
                                setDirty(false);
                                if (pendingServerUpdate)
                                    applyServerProps(pendingServerUpdate);
                                fn();
                            }}
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500"
                        >
                            Continue
                        </button>
                    </div>
                </div>
            </Modal>

            {showTxModal && (
                <NewTransactionModal
                    journalId={journalFile.id}
                    accounts={accounts}
                    commodity={commodity}
                    onClose={() => setShowTxModal(false)}
                />
            )}

            {showAcctModal && (
                <NewAccountModal
                    journalId={journalFile.id}
                    reloadProps={[
                        "content",
                        "contentHash",
                        "balances",
                        "ok",
                        "stderr",
                        "accounts",
                        "commodity",
                    ]}
                    onClose={() => setShowAcctModal(false)}
                />
            )}

            {showBackfillModal && (
                <BackfillTxIdModal
                    journalId={journalFile.id}
                    onClose={() => setShowBackfillModal(false)}
                />
            )}
        </>
    );
}
