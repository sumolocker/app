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

        $this->user      = User::factory()->create();
        $this->otherUser = User::factory()->create();

        $this->validContent = JournalDefaults::content('Test Journal');

        $uuid          = Str::uuid()->toString();
        $encryptedPath = 'journals/' . $this->user->id . '/' . $uuid . '.journal.enc';

        $this->journal = new JournalFile();
        $this->journal->id             = $uuid;
        $this->journal->user_id        = $this->user->id;
        $this->journal->name           = 'Test Journal';
        $this->journal->encrypted_path = $encryptedPath;
        $this->journal->save();

        $dir = dirname(Storage::path($encryptedPath));
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        Storage::put($encryptedPath, Crypt::encryptString($this->validContent));
    }

    protected function tearDown(): void
    {
        if (isset($this->journal) && Storage::exists($this->journal->encrypted_path)) {
            Storage::delete($this->journal->encrypted_path);
        }

        parent::tearDown();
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
        $invalidContent = $this->validContent . "\n2026-01-01 Broken\n  assets:cash  100 GBP\n";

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
        $invalidContent    = $this->validContent . "\n2026-01-01 Broken\n  assets:cash  100 GBP\n";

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
            . "\n2026-03-01 Second edit\n  assets:cash  10.00 GBP\n  equity:opening-balances  -10.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $contentB]);

        $contentC = $this->validContent
            . "\n2026-03-02 Third edit\n  assets:cash  20.00 GBP\n  equity:opening-balances  -20.00 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content'   => $contentC,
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
            . "\n2026-03-01 Edit with hash\n  assets:cash  10.00 GBP\n  equity:opening-balances  -10.00 GBP\n";

        $response = $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), [
                'content'   => $contentB,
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
        $content = $this->validContent . "\n"
            . "account assets:bank:old-name\n\n"
            . "2026-01-01 Test\n"
            . "  assets:bank:old-name  100.00 GBP\n"
            . "  equity:opening-balances  -100.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old'     => 'assets:bank:old-name',
                'newLeaf' => 'new-name',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok'                => true,
            'directivesChanged' => 1,
            'postingsChanged'   => 1,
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
        $content = $this->validContent . "\n"
            . "account expenses:repairs\n"
            . "account expenses:repairs:flat\n"
            . "account expenses:repairs:building\n\n"
            . "2026-01-01 Fix roof\n"
            . "  expenses:repairs:building  200.00 GBP\n"
            . "  assets:cash  -200.00 GBP\n\n"
            . "2026-01-02 Fix pipe\n"
            . "  expenses:repairs:flat  50.00 GBP\n"
            . "  assets:cash  -50.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old'     => 'expenses:repairs',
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
                'old'     => 'assets:cash',
                'newLeaf' => 'cash',
            ]);

        $response->assertStatus(422);
    }

    public function test_rename_account_preview_returns_counts(): void
    {
        $content = $this->validContent . "\n"
            . "account assets:bank:monzo\n\n"
            . "2026-01-01 Deposit\n"
            . "  assets:bank:monzo  500.00 GBP\n"
            . "  income:salary  -500.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old'     => 'assets:bank:monzo',
                'newLeaf' => 'starling',
                'preview' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'ok'                => true,
            'directivesChanged' => 1,
            'postingsChanged'   => 1,
        ]);
    }

    public function test_rename_account_forbidden_for_other_user(): void
    {
        $response = $this->actingAs($this->otherUser)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old'     => 'assets:cash',
                'newLeaf' => 'bank',
            ]);

        $response->assertStatus(403);
    }

    // ── Import journal ──────────────────────────────────────────────

    public function test_import_valid_journal_creates_and_redirects(): void
    {
        $content = JournalDefaults::content('Imported');
        $file    = UploadedFile::fake()->createWithContent('test.journal', $content);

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
            'name'    => 'Imported Journal',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_import_invalid_journal_returns_422(): void
    {
        $content = "2026-01-01 Broken\n  assets:cash  100 GBP\n";
        $file    = UploadedFile::fake()->createWithContent('bad.journal', $content);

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
        $file    = UploadedFile::fake()->createWithContent('inc.journal', $content);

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
        $file    = UploadedFile::fake()->createWithContent('dup.journal', $content);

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
        $file    = UploadedFile::fake()->createWithContent('anon.journal', $content);

        $response = $this->postJson(route('journals.import'), [
            'name' => 'Anon Import',
            'file' => $file,
        ]);

        $response->assertStatus(401);
    }

    // ── Replace journal ────────────────────────────────────────────

    public function test_replace_valid_journal_overwrites_content(): void
    {
        $newContent = $this->validContent . "\n2026-02-01 Replaced entry\n  assets:cash  50.00 GBP\n  equity:opening-balances  -50.00 GBP\n";
        $file       = UploadedFile::fake()->createWithContent('replace.journal', $newContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file'    => $file,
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
                'file'    => $file,
                'confirm' => 'DELETE',
            ]);

        $response->assertStatus(422);
    }

    public function test_replace_rejects_include_directive(): void
    {
        $content = "include other.journal\n\ncommodity GBP\n";
        $file    = UploadedFile::fake()->createWithContent('inc.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file'    => $file,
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
                'file'    => $file,
                'confirm' => 'REPLACE',
            ]);

        $response->assertStatus(403);
    }

    public function test_replace_requires_authentication(): void
    {
        $file = UploadedFile::fake()->createWithContent('r.journal', $this->validContent);

        $response = $this->post(route('journals.import.replace', $this->journal), [
            'file'    => $file,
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
                'content'   => $this->validContent,
                'base_hash' => 'tooshort',
            ]);

        $response->assertStatus(422);
    }

    public function test_import_strips_utf8_bom(): void
    {
        $bom     = "\xEF\xBB\xBF";
        $content = $bom . JournalDefaults::content('BOM Test');
        $file    = UploadedFile::fake()->createWithContent('bom.journal', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'BOM Journal',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);

        $journalId  = $response->json('journalId');
        $downloaded = $this->actingAs($this->user)
            ->get(route('journals.download', $journalId))
            ->getContent();

        $this->assertFalse(str_starts_with($downloaded, $bom), 'BOM should be stripped');
    }

    public function test_import_allows_commented_include(): void
    {
        $content = JournalDefaults::content('Comment Test')
            . "\n; include other.journal\n# include another.journal\n";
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
        $lfContent   = JournalDefaults::content('CRLF Test');
        $crlfContent = str_replace("\n", "\r\n", $lfContent);
        $file        = UploadedFile::fake()->createWithContent('crlf.journal', $crlfContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'CRLF Journal',
                'file' => $file,
            ]);

        $response->assertStatus(200);

        $journalId  = $response->json('journalId');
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
        $file       = UploadedFile::fake()->createWithContent('bad.journal', $badContent);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import.replace', $this->journal), [
                'file'    => $file,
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
        $content = $this->validContent . "\n"
            . "account assets:bank:old\n"
            . "account assets:bank:new\n\n"
            . "2026-01-01 Deposit\n"
            . "  assets:bank:old  100.00 GBP\n"
            . "  equity:opening-balances  -100.00 GBP\n";

        $this->actingAs($this->user)
            ->putJson(route('journals.update', $this->journal), ['content' => $content]);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.accounts.rename', $this->journal), [
                'old'     => 'assets:bank:old',
                'newLeaf' => 'new',
            ]);

        $response->assertStatus(422);
        $this->assertStringContains('already exists', $response->json('stderr'));
    }

    public function test_import_accepts_mixed_case_extension(): void
    {
        $content = JournalDefaults::content('Case Test');
        $file    = UploadedFile::fake()->createWithContent('test.JOURNAL', $content);

        $response = $this->actingAs($this->user)
            ->postJson(route('journals.import'), [
                'name' => 'Mixed Case Ext',
                'file' => $file,
            ]);

        $response->assertStatus(200);
        $response->assertJson(['ok' => true]);
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function assertStringContains(string $needle, ?string $haystack): void
    {
        $this->assertNotNull($haystack);
        $this->assertTrue(
            str_contains($haystack, $needle),
            "Failed asserting that '{$haystack}' contains '{$needle}'."
        );
    }
}
