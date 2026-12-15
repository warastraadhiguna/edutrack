@php
    $formatPoints = static fn (?float $points): string => $points === null
        ? '—'
        : number_format($points, 2, ',', '');
@endphp

<div class="grid gap-4 text-sm">
    <div>
        @if ($period)
            <p>{{ $period }}</p>
        @endif
        <p class="font-semibold">
            Nilai akhir {{ $recap['final'] === null ? 'Belum lengkap' : $formatPoints($recap['final']) }}
            @if (filled($grade))
                · Grade registrasi {{ $grade }}
            @endif
        </p>
        @if ($recap['uses_task_preview'])
            <p class="text-gray-600 dark:text-gray-400">Pratinjau dari poin tugas terkait. Nilai menunggu finalisasi.</p>
        @elseif (! $finalized)
            <p class="text-gray-600 dark:text-gray-400">Nilai menunggu finalisasi.</p>
        @endif
    </div>

    @foreach ($outcomes as $outcome)
        @php($result = $recap['weighted_outcomes'][$outcome['code']])
        <section class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <h3 class="font-semibold">
                {{ $outcome['code'] }} · {{ $outcome['weight'] }}%
                · {{ $result['combined'] === null ? 'Belum lengkap' : $formatPoints($result['combined']).' poin' }}
            </h3>
            <p>Dosen {{ $formatPoints($result['lecturer']) }} · Asisten {{ $formatPoints($result['assistant']) }}</p>

            <details class="mt-2">
                <summary class="cursor-pointer font-medium">Asesmen dan bobot</summary>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($outcome['assessments'] as $assessment)
                        @php($linkedTasks = $tasks->only(\App\Models\CpmkPlan::linkedTaskIds($assessment))->values()->implode(', '))
                        <li>
                            {{ $assessment['name'] }} · Dosen {{ $assessment['lecturer_weight'] }}% · Asisten {{ $assessment['assistant_weight'] }}%
                            @if ($linkedTasks !== '')
                                <div class="text-gray-600 dark:text-gray-400">{{ $linkedTasks }}</div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </details>
        </section>
    @endforeach
</div>
