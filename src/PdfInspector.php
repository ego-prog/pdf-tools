<?php

declare(strict_types=1);

/**
 * Informações de um PDF, sem gerar arquivo: tamanho, páginas, criptografia,
 * permissões e assinaturas digitais (rota /info).
 */
final class PdfInspector
{
    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /**
     * Sem a senha de um PDF que exige senha para abrir, só se sabe o
     * tamanho e que ele é criptografado: o resto volta null.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $inputFile, string $password): array
    {
        $encrypted = $this->process->isEncrypted($inputFile);
        $password  = $this->process->openingPassword($inputFile, $password);

        $info = [
            'bytes'             => PdfFile::size($inputFile),
            'pages'             => null,
            'encrypted'         => $encrypted,
            'password_required' => $password !== '',
            'permissions'       => null,
            'signed'            => null,
            'signatures'        => null,
        ];

        if ($password === null) {
            return $info;
        }

        $workDirectory = dirname($inputFile);
        $structure     = $this->structure($inputFile, $workDirectory . '/info.json', $password);

        $signatures = (new PdfSignatureNotice($this->process))
            ->inspect($inputFile, $workDirectory . '/info-objetos.json', $password);

        $info['pages']       = count($structure['pages'] ?? []);
        $info['permissions'] = $encrypted
            ? self::permissions($structure['encrypt']['capabilities'] ?? [])
            : null;
        $info['signed']     = $signatures !== [];
        $info['signatures'] = $signatures;

        return $info;
    }

    /** Criptografia e páginas, no JSON do qpdf. */
    private function structure(string $inputFile, string $jsonFile, string $password): array
    {
        try {
            $this->process->runQpdf(
                [
                    ...PdfProcess::inputArguments($inputFile, $password),
                    '--json',
                    '--json-key=encrypt',
                    '--json-key=pages',
                    $jsonFile,
                ],
                dirname($jsonFile),
                allowWarnings: true
            );

            return json_decode((string) file_get_contents($jsonFile), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink($jsonFile);
        }
    }

    /**
     * @param array<string, bool> $capabilities "capabilities" do qpdf
     * @return array<string, bool> true = permitido
     */
    private static function permissions(array $capabilities): array
    {
        $allowed = static fn (string $name): bool => (bool) ($capabilities[$name] ?? false);

        return [
            'print'    => $allowed('printhigh') || $allowed('printlow'),
            'copy'     => $allowed('extract'),
            'modify'   => $allowed('modifyother'),
            'annotate' => $allowed('modifyannotations'),
            'forms'    => $allowed('modifyforms'),
            'assemble' => $allowed('modifyassembly'),
        ];
    }
}
