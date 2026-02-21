const SECTION_PREFIX = {
    Assets: "assets",
    Liabilities: "liabilities",
    Equity: "equity",
    Income: "income",
    Revenues: "income",
    Expenses: "expenses",
};

export default function ReportSection({ section }) {
    const prefix =
        SECTION_PREFIX[section.title] ??
        section.title.toLowerCase().split(/\s+/)[0];
    const prefixWithColon = `${prefix}:`;

    return (
        <div className="mb-6">
            <h2 className="mb-2 text-lg font-semibold uppercase tracking-widest text-gray-500 dark:text-gray-400">
                {section.title}
            </h2>
            {section.rows.length > 0 ? (
                <table className="w-full text-sm">
                    <tbody>
                        {section.rows.map((row, i) => {
                            const display = row.account.startsWith(
                                prefixWithColon,
                            )
                                ? row.account.slice(prefixWithColon.length)
                                : row.account;
                            return (
                                <tr
                                    key={`${row.account}-${i}`}
                                    className="hover:bg-gray-50 dark:hover:bg-gray-800/40"
                                    title={row.account}
                                >
                                    <td className="py-0.5 pr-4 tabular-nums text-gray-700 dark:text-gray-300">
                                        {display}
                                    </td>
                                    <td className="py-0.5 text-right tabular-nums text-gray-900 whitespace-nowrap dark:text-gray-100">
                                        {row.amount}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            ) : (
                <p className="text-xs text-gray-400 italic dark:text-gray-500">
                    No accounts.
                </p>
            )}
            {section.total && (
                <div className="mt-1 flex justify-between border-t border-gray-200 pt-1 text-sm font-semibold dark:border-gray-700">
                    <span>Total {section.title}</span>
                    <span className="tabular-nums">{section.total}</span>
                </div>
            )}
        </div>
    );
}
