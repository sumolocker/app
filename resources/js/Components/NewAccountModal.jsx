import { useState } from 'react';
import { router } from '@inertiajs/react';
import { sanitisePath, buildFullName, VALID_TYPES } from '@/Utils/accountSanitiser';
import Modal from '@/Components/Modal';

const TYPE_LABELS = {
    assets: 'Assets',
    liabilities: 'Liabilities',
    equity: 'Equity',
    income: 'Income',
    expenses: 'Expenses',
};

export default function NewAccountModal({ journalId, onClose }) {
    const [type, setType] = useState('assets');
    const [path, setPath] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState(null);
    const [info, setInfo] = useState(null);

    const preview = buildFullName(type, path);
    const canSubmit = preview !== null && !submitting;

    function handleSubmit(e) {
        e.preventDefault();
        if (!canSubmit) return;

        setSubmitting(true);
        setError(null);
        setInfo(null);

        window.axios
            .post(route('journals.accounts.store', journalId), {
                type,
                path: sanitisePath(path),
            })
            .then(({ data }) => {
                if (data.message) {
                    setInfo(data.message);
                    setSubmitting(false);
                    return;
                }

                onClose();
                router.reload({ only: ['accounts', 'ok', 'stderr'] });
            })
            .catch((err) => {
                const data = err.response?.data;
                const status = err.response?.status;
                setError(
                    data?.stderr
                    || data?.message
                    || (status ? `${status} ${err.response.statusText}` : 'Network error.'),
                );
                setSubmitting(false);
            });
    }

    return (
        <Modal show onClose={onClose} maxWidth="md" panelClassName="border border-gray-700 bg-gray-800">
            <div className="p-6">
                <h2 className="mb-4 text-sm font-semibold text-gray-100">New Account</h2>

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-400">Type</label>
                        <select
                            value={type}
                            onChange={(e) => setType(e.target.value)}
                            className="w-full rounded border border-gray-600 bg-gray-900 px-3 py-1.5 text-sm text-gray-100 focus:border-gray-500 focus:outline-none"
                        >
                            {VALID_TYPES.map((t) => (
                                <option key={t} value={t}>{TYPE_LABELS[t]}</option>
                            ))}
                        </select>
                    </div>

                    <div>
                        <label className="mb-1 block text-xs font-medium text-gray-400">Path</label>
                        <input
                            type="text"
                            value={path}
                            onChange={(e) => { setPath(e.target.value); setError(null); setInfo(null); }}
                            placeholder="bank:monzo"
                            className="w-full rounded border border-gray-600 bg-gray-900 px-3 py-1.5 text-sm text-gray-100 placeholder-gray-600 focus:border-gray-500 focus:outline-none"
                            autoFocus
                        />
                        <p className="mt-1 text-xs text-gray-500">
                            Tip: use &apos;:&apos; for sub-accounts (e.g., repairs-maintenance:flat).
                        </p>
                    </div>

                    {preview && (
                        <div className="rounded border border-gray-700 bg-gray-900 px-3 py-2">
                            <span className="text-xs text-gray-500">Preview: </span>
                            <span className="font-mono text-xs text-gray-200">{preview}</span>
                        </div>
                    )}

                    {error && (
                        <div className="rounded border border-red-800 bg-red-950 px-3 py-2">
                            <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{error}</pre>
                        </div>
                    )}

                    {info && (
                        <div className="rounded border border-blue-800 bg-blue-950 px-3 py-2">
                            <p className="text-xs text-blue-300">{info}</p>
                        </div>
                    )}

                    <div className="flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded px-3 py-1.5 text-xs font-medium text-gray-400 transition-colors hover:text-gray-200"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            disabled={!canSubmit}
                            className="rounded bg-gray-600 px-3 py-1.5 text-xs font-medium text-gray-100 transition-colors hover:bg-gray-500 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {submitting ? 'Creating...' : 'Create Account'}
                        </button>
                    </div>
                </form>
            </div>
        </Modal>
    );
}
