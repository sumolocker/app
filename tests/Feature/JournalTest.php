<?php

namespace Tests\Feature;

use App\Models\JournalFile;
use App\Models\User;
use App\Support\JournalDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class JournalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherUser;

    private JournalFile $journal;

    private string $validContent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->otherUser = User::factory()->create();

        $this->validContent = JournalDefaults::content('Test Journal');

        $uuid = Str::uuid()->toString();
        $encryptedPath = 'journals/'.$this->user->id.'/'.$uuid.'.journal.enc';

        $this->journal = new JournalFile;
        $this->journal->id = $uuid;
        $this->journal->user_id = $this->user->id;
        $this->journal->name = 'Test Journal';
        $this->journal->encrypted_path = $encryptedPath;
        $this->journal->save();

        $dir = dirname(Storage::path($encryptedPath));
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        Storage::put($encryptedPath, Crypt::encryptString($this->validContent));
    }

    // ── Download endpoint ────────────────────────────────────────────

    public function test_download_returns_200_with_attachment(): void
    {
        $response = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->assertHeader('Content-Disposition');
        $this->assertStringContains('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContains('.journal', $response->headers->get('Content-Disposition'));
        $response->assertHeader('Cache-Control');
        $this->assertStringContains('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_download_returns_decrypted_content(): void
    {
        $response = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal));

        $this->assertEquals($this->validContent, $response->getContent());
    }

    public function test_download_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->get(route('journals.download', $this->journal));

        $response->assertStatus(403);
    }

    public function test_download_requires_authentication(): void
    {
        $response = $this->get(route('journals.download', $this->journal));

        $response->assertRedirect('/login');
    }

    // ── Invalid save ─────────────────────────────────────────────────

    public function test_invalid_save_returns_422(): void
    {
        $invalidContent = $this->validContent."\n2026-01-01 Broken\n  assets:cash  100 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $invalidContent,
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertArrayHasKey('stderr', $response->json());
        $this->assertNotEmpty($response->json('stderr'));
    }

    public function test_invalid_save_does_not_overwrite_encrypted_file(): void
    {
        $originalEncrypted = Storage::get($this->journal->encrypted_path);
        $invalidContent = $this->validContent."\n2026-01-01 Broken\n  assets:cash  100 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $invalidContent,
            ]);

        $afterEncrypted = Storage::get($this->journal->encrypted_path);
        $this->assertEquals($originalEncrypted, $afterEncrypted);
    }

    public function test_valid_save_returns_200(): void
    {
        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
    }

    // ── Optimistic concurrency ──────────────────────────────────────

    public function test_update_with_stale_hash_returns_409_conflict(): void
    {
        $hashA = hash('sha256', $this->validContent);

        $contentB = $this->validContent
            ."\n2026-03-01 Second edit\n  assets:cash  10.00 GBP\n  equity:opening-balances  -10.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $contentB]);

        $contentC = $this->validContent
            ."\n2026-03-02 Third edit\n  assets:cash  20.00 GBP\n  equity:opening-balances  -20.00 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $contentC,
                'base_hash' => $hashA,
            ]);

        $response->assertStatus(409);
        $response->assertJson(['ok' => false, 'conflict' => true]);
        $this->assertNotNull($response->json('latestHash'));

        $current = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertStringContains('Second edit', $current);
        $this->assertFalse(str_contains($current, 'Third edit'));
    }

    public function test_update_with_correct_hash_succeeds(): void
    {
        $hashA = hash('sha256', $this->validContent);

        $contentB = $this->validContent
            ."\n2026-03-01 Edit with hash\n  assets:cash  10.00 GBP\n  equity:opening-balances  -10.00 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $contentB,
                'base_hash' => $hashA,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);

        $newHash = $response->json('contentHash');
        $this->assertNotNull($newHash);
        $this->assertEquals(64, strlen($newHash));

        $downloaded = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertEquals($newHash, hash('sha256', $downloaded));
    }

    // ── Rename account ────────────────────────────────────────────────

    public function test_rename_account_replaces_directive_and_postings(): void
    {
        $content = $this->validContent."\n"
            ."account assets:bank:old-name\n\n"
            ."2026-01-01 Test\n"
            ."  assets:bank:old-name  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'assets:bank:old-name',
                'newLeaf' => 'new-name',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'directivesChanged' => 1,
            'postingsChanged' => 1,
        ]);

        $plain = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertStringContains('account assets:bank:new-name', $plain);
        $this->assertStringContains('assets:bank:new-name  100.00 GBP', $plain);
        $this->assertFalse(str_contains($plain, 'old-name'));
    }

    public function test_rename_account_subtree_renames_children(): void
    {
        $content = $this->validContent."\n"
            ."account expenses:repairs\n"
            ."account expenses:repairs:flat\n"
            ."account expenses:repairs:building\n\n"
            ."2026-01-01 Fix roof\n"
            ."  expenses:repairs:building  200.00 GBP\n"
            ."  assets:cash  -200.00 GBP\n\n"
            ."2026-01-02 Fix pipe\n"
            ."  expenses:repairs:flat  50.00 GBP\n"
            ."  assets:cash  -50.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'expenses:repairs',
                'newLeaf' => 'maintenance',
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
        $this->assertEquals(3, $response->json('directivesChanged'));
        $this->assertEquals(2, $response->json('postingsChanged'));

        $plain = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertStringContains('account expenses:maintenance', $plain);
        $this->assertStringContains('account expenses:maintenance:flat', $plain);
        $this->assertStringContains('account expenses:maintenance:building', $plain);
        $this->assertStringContains('expenses:maintenance:building  200.00 GBP', $plain);
        $this->assertStringContains('expenses:maintenance:flat  50.00 GBP', $plain);
        $this->assertFalse(str_contains($plain, 'expenses:repairs'));
    }

    public function test_rename_account_rejects_same_name(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'assets:cash',
                'newLeaf' => 'cash',
            ]);

        $response->assertStatus(422);
    }

    public function test_rename_account_preview_returns_counts(): void
    {
        $content = $this->validContent."\n"
            ."account assets:bank:monzo\n\n"
            ."2026-01-01 Deposit\n"
            ."  assets:bank:monzo  500.00 GBP\n"
            ."  income:salary  -500.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'assets:bank:monzo',
                'newLeaf' => 'starling',
                'preview' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok' => true,
            'directivesChanged' => 1,
            'postingsChanged' => 1,
        ]);
    }

    public function test_rename_account_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'assets:cash',
                'newLeaf' => 'bank',
            ]);

        $response->assertStatus(403);
    }

    // ── Import journal ──────────────────────────────────────────────

    public function test_import_valid_journal_creates_and_redirects(): void
    {
        $content = JournalDefaults::content('Imported');
        $file = UploadedFile::fake()->createWithContent('test.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Imported Journal',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
        $this->assertNotNull($response->json('journalId'));
        $this->assertNotNull($response->json('redirect'));

        $this->assertDatabaseHas('journal_files', [
            'name' => 'Imported Journal',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_import_invalid_journal_returns_422(): void
    {
        $content = "2026-01-01 Broken\n  assets:cash  100 GBP\n";
        $file = UploadedFile::fake()->createWithContent('bad.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Bad Import',
                'file' => $file,
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertNotEmpty($response->json('stderr'));

        $this->assertDatabaseMissing('journal_files', [
            'name' => 'Bad Import',
        ]);
    }

    public function test_import_rejects_include_directive(): void
    {
        $content = "include other.journal\n\ncommodity GBP\n";
        $file = UploadedFile::fake()->createWithContent('inc.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Include Import',
                'file' => $file,
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertStringContains('include', $response->json('stderr'));

        $this->assertDatabaseMissing('journal_files', [
            'name' => 'Include Import',
        ]);
    }

    public function test_import_rejects_wrong_extension(): void
    {
        $file = UploadedFile::fake()->createWithContent('data.csv', 'hello');

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'CSV Import',
                'file' => $file,
            ]);

        $response->assertStatus(422);
    }

    public function test_import_rejects_duplicate_name(): void
    {
        $content = JournalDefaults::content('Test Journal');
        $file = UploadedFile::fake()->createWithContent('dup.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Test Journal',
                'file' => $file,
            ]);

        $response->assertStatus(422);
    }

    public function test_import_requires_authentication(): void
    {
        $content = JournalDefaults::content('Anon');
        $file = UploadedFile::fake()->createWithContent('anon.journal', $content);

        $response = $this->postJson(route('journals.import'), [
            'name' => 'Anon Import',
            'file' => $file,
        ]);

        $response->assertStatus(401);
    }

    // ── Replace journal ────────────────────────────────────────────

    public function test_replace_valid_journal_overwrites_content(): void
    {
        $newContent = $this->validContent."\n2026-02-01 Replaced entry\n  assets:cash  50.00 GBP\n  equity:opening-balances  -50.00 GBP\n";
        $file = UploadedFile::fake()->createWithContent('replace.journal', $newContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
                'confirm' => 'REPLACE',
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true, 'journalId' => $this->journal->id]);
        $this->assertNotNull($response->json('redirect'));

        $downloaded = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertStringContains('Replaced entry', $downloaded);
    }

    public function test_replace_rejects_without_confirm(): void
    {
        $file = UploadedFile::fake()->createWithContent('r.journal', $this->validContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
            ]);

        $response->assertStatus(422);
    }

    public function test_replace_rejects_wrong_confirm(): void
    {
        $file = UploadedFile::fake()->createWithContent('r.journal', $this->validContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
                'confirm' => 'DELETE',
            ]);

        $response->assertStatus(422);
    }

    public function test_replace_rejects_include_directive(): void
    {
        $content = "include other.journal\n\ncommodity GBP\n";
        $file = UploadedFile::fake()->createWithContent('inc.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
                'confirm' => 'REPLACE',
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertStringContains('include', $response->json('stderr'));
    }

    public function test_replace_forbidden_for_other_user(): void
    {
        $file = UploadedFile::fake()->createWithContent('r.journal', $this->validContent);

        $response = $this->actingAs($this->otherUser)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
                'confirm' => 'REPLACE',
            ]);

        $response->assertStatus(403);
    }

    public function test_replace_requires_authentication(): void
    {
        $file = UploadedFile::fake()->createWithContent('r.journal', $this->validContent);

        $response = $this->post(route('journals.import.replace', $this->journal), [
            'file' => $file,
            'confirm' => 'REPLACE',
        ]);

        $response->assertRedirect('/login');
    }

    // ── Edge-case hardening ────────────────────────────────────────

    public function test_save_without_base_hash_succeeds(): void
    {
        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
        $this->assertNotNull($response->json('contentHash'));
    }

    public function test_save_with_invalid_base_hash_length_returns_422(): void
    {
        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
                'base_hash' => 'tooshort',
            ]);

        $response->assertStatus(422);
    }

    public function test_import_strips_utf8_bom(): void
    {
        $bom = "\xEF\xBB\xBF";
        $content = $bom.JournalDefaults::content('BOM Test');
        $file = UploadedFile::fake()->createWithContent('bom.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'BOM Journal',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);

        $journalId = $response->json('journalId');
        $downloaded = $this->actingAs($this->user)
            ->get(route('journals.download', $journalId))
            ->getContent();

        $this->assertFalse(str_starts_with($downloaded, $bom), 'BOM should be stripped');
    }

    public function test_import_allows_commented_include(): void
    {
        $content = JournalDefaults::content('Comment Test')
            ."\n; include other.journal\n# include another.journal\n";
        $file = UploadedFile::fake()->createWithContent('commented.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Commented Include',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
    }

    public function test_import_normalizes_crlf(): void
    {
        $lfContent = JournalDefaults::content('CRLF Test');
        $crlfContent = str_replace("\n", "\r\n", $lfContent);
        $file = UploadedFile::fake()->createWithContent('crlf.journal', $crlfContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'CRLF Journal',
                'file' => $file,
            ]);

        $response->assertStatus(200);

        $journalId = $response->json('journalId');
        $downloaded = $this->actingAs($this->user)
            ->get(route('journals.download', $journalId))
            ->getContent();

        $this->assertFalse(str_contains($downloaded, "\r"), 'CRLF should be normalized to LF');
    }

    public function test_replace_invalid_does_not_overwrite(): void
    {
        $originalContent = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $badContent = "2026-01-01 Broken\n  assets:cash  100 GBP\n";
        $file = UploadedFile::fake()->createWithContent('bad.journal', $badContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file' => $file,
                'confirm' => 'REPLACE',
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);

        $afterContent = $this->actingAs($this->user)
            ->get(route('journals.download', $this->journal))
            ->getContent();

        $this->assertEquals($originalContent, $afterContent);
    }

    public function test_rename_collision_rejected(): void
    {
        $content = $this->validContent."\n"
            ."account assets:bank:old\n"
            ."account assets:bank:new\n\n"
            ."2026-01-01 Deposit\n"
            ."  assets:bank:old  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old' => 'assets:bank:old',
                'newLeaf' => 'new',
            ]);

        $response->assertStatus(422);
        $this->assertStringContains('already exists', $response->json('stderr'));
    }

    public function test_import_accepts_mixed_case_extension(): void
    {
        $content = JournalDefaults::content('Case Test');
        $file = UploadedFile::fake()->createWithContent('test.JOURNAL', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Mixed Case Ext',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
    }

    // ── Date filtering (Balance Sheet / Profit & Loss) ─────────────

    public function test_balance_sheet_as_of_filters_totals(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 Jan deposit\n"
            ."  assets:bank  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n\n"
            ."2026-02-15 Feb deposit\n"
            ."  assets:bank  200.00 GBP\n"
            ."  equity:opening-balances  -200.00 GBP\n"
        );

        $filtered = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=2026-01-31');
        $filtered->assertOk();
        $filteredAssets = $this->sectionTotalValue($filtered, 'Assets');
        $this->assertEqualsWithDelta(100.0, $filteredAssets, 0.01);

        $unfiltered = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal));
        $unfiltered->assertOk();
        $unfilteredAssets = $this->sectionTotalValue($unfiltered, 'Assets');
        $this->assertEqualsWithDelta(300.0, $unfilteredAssets, 0.01);
    }

    public function test_profit_loss_date_range_filters_net_income(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2025-12-15 Dec expense\n"
            ."  expenses:misc  50.00 GBP\n"
            ."  assets:bank  -50.00 GBP\n\n"
            ."2026-01-15 Jan expense\n"
            ."  expenses:misc  75.00 GBP\n"
            ."  assets:bank  -75.00 GBP\n"
        );

        $filtered = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal).'?from=2026-01-01&to=2026-01-31');
        $filtered->assertOk();
        $filteredExpenses = $this->sectionTotalValue($filtered, 'Expenses');
        $this->assertEqualsWithDelta(75.0, $filteredExpenses, 0.01);

        $unfiltered = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal));
        $unfiltered->assertOk();
        $unfilteredExpenses = $this->sectionTotalValue($unfiltered, 'Expenses');
        $this->assertEqualsWithDelta(125.0, $unfilteredExpenses, 0.01);
    }

    public function test_balance_sheet_invalid_date_returns_200_with_warning(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 Deposit\n"
            ."  assets:bank  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=not-a-date');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertEquals('Invalid date ignored.', $props['dateWarning']);
        $this->assertNull($props['asOf']);

        $assetsVal = $this->sectionTotalValue($response, 'Assets');
        $this->assertEqualsWithDelta(100.0, $assetsVal, 0.01);
    }

    public function test_balance_sheet_impossible_date_ignored(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 Deposit\n"
            ."  assets:bank  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=2026-02-31');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertEquals('Invalid date ignored.', $props['dateWarning']);
        $this->assertNull($props['asOf']);

        $assetsVal = $this->sectionTotalValue($response, 'Assets');
        $this->assertEqualsWithDelta(100.0, $assetsVal, 0.01);
    }

    public function test_profit_loss_no_filter_returns_all_time(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2025-06-01 Old expense\n"
            ."  expenses:misc  30.00 GBP\n"
            ."  assets:bank  -30.00 GBP\n\n"
            ."2026-03-01 New expense\n"
            ."  expenses:misc  70.00 GBP\n"
            ."  assets:bank  -70.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal));
        $response->assertOk();

        $expenses = $this->sectionTotalValue($response, 'Expenses');
        $this->assertEqualsWithDelta(100.0, $expenses, 0.01);

        $props = $response->original->getData()['page']['props'];
        $this->assertNull($props['from']);
        $this->assertNull($props['to']);
        $this->assertNull($props['dateWarning']);
    }

    public function test_balance_sheet_as_of_is_inclusive(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 On the date\n"
            ."  assets:bank  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n\n"
            ."2026-01-16 Day after\n"
            ."  assets:bank  200.00 GBP\n"
            ."  equity:opening-balances  -200.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=2026-01-15');
        $response->assertOk();

        $assets = $this->sectionTotalValue($response, 'Assets');
        $this->assertEqualsWithDelta(100.0, $assets, 0.01, 'Txn on as_of date should be included');
    }

    public function test_profit_loss_to_date_is_inclusive(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 On the date\n"
            ."  expenses:misc  50.00 GBP\n"
            ."  assets:bank  -50.00 GBP\n\n"
            ."2026-01-16 Day after\n"
            ."  expenses:misc  80.00 GBP\n"
            ."  assets:bank  -80.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal).'?from=2026-01-01&to=2026-01-15');
        $response->assertOk();

        $expenses = $this->sectionTotalValue($response, 'Expenses');
        $this->assertEqualsWithDelta(50.0, $expenses, 0.01, 'Txn on to date should be included');
    }

    public function test_profit_loss_from_only_excludes_earlier(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2025-12-01 Early\n"
            ."  expenses:misc  40.00 GBP\n"
            ."  assets:bank  -40.00 GBP\n\n"
            ."2026-02-01 Later\n"
            ."  expenses:misc  60.00 GBP\n"
            ."  assets:bank  -60.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal).'?from=2026-01-01');
        $response->assertOk();

        $expenses = $this->sectionTotalValue($response, 'Expenses');
        $this->assertEqualsWithDelta(60.0, $expenses, 0.01, 'Only txns from 2026-01-01 onward');
    }

    public function test_profit_loss_to_only_excludes_later(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2025-12-01 Early\n"
            ."  expenses:misc  40.00 GBP\n"
            ."  assets:bank  -40.00 GBP\n\n"
            ."2026-02-01 Later\n"
            ."  expenses:misc  60.00 GBP\n"
            ."  assets:bank  -60.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal).'?to=2025-12-31');
        $response->assertOk();

        $expenses = $this->sectionTotalValue($response, 'Expenses');
        $this->assertEqualsWithDelta(40.0, $expenses, 0.01, 'Only txns up to 2025-12-31');
    }

    public function test_balance_sheet_with_as_of_still_balances(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-10 Deposit\n"
            ."  assets:bank  500.00 GBP\n"
            ."  equity:opening-balances  -500.00 GBP\n\n"
            ."2026-01-20 Expense\n"
            ."  expenses:rent  200.00 GBP\n"
            ."  assets:bank  -200.00 GBP\n\n"
            ."2026-03-01 Future txn\n"
            ."  assets:bank  1000.00 GBP\n"
            ."  equity:opening-balances  -1000.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=2026-01-31');
        $response->assertOk();

        $assets = $this->sectionTotalValue($response, 'Assets');
        $liabilities = $this->sectionTotalValue($response, 'Liabilities');
        $equity = $this->sectionTotalValue($response, 'Equity');
        $check = $assets - ($liabilities + $equity);

        $this->assertEqualsWithDelta(0.0, $check, 0.02, 'BS should balance with retained-earnings injection under as_of filter');
    }

    public function test_profit_loss_invalid_impossible_date_returns_warning(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-15 Expense\n"
            ."  expenses:misc  100.00 GBP\n"
            ."  assets:bank  -100.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.profitloss', $this->journal).'?from=2026-02-31&to=2026-03-15');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertEquals('Invalid date ignored.', $props['dateWarning']);
        $this->assertNull($props['from'], 'Impossible from-date should be nulled out');
        $this->assertEquals('2026-03-15', $props['to'], 'Valid to-date should be preserved');
    }

    public function test_balance_sheet_multi_commodity_does_not_crash(): void
    {
        $content = $this->validContent."\n"
            ."commodity USD\n\n"
            ."2026-01-10 GBP deposit\n"
            ."  assets:bank:gbp  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n\n"
            ."2026-01-10 USD deposit\n"
            ."  assets:bank:usd  200.00 USD\n"
            ."  equity:opening-balances  -200.00 USD\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal).'?as_of=2026-01-31');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $this->assertTrue($props['ok']);
        $this->assertIsArray($props['sections']);
        $this->assertNotEmpty($props['sections']);
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function saveJournalContent(string $content): void
    {
        Storage::put(
            $this->journal->encrypted_path,
            Crypt::encryptString($content),
        );
    }

    private function sectionTotalValue($response, string $sectionTitle): float
    {
        $props = $response->original->getData()['page']['props'];
        $sections = $props['sections'] ?? [];

        foreach ($sections as $section) {
            if ($section['title'] === $sectionTitle) {
                return $section['totalValue'] ?? 0.0;
            }
        }

        return 0.0;
    }

    private function assertStringContains(string $needle, ?string $haystack): void
    {
        $this->assertNotNull($haystack);
        $this->assertTrue(
            str_contains($haystack, $needle),
            "Failed asserting that '{$haystack}' contains '{$needle}'."
        );
    }

    private function findSectionRow($response, string $sectionTitle, string $accountName): ?array
    {
        $props = $response->original->getData()['page']['props'];

        foreach ($props['sections'] ?? [] as $section) {
            if ($section['title'] !== $sectionTitle) {
                continue;
            }
            foreach ($section['rows'] as $row) {
                if ($row['account'] === $accountName) {
                    return $row;
                }
            }
        }

        return null;
    }

    private function findSection($response, string $sectionTitle): ?array
    {
        $props = $response->original->getData()['page']['props'];

        foreach ($props['sections'] ?? [] as $section) {
            if ($section['title'] === $sectionTitle) {
                return $section;
            }
        }

        return null;
    }

    private function buildTransactionJournal(int $count): string
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n";

        for ($i = 1; $i <= $count; $i++) {
            $date = sprintf('2026-02-%02d', (($i - 1) % 28) + 1);
            $amount = 100 + $i;
            $content .= $date.' Txn '.$i."\n"
                .'  expenses:rent  '.number_format((float) $amount, 2, '.', '')." GBP\n"
                .'  assets:bank  -'.number_format((float) $amount, 2, '.', '')." GBP\n\n";
        }

        return $content;
    }

    private function buildMixedAccountTypeTransactionJournal(int $count): string
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount liabilities:credit\naccount expenses:rent\n\n";

        for ($i = 1; $i <= $count; $i++) {
            $date = sprintf('2026-02-%02d', (($i - 1) % 28) + 1);
            $amount = 100 + $i;
            $targetAccount = $i % 2 === 0 ? 'liabilities:credit' : 'expenses:rent';
            $content .= $date.' Txn '.$i."\n"
                ."  {$targetAccount}  ".number_format((float) $amount, 2, '.', '')." GBP\n"
                .'  assets:bank  -'.number_format((float) $amount, 2, '.', '')." GBP\n\n";
        }

        return $content;
    }

    private function stableTransactionRowKey(array $transaction): string
    {
        $firstPosting = $transaction['postings'][0] ?? [];
        $firstAmount = $firstPosting['amount'] ?? '';

        return implode('|', [
            (string) ($transaction['date'] ?? ''),
            (string) ($transaction['description'] ?? ''),
            (string) $firstAmount,
        ]);
    }

    public function test_append_transaction_success(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  1,000.00 GBP\n"
            ."  equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Rent payment',
                'postings' => [
                    ['account' => 'expenses:rent', 'amount' => 500],
                    ['account' => 'assets:bank', 'amount' => -500],
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['ok' => true]);
        $this->assertNotNull($response->json('contentHash'));

        $plain = Crypt::decryptString(Storage::get($this->journal->encrypted_path));
        $this->assertStringContains('2026-02-01 Rent payment', $plain);
        $this->assertStringContains('expenses:rent', $plain);
        $this->assertStringContains('500.00 GBP', $plain);
    }

    public function test_append_transaction_rejects_unknown_account(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Bad account',
                'postings' => [
                    ['account' => 'assets:nonexistent', 'amount' => 100],
                    ['account' => 'expenses:mystery', 'amount' => -100],
                ],
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertStringContains('Unknown account', $response->json('stderr'));
    }

    public function test_append_transaction_unbalanced_rejected_by_hledger(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  1,000.00 GBP\n"
            ."  equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $contentBefore = Storage::get($this->journal->encrypted_path);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Unbalanced',
                'postings' => [
                    ['account' => 'expenses:rent', 'amount' => 500],
                    ['account' => 'assets:bank', 'amount' => -300],
                ],
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);

        $this->assertEquals($contentBefore, Storage::get($this->journal->encrypted_path));
    }

    public function test_balance_sheet_retained_earnings_uses_thousands_separator(): void
    {
        $this->saveJournalContent(
            $this->validContent."\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  5000.00 GBP\n"
            ."  equity:opening-balances  -5000.00 GBP\n\n"
            ."2026-01-15 Large expense\n"
            ."  expenses:rent  1500.00 GBP\n"
            ."  assets:bank  -1500.00 GBP\n"
        );

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal));
        $response->assertOk();

        $row = $this->findSectionRow($response, 'Equity', 'equity:retained-earnings');
        $this->assertNotNull($row, 'Retained earnings row should exist');
        $this->assertMatchesRegularExpression('/-?1,500\.00/', $row['amount']);

        $equitySection = $this->findSection($response, 'Equity');
        $this->assertNotNull($equitySection);
        $this->assertStringContains(',', $equitySection['total']);
    }

    public function test_balance_sheet_retained_earnings_respects_left_side_commodity(): void
    {
        $content = "; Test\ncommodity £\nD £1,000.00\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  £5000.00\n"
            ."  equity:opening-balances  £-5000.00\n\n"
            ."2026-01-15 Expense\n"
            ."  expenses:rent  £1500.00\n"
            ."  assets:bank  £-1500.00\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->get(route('journals.balancesheet', $this->journal));
        $response->assertOk();

        $row = $this->findSectionRow($response, 'Equity', 'equity:retained-earnings');
        $this->assertNotNull($row, 'Retained earnings row should exist');
        $this->assertStringStartsWith('£', ltrim($row['amount'], '-'));
    }

    // ── Audit: auth enforcement tests ───────────────────────────────

    public function test_destroy_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->delete(route('journals.destroy', $this->journal));

        $response->assertForbidden();
        $this->assertDatabaseHas('journal_files', ['id' => $this->journal->id]);
    }

    public function test_destroy_requires_authentication(): void
    {
        $response = $this->delete(route('journals.destroy', $this->journal));

        $response->assertRedirect('/login');
        $this->assertDatabaseHas('journal_files', ['id' => $this->journal->id]);
    }

    public function test_update_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
            ]);

        $response->assertForbidden();
    }

    public function test_update_requires_authentication(): void
    {
        $response = $this->putJson(route('journals.update', $this->journal), [
            'content' => $this->validContent,
        ]);

        $response->assertUnauthorized();
    }

    public function test_store_transaction_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Test',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 100],
                    ['account' => 'expenses:rent', 'amount' => -100],
                ],
            ]);

        $response->assertForbidden();
    }

    public function test_store_transaction_requires_authentication(): void
    {
        $response = $this->postJson(route('journals.transactions.store', $this->journal), [
            'date' => '2026-02-01',
            'description' => 'Test',
            'postings' => [
                ['account' => 'assets:bank', 'amount' => 100],
                ['account' => 'expenses:rent', 'amount' => -100],
            ],
        ]);

        $response->assertUnauthorized();
    }

    // ── Audit: !include directive rejection ─────────────────────────

    public function test_import_rejects_legacy_bang_include_directive(): void
    {
        $content = "!include other.journal\n\ncommodity GBP\n";
        $file = UploadedFile::fake()->createWithContent('bang.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Bang Include',
                'file' => $file,
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertStringContains('include', $response->json('stderr'));
    }

    // ── Audit: stderr does not leak server paths ────────────────────

    public function test_save_error_stderr_does_not_contain_absolute_paths(): void
    {
        $badContent = $this->validContent."\n2026-01-01 Bad\n  assets:bank  100 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $badContent,
            ]);

        $response->assertStatus(422);
        $stderr = $response->json('stderr') ?? '';
        $this->assertDoesNotMatchRegularExpression('#/home/|/tmp/|/storage/#', $stderr);
    }

    // ── Audit: update response includes balanceOk ───────────────────

    public function test_update_response_includes_balance_ok(): void
    {
        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
            ]);

        $response->assertOk();
        $this->assertArrayHasKey('balanceOk', $response->json());
        $this->assertTrue($response->json('balanceOk'));
    }

    // ── Audit: delete acquires lock (no orphan on concurrent write) ─

    public function test_delete_removes_encrypted_file(): void
    {
        $path = $this->journal->encrypted_path;
        $this->assertTrue(Storage::exists($path));

        $this->actingAs($this->user)
            ->delete(route('journals.destroy', $this->journal));

        $this->assertFalse(Storage::exists($path));
        $this->assertDatabaseMissing('journal_files', ['id' => $this->journal->id]);
    }

    // ── tx-id ───────────────────────────────────────────────────────

    public function test_append_transaction_includes_tx_id(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  1,000.00 GBP\n"
            ."  equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Rent payment',
                'postings' => [
                    ['account' => 'expenses:rent', 'amount' => 500],
                    ['account' => 'assets:bank', 'amount' => -500],
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['ok' => true]);

        $txId = $response->json('txId');
        $this->assertNotNull($txId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $txId,
        );

        $plain = Crypt::decryptString(Storage::get($this->journal->encrypted_path));
        $escaped = preg_quote($txId, '/');
        $this->assertMatchesRegularExpression(
            '/^\s*;\s*tx-id:\s*'.$escaped.'\s*$/m',
            $plain,
        );
    }

    // ── Transactions list ───────────────────────────────────────────

    public function test_transactions_page_loads(): void
    {
        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal));

        $response->assertOk();

        $page = $response->original->getData()['page'];
        $this->assertEquals('Ledger/Transactions', $page['component']);
        $this->assertArrayHasKey('transactions', $page['props']);
        $this->assertIsArray($page['props']['transactions']);
        $this->assertArrayHasKey('data', $page['props']['transactions']);
        $this->assertArrayHasKey('links', $page['props']['transactions']);
        $meta = $page['props']['transactions']['meta'] ?? $page['props']['transactions'];
        $this->assertEquals(25, $meta['per_page']);
    }

    public function test_transactions_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->get(route('journals.transactions', $this->journal));

        $response->assertForbidden();
    }

    public function test_transactions_date_filter_works(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  1,000.00 GBP\n"
            ."  equity:opening-balances  -1,000.00 GBP\n\n"
            ."2026-03-01 Rent\n"
            ."  expenses:rent  500.00 GBP\n"
            ."  assets:bank  -500.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?to=2026-01-31');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $txns = $props['transactions']['data'];

        $this->assertCount(1, $txns);
        $this->assertEquals('2026-01-01', $txns[0]['date']);
    }

    public function test_transactions_contain_tx_id(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount liabilities\naccount equity\naccount income\naccount expenses\n"
            ."account assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."  assets:bank  1,000.00 GBP\n"
            ."  equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $storeResponse = $this->actingAs($this->user)
            ->postJson(route('journals.transactions.store', $this->journal), [
                'date' => '2026-02-01',
                'description' => 'Rent',
                'postings' => [
                    ['account' => 'expenses:rent', 'amount' => 500],
                    ['account' => 'assets:bank', 'amount' => -500],
                ],
            ]);

        $storeResponse->assertOk();
        $txId = $storeResponse->json('txId');
        $this->assertNotNull($txId);

        $listResponse = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal));
        $listResponse->assertOk();

        $props = $listResponse->original->getData()['page']['props'];
        $txIds = array_column($props['transactions']['data'], 'txId');

        $this->assertContains($txId, $txIds);

        $txn = collect($props['transactions']['data'])->firstWhere('txId', $txId);
        $this->assertFalse($txn['synthetic']);
    }

    public function test_transactions_paginate_to_25_items(): void
    {
        $this->saveJournalContent($this->buildTransactionJournal(35));

        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal));

        $response->assertOk();
        $props = $response->original->getData()['page']['props'];
        $transactions = $props['transactions'];
        $meta = $transactions['meta'] ?? $transactions;

        $this->assertCount(25, $transactions['data']);
        $this->assertEquals(35, $meta['total']);
        $this->assertEquals(2, $meta['last_page']);
    }

    public function test_transactions_page_2_returns_different_rows_via_stable_keys(): void
    {
        $this->saveJournalContent($this->buildTransactionJournal(35));

        $page1Response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?page=1');
        $page1Response->assertOk();

        $page2Response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?page=2');
        $page2Response->assertOk();

        $page1Txns = $page1Response->original->getData()['page']['props']['transactions']['data'];
        $page2Txns = $page2Response->original->getData()['page']['props']['transactions']['data'];

        $page1Keys = array_map(fn (array $txn) => $this->stableTransactionRowKey($txn), $page1Txns);
        $page2Keys = array_map(fn (array $txn) => $this->stableTransactionRowKey($txn), $page2Txns);

        $this->assertNotEmpty($page1Keys);
        $this->assertNotEmpty($page2Keys);
        $this->assertEmpty(array_intersect($page1Keys, $page2Keys));
    }

    public function test_transactions_pagination_links_preserve_filters(): void
    {
        $this->saveJournalContent($this->buildTransactionJournal(35));

        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?from=2026-02-01&to=2026-02-28&q=Txn&per_page=10');
        $response->assertOk();

        $links = $response->original->getData()['page']['props']['transactions']['links'];
        $pageTwoUrl = null;

        foreach ($links as $link) {
            if (str_contains((string) ($link['url'] ?? ''), 'page=2')) {
                $pageTwoUrl = $link['url'];
                break;
            }
        }

        $this->assertNotNull($pageTwoUrl);
        $this->assertStringContainsString('from=2026-02-01', $pageTwoUrl);
        $this->assertStringContainsString('to=2026-02-28', $pageTwoUrl);
        $this->assertStringContainsString('q=Txn', $pageTwoUrl);
        $this->assertStringContainsString('per_page=10', $pageTwoUrl);
    }

    public function test_transactions_account_type_filter_is_server_side_and_paginated(): void
    {
        $this->saveJournalContent($this->buildMixedAccountTypeTransactionJournal(40));

        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?account_type=liabilities');
        $response->assertOk();

        $props = $response->original->getData()['page']['props'];
        $transactions = $props['transactions'];
        $meta = $transactions['meta'] ?? $transactions;

        $this->assertEquals('liabilities', $props['accountType']);
        $this->assertEquals(20, $meta['total']);
        $this->assertCount(20, $transactions['data']);

        foreach ($transactions['data'] as $transaction) {
            $hasLiabilityPosting = collect($transaction['postings'])->contains(
                fn (array $posting) => str_starts_with(strtolower($posting['account']), 'liabilities:')
            );
            $this->assertTrue($hasLiabilityPosting);
        }
    }

    public function test_transactions_account_type_persists_in_pagination_links(): void
    {
        $this->saveJournalContent($this->buildMixedAccountTypeTransactionJournal(80));

        $response = $this->actingAs($this->user)
            ->get(route('journals.transactions', $this->journal).'?account_type=liabilities&per_page=10');
        $response->assertOk();

        $links = $response->original->getData()['page']['props']['transactions']['links'];
        $pageTwoUrl = null;
        foreach ($links as $link) {
            if (str_contains((string) ($link['url'] ?? ''), 'page=2')) {
                $pageTwoUrl = $link['url'];
                break;
            }
        }

        $this->assertNotNull($pageTwoUrl);
        $this->assertStringContainsString('account_type=liabilities', $pageTwoUrl);
        $this->assertStringContainsString('per_page=10', $pageTwoUrl);
    }

    // ── Backfill tx-id ──────────────────────────────────────────────

    public function test_preview_backfill_txid_returns_missing_count(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n\n"
            ."2026-02-01 Salary\n"
            ."    assets:bank  500.00 GBP\n"
            ."    equity:opening-balances  -500.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->getJson(route('journals.tools.backfillTxId', $this->journal));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'missingCount' => 1]);
        $this->assertCount(1, $response->json('preview'));
        $this->assertEquals('2026-02-01', $response->json('preview.0.date'));
    }

    public function test_apply_backfill_txid_is_idempotent(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $first = $this->actingAs($this->user)
            ->postJson(route('journals.tools.backfillTxId.apply', $this->journal));

        $first->assertOk();
        $first->assertJson(['ok' => true, 'changedCount' => 1]);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertMatchesRegularExpression('/;\s*tx-id:\s*[0-9a-f-]{36}/', $plain);

        $second = $this->actingAs($this->user)
            ->postJson(route('journals.tools.backfillTxId.apply', $this->journal));

        $second->assertOk();
        $second->assertJson(['ok' => true, 'changedCount' => 0]);
    }

    public function test_apply_backfill_txid_preserves_existing(): void
    {
        $existingId = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: {$existingId}\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n\n"
            ."2026-02-01 Salary\n"
            ."    assets:bank  500.00 GBP\n"
            ."    equity:opening-balances  -500.00 GBP\n";

        $this->saveJournalContent($content);

        $this->actingAs($this->user)
            ->postJson(route('journals.tools.backfillTxId.apply', $this->journal))
            ->assertOk()
            ->assertJson(['ok' => true, 'changedCount' => 1]);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));

        $this->assertStringContainsString('; tx-id: '.$existingId, $plain);

        preg_match_all('/;\s*tx-id:\s*([0-9a-f-]{36})/', $plain, $matches);
        $this->assertCount(2, $matches[1]);
        $this->assertContains($existingId, $matches[1]);
    }

    public function test_backfill_txid_same_date_bare_and_described(): void
    {
        $bareId = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $content = "; Test\ncommodity USD\nD 1,000.00 USD\n\n"
            ."account assets\naccount assets:rent-received\naccount expenses\n"
            ."account expenses:accounting\naccount expenses:cleaning\n"
            ."account expenses:insurance\naccount expenses:other\n"
            ."account income\naccount income:rent\naccount equity\n\n"
            ."2026-02-22\n"
            ."    assets:rent-received  -200.00 USD\n"
            ."    expenses:accounting  200.00 USD\n"
            ."    ; tx-id: {$bareId}\n\n"
            ."2026-02-22 cleaning the house\n"
            ."    assets:rent-received  -23.00 USD\n"
            ."    expenses:cleaning  23.00 USD\n\n"
            ."2026-02-22 insurance\n"
            ."    income:rent  -100.00 USD\n"
            ."    expenses:insurance  100.00 USD\n\n"
            ."2026-02-22 cash handout\n"
            ."    assets:rent-received  -1.00 USD\n"
            ."    expenses:other  1.00 USD\n";

        $this->saveJournalContent($content);

        $preview = $this->actingAs($this->user)
            ->getJson(route('journals.tools.backfillTxId', $this->journal));

        $preview->assertOk();
        $preview->assertJson(['ok' => true, 'missingCount' => 3]);

        $apply = $this->actingAs($this->user)
            ->postJson(route('journals.tools.backfillTxId.apply', $this->journal));

        $apply->assertOk();
        $apply->assertJson(['ok' => true, 'changedCount' => 3, 'skipped' => 0]);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));

        $this->assertStringContainsString('; tx-id: '.$bareId, $plain);

        preg_match_all('/;\s*tx-id:\s*([0-9a-f-]{36})/', $plain, $matches);
        $this->assertCount(4, $matches[1]);
        $this->assertContains($bareId, $matches[1]);

        $second = $this->actingAs($this->user)
            ->postJson(route('journals.tools.backfillTxId.apply', $this->journal));
        $second->assertOk();
        $second->assertJson(['ok' => true, 'changedCount' => 0]);
    }

    // ── Normalise accounts ──────────────────────────────────────────

    public function test_normalise_accounts_rewrites_directives_and_postings(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account Assets:Cash_Main\n"
            ."account Expenses:Home Repairs\n\n"
            ."2026-01-01 Test\n"
            ."  Assets:Cash_Main  -100.00 GBP\n"
            ."  Expenses:Home Repairs  100.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->post(route('journals.normaliseAccounts', $this->journal));

        $response->assertRedirect(route('journals.show', $this->journal));
        $response->assertSessionHas('success');
        $response->assertSessionHas('normaliseSummary');

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringContainsString('account assets:cash-main', $plain);
        $this->assertStringContainsString('account expenses:home-repairs', $plain);
        $this->assertStringContainsString('assets:cash-main  -100.00 GBP', $plain);
        $this->assertStringContainsString('expenses:home-repairs  100.00 GBP', $plain);
    }

    public function test_normalise_accounts_reports_collisions_and_skips_colliding_directives(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets:cash-main\n"
            ."account Assets:Cash_Main\n\n"
            ."2026-01-01 Test\n"
            ."  Assets:Cash_Main  100.00 GBP\n"
            ."  equity:opening-balances  -100.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->post(route('journals.normaliseAccounts', $this->journal));

        $response->assertRedirect(route('journals.show', $this->journal));
        $summary = session('normaliseSummary');
        $this->assertIsArray($summary);
        $this->assertNotEmpty($summary['collisions'] ?? []);
        $this->assertNotEmpty($summary['skipped'] ?? []);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringContainsString("account assets:cash-main\naccount Assets:Cash_Main", $plain);
        $this->assertStringContainsString('assets:cash-main  100.00 GBP', $plain);
    }

    public function test_normalise_accounts_is_idempotent(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account Assets:Cash_Main\n\n"
            ."2026-01-01 Test\n"
            ."  Assets:Cash_Main  50.00 GBP\n"
            ."  equity:opening-balances  -50.00 GBP\n";

        $this->saveJournalContent($content);

        $first = $this->actingAs($this->user)
            ->post(route('journals.normaliseAccounts', $this->journal));
        $first->assertRedirect(route('journals.show', $this->journal));

        $second = $this->actingAs($this->user)
            ->post(route('journals.normaliseAccounts', $this->journal));
        $second->assertRedirect(route('journals.show', $this->journal));

        $summary = session('normaliseSummary');
        $this->assertIsArray($summary);
        $this->assertFalse($summary['changed']);
        $this->assertEquals(0, $summary['replacements']);
    }

    public function test_normalise_accounts_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->post(route('journals.normaliseAccounts', $this->journal));

        $response->assertForbidden();
    }

    public function test_normalise_accounts_rewrites_posting_lines_without_amount_tail(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account Assets:Cash_Main\n"
            ."account Expenses:Home Repairs\n\n"
            ."2026-01-01 Test\n"
            ."  Assets:Cash_Main  -100.00 GBP\n"
            ."  Expenses:Home Repairs\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->post(route('journals.normaliseAccounts', $this->journal));

        $response->assertRedirect(route('journals.show', $this->journal));

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringContainsString('assets:cash-main  -100.00 GBP', $plain);
        $this->assertStringContainsString("  expenses:home-repairs\n", $plain);
    }

    // ── Delete transaction ──────────────────────────────────────────

    public function test_delete_transaction_removes_block_by_txid(): void
    {
        $txId1 = 'aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa';
        $txId2 = 'bbbbbbbb-1111-2222-3333-bbbbbbbbbbbb';
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: {$txId1}\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n\n"
            ."2026-02-01 Rent\n"
            ."    ; tx-id: {$txId2}\n"
            ."    expenses:rent  500.00 GBP\n"
            ."    assets:bank  -500.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->deleteJson(route('journals.transactions.delete', [$this->journal, $txId1]));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'deleted' => true]);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringNotContainsString($txId1, $plain);
        $this->assertStringContainsString($txId2, $plain);
        $this->assertStringContainsString('Rent', $plain);
    }

    public function test_delete_transaction_rejects_not_found(): void
    {
        $response = $this->actingAs($this->user)
            ->deleteJson(route('journals.transactions.delete', [
                $this->journal,
                '99999999-0000-0000-0000-999999999999',
            ]));

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
        $this->assertStringContainsString('Transaction not found', $response->json('stderr'));
    }

    public function test_delete_transaction_rejects_invalid_txid(): void
    {
        $response = $this->actingAs($this->user)
            ->deleteJson(route('journals.transactions.delete', [
                $this->journal,
                'not-a-uuid',
            ]));

        $response->assertStatus(422);
        $response->assertJson(['ok' => false, 'stderr' => 'Invalid tx-id format.']);
    }

    // ── Edit transaction ────────────────────────────────────────────

    public function test_update_transaction_replaces_block(): void
    {
        $txId = 'aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa';
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: {$txId}\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->patchJson(route('journals.transactions.update', [$this->journal, $txId]), [
                'date' => '2026-01-15',
                'description' => 'Revised opening',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 2000],
                    ['account' => 'equity:opening-balances', 'amount' => -2000],
                ],
            ]);

        $response->assertOk();
        $response->assertJson(['ok' => true]);

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringContainsString('2026-01-15 Revised opening', $plain);
        $this->assertStringContainsString('; tx-id: '.$txId, $plain);
        $this->assertStringContainsString('2,000.00', $plain);
        $this->assertStringNotContainsString('2026-01-01 Opening', $plain);
    }

    public function test_update_transaction_preserves_sibling_blocks(): void
    {
        $txId1 = 'aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa';
        $txId2 = 'bbbbbbbb-1111-2222-3333-bbbbbbbbbbbb';
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\naccount expenses:rent\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: {$txId1}\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n\n"
            ."2026-02-01 Rent\n"
            ."    ; tx-id: {$txId2}\n"
            ."    expenses:rent  500.00 GBP\n"
            ."    assets:bank  -500.00 GBP\n";

        $this->saveJournalContent($content);

        $this->actingAs($this->user)
            ->patchJson(route('journals.transactions.update', [$this->journal, $txId1]), [
                'date' => '2026-01-15',
                'description' => 'Revised',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 800],
                    ['account' => 'equity:opening-balances', 'amount' => -800],
                ],
            ])
            ->assertOk();

        $plain = Crypt::decryptString(Storage::get($this->journal->fresh()->encrypted_path));
        $this->assertStringContainsString('; tx-id: '.$txId2, $plain);
        $this->assertStringContainsString('2026-02-01 Rent', $plain);
        $this->assertStringContainsString('500.00', $plain);
    }

    public function test_update_transaction_rejects_not_found(): void
    {
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);

        $response = $this->actingAs($this->user)
            ->patchJson(route('journals.transactions.update', [
                $this->journal,
                '99999999-0000-0000-0000-999999999999',
            ]), [
                'date' => '2026-01-01',
                'description' => 'Test',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 100],
                    ['account' => 'equity:opening-balances', 'amount' => -100],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Transaction not found', $response->json('stderr'));
    }

    public function test_update_transaction_rejects_invalid_txid(): void
    {
        $response = $this->actingAs($this->user)
            ->patchJson(route('journals.transactions.update', [
                $this->journal,
                'not-a-uuid',
            ]), [
                'date' => '2026-01-01',
                'description' => 'Test',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 100],
                    ['account' => 'equity:opening-balances', 'amount' => -100],
                ],
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false, 'stderr' => 'Invalid tx-id format.']);
    }

    public function test_update_transaction_rejects_unbalanced(): void
    {
        $txId = 'aaaaaaaa-1111-2222-3333-aaaaaaaaaaaa';
        $content = "; Test\ncommodity GBP\nD 1,000.00 GBP\n\n"
            ."account assets\naccount equity\naccount assets:bank\n\n"
            ."2026-01-01 Opening\n"
            ."    ; tx-id: {$txId}\n"
            ."    assets:bank  1,000.00 GBP\n"
            ."    equity:opening-balances  -1,000.00 GBP\n";

        $this->saveJournalContent($content);
        $hashBefore = $this->journal->fresh()->content_hash;

        $response = $this->actingAs($this->user)
            ->patchJson(route('journals.transactions.update', [$this->journal, $txId]), [
                'date' => '2026-01-01',
                'description' => 'Unbalanced',
                'postings' => [
                    ['account' => 'assets:bank', 'amount' => 500],
                    ['account' => 'equity:opening-balances', 'amount' => 500],
                ],
            ]);

        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);

        $this->assertEquals($hashBefore, $this->journal->fresh()->content_hash);
    }

    // ── Encrypted file permissions ──────────────────────────────────

    public function test_encrypted_journal_file_has_0600_permissions(): void
    {
        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
                'contentHash' => $this->journal->content_hash,
            ])
            ->assertOk();

        $absPath = Storage::path($this->journal->fresh()->encrypted_path);
        $this->assertFileExists($absPath);

        $perms = fileperms($absPath) & 0777;
        $this->assertSame(0600, $perms, sprintf(
            'Encrypted file should be 0600, got %04o',
            $perms,
        ));
    }

    public function test_encrypted_file_parent_directory_has_0700_permissions(): void
    {
        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
                'contentHash' => $this->journal->content_hash,
            ])
            ->assertOk();

        $dir = dirname(Storage::path($this->journal->fresh()->encrypted_path));
        $perms = fileperms($dir) & 0777;
        $this->assertSame(0700, $perms, sprintf(
            'Journal directory should be 0700, got %04o',
            $perms,
        ));
    }

    public function test_no_plaintext_temp_files_remain_after_write(): void
    {
        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $this->validContent,
                'contentHash' => $this->journal->content_hash,
            ])
            ->assertOk();

        $tmpDir = Storage::path('tmp');
        $leftover = glob($tmpDir.'/*.journal');
        $this->assertEmpty($leftover, 'Plaintext temp files were not cleaned up: '.implode(', ', $leftover));
    }

    public function test_no_encrypted_temp_files_remain_after_failed_write(): void
    {
        $invalid = "; broken\n2026-01-01 bad\n  assets:bank  100 GBP\n";
        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content' => $invalid,
                'contentHash' => $this->journal->content_hash,
            ]);

        $tmpDir = Storage::path('tmp');
        $leftoverEnc = glob($tmpDir.'/*.enc');
        $leftoverJournal = glob($tmpDir.'/*.journal');
        $this->assertEmpty($leftoverEnc, 'Encrypted temp files were not cleaned up: '.implode(', ', $leftoverEnc));
        $this->assertEmpty($leftoverJournal, 'Plaintext temp files were not cleaned up: '.implode(', ', $leftoverJournal));
    }
}
