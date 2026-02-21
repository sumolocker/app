import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import JournalTabs from '@/Components/JournalTabs';
import NewAccountModal from '@/Components/NewAccountModal';

const PREFIX_ORDER = ['assets', 'liabilities', 'equity', 'income', 'expenses'];
const PREFIX_LABELS = {
    assets: 'Assets',
    liabilities: 'Liabilities',
    equity: 'Equity',
    income: 'Income',
    expenses: 'Expenses',
};

function groupByPrefix(accounts) {
    const groups = {};
    for (const prefix of PREFIX_ORDER) {
        groups[prefix] = [];
    }
    const other = [];

    for (const name of accounts) {
        const prefix = name.split(':')[0];
        if (groups[prefix]) {
            groups[prefix].push(name);
        } else {
            other.push(name);
        }
    }

    const result = PREFIX_ORDER
        .filter((p) => groups[p].length > 0)
        .map((p) => ({ prefix: p, label: PREFIX_LABELS[p], accounts: groups[p] }));

    if (other.length > 0) {
        result.push({ prefix: 'other', label: 'Other', accounts: other });
    }

    return result;
}

export default function Accounts({ journalFile, ok, accounts, stderr }) {
    const [modalOpen, setModalOpen] = useState(false);

    const groups = groupByPrefix(accounts ?? []);

    return (
        <>
            <Head title={`${journalFile.name} — Accounts`} />

            <div className="flex h-10 items-center justify-between border-b border-gray-700 bg-gray-900 px-4">
                <div className="flex items-center gap-3">
                    <Link
                        href={route('journals.index')}
                        className="text-sm text-gray-400 hover:text-gray-200"
                    >
                        &larr; Journals
                    </Link>
                    <span className="text-sm font-medium text-gray-100">{journalFile.name}</span>
                </div>
                <JournalTabs journalId={journalFile.id} active="accounts" />
            </div>

            {!ok && stderr && (
                <div className="border-b border-red-800 bg-red-950 px-4 py-2">
                    <p className="mb-1 text-xs font-semibold text-red-400">hledger error:</p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{stderr}</pre>
                </div>
            )}

            <div className="min-h-screen bg-gray-900 text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <div className="mb-6 flex items-center justify-between">
                        <h1 className="text-lg font-semibold">Accounts</h1>
                        <button
                            onClick={() => setModalOpen(true)}
                            className="rounded bg-gray-700 px-3 py-1.5 text-xs font-medium text-gray-100 transition-colors hover:bg-gray-600"
                        >
                            + New Account
                        </button>
                    </div>

                    {groups.length === 0 && (
                        <p className="text-sm text-gray-500 italic">
                            No accounts yet. Create one to get started.
                        </p>
                    )}

                    {groups.map((group) => (
                        <div key={group.prefix} className="mb-6">
                            <h2 className="mb-2 text-xs font-semibold uppercase tracking-widest text-gray-400">
                                {group.label}
                            </h2>
                            <ul className="space-y-0.5">
                                {group.accounts.map((name) => {
                                    const prefixWithColon = `${group.prefix}:`;
                                    const display = name.startsWith(prefixWithColon)
                                        ? name.slice(prefixWithColon.length)
                                        : name;
                                    return (
                                        <li
                                            key={name}
                                            title={name}
                                            className="rounded px-2 py-0.5 font-mono text-sm text-gray-300 hover:bg-gray-800/40"
                                        >
                                            {display}
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))}
                </div>
            </div>

            {modalOpen && (
                <NewAccountModal
                    journalId={journalFile.id}
                    onClose={() => setModalOpen(false)}
                />
            )}
        </>
    );
}
