<?php

namespace App\Policies;

use App\Models\JournalFile;
use App\Models\User;

class JournalFilePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, JournalFile $journalFile): bool
    {
        return (int) $user->id === (int) $journalFile->user_id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, JournalFile $journalFile): bool
    {
        return (int) $user->id === (int) $journalFile->user_id;
    }

    public function delete(User $user, JournalFile $journalFile): bool
    {
        return (int) $user->id === (int) $journalFile->user_id;
    }
}
