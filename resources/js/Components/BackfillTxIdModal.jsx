import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import Modal from "@/Components/Modal";

export default function BackfillTxIdModal({ journalId, onClose }) {
    const [loading, setLoading] = useState(true);
    const [applying, setApplying] = useState(false);
    const [preview, setPreview] = useState(null);
    const [error, setError] = useState(null);
    const [result, setResult] = useState(null);

    useEffect(() => {
        window.axios
            .get(route("journals.tools.backfillTxId", journalId))
            .then(({ data }) => {
                if (data.ok) {
                    setPreview(data);
                } else {
                    setError(data.stderr || "Failed to load preview.");
                }
            })
            .catch((err) => {
                setError(err.response?.data?.stderr || err.message || "Network error.");
            })
            .finally(() => setLoading(false));
    }, [journalId]);

    function handleApply() {
        setApplying(true);
        setError(null);

        window.axios
            .post(route("journals.tools.backfillTxId.apply", journalId))
            .then(({ data }) => {
                if (data.ok) {
                    setResult(data);
                    router.reload({
                        only: ["content", "contentHash", "balances", "ok", "stderr", "accounts", "commodity"],
                    });
                    onClose();
                } else {
                    setError(data.stderr || "Failed to apply.");
                }
            })
            .catch((err) => {
                setError(err.response?.data?.stderr || err.message || "Network error.");
            })
            .finally(() => setApplying(false));
    }

    return (
        <Modal show onClose={onClose} maxWidth="md" panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
            <div className="flex min-h-[12rem] flex-col p-6">
                <h2 className="mb-4 text-sm font-semibold text-gray-900 dark:text-gray-100">
                    Backfill tx-id
                </h2>

                <div className="flex-1">
                    {loading && (
                        <p className="text-xs text-gray-500 dark:text-gray-400">Scanning transactions...</p>
                    )}

                    {error && (
                        <div className="mb-4 rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-800 dark:bg-red-950">
                            <pre className="whitespace-pre-wrap text-xs text-red-600 dark:text-red-300">{error}</pre>
                        </div>
                    )}

                    {!loading && preview && preview.missingCount === 0 && (
                        <p className="text-xs text-gray-600 dark:text-gray-400">
                            All transactions already have a tx-id. Nothing to do.
                        </p>
                    )}

                    {!loading && preview && preview.missingCount > 0 && (
                        <div>
                            <p className="mb-3 text-xs text-gray-600 dark:text-gray-400">
                                Found <span className="font-semibold text-gray-900 dark:text-gray-100">{preview.missingCount}</span> transaction{preview.missingCount !== 1 ? "s" : ""} without tx-id.
                            </p>

                            {preview.preview.length > 0 && (
                                <div className="max-h-48 overflow-auto rounded border border-gray-200 dark:border-gray-700">
                                    <table className="w-full text-xs">
                                        <thead className="bg-gray-50 dark:bg-gray-900">
                                            <tr>
                                                <th className="px-3 py-1.5 text-left font-medium text-gray-500 dark:text-gray-400">Date</th>
                                                <th className="px-3 py-1.5 text-left font-medium text-gray-500 dark:text-gray-400">Description</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                                            {preview.preview.map((item, i) => (
                                                <tr key={i}>
                                                    <td className="whitespace-nowrap px-3 py-1.5 tabular-nums text-gray-700 dark:text-gray-300">{item.date}</td>
                                                    <td className="px-3 py-1.5 text-gray-700 dark:text-gray-300">
                                                        {item.description || <span className="italic text-gray-400 dark:text-gray-500">No description</span>}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {preview.missingCount > preview.preview.length && (
                                <p className="mt-1 text-xs text-gray-400 dark:text-gray-500">
                                    ...and {preview.missingCount - preview.preview.length} more.
                                </p>
                            )}
                        </div>
                    )}
                </div>

                <div className="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded px-3 py-1.5 text-xs font-medium text-gray-500 transition-colors hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200"
                    >
                        {preview?.missingCount === 0 ? "Close" : "Cancel"}
                    </button>
                    {preview && preview.missingCount > 0 && (
                        <button
                            type="button"
                            onClick={handleApply}
                            disabled={applying}
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500 disabled:opacity-50"
                        >
                            {applying ? "Applying..." : `Apply (${preview.missingCount})`}
                        </button>
                    )}
                </div>
            </div>
        </Modal>
    );
}
