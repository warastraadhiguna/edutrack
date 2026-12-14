<x-filament-panels::page>
    @can('download-database-backup')
        <form method="POST" action="{{ route('admin.database-backup.download') }}">
            @csrf

            <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">
                Unduh Backup Database
            </x-filament::button>

            @if (session('database-backup-error'))
                <p class="mt-2 text-sm text-danger-600 dark:text-danger-400" role="alert">
                    {{ session('database-backup-error') }}
                </p>
            @endif
        </form>
    @endcan
</x-filament-panels::page>
