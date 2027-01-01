<?php

declare(strict_types=1);

$config = require __DIR__ . '/../config/config.php';

$process = new PdfProcess(
    $config['tools']['qpdf'],
    $config['tools']['ghostscript'],
    $config['tools']['timeout'],
    $config['process_timeout']
);

$ocr = new PdfOcr(
    $process,
    $config['tools']['tesseract'],
    $config['tools']['pdftotext'],
    $config['tools']['pdfinfo'],
    $config['tools']['pdfimages']
);

return [
    'process' => $process,
    'service' => new PdfService($process, new PdfUpload(), $ocr),
    'application' => new PdfApplication(
        new PdfWorkspace($config['storage']['temporary_path'])
    ),
];
