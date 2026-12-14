<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CpmkPlan extends Model
{
    protected $fillable = ['lecturer_id', 'assistant_id', 'outcomes', 'finalized_at'];

    protected function casts(): array
    {
        return [
            'outcomes' => 'array',
            'lecturer_id' => 'integer',
            'assistant_id' => 'integer',
            'finalized_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(CpmkScore::class);
    }
}
