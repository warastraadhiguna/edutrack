<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cpmk_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('schedule_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('lecturer_id')->nullable();
            $table->unsignedSmallInteger('assistant_id')->nullable();
            $table->foreign('lecturer_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('assistant_id')->references('id')->on('users')->nullOnDelete();
            $table->json('outcomes');
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cpmk_scores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cpmk_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('student_user_id');
            $table->foreign('student_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('assessment_key');
            $table->decimal('lecturer_score', 5, 2)->nullable();
            $table->decimal('assistant_score', 5, 2)->nullable();
            $table->timestamps();
            $table->unique(['cpmk_plan_id', 'student_user_id', 'assessment_key'], 'cpmk_scores_student_assessment_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cpmk_scores');
        Schema::dropIfExists('cpmk_plans');
    }
};
