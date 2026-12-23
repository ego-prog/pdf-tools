<?php

declare(strict_types=1);

/**
 * Tira do PDF os campos de assinatura: widgets das páginas, campos do
 * formulário, /SigFlags e /Perms.
 */
final class PdfSignatureRemoval
{
    public function remove(PdfObjects $objects, array $pages, array $widgets): void
    {
        // Widgets das páginas.
        $byPage = [];

        foreach ($widgets as $widget) {
            $byPage[$widget['page']][$widget['annotIndex']] = true;
        }

        foreach ($byPage as $pageIndex => $indices) {
            $pageRef = $pages[$pageIndex]['ref'];
            $page    = $objects->resolve($pageRef);
            $annots  = $objects->resolve($page->{'/Annots'} ?? null);

            $remaining = array_values(array_filter(
                is_array($annots) ? $annots : [],
                static fn (int $index) => !isset($indices[$index]),
                ARRAY_FILTER_USE_KEY
            ));

            if ($remaining === []) {
                unset($page->{'/Annots'});
            } else {
                $page->{'/Annots'} = $remaining;
            }

            $objects->touch($pageRef);
        }

        // Campos do formulário.
        $rootRef = $objects->trailer()->{'/Root'} ?? null;
        $root    = $objects->resolve($rootRef);

        if (!$root instanceof stdClass || !PdfObjects::isRef($rootRef)) {
            return;
        }

        foreach ($widgets as $widget) {
            if ($widget['field'] !== null) {
                $this->removeField($objects, $root, $widget['field']);
            }
        }

        // DocMDP/UR3 referenciam a assinatura removida.
        unset($root->{'/Perms'});

        $acroFormRef = $root->{'/AcroForm'} ?? null;
        $acroForm    = $objects->resolve($acroFormRef);

        if ($acroForm instanceof stdClass) {
            unset($acroForm->{'/SigFlags'});

            if (PdfObjects::isRef($acroFormRef)) {
                $objects->touch($acroFormRef);
            }
        }

        $objects->touch($rootRef);
    }

    /** Tira o campo da lista do pai (/Kids) ou do /AcroForm (/Fields). */
    private function removeField(PdfObjects $objects, stdClass $root, string $fieldRef, int $depth = 0): void
    {
        $field = $objects->resolve($fieldRef);

        if (!$field instanceof stdClass || $depth > 32) {
            return;
        }

        $parentRef = $field->{'/Parent'} ?? null;

        if (PdfObjects::isRef($parentRef)) {
            $parent = $objects->resolve($parentRef);

            if (!$parent instanceof stdClass) {
                return;
            }

            $kids = $this->withoutRef($objects, $parent, '/Kids', $fieldRef);
            $objects->touch($parentRef);

            // Pai que ficou sem filhos também sai.
            if ($kids === []) {
                $this->removeField($objects, $root, $parentRef, $depth + 1);
            }

            return;
        }

        $acroFormRef = $root->{'/AcroForm'} ?? null;
        $acroForm    = $objects->resolve($acroFormRef);

        if ($acroForm instanceof stdClass) {
            $this->withoutRef($objects, $acroForm, '/Fields', $fieldRef);

            if (PdfObjects::isRef($acroFormRef)) {
                $objects->touch($acroFormRef);
            }
        }
    }

    /**
     * Remove $ref do array $dict->$key (direto ou indireto).
     *
     * @return list<mixed> O array resultante
     */
    private function withoutRef(PdfObjects $objects, stdClass $dict, string $key, string $ref): array
    {
        $holder = $dict->{$key} ?? null;
        $array  = $objects->resolve($holder);

        $result = array_values(array_filter(
            is_array($array) ? $array : [],
            static fn (mixed $item) => $item !== $ref
        ));

        if (PdfObjects::isRef($holder)) {
            $objects->set($holder, $result);
        } else {
            $dict->{$key} = $result;
        }

        return $result;
    }
}
