<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalFile extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'content_hash',
        'last_validated_at',
        'last_validation_exit_code',
    ];

    protected $hidden = [
        'encrypted_path',
        'content_hash',
    ];

    protected $casts = [
        'user_id'           => 'integer',
        'last_validated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
