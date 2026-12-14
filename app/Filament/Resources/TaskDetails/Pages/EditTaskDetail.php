<?php

namespace App\Filament\Resources\TaskDetails\Pages;

use App\Filament\Resources\TaskDetails\TaskDetailResource;
use Filament\Resources\Pages\EditRecord;

class EditTaskDetail extends EditRecord
{
    protected static string $resource = TaskDetailResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['document_link'] ??= '';

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        // Redirect ke halaman index setelah create
        return $this->getResource()::getUrl('index');
    }
}
