<?php

declare(strict_types=1);

final class PdfMerge
{
    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /**
     * @param string[]              $inputFiles
     * @param array<string, string> $passwords  Mapa caminho => senha
     */
    public function merge(
        array $inputFiles,
        string $outputFile,
        array $passwords = []
    ): void {
        if (count($inputFiles) < 2) {
            throw new InvalidArgumentException(
                'É necessário informar pelo menos dois arquivos PDF.'
            );
        }

        foreach ($inputFiles as $inputFile) {
            PdfFile::assertValidInput($inputFile);
        }

        PdfFile::assertOutput($outputFile, $inputFiles);

        $arguments = [
            '--empty',
            '--pages',
        ];

        foreach ($inputFiles as $inputFile) {
            // Dentro de --pages: arquivo primeiro, depois --password
            array_push($arguments, ...PdfProcess::inputArguments($inputFile, $passwords[$inputFile] ?? ''));
        }

        $arguments[] = '--';
        $arguments[] = $outputFile;

        $this->process->runQpdf($arguments, dirname($outputFile), allowWarnings: true);

        PdfFile::assertCreated($outputFile, 'O PDF resultante não foi criado corretamente.');
    }
}
