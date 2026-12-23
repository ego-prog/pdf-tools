<?php

declare(strict_types=1);

final class PdfApplication
{
    public function __construct(
        private readonly PdfWorkspace $workspace
    ) {}

    /**
     * Executa uma operação dentro de um workspace temporário.
     *
     * @param callable(string): (PdfResult|array) $operation PDF gerado ou dados (info)
     * @param callable(PdfResult|array): void     $consumer  entrega a resposta
     */
    public function run(callable $operation, callable $consumer): void
    {
        $workspacePath = $this->workspace->create();

        try {
            $result = $operation($workspacePath);

            if (
                $result instanceof PdfResult
                && (!is_file($result->path) || PdfFile::size($result->path) === 0)
            ) {
                throw new RuntimeException(
                    'O arquivo de resultado não existe ou está vazio.'
                );
            }

            // O streaming acontece aqui dentro; ao sair, o workspace é limpo.
            $consumer($result);
        } finally {
            $this->workspace->cleanup();
        }
    }
}
