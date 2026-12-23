<?php

declare(strict_types=1);

final class PdfRemovePassword
{
    public function __construct(
        private readonly PdfProcess $process
    ) {}

    public function removePassword(
        string $inputFile,
        string $outputFile,
        string $password = ''
    ): void {
        PdfFile::assertValidInput($inputFile);
        PdfFile::assertOutput($outputFile, [$inputFile]);

        // Senha vazia: PDF só com senha de proprietário, que o qpdf
        // descriptografa sem precisar dela.
        // allowWarnings: true — qpdf pode retornar exit 3 para warnings
        // que não impedem a descriptografia.
        $this->process->runQpdf(
            [...PdfProcess::inputArguments($inputFile, $password), '--decrypt', $outputFile],
            dirname($outputFile),
            allowWarnings: true
        );

        PdfFile::assertCreated($outputFile, 'O PDF sem senha não foi criado corretamente.');
    }
}
