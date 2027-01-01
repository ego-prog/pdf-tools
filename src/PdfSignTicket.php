<?php

declare(strict_types=1);

/**
 * Bilhete da assinatura avulsa: o único lugar em que o PDF Tools guarda um PDF entre
 * duas requisições. Fica em memória (tmpfs), vale 10 minutos e é apagado ao baixar o
 * assinado. Em disco nada vai; o deploy/install.sh limpa os esquecidos a cada minuto.
 */
final class PdfSignTicket
{
    private const TTL = 600;

    /** Bilhetes abertos ao mesmo tempo, para o envio repetido não encher a memória. */
    private const MAX_OPEN = 20;

    public function __construct(
        private readonly string $basePath
    ) {}

    /** @return array{0: string, 1: string} [código do bilhete, pasta] */
    public function create(): array
    {
        $this->purge();

        if (!is_dir($this->basePath) && !@mkdir($this->basePath, 0700, true) && !is_dir($this->basePath)) {
            throw new RuntimeException("Não foi possível criar a pasta dos bilhetes: {$this->basePath}");
        }

        if (count(glob($this->basePath . '/*', GLOB_ONLYDIR) ?: []) >= self::MAX_OPEN) {
            throw new PdfToolException('busy', 'Há assinaturas demais em andamento. Tente de novo em alguns minutos.', 429);
        }

        $token     = bin2hex(random_bytes(32));
        $directory = $this->directory($token);

        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Não foi possível criar o bilhete.');
        }

        return [$token, $directory];
    }

    /** Pasta do bilhete, se ele ainda vale. */
    public function open(string $token): string
    {
        $this->purge();
        $directory = preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? $this->directory($token) : '';

        if ($directory === '' || !is_dir($directory)) {
            throw new PdfToolException('expired', 'Este pedido de assinatura não vale mais. Envie o PDF de novo.', 404);
        }

        return $directory;
    }

    /** @return array<string, mixed> */
    public function read(string $directory): array
    {
        return (array) json_decode((string) @file_get_contents($directory . '/dados.json'), true);
    }

    /** Grava os dados e renova o prazo. @param array<string, mixed> $data */
    public function write(string $directory, array $data): void
    {
        file_put_contents($directory . '/dados.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        touch($directory);
    }

    public function delete(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($directory);
    }

    public function purge(): void
    {
        clearstatcache();

        foreach (glob($this->basePath . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if ((int) @filemtime($directory) < time() - self::TTL) {
                $this->delete($directory);
            }
        }
    }

    /** A pasta leva o resumo do código: quem lista a pasta não ganha o bilhete. */
    private function directory(string $token): string
    {
        return $this->basePath . '/' . hash('sha256', $token);
    }
}
