import { Head, Link, router } from "@inertiajs/react";
import { useEffect, useState } from "react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import Modal from "@/Components/Modal";
import NewTransactionModal from "@/Components/NewTransactionModal";
import EditTransactionModal from "@/Components/EditTransactionModal";
import WarningPill from "@/Components/WarningPill";
import useDateInputGuard from "@/Hooks/useDateInputGuard";

const ACCOUNT_TYPES = [
    { label: "All", value: "all" },
    { label: "Assets", value: "assets" },
    { label: "Liabilities", value: "liabilities" },
    { label: "Equity", value: "equity" },
    { label: "Income", value: "income" },
    { label: "Expenses", value: "expenses" },
];

export default function Transactions({
    journalFile,
    transactions = {},
    ok,
    stderr,
    accounts = [],
    commodity = "",
    from,
    to,
    q,
    accountType: appliedAccountType = "all",
    dateWarning,
}) {
    const [showTxModal, setShowTxModal] = useState(false);
    const [search, setSearch] = useState(q ?? "");
    const [accountType, setAccountType] = useState(appliedAccountType ?? "all");
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [deleteError, setDeleteError] = useState(null);
    const [deleteLoading, setDeleteLoading] = useState(false);

    // TODO: Remove fallback once all environments return paginator-shaped transactions.
    const transactionsList = transactions?.data ?? [];
    const paginationLinks = transactions?.links ?? [];
    const paginationMeta = transactions?.meta ?? transactions ?? {};

    useEffect(() => {
        setAccountType(appliedAccountType ?? "all");
    }, [appliedAccountType]);

    const fromGuard = useDateInputGuard(from ?? "");
    const toGuard = useDateInputGuard(to ?? "");

    const rangeInvalid =
        fromGuard.value !== "" && toGuard.value !== "" && fromGuard.value > toGuard.value;
    const anyCleared = fromGuard.cleared || toGuard.cleared;
    const applyDisabled = rangeInvalid;

    function applyFilter() {
        if (applyDisabled) return;
        const params = {};
        if (fromGuard.value) params.from = fromGuard.value;
        if (toGuard.value) params.to = toGuard.value;
        if (search.trim()) params.q = search.trim();
        if (accountType !== "all") params.account_type = accountType;
        if (paginationMeta?.per_page) params.per_page = paginationMeta.per_page;
        params.page = 1;
        router.get(
            route("journals.transactions", journalFile.id),
            params,
            { preserveState: true },
        );
    }

    function clearFilter() {
        fromGuard.reset();
        toGuard.reset();
        setSearch("");
        setAccountType("all");
        const params = {};
        if (paginationMeta?.per_page) params.per_page = paginationMeta.per_page;
        router.get(route("journals.transactions", journalFile.id), params, {
            preserveState: true,
        });
    }

    async function handleDelete() {
        setDeleteLoading(true);
        setDeleteError(null);
        try {
            const { data } = await window.axios.delete(
                route("journals.transactions.delete", [journalFile.id, deleting]),
            );
            if (data.ok) {
                setDeleting(null);
                router.reload({
                    only: ["transactions", "content", "contentHash", "balances", "ok", "stderr", "accounts", "commodity"],
                });
            } else {
                setDeleteError(data.stderr || "Delete failed.");
            }
        } catch (err) {
            setDeleteError(
                err.response?.data?.stderr || err.response?.data?.message || err.message,
            );
        } finally {
            setDeleteLoading(false);
        }
    }

    const hasFilters = from || to || q || accountType !== "all";
    const total = paginationMeta?.total ?? transactionsList.length;
    const summaryText = accountType === "all"
        ? `Showing ${paginationMeta?.from ?? 0}-${paginationMeta?.to ?? 0} of ${total}`
        : `Showing ${transactionsList.length} on this page (filtered) • Total ${total}`;

    function linkLabel(label = "") {
        return label
            .replace(/<[^>]*>/g, "")
            .replace(/&laquo;/g, "«")
            .replace(/&raquo;/g, "»")
            .replace(/&amp;/g, "&")
            .trim();
    }

    return (
        <>
            <Head title={`${journalFile.name} — Transactions`} />
            <JournalPageHeader
                journalFile={journalFile}
                active="transactions"
                ok={ok}
                stderr={stderr}
            />

            <div className="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-900 dark:text-gray-100">
                <div className="mx-auto max-w-5xl px-6 py-8">
                    <div className="mb-6 flex items-center justify-between">
                        <h1 className="text-3xl font-semibold">Transactions</h1>
                        <button
                            type="button"
                            onClick={() => setShowTxModal(true)}
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500"
                        >
                            + Transaction
                        </button>
                    </div>

                    <div className="mb-6">
                        <div className="flex flex-wrap items-center gap-3">
                            <label className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                From
                            </label>
                            <input
                                key={"from-" + fromGuard.inputKey}
                                type="date"
                                value={fromGuard.value}
                                {...fromGuard.inputProps}
                                onKeyDown={(e) => {
                                    fromGuard.inputProps.onKeyDown(e);
                                    if (e.key === "Enter") applyFilter();
                                }}
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            />
                            <label className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                To
                            </label>
                            <input
                                key={"to-" + toGuard.inputKey}
                                type="date"
                                value={toGuard.value}
                                {...toGuard.inputProps}
                                onKeyDown={(e) => {
                                    toGuard.inputProps.onKeyDown(e);
                                    if (e.key === "Enter") applyFilter();
                                }}
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            />
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                onKeyDown={(e) => { if (e.key === "Enter") applyFilter(); }}
                                placeholder="Search description…"
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 placeholder:text-gray-400 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:placeholder:text-gray-500"
                            />
                            <select
                                value={accountType}
                                onChange={(e) => setAccountType(e.target.value)}
                                className="w-36 rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            >
                                {ACCOUNT_TYPES.map((t) => (
                                    <option key={t.value} value={t.value}>{t.label}</option>
                                ))}
                            </select>
                            <button
                                onClick={applyFilter}
                                disabled={applyDisabled}
                                className="rounded bg-indigo-600 px-3 py-1 text-xs font-medium text-white transition-colors hover:bg-indigo-500 disabled:opacity-50"
                            >
                                Apply
                            </button>
                            {hasFilters && (
                                <button
                                    onClick={clearFilter}
                                    className="text-xs text-gray-500 underline transition-colors hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200"
                                >
                                    Clear
                                </button>
                            )}
                        </div>
                        <div className="mt-1.5 min-h-[1.5rem]">
                            {dateWarning ? (
                                <WarningPill>{dateWarning} Showing unfiltered results.</WarningPill>
                            ) : anyCleared ? (
                                <WarningPill>Invalid or incomplete date. Please enter a valid date.</WarningPill>
                            ) : rangeInvalid ? (
                                <WarningPill>From date must be on or before To date.</WarningPill>
                            ) : null}
                        </div>
                    </div>

                    {transactionsList.length === 0 ? (
                        <p className="py-12 text-center text-sm text-gray-400 dark:text-gray-500">
                            No transactions found.
                        </p>
                    ) : (
                        <div className="overflow-x-auto rounded border border-gray-200 dark:border-gray-700">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-gray-200 bg-gray-100 dark:border-gray-700 dark:bg-gray-800">
                                    <tr>
                                        <th className="whitespace-nowrap px-4 py-2 text-xs font-medium text-gray-500 dark:text-gray-400">Date</th>
                                        <th className="px-4 py-2 text-xs font-medium text-gray-500 dark:text-gray-400">Description</th>
                                        <th className="px-4 py-2 text-xs font-medium text-gray-500 dark:text-gray-400">Postings</th>
                                        <th className="w-16 px-4 py-2"></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                                    {transactionsList.map((txn, index) => (
                                        <tr key={txn.txId ?? `${txn.date}-${txn.description}-${index}`} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                                            <td className="whitespace-nowrap px-4 py-2 tabular-nums text-gray-900 dark:text-gray-100">
                                                {txn.date}
                                            </td>
                                            <td className="px-4 py-2 text-gray-900 dark:text-gray-100">
                                                {txn.description || (
                                                    <span className="italic text-gray-400 dark:text-gray-500">No description</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2">
                                                <div className="flex flex-col gap-0.5">
                                                    {txn.postings.map((p, i) => (
                                                        <span key={i} className="text-xs text-gray-600 dark:text-gray-400">
                                                            <span className="font-medium text-gray-700 dark:text-gray-300">{p.account}</span>
                                                            {" "}
                                                            <span className="tabular-nums">{p.amount}</span>
                                                        </span>
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {!txn.synthetic && (
                                                    <div className="flex justify-end gap-2">
                                                        <button
                                                            onClick={() => setEditing(txn)}
                                                            className="text-xs text-indigo-500 transition-colors hover:text-indigo-700 dark:text-indigo-400 dark:hover:text-indigo-300"
                                                        >
                                                            Edit
                                                        </button>
                                                        <button
                                                            onClick={() => { setDeleting(txn.txId); setDeleteError(null); }}
                                                            className="text-xs text-red-500 transition-colors hover:text-red-700 dark:text-red-400 dark:hover:text-red-300"
                                                        >
                                                            Delete
                                                        </button>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {transactionsList.length > 0 && (
                        <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                            <p className="text-xs text-gray-500 dark:text-gray-400">{summaryText}</p>
                            <div className="flex flex-wrap items-center gap-1">
                                {paginationLinks.map((link, index) => {
                                    const baseClass = "rounded border px-2.5 py-1 text-xs";
                                    if (link.url === null) {
                                        return (
                                            <span
                                                key={`page-link-${index}`}
                                                className={`${baseClass} cursor-not-allowed border-gray-200 text-gray-400 dark:border-gray-700 dark:text-gray-500`}
                                            >
                                                {linkLabel(link.label)}
                                            </span>
                                        );
                                    }

                                    return (
                                        <Link
                                            key={`page-link-${index}`}
                                            href={link.url}
                                            preserveScroll
                                            preserveState
                                            className={
                                                link.active
                                                    ? `${baseClass} border-indigo-600 bg-indigo-600 text-white`
                                                    : `${baseClass} border-gray-300 text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800`
                                            }
                                        >
                                            {linkLabel(link.label)}
                                        </Link>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {showTxModal && (
                <NewTransactionModal
                    journalId={journalFile.id}
                    accounts={accounts}
                    commodity={commodity}
                    reloadProps={["transactions", "ok", "stderr", "accounts", "commodity"]}
                    onClose={() => setShowTxModal(false)}
                />
            )}

            {editing && (
                <EditTransactionModal
                    journalId={journalFile.id}
                    txn={editing}
                    accounts={accounts}
                    commodity={commodity}
                    onClose={() => setEditing(null)}
                />
            )}

            <Modal show={!!deleting} onClose={() => setDeleting(null)} maxWidth="sm"
                panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <div className="p-6">
                    <h2 className="mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100">
                        Delete transaction
                    </h2>
                    <p className="mb-4 text-xs text-gray-600 dark:text-gray-400">
                        This will permanently remove the transaction from the journal. This cannot be undone.
                    </p>
                    {deleteError && (
                        <div className="mb-3 rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-800 dark:bg-red-950">
                            <p className="text-xs text-red-600 dark:text-red-300">{deleteError}</p>
                        </div>
                    )}
                    <div className="flex justify-end gap-2">
                        <button
                            onClick={() => setDeleting(null)}
                            className="rounded px-3 py-1.5 text-xs font-medium text-gray-500 transition-colors hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200"
                        >
                            Cancel
                        </button>
                        <button
                            onClick={handleDelete}
                            disabled={deleteLoading}
                            className="rounded bg-red-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-red-500 disabled:opacity-50"
                        >
                            {deleteLoading ? "Deleting..." : "Delete"}
                        </button>
                    </div>
                </div>
            </Modal>
        </>
    );
}
