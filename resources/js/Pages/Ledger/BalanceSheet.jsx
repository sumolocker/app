import { Head, Link } from '@inertiajs/react';
import JournalTabs from '@/Components/JournalTabs';

export default function BalanceSheet({
    journalFile,
    ok,
    sections,
    netTotal,
    netTotalLabel,
    netTotalValue,
    netTotalCommodity,
    stderr,
}) {
    const sectionMap = {};
    (sections ?? []).forEach((s) => {
        sectionMap[s.title] = s;
    });

    const assetsVal      = sectionMap['Assets']?.totalValue ?? 0;
    const liabilitiesVal = sectionMap['Liabilities']?.totalValue ?? 0;
    const equityVal      = sectionMap['Equity']?.totalValue ?? 0;
    const checkValue     = assetsVal - (liabilitiesVal + equityVal);
    const checkCommodity = netTotalCommodity || sectionMap['Assets']?.totalCommodity || '';

    return (
        <>
            <Head title={`${journalFile.name} — Balance Sheet`} />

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
                <JournalTabs journalId={journalFile.id} active="balancesheet" />
            </div>

            {!ok && stderr && (
                <div className="border-b border-red-800 bg-red-950 px-4 py-2">
                    <p className="mb-1 text-xs font-semibold text-red-400">hledger error:</p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{stderr}</pre>
                </div>
            )}

            <div className="min-h-screen bg-gray-900 text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <h1 className="mb-6 text-lg font-semibold">Balance Sheet</h1>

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

                    <div className="mt-3 border-t border-dashed border-gray-700 pt-3">
                        <div className="flex justify-between text-xs text-gray-400">
                            <span>Check: Assets - (Liabilities + Equity)</span>
                            <span className={
                                'font-mono ' +
                                (Math.abs(checkValue) < 0.015 ? 'text-green-400' : 'text-yellow-400')
                            }>
                                {checkValue.toFixed(2)} {checkCommodity}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}

function ReportSection({ section }) {
    return (
        <div className="mb-6">
            <h2 className="mb-2 text-xs font-semibold uppercase tracking-widest text-gray-400">
                {section.title}
            </h2>
            {section.rows.length > 0 ? (
                <table className="w-full text-sm">
                    <tbody>
                        {section.rows.map((row, i) => (
                            <tr key={`${row.account}-${i}`} className="hover:bg-gray-800/40">
                                <td
                                    className="py-0.5 pr-4 text-gray-300"
                                    style={{ paddingLeft: `${(row.depth ?? 0) * 0.75}rem` }}
                                >
                                    {row.account}
                                </td>
                                <td className="py-0.5 text-right font-mono text-gray-100 whitespace-nowrap">
                                    {row.amount}
                                </td>
                            </tr>
                        ))}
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
