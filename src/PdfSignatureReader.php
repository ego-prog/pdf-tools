<?php

declare(strict_types=1);

/**
 * Lê um PDF atrás de assinaturas digitais: as páginas, os widgets dos
 * campos assinados (com a aparência do carimbo) e os dados de cada
 * assinatura.
 */
final class PdfSignatureReader
{
    // Widgets menores que isso (pt) são assinaturas invisíveis.
    private const MIN_VISIBLE_SIZE = 2.0;

    // Bits de /F (anotação): 2 = Hidden, 6 = NoView.
    private const HIDDEN_FLAGS = 0b100010;

    public function __construct(
        private readonly PdfProcess $process
    ) {}

    /**
     * @param string $jsonFile caminho livre no workspace para o JSON do qpdf
     * @return array{0: PdfObjects, 1: array, 2: array, 3: array} [objetos, páginas, widgets, assinaturas]
     */
    public function read(string $inputFile, string $jsonFile, string $password): array
    {
        [$objects, $pages] = PdfPages::read($this->process, $inputFile, $jsonFile, $password);

        $widgets = $this->signatureWidgets($objects, $pages);

        return [$objects, $pages, $widgets, $this->signatures($objects, $widgets)];
    }

    /**
     * Widgets de campos de assinatura preenchidos (com /V contendo /ByteRange).
     *
     * @return list<array{page: int, annotIndex: int, field: ?string, signature: string, rect: ?array, visible: bool, appearance: ?array}>
     */
    private function signatureWidgets(PdfObjects $objects, array $pages): array
    {
        $widgets = [];

        foreach ($pages as $pageIndex => $page) {
            $pageDict = $objects->resolve($page['ref']);
            $annots   = $objects->resolve($pageDict->{'/Annots'} ?? null);

            if (!is_array($annots)) {
                continue;
            }

            foreach ($annots as $annotIndex => $annot) {
                $widget = $objects->resolve($annot);

                if (!$widget instanceof stdClass || ($widget->{'/Subtype'} ?? null) !== '/Widget') {
                    continue;
                }

                // Sobe pela hierarquia (/Parent) atrás de /FT, /V e do campo.
                $fieldType = null;
                $value     = null;
                $field     = null;
                $node      = $widget;
                $nodeRef   = PdfObjects::isRef($annot) ? $annot : null;

                for ($depth = 0; $node instanceof stdClass && $depth < 32; $depth++) {
                    $fieldType ??= $node->{'/FT'} ?? null;
                    $value     ??= $node->{'/V'} ?? null;

                    if ($field === null && property_exists($node, '/T')) {
                        $field = $nodeRef;
                    }

                    $nodeRef = $node->{'/Parent'} ?? null;
                    $node    = $objects->resolve($nodeRef);
                }

                if ($fieldType !== '/Sig' || !PdfObjects::isRef($value)) {
                    continue;
                }

                $signature = $objects->resolve($value);

                if (!$signature instanceof stdClass || !property_exists($signature, '/ByteRange')) {
                    continue;
                }

                $rect  = PdfPages::box($objects->resolve($widget->{'/Rect'} ?? null));
                $flags = (int) ($objects->resolve($widget->{'/F'} ?? 0) ?? 0);

                $widgets[] = [
                    'page'       => $pageIndex,
                    'annotIndex' => $annotIndex,
                    'field'      => $field ?? (PdfObjects::isRef($annot) ? $annot : null),
                    'signature'  => $value,
                    'rect'       => $rect,
                    'visible'    => $rect !== null
                        && $rect[2] - $rect[0] >= self::MIN_VISIBLE_SIZE
                        && $rect[3] - $rect[1] >= self::MIN_VISIBLE_SIZE
                        && ($flags & self::HIDDEN_FLAGS) === 0,
                    'appearance' => $this->appearance($objects, $widget),
                ];
            }
        }

        return $widgets;
    }

    /**
     * Aparência normal do widget (/AP /N, ou o estado /AS), se for um
     * form XObject utilizável: [referência, /BBox, /Matrix].
     *
     * @return array{ref: string, bbox: array, matrix: array}|null
     */
    private function appearance(PdfObjects $objects, stdClass $widget): ?array
    {
        $normal = ($objects->resolve($widget->{'/AP'} ?? null))->{'/N'} ?? null;

        if (!PdfObjects::isRef($normal)) {
            // Dicionário de estados: vale o estado atual (/AS).
            $states = $objects->resolve($normal);
            $state  = $objects->resolve($widget->{'/AS'} ?? null);
            $normal = $states instanceof stdClass && is_string($state) ? ($states->{$state} ?? null) : null;
        }

        $form = PdfObjects::isRef($normal) ? $objects->resolve($normal) : null;

        if (!$form instanceof stdClass || ($form->{'/Subtype'} ?? null) !== '/Form' || !$objects->isStream($normal)) {
            return null;
        }

        $bbox   = PdfPages::box($objects->resolve($form->{'/BBox'} ?? null));
        $matrix = $objects->resolve($form->{'/Matrix'} ?? null);

        if (!is_array($matrix) || count($matrix) !== 6 || array_filter($matrix, static fn ($n) => !is_int($n) && !is_float($n)) !== []) {
            $matrix = [1, 0, 0, 1, 0, 0];
        }

        if ($bbox === null || $bbox[2] - $bbox[0] <= 0 || $bbox[3] - $bbox[1] <= 0) {
            return null;
        }

        return ['ref' => $normal, 'bbox' => $bbox, 'matrix' => array_map('floatval', $matrix)];
    }

    /**
     * Assinaturas do documento: as dos widgets e também dicionários de
     * assinatura soltos (sem campo visível nas páginas), que também
     * indicam que o original era assinado.
     *
     * @return array<string, array{name: string, document: string, date: string, time: string, certificate: string}> referência => dados
     */
    private function signatures(PdfObjects $objects, array $widgets): array
    {
        $signatures = [];

        foreach ($widgets as $widget) {
            $signatures[$widget['signature']] = null;
        }

        foreach ($objects->values() as $ref => $value) {
            if (
                $value instanceof stdClass
                && property_exists($value, '/ByteRange')
                && property_exists($value, '/Contents')
                && in_array($value->{'/Type'} ?? '/Sig', ['/Sig', '/DocTimeStamp'], true)
            ) {
                $signatures[$ref] ??= null;
            }
        }

        foreach (array_keys($signatures) as $ref) {
            $signatures[$ref] = $this->signatureInfo($objects->resolve($ref));
        }

        return $signatures;
    }

    /** @return array{name: string, document: string, date: string, time: string, certificate: string} */
    private function signatureInfo(mixed $signature): array
    {
        if (!$signature instanceof stdClass) {
            return ['name' => '', 'document' => '', 'date' => '', 'time' => '', 'certificate' => ''];
        }

        [$certificateName, $document, $responsible, $certificate] = PdfCertificate::holder(
            PdfObjects::bytes($signature->{'/Contents'} ?? null)
        );

        $name = PdfCertificate::clean(PdfObjects::text($signature->{'/Name'} ?? null));
        [$date, $time] = self::dateAndTime(PdfObjects::text($signature->{'/M'} ?? null));

        return [
            // No e-CNPJ, o /Name costuma ser a empresa.
            'name'     => $name !== '' && !$responsible ? $name : $certificateName,
            'document'    => $document,
            'date'        => $date,
            'time'        => $time,
            'certificate' => $certificate,
        ];
    }

    /**
     * "D:20260312101500-03'00'" → ["12/03/2026", "10:15"], no horário de Brasília quando o fuso vem informado.
     * Sem hora, a segunda parte é vazia.
     *
     * @return array{0: string, 1: string}
     */
    private static function dateAndTime(string $date): array
    {
        if (!preg_match('/^(?:D:)?(\d{4})(\d{2})(\d{2})(?:(\d{2})(\d{2})(?:\d{2})?(?:(Z)|([+-])(\d{2})\'?(\d{2})?)?)?/', $date, $match)) {
            return ['', ''];
        }

        [, $year, $month, $day] = $match;

        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            return ['', ''];
        }

        $hour   = $match[4] ?? '';
        $minute = $match[5] ?? '';

        if ($hour === '' || (int) $hour > 23 || (int) $minute > 59) {
            return ["{$day}/{$month}/{$year}", ''];
        }

        $zone = match (true) {
            ($match[6] ?? '') === 'Z' => '+00:00',
            ($match[7] ?? '') !== ''  => $match[7] . $match[8] . ':' . (($match[9] ?? '') ?: '00'),
            default                   => '',
        };

        if ($zone === '') {
            return ["{$day}/{$month}/{$year}", "{$hour}:{$minute}"];
        }

        $moment = (new DateTimeImmutable("{$year}-{$month}-{$day} {$hour}:{$minute}{$zone}"))->setTimezone(new DateTimeZone('America/Sao_Paulo'));

        return [$moment->format('d/m/Y'), $moment->format('H:i')];
    }
}
