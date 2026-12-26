<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LegacyTransactionArchive extends Model
{
    use HasFactory;

    public const TABLE = 'transaction_archives';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected $casts = [
        'document_date' => 'datetime',
        'payload' => 'array',
    ];
}