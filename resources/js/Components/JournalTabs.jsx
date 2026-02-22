import { Link } from '@inertiajs/react';

const TABS = [
    { key: 'editor',       label: 'Editor',        routeName: 'journals.show' },
    { key: 'transactions', label: 'Transactions',   routeName: 'journals.transactions' },
    { key: 'balancesheet', label: 'Balance Sheet',  routeName: 'journals.balancesheet' },
    { key: 'profitloss',   label: 'Profit & Loss',  routeName: 'journals.profitloss' },
    { key: 'accounts',     label: 'Accounts',       routeName: 'journals.accounts' },
];

export default function JournalTabs({ journalId, active }) {
    return (
        <nav className="flex gap-1">
            {TABS.map((tab) => {
                const isCurrent = tab.key === active;
                return (
                    <Link
                        key={tab.key}
                        href={route(tab.routeName, journalId)}
                        className={
                            'rounded-t px-3 py-1.5 text-xs font-medium transition-colors ' +
                            (isCurrent
                                ? 'bg-gray-100 text-gray-900 dark:bg-gray-800 dark:text-gray-100'
                                : 'text-gray-500 hover:bg-gray-100/50 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800/50 dark:hover:text-gray-200')
                        }
                    >
                        {tab.label}
                    </Link>
                );
            })}
        </nav>
    );
}
