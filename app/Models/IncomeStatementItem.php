<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncomeStatementItem extends Model
{
    use \App\Traits\LogsGlobalActivity;

    protected $fillable = [
        'account_name',
        'debit',
        'credit',
        'balance',
        'code',
        'description',
        'amount',
        'row_type',
    ];

    public $timestamps = false;
}
