/**
 * Renders a pre-normalized balance table.
 *
 * Props:
 *   balances: Array<{ account: string, amount: string }>
 *   error:    string | null — stderr from a failed balance fetch
 *
 * All parsing happens server-side in HledgerService. The frontend
 * only renders plain strings — no amount objects ever reach here.
 */
export default function BalancePanel({ balances, error }) {
    return (
        <div className="h-full overflow-auto px-4 py-4">
            <h2 className="mb-3 text-xs font-semibold uppercase tracking-widest text-gray-400">
                Balances
            </h2>

            {error && (
                <div className="mb-3 rounded border border-red-800 bg-red-950 px-3 py-2">
                    <p className="mb-1 text-xs font-semibold text-red-400">
                        Balance fetch error:
                    </p>
                    <pre className="whitespace-pre-wrap font-mono text-xs text-red-300">{error}</pre>
                </div>
            )}

            {(!Array.isArray(balances) || balances.length === 0) ? (
                !error && (
                    <div className="flex items-center justify-center pt-8 text-sm text-gray-500">
                        No balances yet.
                    </div>
                )
            ) : (
                <table className="w-full text-sm">
                    <tbody>
                        {balances.map((row, i) => {
                            const account = String(row?.account ?? '');
                            const amount = String(row?.amount ?? '');
                            const isTotal = account === 'Total';

                            return (
                                <tr
                                    key={`${account}-${i}`}
                                    className={
                                        isTotal
                                            ? 'border-t border-gray-600 font-semibold'
                                            : 'hover:bg-gray-800/40'
                                    }
                                >
                                    <td className="py-0.5 pr-4 text-gray-300">
                                        {account}
                                    </td>
                                    <td className="py-0.5 text-right font-mono text-gray-100 whitespace-nowrap">
                                        {amount}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            )}
        </div>
    );
}
