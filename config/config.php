<?php

return [
    'storage' => [
        // Em memória (tmpfs): uploads e resultados nunca vão para o disco.
        // Criado sob demanda (o /dev/shm é esvaziado a cada boot).
        // PDF_TOOLS_TMP: só para os testes (tests/run.php).
        'temporary_path' => getenv('PDF_TOOLS_TMP') ?: '/dev/shm/pdf-tools',
    ],

    'tools' => [
        'qpdf' => '/usr/bin/qpdf',
        'ghostscript' => '/usr/bin/gs',
        'timeout' => '/usr/bin/timeout',
        // Reconhecimento de texto (tesseract-ocr, tesseract-ocr-por e
        // poppler-utils).
        'tesseract' => '/usr/bin/tesseract',
        'pdftotext' => '/usr/bin/pdftotext',
        'pdfinfo' => '/usr/bin/pdfinfo',
        'pdfimages' => '/usr/bin/pdfimages',
    ],

    // Tempo máximo (segundos) de cada execução do qpdf/gs.
    'process_timeout' => 120,

    'api' => [
        // Hashes das chaves de API (fora do git). Gerencie com:
        // php bin/api-key.php add <cliente>
        // PDF_TOOLS_KEYS: só para os testes (tests/run.php).
        'keys_file' => getenv('PDF_TOOLS_KEYS') ?: __DIR__ . '/api-keys.json',
    ],
];
