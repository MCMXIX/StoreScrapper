<?php 

return [
    'sheets' => [
        'spreadsheet_id'   => env('GOOGLE_SHEETS_SPREADSHEET_ID'),
        'credentials_path' => storage_path('app/private/google/service-account.json')
    ],
    'drive' => [
        'export_folder_id' => env('GOOGLE_DRIVE_EXPORT_FOLDER_ID'),
    ]
];