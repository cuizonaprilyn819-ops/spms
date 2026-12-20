<?php

namespace App\Services;

/** Editable legal-landscape layout measured from IPCR(format).pdf. */
class IpcrWordLayout
{
    private const COLUMNS = [6390, 1626, 3506, 840, 728, 720, 722, 2868];

    public function body(array $forms, array $images = []): string
    {
        $body = '';
        $drawingId = 0;
        foreach ($forms as $index => $form) {
            $school = $form['school_format'];
            $body .= $this->paragraph($form['heading'], 10, true, 'center', after: 12, newPage: $index > 0);
            $office = $school['office'] ? ', '.$school['office'] : '';
            $body .= $this->paragraph('I, '.$school['employee'].$office.', commit to deliver to be rated and agree on the attainment of the following targets in accordance with the indicated measures for the period of '.$form['evaluation_period'].'.', 9, left: 36, firstLine: 27, after: 32);
            foreach ($form['linked_pcrs'] ?? [] as $level => $title) {
                $body .= $this->paragraph('Linked '.$level.' · '.$title, 9, left: 36);
            }
            $body .= $this->paragraph(mb_strtoupper($school['employee']), 9, true, left: 684)
                .$this->paragraph($school['position'], 9, italic: true, left: 684)
                .$this->paragraph('Date: ___________', 9, after: 16, left: 684);

            $body .= $this->opening($school, $form['rating_scale']);
            $body .= $this->paragraph('', 1, after: 24);
            $body .= $this->targetTable($school);
            $body .= $this->signatures($school);
            $body .= $this->paragraph('Legend     1- Quality                2 – Efficiency          3 – Timeliness          4 - Average', italic: true, left: 36);
            if ($school['evidence'] || ($form['approved'] ?? false)) {
                $body .= $this->paragraph('MEANS OF VERIFICATION (MOV)', 11, true, after: 10, newPage: true);
                foreach ($school['evidence'] as $file) {
                    $body .= $this->paragraph($file['reference'].'. '.$file['name'], bold: true)
                        .$this->paragraph($file['target_title'] ?? '')
                        .$this->paragraph($file['description'] ?? '', after: 6);
                    if (isset($images[$file['image_id'] ?? $file['target_mov_id'] ?? null])) {
                        $body .= $this->image($images[$file['image_id'] ?? $file['target_mov_id']], ++$drawingId);
                    }
                }
            }
        }

        return $body ?: $this->paragraph('INDIVIDUAL PERFORMANCE COMMITMENT AND REVIEW (IPCR)', 10, true, 'center');
    }

    public function image(array $image, int $id): string
    {
        $scale = min(640 * 12700 / $image['width'], 320 * 12700 / $image['height']);
        $width = (int) round($image['width'] * $scale);
        $height = (int) round($image['height'] * $scale);
        $extent = ' cx="'.$width.'" cy="'.$height.'"';
        $name = $image['name'];

        return '<w:p><w:r><w:drawing><wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
            .'<wp:extent'.$extent.'/><wp:docPr id="'.$id.'" name="'.$name.'"/>'
            .'<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="0" name="'.$name.'"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="'.$image['relationship'].'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext'.$extent.'/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'
            .'</a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    private function opening(array $school, array $scale): string
    {
        $widths = [5380, 6820, 5200];
        $cells = [];
        foreach (['reviewer', 'approver'] as $person) {
            $cells[] = $this->cell(
                $this->paragraph(mb_strtoupper($school[$person]), 9, true)
                .$this->paragraph(implode(', ', array_filter([$school[$person.'_position'], $school[$person.'_office']])), 9),
                $widths[count($cells)], vertical: 'bottom',
            );
        }
        $cells[] = $this->cell($this->paragraph($school['approval_date'], 9), $widths[2], vertical: 'bottom');

        return $this->table($widths,
            $this->textRow(['Reviewed by:', 'Approved by:', 'Date:'], $widths, 12, 9)
            .$this->row($cells, 46)
            .$this->textRow(['', '', ''], $widths, 12, 9)
            .$this->row([
                $this->cell($this->paragraph('RATING SCALE', 9, true), $widths[0]),
                $this->cell($this->paragraph(''), $widths[1]),
                $this->cell($this->paragraph(implode("\n", $scale), 9), $widths[2]),
            ], 57));
    }

    private function targetTable(array $school): string
    {
        $columns = self::COLUMNS;
        $rows = $this->row([
            $this->cell($this->paragraph('Success Indicator', align: 'center'), $columns[0]),
            $this->cell($this->paragraph('Alloted Budget', align: 'center'), $columns[1], merge: 'restart', vertical: 'center'),
            $this->cell($this->paragraph('Actual Accomplishments', align: 'center'), $columns[2], merge: 'restart', vertical: 'center'),
            $this->cell($this->paragraph('Rating', align: 'center'), array_sum(array_slice($columns, 3, 4)), span: 4),
            $this->cell($this->paragraph('Remarks', align: 'center'), $columns[7], merge: 'restart', vertical: 'center'),
        ], 12, true);
        $rows .= $this->row([
            $this->cell($this->paragraph('(Target + Measure)', align: 'center'), $columns[0]),
            $this->cell($this->paragraph(''), $columns[1], merge: 'continue'),
            $this->cell($this->paragraph(''), $columns[2], merge: 'continue'),
            ...array_map(fn ($label, $width) => $this->cell($this->paragraph($label, align: 'center'), $width), ['Q1', 'E2', 'T3', 'A4'], array_slice($columns, 3, 4)),
            $this->cell($this->paragraph(''), $columns[7], merge: 'continue'),
        ], 13, true);

        foreach ($school['sections'] as $section => $targets) {
            if ($section !== '' && $section !== 'Unclassified Targets' && $targets !== []) {
                $label = isset($school['weights'][$section]) && !str_ends_with($section, '%)')
                    ? $section.' ('.round($school['weights'][$section], 2).'%)' : $section;
                $rows .= $this->fullRow($label, 15, true);
            }
            foreach ($targets as $index => $target) {
                $rows .= $this->targetRow($target, 28, $index + 1);
            }
        }
        $rows .= $this->textRow(['Total Overall Rating'], self::COLUMNS, 17, bold: true)
            .$this->textRow(['Final Average Rating', '', '', '', '', '', $school['average']], self::COLUMNS, 17)
            .$this->textRow(['Adjectival Rating', '', '', '', '', '', '', $school['adjectival']], self::COLUMNS, 17)
            .$this->fullRow('', 17)
            .$this->fullRow('Comments and Recommendation for Development Purposes', 17, true)
            .$this->fullRow($school['comments'], 49);

        return $this->table(self::COLUMNS, $rows);
    }

    private function signatures(array $school): string
    {
        $columns = [6390, 1626, 3506, 1568, 2882, 1428];
        $officer = implode(', ', array_filter([$school['approver_position'], $school['approver_office']]));
        $cells = array_map(fn ($width) => $this->cell($this->paragraph(''), $width), $columns);
        $cells[0] = $this->cell($this->paragraph(mb_strtoupper($school['employee']), bold: true, align: 'center', underline: true)
            .$this->paragraph($school['position'], align: 'center', after: 12, underline: true), $columns[0], vertical: 'bottom');
        $cells[2] = $this->cell($this->paragraph("I hereby certify that I discussed my\nassessment of the performance with\nemployee.", after: 27)
            .$this->paragraph($school['approver'], bold: true, align: 'center', underline: true)
            .$this->paragraph($officer, align: 'center'), $columns[2]);

        return $this->table($columns,
            $this->textRow(['Discussed with:', 'Date', 'Assessed by:', 'Date', 'Approved by:', 'Date'], $columns, 17, bold: true)
            .$this->row($cells, 75));
    }

    private function targetRow(array $data, float $height, ?int $number = null): string
    {
        if ($number !== null) {
            $data[0] = $number.'. '.($data[0] ?? '');
        }
        $cells = [];
        foreach (self::COLUMNS as $i => $width) {
            $cells[] = $this->cell($this->paragraph((string) ($data[$i] ?? ''),
                align: $i >= 3 && $i <= 6 ? 'center' : 'left', left: $i === 0 && $number !== null ? 17 : 0), $width);
        }

        return $this->row($cells, $height);
    }

    private function fullRow(string $text, float $height, bool $bold = false): string
    {
        return $this->row([$this->cell($this->paragraph($text, bold: $bold), array_sum(self::COLUMNS), span: 8)], $height);
    }

    private function textRow(array $data, array $widths, float $height, int $size = 8, bool $bold = false): string
    {
        $cells = [];
        foreach ($widths as $i => $width) {
            $cells[] = $this->cell($this->paragraph((string) ($data[$i] ?? ''), $size, $bold,
                $i >= 3 || ($data[$i] ?? '') === 'Date' ? 'center' : 'left'), $width);
        }
        return $this->row($cells, $height);
    }

    private function table(array $widths, string $rows): string
    {
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="'.array_sum($widths).'" w:type="dxa"/><w:tblInd w:w="550" w:type="dxa"/><w:tblBorders>';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $edge) {
            $xml .= '<w:'.$edge.' w:val="single" w:sz="4" w:color="000000"/>';
        }
        $xml .= '</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($widths as $width) {
            $xml .= '<w:gridCol w:w="'.$width.'"/>';
        }
        return $xml.'</w:tblGrid>'.$rows.'</w:tbl>';
    }

    private function row(array $cells, float $height, bool $header = false): string
    {
        return '<w:tr><w:trPr><w:trHeight w:val="'.(int) round(($height - 0.5) * 20).'" w:hRule="atLeast"/>'
            .($header ? '<w:tblHeader/>' : '').'</w:trPr>'.implode('', $cells).'</w:tr>';
    }

    private function cell(string $body, int $width, int $span = 1, ?string $merge = null, string $vertical = 'top'): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'
            .($span > 1 ? '<w:gridSpan w:val="'.$span.'"/>' : '')
            .($merge ? '<w:vMerge w:val="'.$merge.'"/>' : '')
            .'<w:vAlign w:val="'.$vertical.'"/></w:tcPr>'.$body.'</w:tc>';
    }

    private function paragraph(string $text, int $size = 8, bool $bold = false, string $align = 'left', int $after = 0,
        int $left = 0, int $firstLine = 0, bool $italic = false, bool $underline = false, bool $newPage = false): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        $lines = array_map(fn ($line) => '<w:t xml:space="preserve">'.htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t>', preg_split('/\R/u', $text));
        $font = '<w:sz w:val="'.($size * 2).'"/>'.($bold ? '<w:b/>' : '').($italic ? '<w:i/>' : '').($underline ? '<w:u w:val="single"/>' : '');
        $lineHeight = $size === 1 ? 1 : $size + 2;
        $spacing = '<w:spacing w:before="0" w:after="'.($after * 20).'" w:line="'.($lineHeight * 20).'" w:lineRule="exact"/>';
        return '<w:p><w:pPr>'.($newPage ? '<w:pageBreakBefore/>' : '').$spacing
            .'<w:ind w:left="'.($left * 20).'" w:firstLine="'.($firstLine * 20).'"/><w:jc w:val="'.$align.'"/>'
            .'<w:rPr>'.$font.'</w:rPr></w:pPr><w:r><w:rPr>'.$font.'</w:rPr>'
            .implode('<w:br/>', $lines).'</w:r></w:p>';
    }
}
