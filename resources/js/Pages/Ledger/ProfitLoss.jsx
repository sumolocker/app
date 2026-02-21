import { Head } from "@inertiajs/react";
import JournalPageHeader from "@/Components/JournalPageHeader";
import ReportSection from "@/Components/ReportSection";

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
