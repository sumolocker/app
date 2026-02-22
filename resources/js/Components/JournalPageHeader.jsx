import { Link } from '@inertiajs/react';
import ApplicationLogo from '@/Components/ApplicationLogo';
import JournalTabs from '@/Components/JournalTabs';
import ThemeToggle from '@/Components/ThemeToggle';

export default function JournalPageHeader({ journalFile, active, actions, ok, stderr }) {
    return (
        <>
            <div className="flex h-12 items-stretch justify-between border-b border-gray-200 bg-white px-4 dark:border-gray-700 dark:bg-gray-900">
                <div className="flex items-stretch gap-6">
                    <div className="flex items-center gap-3 border-r border-gray-200 pr-6 dark:border-gray-700">
                        <Link href={route('journals.index')} className="flex items-center gap-2 text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                            <span className="text-sm">←</span>
                            <ApplicationLogo className="block h-7 w-auto" />
                        </Link>
                        <span className="text-sm font-medium text-gray-900 dark:text-gray-100">{journalFile.name}</span>
                    </div>
                    <JournalTabs journalId={journalFile.id} active={active} />
                </div>

                <div className="flex items-center gap-4">
                    {actions && (
                        <div className="shrink-0 text-right">
                            {actions}
                        </div>
                    )}
                    <ThemeToggle />
                </div>
            </div>

            {!ok && stderr && (
                <div className="border-b border-red-300 bg-red-50 px-4 py-2 dark:border-red-800 dark:bg-red-950">
                    <p className="mb-1 text-xs font-semibold text-red-600 dark:text-red-400">hledger error:</p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-500 dark:text-red-300">{stderr}</pre>
                </div>
            )}
        </>
    );
}
