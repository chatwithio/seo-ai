<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerActionAlert extends Model
{
    protected $guarded = [];

    protected $casts = [
        'last_failed_at' => 'datetime',
        'last_counted_at' => 'datetime',
        'sending_at' => 'datetime',
        'due_at' => 'datetime',
        'sent_at' => 'datetime',
    ];
}
