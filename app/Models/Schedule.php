<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Schedule extends Model
{
    protected $fillable = [
        'user_id',
        'subject_id',
        'period_id',
        'note',
        'drive_location',
        'rps_url',
        'grade_reference',
    ];

    protected function casts(): array
    {
        return ['grade_reference' => 'array'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function period()
    {
        return $this->belongsTo(Period::class);
    }

    public function registrations()
    {
        return $this->hasMany(Registration::class);
    }

    public function cpmkPlan(): HasOne
    {
        return $this->hasOne(CpmkPlan::class);
    }
}
