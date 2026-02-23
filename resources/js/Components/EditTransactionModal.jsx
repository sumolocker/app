import { useState, useMemo } from "react";
import { router } from "@inertiajs/react";
import Modal from "@/Components/Modal";
import { PREFIX_ORDER, PREFIX_LABELS } from "@/Utils/accountPrefixes";

const DEFAULT_RELOAD_PROPS = ["transactions", "content", "contentHash", "balances", "ok", "stderr", "accounts", "commodity"];

function deriveType(account) {
    const prefix = account.split(":")[0];
    return PREFIX_ORDER.includes(prefix) ? prefix : "assets";
}

export default function EditTransactionModal({ journalId, txn, accounts = [], commodity = "", onClose, reloadProps }) {
    const [date, setDate] = useState(txn.date);
    const [description, setDescription] = useState(txn.description ?? "");
    const [postings, setPostings] = useState(
        txn.postings.map((p) => ({
            type: deriveType(p.account),
            account: p.account,
            amount: p.amountValue != null ? String(p.amountValue) : "",
        })),
    );
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState(null);

    const balanceSum = useMemo(() => {
        return postings.reduce((sum, p) => {
            const v = parseFloat(p.amount);
            return sum + (isNaN(v) ? 0 : v);
        }, 0);
    }, [postings]);

    const unbalanced = Math.abs(balanceSum) >= 0.005;

    function updatePosting(idx, field, value) {
        setPostings((prev) =>
            prev.map((p, i) => {
                if (i !== idx) return p;
                if (field === "type") return { ...p, type: value, account: "" };
                return { ...p, [field]: value };
            }),
        );
    }

    function addPosting() {
        setPostings((prev) => [...prev, { type: "assets", account: "", amount: "" }]);
    }

    function removePosting(idx) {
        if (postings.length <= 2) return;
        setPostings((prev) => prev.filter((_, i) => i !== idx));
    }

    async function handleSubmit(e) {
        e.preventDefault();
        setSubmitting(true);
        setError(null);

        try {
            const { data } = await window.axios.patch(
                route("journals.transactions.update", [journalId, txn.txId]),
                { date, description, postings },
            );

            if (data.ok) {
                router.reload({
                    only: reloadProps ?? DEFAULT_RELOAD_PROPS,
                });
                onClose();
            } else {
                setError(data.stderr || "Update failed.");
            }
        } catch (err) {
            const resp = err.response?.data;
            setError(resp?.stderr || resp?.message || err.message);
        } finally {
            setSubmitting(false);
        }
    }

    const canSubmit = date && postings.every((p) => p.account && p.amount !== "") && !submitting;

    return (
        <Modal show={true} onClose={onClose} maxWidth="lg" panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
            <form onSubmit={handleSubmit} className="p-6">
                <h2 className="mb-4 text-sm font-semibold text-gray-900 dark:text-gray-100">Edit Transaction</h2>

                {error && (
                    <div className="mb-4 rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-700 dark:bg-red-950">
                        <pre className="whitespace-pre-wrap text-xs text-red-600 dark:text-red-300">{error}</pre>
                    </div>
                )}

                <div className="mb-4 grid grid-cols-2 gap-4">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Date</label>
                        <input
                            type="date"
                            value={date}
                            onChange={(e) => setDate(e.target.value)}
                            className="w-full rounded border border-gray-300 bg-white px-2 py-1.5 text-xs text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                            required
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Description</label>
                        <input
                            type="text"
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder="e.g. Rent payment"
                            className="w-full rounded border border-gray-300 bg-white px-2 py-1.5 text-xs text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                            maxLength={255}
                        />
                    </div>
                </div>

                <div className="mb-1">
                    <label className="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Postings</label>
                </div>

                <div className="mb-4 space-y-2">
                    {postings.map((posting, idx) => {
                        const prefix = posting.type + ":";
                        const filtered = accounts.filter((a) => a.startsWith(prefix));

                        return (
                            <div key={idx} className="flex items-center gap-2">
                                <select
                                    value={posting.type}
                                    onChange={(e) => updatePosting(idx, "type", e.target.value)}
                                    className="w-28 shrink-0 rounded border border-gray-300 bg-white px-2 py-1.5 text-xs text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                                >
                                    {PREFIX_ORDER.map((t) => (
                                        <option key={t} value={t}>{PREFIX_LABELS[t]}</option>
                                    ))}
                                </select>

                                <select
                                    value={posting.account}
                                    onChange={(e) => updatePosting(idx, "account", e.target.value)}
                                    className="min-w-0 flex-1 rounded border border-gray-300 bg-white px-2 py-1.5 text-xs text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                                    required
                                >
                                    <option value="">Select account…</option>
                                    {filtered.map((a) => (
                                        <option key={a} value={a}>{a.slice(prefix.length)}</option>
                                    ))}
                                </select>

                                <div className="flex items-center gap-1">
                                    <input
                                        type="number"
                                        step="any"
                                        value={posting.amount}
                                        onChange={(e) => updatePosting(idx, "amount", e.target.value)}
                                        placeholder="0.00"
                                        className="w-28 rounded border border-gray-300 bg-white px-2 py-1.5 text-right text-xs tabular-nums text-gray-900 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                                        required
                                    />
                                    {commodity && (
                                        <span className="text-xs text-gray-500 dark:text-gray-400">{commodity}</span>
                                    )}
                                </div>

                                {postings.length > 2 && (
                                    <button
                                        type="button"
                                        onClick={() => removePosting(idx)}
                                        className="text-xs text-red-500 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300"
                                        title="Remove posting"
                                    >
                                        &times;
                                    </button>
                                )}
                            </div>
                        );
                    })}
                </div>

                <button
                    type="button"
                    onClick={addPosting}
                    className="mb-4 text-xs font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                >
                    + Add posting
                </button>

                {unbalanced && (
                    <div className="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-2 dark:border-amber-700 dark:bg-amber-950">
                        <p className="text-xs text-amber-700 dark:text-amber-300">
                            Postings are unbalanced by {balanceSum.toFixed(2)}{commodity ? ` ${commodity}` : ""}. hledger will reject unbalanced transactions.
                        </p>
                    </div>
                )}

                <div className="flex items-center justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded px-3 py-1.5 text-xs font-medium text-gray-500 transition-colors hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        disabled={!canSubmit}
                        className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500 disabled:opacity-50"
                    >
                        {submitting ? "Saving…" : "Save"}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
