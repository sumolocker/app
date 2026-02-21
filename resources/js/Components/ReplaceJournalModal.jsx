import { useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';

export default function ReplaceJournalModal({ journalId, journalName, onClose }) {
    const [file, setFile] = useState(null);
    const [confirm, setConfirm] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState(null);
    const [fieldErrors, setFieldErrors] = useState({});

    const canSubmit = file !== null && confirm === 'REPLACE' && !submitting;

    function handleFileChange(e) {
        setFile(e.target.files?.[0] ?? null);
        setError(null);
        setFieldErrors({});
    }

    function handleSubmit(e) {
        e.preventDefault();
        if (!canSubmit) return;

        setSubmitting(true);
        setError(null);
        setFieldErrors({});

        const formData = new FormData();
        formData.append('file', file);
        formData.append('confirm', confirm);

        window.axios
            .post(route('journals.import.replace', journalId), formData)
            .then(({ data }) => {
                if (data.ok && data.redirect) {
                    router.visit(data.redirect);
                }
            })
            .catch((err) => {
                const data = err.response?.data;
                const status = err.response?.status;

                if (data?.errors) {
                    setFieldErrors(data.errors);
                } else {
                    setError(
                        data?.stderr
                        || data?.message
                        || (status ? `${status} ${err.response.statusText}` : 'Network error.'),
                    );
                }

                setSubmitting(false);
            });
    }

    return (
        <Modal show onClose={onClose} maxWidth="md" panelClassName="border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
            <div className="p-6">
                <h2 className="mb-4 text-sm font-semibold text-gray-900 dark:text-gray-100">Replace Journal</h2>

                <div className="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-2 dark:border-amber-700 dark:bg-amber-950">
                    <p className="text-xs text-amber-800 dark:text-amber-200">
                        This overwrites the contents of <strong>{journalName}</strong>. This cannot be undone.
                    </p>
                </div>

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">File</label>
                        <input
                            type="file"
                            accept=".journal,.txt,.ledger"
                            onChange={handleFileChange}
                            className="w-full text-sm text-gray-700 file:mr-3 file:rounded file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-gray-700 hover:file:bg-gray-200 dark:text-gray-300 dark:file:bg-gray-700 dark:file:text-gray-200 dark:hover:file:bg-gray-600"
                        />
                        <p className="mt-1 text-xs text-gray-400 dark:text-gray-500">
                            Accepts .journal, .txt, or .ledger files up to 5 MB.
                        </p>
                        {fieldErrors.file && (
                            <p className="mt-1 text-xs text-red-500">{fieldErrors.file[0]}</p>
                        )}
                    </div>

                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">
                            Type <span className="font-mono font-bold">REPLACE</span> to confirm
                        </label>
                        <input
                            type="text"
                            value={confirm}
                            onChange={(e) => { setConfirm(e.target.value); setFieldErrors({}); setError(null); }}
                            placeholder="REPLACE"
                            className="w-full rounded border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-900 placeholder-gray-400 focus:border-indigo-500 focus:outline-none dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 dark:placeholder-gray-600 dark:focus:border-gray-500"
                            autoComplete="off"
                        />
                        {fieldErrors.confirm && (
                            <p className="mt-1 text-xs text-red-500">{fieldErrors.confirm[0]}</p>
                        )}
                    </div>

                    {error && (
                        <div className="rounded border border-red-300 bg-red-50 px-3 py-2 dark:border-red-800 dark:bg-red-950">
                            <pre className="whitespace-pre-wrap font-mono text-xs text-red-600 dark:text-red-300">{error}</pre>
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
                            className="rounded bg-red-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-red-500 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {submitting ? 'Replacing…' : 'Replace'}
                        </button>
                    </div>
                </form>
            </div>
        </Modal>
    );
}
