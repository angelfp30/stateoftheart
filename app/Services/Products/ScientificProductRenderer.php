<?php

namespace App\Services\Products;

use App\Support\BibliographicMetadata;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use RuntimeException;

final class ScientificProductRenderer
{
    public const REFERENCE_NOTE = 'Se conservan los marcadores internos de la síntesis. Fuentes sin metadatos bibliográficos verificados o documentos sintéticos: identificación por nombre del archivo. APA 7 se propone para futuras referencias con metadatos respaldados; no se inventan autores, fechas, títulos, revistas ni DOI.';

    /** @param array<string,mixed> $data */
    public function docx(array $data, string $path): void
    {
        foreach ([$data['topic'], $data['notice'],
            ...array_column($data['writing']['writing_blocks'], 'content'),
            ...array_map(fn ($reference) => BibliographicMetadata::reference($reference), $data['references'])] as $text) {
            if (! mb_check_encoding($text, 'UTF-8')
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', $text)) {
                throw new RuntimeException('Text cannot be represented faithfully in XML.');
            }
        }
        Settings::setOutputEscapingEnabled(true);
        $word = new PhpWord;
        $word->setDefaultFontName('Times New Roman');
        $word->setDefaultFontSize(12);
        $word->setDefaultParagraphStyle(['lineHeight' => 1.5, 'spaceBefore' => 0, 'spaceAfter' => 120]);
        $word->addParagraphStyle('SotaTitle', ['alignment' => 'center', 'spaceAfter' => 240, 'keepNext' => true]);
        $word->addParagraphStyle('SotaTopic', ['spaceAfter' => 240, 'keepNext' => true]);
        $word->addParagraphStyle('SotaHeading', ['spaceBefore' => 240, 'spaceAfter' => 120, 'keepNext' => true]);
        $word->addParagraphStyle('SotaBody', ['alignment' => 'both', 'lineHeight' => 1.5, 'spaceBefore' => 0, 'spaceAfter' => 120]);
        $word->addParagraphStyle('SotaWarning', ['indentation' => ['left' => 240, 'right' => 240],
            'shading' => ['fill' => 'F2F2F2'], 'spaceBefore' => 120, 'spaceAfter' => 240]);
        $word->addParagraphStyle('SotaReference', ['spaceAfter' => 120]);
        $word->getDocInfo()->setTitle('Estado del arte');
        $section = $word->addSection(['pageSizeW' => 11906, 'pageSizeH' => 16838, 'marginTop' => 1440, 'marginBottom' => 1440,
            'marginLeft' => 1440, 'marginRight' => 1440]);
        $section->addText('Estado del arte', ['bold' => true], 'SotaTitle');
        $section->addText('Tema de investigación', ['bold' => true], 'SotaHeading');
        $section->addText($data['topic'], ['italic' => true], 'SotaTopic');
        $section->addText($data['availability'] === 'technically_complete'
            ? 'Conformidad técnica completa · Revisión científica pendiente'
            : 'PRODUCTO PARCIAL. No constituye un resultado definitivo.', ['italic' => true], 'SotaTopic');
        $section->addText('Advertencias científicas', ['bold' => true], 'SotaHeading');
        $section->addText($data['notice'], [], 'SotaWarning');
        $section->addText('Síntesis', ['bold' => true], 'SotaHeading');
        foreach ($data['writing']['writing_blocks'] as $block) {
            // The persisted P4 text, including citation markers, is never rewritten.
            $section->addText($block['content'], $block['block_type'] === 'heading' ? ['bold' => true] : [],
                $block['block_type'] === 'heading' ? 'SotaHeading' : 'SotaBody');
        }
        $section->addText('Referencias documentales', ['bold' => true], 'SotaHeading');
        $section->addText(($data['format_version'] ?? 1) === 2 ? BibliographicMetadata::NOTICE : self::REFERENCE_NOTE, [], 'SotaReference');
        foreach ($data['references'] as $reference) {
            $section->addText(BibliographicMetadata::reference($reference), [], 'SotaReference');
        }
        IOFactory::createWriter($word, 'Word2007')->save($path);
    }

    /** @param array<string,mixed> $data */
    public function html(array $data): string
    {
        return (new ScientificReportHtml)->render($data);
    }
}
