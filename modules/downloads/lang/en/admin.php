<?php

declare(strict_types=1);

return [
    'title' => 'Downloads',
    'lede' => 'Upload downloadable files for products with the digital capability.',
    'add' => 'Add asset',
    'label' => 'Label',
    'file' => 'File',
    'filename' => 'Filename',
    'download_limit' => 'Download limit',
    'download_limit_hint' => 'Leave empty for unlimited downloads per entitlement.',
    'save' => 'Save asset',
    'saved' => 'Digital asset saved.',
    'deleted' => 'Digital asset deleted.',
    'delete_confirm' => 'Delete :name? Customers may lose access to this download. This cannot be undone.',
    'empty' => 'No digital assets yet.',
    'empty_text' => 'Upload a file to let customers download it after payment.',
    'customer_heading' => 'Downloads',
    'customer_empty' => 'No download entitlements for this customer.',
    'getting_started' => [
        'step' => 'Upload a downloadable file asset',
        'step_description' => 'Prepare a file for digital products.',
    ],
    'webhooks' => [
        'group' => 'Digital delivery',
        'events' => [
            'downloads_granted' => 'Downloads available',
        ],
        'fields' => [
            'file_count' => 'Files',
        ],
    ],
];
