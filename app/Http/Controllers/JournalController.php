<?php

namespace App\Http\Controllers;

use App\Models\JournalFile;
use App\Services\JournalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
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

        $journal = Auth::user()->journalFiles()->create([
            'id'             => $uuid,
            'name'           => $validated['name'],
            'encrypted_path' => $encryptedPath,
        ]);

        $this->journals->write($journal, '; ' . $validated['name'] . "\n");

        return redirect()->route('journals.show', $journal);
    }

    public function show(JournalFile $journal): Response
    {
        abort_unless((int) Auth::id() === (int) $journal->user_id, 403);

        $plainText     = $this->journals->read($journal);
        $balanceResult = $this->journals->getBalances($journal);

        return Inertia::render('Ledger/Show', [
            'journalFile'    => $journal->only('id', 'name'),
            'content'        => $plainText,
            'balances'       => $balanceResult['balances'],
            'balancesOk'     => $balanceResult['ok'],
            'balancesStderr' => $balanceResult['stderr'],
        ]);
    }

    public function update(Request $request, JournalFile $journal): \Illuminate\Http\JsonResponse|RedirectResponse
    {
        abort_unless((int) Auth::id() === (int) $journal->user_id, 403);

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
            'ok'             => true,
            'balances'       => $balanceResult['balances'],
            'balancesOk'     => $balanceResult['ok'],
            'balancesStderr' => $balanceResult['stderr'],
        ]);
    }

    public function destroy(JournalFile $journal): RedirectResponse
    {
        abort_unless((int) Auth::id() === (int) $journal->user_id, 403);

        $this->journals->delete($journal);

        return redirect()->route('journals.index');
    }
}
