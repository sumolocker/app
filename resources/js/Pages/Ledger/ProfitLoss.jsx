import { Head, Link } from '@inertiajs/react';
import JournalTabs from '@/Components/JournalTabs';

export default function ProfitLoss({
    journalFile,
    ok,
    sections,
    netTotal,
    netTotalLabel,
    stderr,
}) {
    return (
        <>
            <Head title={`${journalFile.name} — Profit & Loss`} />

            <div className="flex h-10 items-center justify-between border-b border-gray-700 bg-gray-900 px-4">
                <div className="flex items-center gap-3">
                    <Link
                        href={route('journals.index')}
                        className="text-sm text-gray-400 hover:text-gray-200"
                    >
                        ← Journals
                    </Link>
                    <span className="text-sm font-medium text-gray-100">{journalFile.name}</span>
                </div>
                <JournalTabs journalId={journalFile.id} active="profitloss" />
            </div>

            {!ok && stderr && (
                <div className="border-b border-red-800 bg-red-950 px-4 py-2">
                    <p className="mb-1 text-xs font-semibold text-red-400">hledger error:</p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{stderr}</pre>
                </div>
            )}

            <div className="min-h-screen bg-gray-900 text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <h1 className="mb-6 text-lg font-semibold">Profit & Loss</h1>

                    {(sections ?? []).map((section) => (
                        <ReportSection key={section.title} section={section} />
                    ))}

                    {netTotal && (
                        <div className="mt-6 border-t border-gray-600 pt-3">
                            <div className="flex justify-between text-sm font-semibold">
                                <span>{netTotalLabel}</span>
                                <span className="font-mono">{netTotal}</span>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}

const SECTION_PREFIX = {
    Income: 'income',
    Revenues: 'income',
    Expenses: 'expenses',
};

function ReportSection({ section }) {
    const prefix = SECTION_PREFIX[section.title] ?? section.title.toLowerCase().split(/\s+/)[0];
    const prefixWithColon = `${prefix}:`;

    return (
        <div className="mb-6">
            <h2 className="mb-2 text-xs font-semibold uppercase tracking-widest text-gray-400">
                {section.title}
            </h2>
            {section.rows.length > 0 ? (
                <table className="w-full text-sm">
                    <tbody>
                        {section.rows.map((row, i) => {
                            const display = row.account.startsWith(prefixWithColon)
                                ? row.account.slice(prefixWithColon.length)
                                : row.account;
                            return (
                                <tr key={`${row.account}-${i}`} className="hover:bg-gray-800/40" title={row.account}>
                                    <td className="py-0.5 pr-4 font-mono text-gray-300">
                                        {display}
                                    </td>
                                    <td className="py-0.5 text-right font-mono text-gray-100 whitespace-nowrap">
                                        {row.amount}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            ) : (
                <p className="text-xs text-gray-500 italic">No accounts.</p>
            )}
            {section.total && (
                <div className="mt-1 flex justify-between border-t border-gray-700 pt-1 text-sm font-semibold">
                    <span>Total {section.title}</span>
                    <span className="font-mono">{section.total}</span>
                </div>
            )}
        </div>
    );
}
