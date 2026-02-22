import { useState, useEffect } from "react";
import { router } from "@inertiajs/react";
import Modal from "@/Components/Modal";

const LEAF_RE = /^[a-z0-9-]+$/;

function computeNewFull(old, newLeaf) {
    const segs = old.split(":");
    segs[segs.length - 1] = newLeaf;
    return segs.join(":");
}

export default function RenameAccountModal({
    journalId,
    old,
    accounts,
    onClose,
}) {
    const [newLeaf, setNewLeaf] = useState("");
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState(null);
    const [preview, setPreview] = useState(null);
    const [loadingPreview, setLoadingPreview] = useState(false);

    const currentLeaf = old.split(":").pop();
    const leafValid = newLeaf !== "" && LEAF_RE.test(newLeaf);
    const newFull = leafValid ? computeNewFull(old, newLeaf) : null;
    const isSameName = newFull === old;

    const collision = (() => {
        if (!newFull || isSameName) return null;
        const oldColon = old + ":";
        const hit = accounts.find((a) => {
            if (a === old || a.startsWith(oldColon)) return false;
            return a === newFull || a.startsWith(newFull + ":");
        });
        return hit ?? null;
    })();

    const canSubmit = leafValid && !isSameName && !collision && !submitting;

    useEffect(() => {
        if (!leafValid || isSameName || collision) {
            setPreview(null);
            return;
        }

        setLoadingPreview(true);
        const timer = setTimeout(() => {
            window.axios
                .post(route("journals.accounts.rename", journalId), {
                    old,
                    newLeaf,
                    preview: true,
                })
                .then(({ data }) => {
                    setPreview(data);
                    setLoadingPreview(false);
                })
                .catch(() => {
                    setPreview(null);
                    setLoadingPreview(false);
                });
        }, 300);

        return () => clearTimeout(timer);
    }, [newLeaf, old, journalId, leafValid, isSameName, collision]);

    function handleSubmit(e) {
        e.preventDefault();
        if (!canSubmit) return;

        setSubmitting(true);
        setError(null);

        window.axios
            .post(route("journals.accounts.rename", journalId), {
                old,
                newLeaf,
            })
            .then(() => {
                onClose();
                router.reload({ only: ["accounts", "ok", "stderr"] });
            })
            .catch((err) => {
                const data = err.response?.data;
                const status = err.response?.status;
                setError(
                    data?.stderr ||
                        data?.message ||
                        (status
                            ? `${status} ${err.response.statusText}`
                            : "Network error."),
                );
                setSubmitting(false);
            });
    }

    return (
        <Modal
            show
            onClose={onClose}
            maxWidth="md"
            panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800"
        >
            <div className="p-6">
                <h2 className="mb-4 text-sm font-semibold text-gray-900 dark:text-gray-100">
                    Rename Account
                </h2>

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">
                            Current account
                        </label>
                        <div className="rounded border border-gray-200 bg-gray-50 px-3 py-2 tabular-nums text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            {old}
                        </div>
                    </div>

                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">
                            New leaf name{" "}
                            <span className="text-gray-400 dark:text-gray-500">
                                (replaces &ldquo;{currentLeaf}&rdquo;)
                            </span>
                        </label>
                        <input
                            type="text"
                            value={newLeaf}
                            onChange={(e) => {
                                setNewLeaf(e.target.value.toLowerCase());
                                setError(null);
                            }}
                            placeholder={currentLeaf}
                            className="w-full rounded border border-gray-300 bg-white px-3 py-1.5 tabular-nums text-sm text-gray-900 placeholder-gray-400 focus:border-indigo-500 focus:outline-none dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 dark:placeholder-gray-600 dark:focus:border-gray-500"
                            autoFocus
                        />
                        <p className="mt-1 text-xs text-gray-400 dark:text-gray-500">
                            Lowercase letters, numbers, and hyphens only. No
                            colons.
                        </p>
                    </div>

                    {newFull && !isSameName && (
                        <div className="rounded border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-900">
                            <span className="text-xs text-gray-400 dark:text-gray-500">
                                New name:{" "}
                            </span>
                            <span className="tabular-nums text-xs text-gray-700 dark:text-gray-200">
                                {newFull}
                            </span>
                        </div>
                    )}

                    {preview &&
                        preview.ok &&
                        (preview.directivesChanged > 0 ||
                            preview.postingsChanged > 0) && (
                            <div className="rounded border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-900">
                                <p className="text-xs text-gray-500 dark:text-gray-400">
                                    Impact: {preview.directivesChanged}{" "}
                                    directive
                                    {preview.directivesChanged !== 1 ? "s" : ""}
                                    , {preview.postingsChanged} posting
                                    {preview.postingsChanged !== 1 ? "s" : ""}{" "}
                                    will change.
                                </p>
                            </div>
                        )}

                    {loadingPreview &&
                        leafValid &&
                        !isSameName &&
                        !collision && (
                            <p className="text-xs text-gray-400 dark:text-gray-500 italic">
                                Calculating impact...
                            </p>
                        )}

                    {isSameName && newLeaf !== "" && (
                        <div className="rounded border border-yellow-300 bg-yellow-50 px-3 py-2 dark:border-yellow-800 dark:bg-yellow-950">
                            <p className="text-xs text-yellow-600 dark:text-yellow-300">
                                New name is the same as current name.
                            </p>
                        </div>
                    )}

                    {collision && (
                        <div className="rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-800 dark:bg-red-950">
                            <p className="text-xs text-red-600 dark:text-red-300">
                                Collision:{" "}
                                <span className="tabular-nums">
                                    {collision}
                                </span>{" "}
                                already exists.
                            </p>
                        </div>
                    )}

                    {error && (
                        <div className="rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-800 dark:bg-red-950">
                            <pre className="whitespace-pre-wrap tabular-nums text-xs text-red-600 dark:text-red-300">
                                {error}
                            </pre>
                        </div>
                    )}

                    <div className="flex justify-end gap-2">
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
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {submitting ? "Renaming..." : "Rename"}
                        </button>
                    </div>
                </form>
            </div>
        </Modal>
    );
}
