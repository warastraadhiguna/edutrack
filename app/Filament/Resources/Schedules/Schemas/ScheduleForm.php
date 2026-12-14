<?php

namespace App\Filament\Resources\Schedules\Schemas;

use App\Models\Period;
use App\Models\Subject;
use App\Support\GradeReference;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class ScheduleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('subject_id')
                    ->label('Subject')
                    ->relationship('subject', 'name') // pakai relasi; HAPUS ->options()
                    ->getOptionLabelFromRecordUsing(fn (Subject $r) => "{$r->code} - {$r->name}")
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search): array {
                        return Subject::query()
                            ->where(fn ($q) => $q
                                ->where('code', 'like', "%{$search}%")
                                ->orWhere('name', 'like', "%{$search}%"))
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn ($s) => [$s->id => "{$s->code} - {$s->name}"])
                            ->toArray();
                    })
                    ->preload()   // optional: load opsi di awal kalau datanya kecil
                    ->required(),
                Textarea::make('note')->label('Note'),
                TextInput::make('drive_location')
                    ->label('Google Drive Folder')
                    ->placeholder('https://drive.google.com/drive/folders/...')
                    ->helperText('Main Google Drive folder for all course materials and assignments.')
                    ->url()
                    ->maxLength(2048),
                TextInput::make('rps_url')
                    ->label('Tautan RPS')
                    ->placeholder('https://drive.google.com/file/d/...')
                    ->url()
                    ->regex('~\Ahttps://(?:drive|docs)\.google\.com/~i')
                    ->validationMessages(['regex' => 'Gunakan tautan HTTPS dari Google Drive atau Google Docs.'])
                    ->maxLength(2048),
                Repeater::make('grade_reference')
                    ->label('Acuan Grade Khusus')
                    ->helperText('Kosongkan untuk memakai acuan bawaan. Untuk acuan khusus, isi nilai minimum tiap grade dan sertakan batas bawah 0.')
                    ->addActionLabel('Tambah batas grade')
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('grade')
                            ->label('Grade')
                            ->placeholder('Contoh: A-')
                            ->regex(GradeReference::LETTER_PATTERN)
                            ->maxLength(2)
                            ->required(),
                        TextInput::make('minimum')
                            ->label('Nilai minimum')
                            ->inputMode('decimal')
                            ->placeholder('Contoh: 84,5')
                            ->required(),
                    ])
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_array($value)) {
                            $fail('Masukkan daftar batas grade yang valid.');

                            return;
                        }

                        try {
                            GradeReference::normalize($value);
                        } catch (InvalidArgumentException $exception) {
                            $fail($exception->getMessage());
                        }
                    })
                    ->mutateDehydratedStateUsing(fn (?array $state): ?array => GradeReference::normalize($state ?? []) ?: null),
                Hidden::make('period_id')
                    ->default(Period::where('default', '1')->first()->id),
                Hidden::make('user_id')
                    ->default(Auth::id()),
            ]);
    }
}
