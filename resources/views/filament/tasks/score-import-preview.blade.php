<div class="grid gap-2 text-sm">
    @if ($issues !== [])
        <div role="alert" class="text-danger-600 dark:text-danger-400">
            <p>Kembali ke langkah Data nilai dan perbaiki baris berikut.</p>
            <ul class="list-disc pl-5">
                @foreach ($issues as $issue)
                    <li>{{ $issue }}</li>
                @endforeach
            </ul>
        </div>
    @elseif ($rows !== [])
        @php
            $formatScore = static fn (?float $score): string => $score === null
                ? '—'
                : number_format($score, round($score, 1) === $score ? 1 : 2, ',', '');
        @endphp
        <p>Periksa nama mahasiswa dan nilai baru sebelum menyimpan.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <th scope="col" class="p-2">NIM</th>
                        <th scope="col" class="p-2">Mahasiswa</th>
                        <th scope="col" class="p-2">Nilai lama</th>
                        <th scope="col" class="p-2">Nilai baru</th>
                        <th scope="col" class="p-2">Hasil</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <td class="p-2">{{ $row['nim'] }}</td>
                            <td class="p-2">{{ $row['name'] }}</td>
                            <td class="p-2">{{ $formatScore($row['previous']) }}</td>
                            <td class="p-2">{{ $formatScore($row['score']) }}</td>
                            <td class="p-2">{{ match ($row['status']) {
                                'created' => 'Buat detail',
                                'updated' => 'Perbarui nilai',
                                'unchanged' => 'Nilai sudah sama',
                                'skipped' => 'Lewati · detail belum ada',
                            } }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
