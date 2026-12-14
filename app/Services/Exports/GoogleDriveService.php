<?php

namespace App\Services\Exports;

use Google\Service\Drive;
use Google\Service\Drive\DriveFile;

class GoogleDriveService
{
    private Drive $drive;

    public function __construct(GoogleOAuthService $oauth)
    {
        $this->drive = new Drive($oauth->client());
    }

    public function createWorkbook(int $runId, int $number): string
    {
        $folderId = config('google.drive.export_folder_id');
        $key = "catalog-{$runId}-{$number}";
        $name = $number === 0 ? 'Yarbug - Products' : sprintf('Yarbug - Compatible Devices %02d', $number);
        $existing = $this->drive->files->listFiles([
            'q'      => "'{$folderId}' in parents and trashed = false " . "and appProperties has { key='export_key' and value='{$key}' }",
            'fields' => 'files(id)',
        ]);

        if ($existing->getFiles()) {
            return $existing->getFiles()[0]->getId();
        }

        $file = new DriveFile([
            'name'          => $name,
            'mimeType'      => 'application/vnd.google-apps.spreadsheet',
            'parents'       => [$folderId],
            'appProperties' => ['export_key' => $key],
        ]);

        return $this->drive->files->create($file, [
            'fields' => 'id',
        ])->getId();
    }
}