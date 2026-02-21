<?php

namespace Tests\Feature;

use App\Models\JournalFile;
use App\Models\User;
use App\Support\JournalDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
