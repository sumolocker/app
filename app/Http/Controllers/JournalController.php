<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequest;
use App\Models\JournalFile;
use App\Services\JournalService;
use App\Support\JournalDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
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
        $this->authorize('create', JournalFile::class);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('journal_files', 'name')->where('user_id', Auth::id()),
            ],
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

        $result = $this->journals->write($journal, JournalDefaults::content($validated['name']));

        if (! $result['ok']) {
            $journal->delete();

            return redirect()->route('journals.index')
                ->withErrors(['name' => 'Failed to initialize journal: ' . $result['stderr']]);
        }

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
            'journalFile' => $journal->only('id', 'name'),
            'ok'          => $result['ok'],
            'sections'    => $result['sections'],
            'stderr'      => $result['stderr'],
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

    public function storeAccount(StoreAccountRequest $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        try {
            $fullName = $request->accountFullName();
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'stderr' => $e->getMessage()], 422);
        }

        $result = $this->journals->addAccountDirective($journal, $fullName);

        if (! $result['ok']) {
            return response()->json(['ok' => false, 'stderr' => $result['stderr']], 422);
        }

        return response()->json($result);
    }

    public function download(JournalFile $journal): HttpResponse
    {
        $this->authorize('view', $journal);

        $plain    = $this->journals->read($journal);
        $slug     = Str::slug($journal->name, '-') ?: ('journal-' . $journal->id);
        $filename = $slug . '.journal';

        return response($plain, 200, [
            'Content-Type'        => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'              => 'no-cache',
        ]);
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
