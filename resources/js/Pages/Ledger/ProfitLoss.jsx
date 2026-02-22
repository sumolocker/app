import { Head, router } from "@inertiajs/react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import ReportSection from "@/Components/ReportSection";
import WarningPill from "@/Components/WarningPill";
import useDateInputGuard from "@/Hooks/useDateInputGuard";

export default function ProfitLoss({
    journalFile,
    ok,
    sections,
    netTotal,
    netTotalLabel,
    stderr,
    from,
    to,
    dateWarning,
}) {
    const fromGuard = useDateInputGuard(from ?? "");
    const toGuard = useDateInputGuard(to ?? "");

    const rangeInvalid =
        fromGuard.value !== "" && toGuard.value !== "" && fromGuard.value > toGuard.value;
    const anyCleared = fromGuard.cleared || toGuard.cleared;
    const applyDisabled = rangeInvalid;

    function applyFilter() {
        if (applyDisabled) return;
        const params = {};
        if (fromGuard.value) params.from = fromGuard.value;
        if (toGuard.value) params.to = toGuard.value;
        router.get(
            route("journals.profitloss", journalFile.id),
            params,
            { preserveState: true },
        );
    }

    function clearFilter() {
        fromGuard.reset();
        toGuard.reset();
        router.get(route("journals.profitloss", journalFile.id), {}, {
            preserveState: true,
        });
    }

    return (
        <>
            <Head title={`${journalFile.name} — Profit & Loss`} />
            <JournalPageHeader
                journalFile={journalFile}
                active="profitloss"
                ok={ok}
                stderr={stderr}
            />

            <div className="min-h-screen bg-gray-50 text-gray-900 dark:bg-gray-900 dark:text-gray-100">
                <div className="mx-auto max-w-4xl px-6 py-8">
                    <h1 className="mb-6 text-3xl font-semibold">
                        Profit & Loss
                    </h1>

                    <div className="mb-6">
                        <div className="flex flex-wrap items-center gap-3">
                            <label className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                From
                            </label>
                            <input
                                key={"from-" + fromGuard.inputKey}
                                type="date"
                                value={fromGuard.value}
                                {...fromGuard.inputProps}
                                onKeyDown={(e) => {
                                    fromGuard.inputProps.onKeyDown(e);
                                    if (e.key === "Enter") applyFilter();
                                }}
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            />
                            <label className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                To
                            </label>
                            <input
                                key={"to-" + toGuard.inputKey}
                                type="date"
                                value={toGuard.value}
                                {...toGuard.inputProps}
                                onKeyDown={(e) => {
                                    toGuard.inputProps.onKeyDown(e);
                                    if (e.key === "Enter") applyFilter();
                                }}
                                className="rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            />
                            <button
                                onClick={applyFilter}
                                disabled={applyDisabled}
                                className={
                                    "rounded px-3 py-1 text-xs font-medium text-white transition-colors " +
                                    (applyDisabled
                                        ? "cursor-not-allowed bg-indigo-400 opacity-50"
                                        : "bg-indigo-600 hover:bg-indigo-500")
                                }
                            >
                                Apply
                            </button>
                            {(from || to || fromGuard.value || toGuard.value || anyCleared) && (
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
                                <WarningPill>{dateWarning} Showing unfiltered results.</WarningPill>
                            ) : anyCleared ? (
                                <WarningPill>Invalid or incomplete date. Please enter a valid date.</WarningPill>
                            ) : rangeInvalid ? (
                                <WarningPill>From date must be on or before To date.</WarningPill>
                            ) : null}
                        </div>
                    </div>

                    {(sections ?? []).map((section) => (
                        <ReportSection key={section.title} section={section} />
                    ))}

                    {netTotal && (
                        <div className="mt-6 border-t border-gray-200 pt-3 dark:border-gray-600">
                            <div className="flex justify-between text-sm font-semibold">
                                <span>{netTotalLabel}</span>
                                <span className="tabular-nums">{netTotal}</span>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}
