<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequest;
use App\Models\JournalFile;
use App\Services\JournalService;
use App\Support\AccountSanitiser;
use App\Support\JournalDefaults;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class JournalController extends Controller
{
    public function __construct(
        private readonly JournalService $journals,
    ) {}

    public function index(): Response
    {
        $this->authorize('viewAny', JournalFile::class);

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

        $uuid = Str::uuid()->toString();
        $userId = Auth::id();
        $encryptedPath = 'journals/'.$userId.'/'.$uuid.'.journal.enc';

        $journal = new JournalFile;
        $journal->id = $uuid;
        $journal->user_id = $userId;
        $journal->name = $validated['name'];
        $journal->encrypted_path = $encryptedPath;
        $journal->save();

        $result = $this->journals->write($journal, JournalDefaults::content($validated['name']));

        if (! $result['ok']) {
            $journal->delete();

            return redirect()->route('journals.index')
                ->withErrors(['name' => 'Failed to initialize journal: '.$result['stderr']]);
        }

        return redirect()->route('journals.show', $journal);
    }

    public function show(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $plainText = $this->journals->read($journal);
        $content = $plainText !== '' ? $plainText : JournalDefaults::content($journal->name);
        $balanceResult = $this->journals->getBalances($journal);
        $accountsResult = $this->journals->getAccounts($journal);

        $commodity = $this->extractCommodityFromBalances($balanceResult['balances']);

        return Inertia::render('Ledger/Show', [
            'journalFile' => $journal->only('id', 'name'),
            'content' => $content,
            'contentHash' => hash('sha256', $content),
            'balances' => $balanceResult['balances'],
            'ok' => $balanceResult['ok'],
            'stderr' => $balanceResult['stderr'],
            'accounts' => $accountsResult['accounts'],
            'commodity' => $commodity,
        ]);
    }

    public function update(Request $request, JournalFile $journal): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'content' => ['required', 'string'],
            'base_hash' => ['sometimes', 'nullable', 'string', 'size:64'],
        ]);

        $result = $this->journals->write(
            $journal,
            $validated['content'],
            $validated['base_hash'] ?? null,
        );

        if ($result['conflict'] ?? false) {
            return response()->json([
                'ok' => false,
                'conflict' => true,
                'message' => $result['message'],
                'latestHash' => $result['latestHash'],
            ], 409);
        }

        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'stderr' => $result['stderr'],
            ], 422);
        }

        $balanceResult = $this->journals->getBalances($journal);

        return response()->json([
            'ok' => true,
            'balances' => $balanceResult['balances'],
            'balanceOk' => $balanceResult['ok'],
            'stderr' => $balanceResult['stderr'],
            'contentHash' => $result['contentHash'],
        ]);
    }

    public function destroy(JournalFile $journal): RedirectResponse
    {
        $this->authorize('delete', $journal);

        $this->journals->delete($journal);

        return redirect()->route('journals.index');
    }

    public function balanceSheet(Request $request, JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $rawAsOf = $request->query('as_of');
        $asOf = $this->validateDateParam($rawAsOf);
        $dateWarning = ($rawAsOf && ! $asOf) ? 'Invalid date ignored.' : null;

        $result = $this->journals->getBalanceSheet($journal, asOf: $asOf);

        return Inertia::render('Ledger/BalanceSheet', [
            'journalFile' => $journal->only('id', 'name'),
            'ok' => $result['ok'],
            'sections' => $result['sections'],
            'stderr' => $result['stderr'],
            'asOf' => $asOf,
            'dateWarning' => $dateWarning,
        ]);
    }

    public function profitLoss(Request $request, JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');
        $from = $this->validateDateParam($rawFrom);
        $to = $this->validateDateParam($rawTo);
        $dateWarning = (($rawFrom && ! $from) || ($rawTo && ! $to)) ? 'Invalid date ignored.' : null;

        $result = $this->journals->getProfitAndLoss($journal, from: $from, to: $to);

        return Inertia::render('Ledger/ProfitLoss', [
            'journalFile' => $journal->only('id', 'name'),
            'ok' => $result['ok'],
            'sections' => $result['sections'],
            'netTotal' => $result['netTotal'],
            'netTotalLabel' => $result['netTotalLabel'],
            'netTotalValue' => $result['netTotalValue'],
            'netTotalCommodity' => $result['netTotalCommodity'],
            'stderr' => $result['stderr'],
            'from' => $from,
            'to' => $to,
            'dateWarning' => $dateWarning,
        ]);
    }

    public function transactions(Request $request, JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');
        $from = $this->validateDateParam($rawFrom);
        $to = $this->validateDateParam($rawTo);
        $q = is_string($request->query('q')) ? substr($request->query('q'), 0, 100) : null;
        $rawAccountType = strtolower((string) $request->query('account_type', 'all'));
        $allowedAccountTypes = ['all', 'assets', 'liabilities', 'equity', 'income', 'expenses'];
        $accountType = in_array($rawAccountType, $allowedAccountTypes, true) ? $rawAccountType : 'all';
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $paginationQuery = collect($request->query())->except('page')->all();
        $dateWarning = (($rawFrom && ! $from) || ($rawTo && ! $to)) ? 'Invalid date ignored.' : null;

        $result = $this->journals->listTransactions(
            $journal,
            $from,
            $to,
            $q,
            $accountType,
            $page,
            $perPage,
            $request->url(),
            $paginationQuery,
        );
        $accountsResult = $this->journals->getAccounts($journal);
        $balanceResult = $this->journals->getBalances($journal);
        $commodity = $this->extractCommodityFromBalances($balanceResult['balances']);

        return Inertia::render('Ledger/Transactions', [
            'journalFile' => $journal->only('id', 'name'),
            'transactions' => $result['transactions'],
            'ok' => $result['ok'],
            'stderr' => $result['stderr'],
            'accounts' => $accountsResult['accounts'],
            'commodity' => $commodity,
            'from' => $from,
            'to' => $to,
            'q' => $q,
            'accountType' => $accountType,
            'dateWarning' => $dateWarning,
        ]);
    }

    public function updateTransaction(Request $request, JournalFile $journal, string $txId): JsonResponse
    {
        $this->authorize('update', $journal);

        if (str_starts_with($txId, '_')) {
            return response()->json(['ok' => false, 'stderr' => 'Synthetic transaction cannot be edited. Run Backfill tx-id first.'], 422);
        }

        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $txId)) {
            return response()->json(['ok' => false, 'stderr' => 'Invalid tx-id format.'], 422);
        }

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'postings' => ['required', 'array', 'min:2'],
            'postings.*.account' => ['required', 'string', 'regex:'.AccountSanitiser::FULL_NAME_PATTERN],
            'postings.*.amount' => ['required', 'numeric'],
        ]);

        $result = $this->journals->updateTransaction($journal, $txId, $validated);

        if (! $result['ok']) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }

    public function deleteTransaction(Request $request, JournalFile $journal, string $txId): JsonResponse
    {
        $this->authorize('update', $journal);

        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $txId)) {
            return response()->json(['ok' => false, 'stderr' => 'Invalid tx-id format.'], 422);
        }

        $result = $this->journals->deleteTransaction($journal, $txId);

        if (! $result['ok']) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }

    public function backfillTxIdPreview(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $limit = (int) $request->query('limit', 10);

        return response()->json($this->journals->previewBackfillTxId($journal, $limit));
    }

    public function backfillTxIdApply(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        return response()->json($this->journals->applyBackfillTxId($journal));
    }

    public function normaliseAccounts(Request $request, JournalFile $journal): RedirectResponse
    {
        $this->authorize('update', $journal);

        $result = $this->journals->normaliseJournalAccounts($journal);
        $summary = $result['summary'] ?? [];

        if (! ($result['ok'] ?? false)) {
            return redirect()
                ->route('journals.show', $journal)
                ->with('error', $result['stderr'] ?? 'Normalize failed.')
                ->with('normaliseSummary', $summary);
        }

        $changed = $summary['replacements'] ?? 0;
        $collisions = is_array($summary['collisions'] ?? null) ? count($summary['collisions']) : 0;
        $skipped = is_array($summary['skipped'] ?? null) ? count($summary['skipped']) : 0;

        $message = $changed > 0
            ? "Normalise complete: {$changed} replacement(s), {$collisions} collision group(s), {$skipped} skipped line(s)."
            : "Normalise complete: no changes needed ({$collisions} collision group(s), {$skipped} skipped line(s)).";

        return redirect()
            ->route('journals.show', $journal)
            ->with('success', $message)
            ->with('normaliseSummary', $summary);
    }

    public function accounts(JournalFile $journal): Response
    {
        $this->authorize('view', $journal);

        $result = $this->journals->getAccounts($journal);

        return Inertia::render('Ledger/Accounts', [
            'journalFile' => $journal->only('id', 'name'),
            'ok' => $result['ok'],
            'accounts' => $result['accounts'],
            'stderr' => $result['stderr'],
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

    public function storeTransaction(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'postings' => ['required', 'array', 'min:2'],
            'postings.*.account' => ['required', 'string', 'regex:'.AccountSanitiser::FULL_NAME_PATTERN],
            'postings.*.amount' => ['required', 'numeric'],
            'txId' => ['nullable', 'uuid'],
        ]);

        $result = $this->journals->appendTransaction($journal, $validated);

        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'stderr' => $result['stderr'] ?? '',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'contentHash' => $result['contentHash'] ?? null,
            'txId' => $result['txId'] ?? null,
        ]);
    }

    public function renameAccount(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $validated = $request->validate([
            'old' => ['required', 'string', 'regex:'.AccountSanitiser::FULL_NAME_PATTERN],
            'newLeaf' => ['required', 'string', 'regex:/^[a-z0-9-]+$/'],
            'preview' => ['sometimes', 'boolean'],
        ]);

        $old = $validated['old'];
        $newLeaf = $validated['newLeaf'];

        $segments = explode(':', $old);
        $segments[count($segments) - 1] = $newLeaf;
        $newFull = implode(':', $segments);

        if ($newFull === $old) {
            return response()->json(['ok' => false, 'stderr' => 'New name is the same as old name.'], 422);
        }

        if (! preg_match(AccountSanitiser::FULL_NAME_PATTERN, $newFull)) {
            return response()->json(['ok' => false, 'stderr' => 'Invalid resulting account name.'], 422);
        }

        if ($request->boolean('preview')) {
            return response()->json(
                $this->journals->previewRenameAccount($journal, $old, $newLeaf),
            );
        }

        $result = $this->journals->renameAccount($journal, $old, $newLeaf);

        if (! $result['ok']) {
            return response()->json(['ok' => false, 'stderr' => $result['stderr']], 422);
        }

        return response()->json($result);
    }

    public function importStore(Request $request): JsonResponse
    {
        $this->authorize('create', JournalFile::class);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('journal_files', 'name')->where('user_id', Auth::id()),
            ],
            'file' => [
                'required',
                'file',
                'max:5120',
                $this->extensionRule(),
            ],
        ]);

        $content = $this->validatedUploadToString($request->file('file'));

        $uuid = Str::uuid()->toString();
        $userId = Auth::id();
        $encryptedPath = 'journals/'.$userId.'/'.$uuid.'.journal.enc';

        $journal = new JournalFile;
        $journal->id = $uuid;
        $journal->user_id = $userId;
        $journal->name = $validated['name'];
        $journal->encrypted_path = $encryptedPath;
        $journal->save();

        $result = $this->journals->write($journal, $content);

        if (! $result['ok']) {
            $journal->delete();

            return response()->json([
                'ok' => false,
                'stderr' => $result['stderr'],
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'journalId' => $journal->id,
            'redirect' => route('journals.show', $journal),
        ]);
    }

    public function importReplace(Request $request, JournalFile $journal): JsonResponse
    {
        $this->authorize('update', $journal);

        $request->validate([
            'file' => ['required', 'file', 'max:5120', $this->extensionRule()],
            'confirm' => ['required', 'string', 'in:REPLACE'],
        ]);

        $content = $this->validatedUploadToString($request->file('file'));
        $result = $this->journals->write($journal, $content);

        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'stderr' => $result['stderr'],
            ], 422);
        }

        session()->flash('success', 'Journal replaced successfully.');

        return response()->json([
            'ok' => true,
            'journalId' => $journal->id,
            'redirect' => route('journals.show', $journal),
        ]);
    }

    public function download(JournalFile $journal): HttpResponse
    {
        $this->authorize('view', $journal);

        $plain = $this->journals->read($journal);
        $slug = Str::slug($journal->name, '-') ?: ('journal-'.$journal->id);
        $filename = $slug.'.journal';

        return response($plain, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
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

    /**
     * Read uploaded file bytes and reject invalid UTF-8 or include directives.
     *
     * @throws HttpResponseException
     */
    private function validatedUploadToString(UploadedFile $file): string
    {
        $content = JournalService::normalizePlaintext($file->get());

        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new HttpResponseException(response()->json([
                'ok' => false,
                'stderr' => 'File must be UTF-8 text.',
            ], 422));
        }

        if (preg_match('/^!?include\s+/m', $content)) {
            throw new HttpResponseException(response()->json([
                'ok' => false,
                'stderr' => 'Import failed: "include" directives are not allowed. Remove any include lines and try again.',
            ], 422));
        }

        return $content;
    }

    /**
     * Extract commodity symbol from balance rows (Total first, then first non-empty row).
     */
    private function extractCommodityFromBalances(array $balances): string
    {
        $pattern = '/[A-Za-z\x{00A3}\x{20AC}\x{0024}\x{00A5}]+/u';

        foreach ($balances as $b) {
            if (($b['account'] ?? '') === 'Total' && preg_match($pattern, $b['amount'] ?? '', $m)) {
                return $m[0];
            }
        }

        foreach ($balances as $b) {
            if (($b['account'] ?? '') !== 'Total' && preg_match($pattern, $b['amount'] ?? '', $m)) {
                return $m[0];
            }
        }

        return '';
    }

    private function extensionRule(): \Closure
    {
        return function ($attribute, $value, $fail) {
            $ext = strtolower($value->getClientOriginalExtension());
            if (! in_array($ext, ['journal', 'txt', 'ledger'], true)) {
                $fail('File must be a .journal, .txt, or .ledger file.');
            }
        };
    }

    /**
     * Validate a YYYY-MM-DD date string via Carbon round-trip.
     * Returns the valid date string or null if invalid/impossible.
     */
    private function validateDateParam(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Exception) {
            return null;
        }

        if (! $parsed || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $value;
    }
}
