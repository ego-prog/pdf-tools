<?php

declare(strict_types=1);

$config = require __DIR__ . '/../config/config.php';

$process = new PdfProcess(
    $config['tools']['qpdf'],
    $config['tools']['ghostscript'],
    $config['tools']['timeout'],
    $config['process_timeout']
);

return [
    'service' => new PdfService($process, new PdfUpload()),
    'application' => new PdfApplication(
        new PdfWorkspace($config['storage']['temporary_path'])
    ),
];
