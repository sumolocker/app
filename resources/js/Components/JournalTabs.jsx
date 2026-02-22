import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

const TABS = [
    { key: 'editor',       label: 'Editor',       routeName: 'journals.show' },
    { key: 'transactions', label: 'Transactions',  routeName: 'journals.transactions' },
    { key: 'accounts',     label: 'Accounts',      routeName: 'journals.accounts' },
];

const REPORT_ITEMS = [
    { key: 'balancesheet', label: 'Balance Sheet', routeName: 'journals.balancesheet' },
    { key: 'profitloss',   label: 'Profit & Loss', routeName: 'journals.profitloss' },
];

const REPORT_KEYS = new Set(REPORT_ITEMS.map((r) => r.key));

const activeClass = 'bg-gray-100 text-gray-900 dark:bg-gray-800 dark:text-gray-100';
const inactiveClass = 'text-gray-500 hover:bg-gray-100/50 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800/50 dark:hover:text-gray-200';
const baseClass = 'rounded-t px-3 py-1.5 text-xs font-medium transition-colors ';

export default function JournalTabs({ journalId, active }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) return;
        function handleClick(e) {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        }
        document.addEventListener('mousedown', handleClick);
        return () => document.removeEventListener('mousedown', handleClick);
    }, [open]);

    const reportsActive = REPORT_KEYS.has(active);

    return (
        <nav className="flex gap-1">
            {TABS.map((tab) => (
                <Link
                    key={tab.key}
                    href={route(tab.routeName, journalId)}
                    className={baseClass + (tab.key === active ? activeClass : inactiveClass)}
                >
                    {tab.label}
                </Link>
            ))}

            <div className="relative" ref={ref}>
                <button
                    type="button"
                    onClick={() => setOpen((o) => !o)}
                    className={baseClass + (reportsActive ? activeClass : inactiveClass)}
                >
                    Reports ▾
                </button>
                {open && (
                    <div className="absolute left-0 z-50 mt-0.5 w-40 rounded border border-gray-200 bg-white py-1 shadow-lg dark:border-gray-700 dark:bg-gray-800">
                        {REPORT_ITEMS.map((item) => (
                            <Link
                                key={item.key}
                                href={route(item.routeName, journalId)}
                                onClick={() => setOpen(false)}
                                className={
                                    'block w-full px-4 py-1.5 text-left text-xs transition-colors ' +
                                    (item.key === active
                                        ? 'font-medium text-gray-900 dark:text-gray-100'
                                        : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700')
                                }
                            >
                                {item.label}
                            </Link>
                        ))}
                    </div>
                )}
            </div>
        </nav>
    );
}
