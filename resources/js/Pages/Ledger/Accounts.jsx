import { Head } from "@inertiajs/react";
import { useState } from "react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import NewAccountModal from "@/Components/NewAccountModal";
import RenameAccountModal from "@/Components/RenameAccountModal";

const PREFIX_ORDER = ["assets", "liabilities", "equity", "income", "expenses"];
const PREFIX_LABELS = {
    assets: "Assets",
    liabilities: "Liabilities",
    equity: "Equity",
    income: "Income",
    expenses: "Expenses",
};

function groupByPrefix(accounts) {
    const groups = {};
    for (const prefix of PREFIX_ORDER) {
        groups[prefix] = [];
    }
    const other = [];

    for (const name of accounts) {
        const prefix = name.split(":")[0];
        if (groups[prefix]) {
            groups[prefix].push(name);
        } else {
            other.push(name);
        }
    }

    const result = PREFIX_ORDER.filter((p) => groups[p].length > 0).map(
        (p) => ({ prefix: p, label: PREFIX_LABELS[p], accounts: groups[p] }),
    );

    if (other.length > 0) {
        result.push({ prefix: "other", label: "Other", accounts: other });
    }

    return result;
}

export default function Accounts({ journalFile, ok, accounts, stderr }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [renaming, setRenaming] = useState(null);

    const groups = groupByPrefix(accounts ?? []);

    return (
        <>
            <Head title={`${journalFile.name} — Accounts`} />
            <JournalPageHeader
                journalFile={journalFile}
                active="accounts"
                ok={ok}
                stderr={stderr}
            />

            <div className="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-900 dark:text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <div className="mb-6 flex items-center justify-between">
                        <h1 className="text-lg font-semibold">Accounts</h1>
                        <button
                            onClick={() => setModalOpen(true)}
                            className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-indigo-500"
                        >
                            + New Account
                        </button>
                    </div>

                    {groups.length === 0 && (
                        <p className="text-sm text-gray-400 italic dark:text-gray-500">
                            No accounts yet. Create one to get started.
                        </p>
                    )}

                    {groups.map((group) => (
                        <div key={group.prefix} className="mb-6">
                            <h2 className="mb-2 text-xs font-semibold uppercase tracking-widest text-gray-500 dark:text-gray-400">
                                {group.label}
                            </h2>
                            <ul className="space-y-0.5">
                                {group.accounts.map((name) => {
                                    const prefixWithColon = `${group.prefix}:`;
                                    const display = name.startsWith(
                                        prefixWithColon,
                                    )
                                        ? name.slice(prefixWithColon.length)
                                        : name;
                                    return (
                                        <li
                                            key={name}
                                            title={name}
                                            className="group flex items-center justify-between rounded px-2 py-0.5 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800/40"
                                        >
                                            <span className="tabular-nums tabular-nums">
                                                {display}
                                            </span>
                                            <button
                                                onClick={() =>
                                                    setRenaming(name)
                                                }
                                                className="ml-2 text-xs text-gray-400 opacity-0 transition-opacity group-hover:opacity-100 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300"
                                            >
                                                Rename
                                            </button>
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

            {renaming && (
                <RenameAccountModal
                    journalId={journalFile.id}
                    old={renaming}
                    accounts={accounts ?? []}
                    onClose={() => setRenaming(null)}
                />
            )}
        </>
    );
}
