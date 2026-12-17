<x-filament-panels::page>
    <div class="grid gap-4 sm:grid-cols-2">
        <label class="grid gap-1 text-sm font-medium">
            Mata kuliah pada periode aktif
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live.number="scheduleId">
                    <option value="">Pilih jadwal</option>
                    @foreach ($schedules as $scheduleOption)
                        <option value="{{ $scheduleOption->id }}">
                            {{ $scheduleOption->subject?->code }} {{ $scheduleOption->subject?->name }}
                            · {{ $scheduleOption->period?->name ?? 'Tanpa periode' }}
                            @if (filled($scheduleOption->note))
                                · {{ $scheduleOption->note }}
                            @endif
                        </option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>

        @if ($plan)
            <label class="grid gap-1 text-sm font-medium">
                Mahasiswa
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live.number="studentId" wire:key="cpmk-student-{{ $plan->id }}">
                        <option value="">Pilih mahasiswa</option>
                        @foreach ($students as $student)
                            <option value="{{ $student->id }}">
                                {{ $student->name }} · {{ \App\Services\RegistrationExportService::shortEmail($student->email) }}
                            </option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @endif
    </div>

    @if ($schedules->isEmpty())
        <p class="text-sm">Belum ada jadwal yang dapat diakses pada periode aktif.</p>
    @endif

    @error('grading')
        <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
    @enderror

    @if ($this->schedule && ! $plan)
        <p class="text-sm">
            Belum ada pengaturan CPMK.
            @if ($canConfigure)
                Gunakan <strong>Atur CPMK</strong> untuk mengisi bobot dan asesmen.
            @endif
        </p>
    @elseif ($plan)
        @if ($plan->finalized_at)
            <p class="text-sm font-medium">Status nilai: Final</p>
        @endif

        @if ($studentId)
            <form wire:submit="saveGrades" wire:key="cpmk-grades-{{ $plan->id }}-{{ $studentId }}" class="grid gap-4">
                @foreach ($plan->outcomes as $outcome)
                    <x-filament::section>
                        <x-slot name="heading">{{ $outcome['code'] }} · {{ $outcome['weight'] }}%</x-slot>

                        <div class="grid gap-4">
                            @foreach ($outcome['assessments'] as $assessment)
                                @php
                                    $visibleComponents = array_filter(
                                        $components,
                                        fn ($graderType) => $assessment[$graderType.'_weight'] > 0,
                                    );
                                    $hasSeparateTasks = filled($assessment['lecturer_task_ids'] ?? null)
                                        || filled($assessment['assistant_task_ids'] ?? null);
                                    $linkedTasks = $tasks->only($assessment['task_ids'])->values()->implode(', ');
                                @endphp

                                @if ($visibleComponents !== [])
                                    <div class="grid gap-2 sm:grid-cols-3">
                                        <div>
                                            <p class="text-sm font-medium">{{ $assessment['name'] }}</p>
                                            @if (! $hasSeparateTasks && $linkedTasks !== '')
                                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ $linkedTasks }}</p>
                                            @endif
                                        </div>

                                        @foreach ($visibleComponents as $graderType)
                                            <label class="grid gap-1 text-sm">
                                                {{ $graderType === 'lecturer' ? 'Dosen' : 'Asisten' }} · {{ $assessment[$graderType.'_weight'] }}%
                                                @if (filled($assessment[$graderType.'_task_ids'] ?? null))
                                                    <span class="text-sm text-gray-600 dark:text-gray-400">
                                                        {{ $tasks->only($assessment[$graderType.'_task_ids'])->values()->implode(', ') }}
                                                    </span>
                                                @endif
                                                @if (! $plan->finalized_at)
                                                    <x-filament::input.wrapper>
                                                        <x-filament::input type="number" min="0" max="100" step="0.01"
                                                            wire:model="grades.{{ $assessment['key'] }}.{{ $graderType }}" />
                                                    </x-filament::input.wrapper>
                                                @else
                                                    <span>{{ $grades[$assessment['key']][$graderType] ?? 'Belum diisi' }}</span>
                                                @endif
                                            </label>
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </x-filament::section>
                @endforeach

                @unless ($plan->finalized_at)
                    <div>
                        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="saveGrades">
                            Simpan nilai
                        </x-filament::button>
                    </div>
                @endunless
            </form>
        @endif

        <x-filament::section>
            <x-slot name="heading">Rekap nilai CPMK</x-slot>

            @if ($recap->isEmpty())
                <p class="text-sm">Belum ada mahasiswa yang terdaftar.</p>
            @else
                @php
                    $formatPoints = static fn (?float $points): ?string => $points === null
                        ? null
                        : number_format($points, 2, ',', '');
                @endphp
                <p class="mb-3 text-sm">Setiap kolom CPMK menampilkan poin setelah dikalikan bobot. Nilai akhir menjumlahkan seluruh kontribusi CPMK.</p>
                @if ($recap->contains('uses_task_preview', true))
                    <p class="mb-3 text-sm">
                        Pratinjau dihitung dari poin tugas terkait yang sesuai bobot.
                        Klik <strong>Salin Skor Tugas Satu Kelas</strong> untuk menyimpan ke CPMK sebelum finalisasi.
                    </p>
                @endif
                @if ($recap->contains(fn (array $row): bool => $row['final'] === null))
                    <p class="mb-3 text-sm">
                        Grade di Registrations bisa berasal dari Total Score atau input manual.
                        Rekap ini lengkap setelah seluruh komponen Dosen dan Asisten yang berbobot memiliki nilai.
                    </p>
                @endif
                <div class="overflow-x-auto" x-data="{
                    async copyRecap(payload, label) {
                        try {
                            await navigator.clipboard.writeText(JSON.parse(payload))
                            new FilamentNotification().title(label + ' disalin').success().send()
                        } catch {
                            new FilamentNotification().title(label + ' gagal disalin').danger().send()
                        }
                    },
                }">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left dark:border-gray-700">
                                <th scope="col" class="p-2">NIM</th>
                                <th scope="col" class="p-2">Mahasiswa</th>
                                @foreach ($plan->outcomes as $outcome)
                                    @php
                                        $clipboardRows = $recap->map(function (array $row) use ($outcome): string {
                                            $score = $row['outcomes'][$outcome['code']]['combined'];
                                            $formattedScore = $score === null ? '' : rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');

                                            return $row['nim']."\t".$formattedScore;
                                        });
                                        $clipboardText = $clipboardRows->prepend("NIM\tNilaiCPMK")->implode("\n");
                                    @endphp
                                    <th scope="col" class="p-2">
                                        <div class="flex items-center gap-2 whitespace-nowrap">
                                            {{ $outcome['code'] }} · {{ $outcome['weight'] }}%
                                            <x-filament::icon-button
                                                icon="heroicon-o-clipboard-document"
                                                size="sm"
                                                color="gray"
                                                :label="'Salin NIM dan nilai '.$outcome['code'].' (0–100)'"
                                                :tooltip="'Salin NIM dan nilai '.$outcome['code'].' (0–100)'"
                                                :data-cpmk-clipboard="json_encode($clipboardText, JSON_THROW_ON_ERROR)"
                                                x-on:click="copyRecap($el.dataset.cpmkClipboard, 'Nilai CPMK')"
                                            />
                                        </div>
                                    </th>
                                @endforeach
                                <th scope="col" class="p-2">Nilai akhir</th>
                                @php
                                    $gradeClipboard = $recap
                                        ->map(fn (array $row): string => $row['nim']."\t".($row['estimated_grade'] ?? ''))
                                        ->prepend("NIM\tGrade")
                                        ->implode("\n");
                                @endphp
                                <th scope="col" class="p-2">
                                    <div class="flex items-center gap-2 whitespace-nowrap">
                                        Perkiraan grade
                                        <x-filament::icon-button
                                            icon="heroicon-o-clipboard-document"
                                            size="sm"
                                            color="gray"
                                            label="Salin NIM dan perkiraan grade"
                                            tooltip="Salin NIM dan perkiraan grade"
                                            :data-cpmk-clipboard="json_encode($gradeClipboard, JSON_THROW_ON_ERROR)"
                                            x-on:click="copyRecap($el.dataset.cpmkClipboard, 'Perkiraan grade')"
                                        />
                                    </div>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($recap as $row)
                                <tr class="border-b border-gray-200 align-top dark:border-gray-700" wire:key="cpmk-recap-{{ $row['student']->id }}">
                                    <td class="p-2 tabular-nums">{{ $row['nim'] ?? '—' }}</td>
                                    <th scope="row" class="p-2 text-left font-medium">{{ $row['student']->name }}</th>
                                    @foreach ($row['weighted_outcomes'] as $result)
                                        <td class="p-2">
                                            <strong>{{ $formatPoints($result['combined']) ?? 'Belum lengkap' }}</strong>
                                            <div class="whitespace-nowrap text-xs text-gray-600 dark:text-gray-400">
                                                Dosen {{ $formatPoints($result['lecturer']) ?? '—' }} · Asisten {{ $formatPoints($result['assistant']) ?? '—' }}
                                            </div>
                                        </td>
                                    @endforeach
                                    <td class="p-2 font-medium">
                                        {{ $formatPoints($row['final']) ?? 'Belum lengkap' }}
                                        @if ($row['uses_task_preview'])
                                            <div class="text-xs text-gray-600 dark:text-gray-400">Pratinjau</div>
                                        @endif
                                    </td>
                                    <td class="p-2 font-medium">{{ $row['estimated_grade'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
