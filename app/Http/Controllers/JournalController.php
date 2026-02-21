<?php

namespace App\Http\Controllers;

use App\Models\JournalFile;
use App\Services\JournalService;
use App\Support\AccountSanitiser;
use App\Support\JournalDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;

class JournalController extends Controller
{
    public function __construct(
        private readonly JournalService $journals,
    ) {}

    public function index(): Response
    {
        $journalFiles = Auth::user()
            ->journalFiles()
            ->orderBy('name')
            ->get(['id', 'name', 'created_at', 'last_validated_at', 'last_validation_exit_code']);

        return Inertia::render('Ledger/Index', [
            'journalFiles' => $journalFiles,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $uuid          = Str::uuid()->toString();
        $userId        = Auth::id();
        $encryptedPath = 'journals/' . $userId . '/' . $uuid . '.journal.enc';

        $journal = new JournalFile();
        $journal->id             = $uuid;
        $journal->user_id        = $userId;
        $journal->name           = $validated['name'];
        $journal->encrypted_path = $encryptedPath;
        $journal->save();

        $this->journals->write($journal, JournalDefaults::content($validated['name']));

        return redirect()->route('journals.show', $journal);
    }

    public function show(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $plainText     = $this->journals->read($journal);
        $balanceResult = $this->journals->getBalances($journal);

        return Inertia::render('Ledger/Show', [
            'journalFile' => $journal->only('id', 'name'),
            'content'     => $plainText !== '' ? $plainText : JournalDefaults::content($journal->name),
            'balances'    => $balanceResult['balances'],
            'ok'          => $balanceResult['ok'],
            'stderr'      => $balanceResult['stderr'],
        ]);
    }

    public function update(Request $request, JournalFile $journal): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'content' => ['required', 'string'],
        ]);

        $result = $this->journals->write($journal, $validated['content']);

        if (! $result['ok']) {
            return response()->json([
                'ok'     => false,
                'stderr' => $result['stderr'],
            ], 422);
        }

        $balanceResult = $this->journals->getBalances($journal);

        return response()->json([
            'ok'       => true,
            'balances' => $balanceResult['balances'],
            'stderr'   => $balanceResult['stderr'],
        ]);
    }

    public function destroy(JournalFile $journal): RedirectResponse
    {
        $this->authorize('delete', $journal);

        $this->journals->delete($journal);

        return redirect()->route('journals.index');
    }

    public function balanceSheet(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $result = $this->journals->getBalanceSheet($journal);

        return Inertia::render('Ledger/BalanceSheet', [
            'journalFile'       => $journal->only('id', 'name'),
            'ok'                => $result['ok'],
            'sections'          => $result['sections'],
            'netTotal'          => $result['netTotal'],
            'netTotalLabel'     => $result['netTotalLabel'],
            'netTotalValue'     => $result['netTotalValue'],
            'netTotalCommodity' => $result['netTotalCommodity'],
            'stderr'            => $result['stderr'],
        ]);
    }

    public function profitLoss(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $result = $this->journals->getProfitAndLoss($journal);

        return Inertia::render('Ledger/ProfitLoss', [
            'journalFile'       => $journal->only('id', 'name'),
            'ok'                => $result['ok'],
            'sections'          => $result['sections'],
            'netTotal'          => $result['netTotal'],
            'netTotalLabel'     => $result['netTotalLabel'],
            'netTotalValue'     => $result['netTotalValue'],
            'netTotalCommodity' => $result['netTotalCommodity'],
            'stderr'            => $result['stderr'],
        ]);
    }

    public function accounts(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $result = $this->journals->getAccounts($journal);

        return Inertia::render('Ledger/Accounts', [
            'journalFile' => $journal->only('id', 'name'),
            'ok'          => $result['ok'],
            'accounts'    => $result['accounts'],
            'stderr'      => $result['stderr'],
        ]);
    }

    public function storeAccount(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(AccountSanitiser::VALID_TYPES)],
            'path' => ['required', 'string', 'max:255'],
        ]);

        try {
            $fullName = AccountSanitiser::buildFullName($validated['type'], $validated['path']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'stderr' => $e->getMessage()], 422);
        }

        $result = $this->journals->addAccountDirective($journal, $fullName);

        if (! $result['ok']) {
            return response()->json(['ok' => false, 'stderr' => $result['stderr']], 422);
        }

        return response()->json($result);
    }

    public function rename(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('journal_files', 'name')
                    ->where('user_id', Auth::id())
                    ->ignore($journal->id),
            ],
        ]);

        $journal->update(['name' => $validated['name']]);

        return response()->json(['ok' => true, 'name' => $journal->name]);
    }
}
