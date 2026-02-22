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

const baseClass =
    'inline-flex items-center border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none ';
const activeClass =
    'border-indigo-400 text-gray-900 focus:border-indigo-500 dark:text-gray-100';
const inactiveClass =
    'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 focus:border-gray-300 focus:text-gray-700 dark:text-gray-400 dark:hover:border-gray-600 dark:hover:text-gray-200 dark:focus:border-gray-600 dark:focus:text-gray-200';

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
        <nav className="flex space-x-8">
            {TABS.map((tab) => (
                <Link
                    key={tab.key}
                    href={route(tab.routeName, journalId)}
                    className={baseClass + (tab.key === active ? activeClass : inactiveClass)}
                >
                    {tab.label}
                </Link>
            ))}

            <div className="relative flex items-stretch" ref={ref}>
                <button
                    type="button"
                    onClick={() => setOpen((o) => !o)}
                    className={baseClass + (reportsActive ? activeClass : inactiveClass)}
                >
                    Reports ▾
                </button>
                {open && (
                    <div className="absolute left-0 top-full z-50 mt-px w-44 rounded-md border border-gray-200 bg-white py-1 shadow-lg dark:border-gray-700 dark:bg-gray-800">
                        {REPORT_ITEMS.map((item) => (
                            <Link
                                key={item.key}
                                href={route(item.routeName, journalId)}
                                onClick={() => setOpen(false)}
                                className={
                                    'block px-4 py-2 text-sm transition-colors ' +
                                    (item.key === active
                                        ? 'font-medium text-gray-900 dark:text-gray-100'
                                        : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-gray-100')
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
