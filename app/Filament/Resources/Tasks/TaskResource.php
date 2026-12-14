<?php

namespace App\Filament\Resources\Tasks;

use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Schemas\TaskForm;
use App\Filament\Resources\Tasks\Tables\TasksTable;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Task;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::RectangleStack;

    protected static \UnitEnum|string|null $navigationGroup = 'Semester Plan';

    protected static ?string $recordTitleAttribute = 'Task';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withCount(['taskDetails' => fn (Builder $query) => $query
                ->select(DB::raw('count(distinct task_details.user_id)'))
                ->whereIn('task_details.user_id', Registration::query()
                    ->select('student_user_id')
                    ->whereColumn('registrations.schedule_id', 'tasks.schedule_id'))])
            ->with([
                'schedule.cpmkPlan:id,schedule_id,outcomes',
                'schedule' => fn ($query) => $query->withCount([
                    'registrations' => fn (Builder $query) => $query
                        ->select(DB::raw('count(distinct registrations.student_user_id)')),
                ]),
            ])
            ->whereHas('schedule', fn (Builder $query) => $query->where('period_id', Period::where('default', '1')->first()->id));
    }

    public static function form(Schema $schema): Schema
    {
        return TaskForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TasksTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTasks::route('/'),
            'create' => CreateTask::route('/create'),
            'edit' => EditTask::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true);
    }

    public static function canCreate(): bool
    {
        return in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true);
    }

    public static function canEdit($record): bool
    {
        return in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true);
    }

    public static function canDelete($record): bool
    {
        return in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true);
    }

    public static function canDeleteAny(): bool
    {
        return in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true);
    }
}
