<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CpmkScore extends Model
{
    protected $fillable = ['student_user_id', 'assessment_key', 'lecturer_score', 'assistant_score'];
}
