import { Head, router } from "@inertiajs/react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import ReportSection from "@/Components/ReportSection";
import WarningPill from "@/Components/WarningPill";
import useDateInputGuard from "@/Hooks/useDateInputGuard";

export default function BalanceSheet({
    journalFile,
    ok,
    sections,
    stderr,
    asOf,
    dateWarning,
}) {
    const guard = useDateInputGuard(asOf ?? "");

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

    function applyFilter() {
        const params = guard.value ? { as_of: guard.value } : {};
        router.get(route("journals.balancesheet", journalFile.id), params, {
            preserveState: true,
        });
    }

    function clearFilter() {
        guard.reset();
        router.get(
            route("journals.balancesheet", journalFile.id),
            {},
            {
                preserveState: true,
            },
        );
    }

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
                                Equity
                            </span>
                            <p className="tabular-nums text-xl font-bold text-gray-900 dark:text-gray-50">
                                {sectionMap["Equity"]?.total ?? ""}
                            </p>
                        </div>
                    </div>

                    <div className="mb-6">
                        <div className="flex flex-wrap items-center gap-3">
                            <label className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                As of
                            </label>
                            <input
                                key={guard.inputKey}
                                type="date"
                                value={guard.value}
                                {...guard.inputProps}
                                onKeyDown={(e) => {
                                    guard.inputProps.onKeyDown(e);
                                    if (e.key === "Enter") applyFilter();
                                }}
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            />
                            <button
                                onClick={applyFilter}
                                className="rounded bg-indigo-600 px-3 py-1 text-xs font-medium text-white transition-colors hover:bg-indigo-500"
                            >
                                Apply
                            </button>
                            {(asOf || guard.value || guard.cleared) && (
                                <button
                                    onClick={clearFilter}
                                    className="text-xs text-gray-500 underline transition-colors hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200"
                                >
                                    Clear
                                </button>
                            )}
                        </div>
                        <div className="mt-1.5 min-h-[1.5rem]">
                            {dateWarning ? (
                                <WarningPill>
                                    {dateWarning} Showing unfiltered results.
                                </WarningPill>
                            ) : guard.cleared ? (
                                <WarningPill>
                                    Invalid or incomplete date. Please enter a
                                    valid date.
                                </WarningPill>
                            ) : null}
                        </div>
                    </div>

                    {(sections ?? []).map((section) => (
                        <ReportSection key={section.title} section={section} />
                    ))}

                    <div className="mt-6 border-t border-dashed border-gray-300 pt-3 dark:border-gray-700">
                        <div className="flex justify-between text-xs text-gray-500 dark:text-gray-400">
                            <span>Check</span>
                            {Math.abs(checkValue) < 0.015 ? (
                                <span className="text-green-600 dark:text-green-400">
                                    Balanced
                                </span>
                            ) : (
                                <span className="tabular-nums text-yellow-600 dark:text-yellow-400">
                                    Out of balance: {checkValue.toFixed(2)}{" "}
                                    {commodity}
                                </span>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
