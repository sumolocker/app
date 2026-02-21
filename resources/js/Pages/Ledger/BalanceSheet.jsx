import { Head } from "@inertiajs/react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import ReportSection from "@/Components/ReportSection";

export default function BalanceSheet({ journalFile, ok, sections, stderr }) {
    const sectionMap = {};
    (sections ?? []).forEach((s) => {
        sectionMap[s.title] = s;
    });

    const assetsVal = sectionMap["Assets"]?.totalValue ?? 0;
    const liabilitiesVal = sectionMap["Liabilities"]?.totalValue ?? 0;
    const equityVal = sectionMap["Equity"]?.totalValue ?? 0;
    const checkValue = assetsVal - (liabilitiesVal + equityVal);
    const commodity =
        sectionMap["Assets"]?.totalCommodity ||
        sectionMap["Liabilities"]?.totalCommodity ||
        sectionMap["Equity"]?.totalCommodity ||
        "";
    const netAssets = assetsVal - liabilitiesVal;

    return (
        <>
            <Head title={`${journalFile.name} — Balance Sheet`} />
            <JournalPageHeader
                journalFile={journalFile}
                active="balancesheet"
                ok={ok}
                stderr={stderr}
            />

            <div className="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-900 dark:text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <div className="mb-8 flex items-baseline justify-between">
                        <h1 className="text-3xl font-semibold">
                            Balance Sheet
                        </h1>
                        <div className="text-right">
                            <span className="text-xs uppercase tracking-widest text-gray-500 dark:text-gray-400">
                                Equity (Net Assets)
                            </span>
                            <p className="tabular-nums text-xl font-bold text-gray-900 dark:text-gray-50">
                                {netAssets.toFixed(2)} {commodity}
                            </p>
                        </div>
                    </div>

                    {(sections ?? []).map((section) => (
                        <ReportSection key={section.title} section={section} />
                    ))}

                    <div className="mt-6 border-t border-dashed border-gray-300 pt-3 dark:border-gray-700">
                        <div className="flex justify-between text-xs text-gray-500 dark:text-gray-400">
                            <span>Check: Assets - (Liabilities + Equity)</span>
                            <span
                                className={
                                    "tabular-nums " +
                                    (Math.abs(checkValue) < 0.015
                                        ? "text-green-600 dark:text-green-400"
                                        : "text-yellow-600 dark:text-yellow-400")
                                }
                            >
                                {checkValue.toFixed(2)} {commodity}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
