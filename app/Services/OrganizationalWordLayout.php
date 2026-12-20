<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Renders the school Word forms with a variable number of target rows. */
class OrganizationalWordLayout
{
    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function body(string $type, array $forms, array $images = []): string
    {
        $office = $type === 'opcr';
        $division = $office || $type === 'dpcr';
        if (!$forms && $office) return '<w:p><w:r><w:t>OFFICE PERFORMANCE COMMITMENT AND REVIEW (OPCR)</w:t></w:r></w:p>';
        if (! $forms) {
            return '<w:p><w:r><w:t>'.($division
                ? 'DEVELOPMENT PERFORMANCE COMMITMENT AND REVIEW (DPCR)'
                : 'UNIT PERFORMANCE COMMITMENT AND REVIEW (UPCR)').'</w:t></w:r></w:p>';
        }

        $body = [];
        $drawingId = 0;
        foreach ($forms as $form) {
            $document = new DOMDocument;
            $template = $division ? 'dpcr.xml' : 'upcr.xml';
            if (! $document->load(resource_path('report-templates/'.$template), LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new \RuntimeException('The school Word form could not be loaded.');
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', self::WORD);
            $root = $document->documentElement;
            $elements = iterator_to_array($xpath->query('./*', $root));
            if ($division) {
                [, $commitment, $signature, $opening, $matrix, $closing, , $pageBreak, $support] = $elements;
            } else {
                [, $commitment, $signature, $opening, $matrix, $spacer, $pageBreak, $closing, , $support] = $elements;
                $xpath->query('./w:pPr/w:spacing', $spacer)->item(0)->setAttributeNS(self::WORD, 'w:after', '100');
                $root->insertBefore($spacer->cloneNode(true), $matrix);
            }
            if (!empty($form['mode_label'])) $this->write($xpath, $elements[0], $form['heading']);
            $school = $form['school_format'];
            $parentPosition = implode(', ', array_filter([$school['approver_position'], $school['parent_office']]));

            $this->replace($xpath, $commitment, [
                '(Name of the User)' => $school['employee'],
                '(Position Title)' => $school['position'],
                '(Office of the user)' => $school['office'],
                '(Evaluation Period)' => $form['evaluation_period'],
            ]);
            $this->replace($xpath, $signature, [
                '(NAME OF THE USER)' => mb_strtoupper($school['employee']),
                '(Position Title)' => $school['position'],
            ]);
            $this->replace($xpath, $opening, [
                '(NAME OF THE PARENT OFFICE HEAD)' => mb_strtoupper($school['approver']),
                '(Position Title of the parent office Head, Parent Office)' => $parentPosition,
            ]);
            $this->fillRow($xpath, $xpath->query('./w:tr', $opening)->item(1), [1 => $school['approval_date']]);

            [$header, $ratingHeader, $goalRow, $titleRow, $targetRow] = iterator_to_array($xpath->query('./w:tr', $matrix));
            foreach ([$header, $ratingHeader] as $row) {
                $properties = $xpath->query('./w:trPr', $row)->item(0);
                if (! $xpath->query('./w:tblHeader', $properties)->length) {
                    $properties->appendChild($document->createElementNS(self::WORD, 'w:tblHeader'));
                }
            }
            foreach ([$goalRow, $titleRow, $targetRow] as $row) {
                $matrix->removeChild($row);
            }
            if ($office) {
                foreach (iterator_to_array($xpath->query('./w:tr[position() <= 2]', $opening)) as $row) {
                    $opening->removeChild($row);
                }
                $this->fillRow($xpath, $header, [0 => 'Program', 1 => 'Program Outcomes', 3 => 'Allotted Budget']);
                $this->appendRow($xpath, $matrix, $goalRow, ['BREAKTHROUGH GOAL']);
            }
            foreach ($school['groups'] as $group) {
                if ($group['heading'] !== '') {
                    $this->appendRow($xpath, $matrix, $goalRow, [$group['heading']]);
                }
                foreach ($group['titles'] as $title) {
                    if ($title['heading'] !== '') {
                        $this->appendRow($xpath, $matrix, $titleRow, [$title['heading']]);
                    }
                    foreach ($title['rows'] as $row) {
                        $this->appendRow($xpath, $matrix, $targetRow, $row);
                    }
                }
            }

            $closingRows = $xpath->query('./w:tr', $closing);
            foreach (['overall', 'average', 'adjectival'] as $index => $key) {
                $column = ($key === 'adjectival' ? 9 : 8) + (int) $division;
                $row = $closingRows->item($index);
                $this->fillRow($xpath, $row, [$column => $school[$key]]);
                if ($division && $key !== 'adjectival') {
                    $this->formatScore($xpath, $xpath->query('./w:tc', $row)->item($column));
                }
            }
            $this->replace($xpath, $closing, [
                '(NAME OF THE USER)' => mb_strtoupper($school['employee']),
                '(Position Title)' => $school['position'],
                '(NAME OF THE PMT Chairman)' => mb_strtoupper($school['reviewer']),
                '(NAME OF THE PARENT OFFICE HEAD)' => mb_strtoupper($school['approver']),
                '(Position Title of the parent office Head)' => $school['approver_position'],
            ]);
            $this->fillRow($xpath, $closingRows->item(4), [5 => "Date:\n".$school['approval_date']]);
            if ($office) {
                // Reuse the school's twelve-column signature grid, giving the reviewer the remaining space.
                foreach ([3 => [1, 9, 10170], 4 => [2, 8, 8730], 5 => [2, 8, 8730]] as $index => [$reviewer, $span, $width]) {
                    $row = $closingRows->item($index);
                    $cells = iterator_to_array($xpath->query('./w:tc', $row));
                    $xpath->query('./w:tcPr/w:gridSpan', $cells[$reviewer])->item(0)->setAttributeNS(self::WORD, 'w:val', (string) $span);
                    $xpath->query('./w:tcPr/w:tcW', $cells[$reviewer])->item(0)->setAttributeNS(self::WORD, 'w:w', (string) $width);
                    foreach (array_slice($cells, $reviewer + 1, $index === 3 ? null : -1) as $cell) $row->removeChild($cell);
                    if ($index === 4) {
                        foreach (iterator_to_array($xpath->query('./w:p[position() > 1]', $cells[2])) as $paragraph) {
                            $cells[2]->removeChild($paragraph);
                        }
                        $this->fillRow($xpath, $row, [2 => mb_strtoupper($school['reviewer']), 3 => 'Date:']);
                    } elseif ($index === 5) {
                        $this->fillRow($xpath, $row, [2 => $school['reviewer_role']]);
                    }
                }
            }
            if ($school['evidence'] || $form['approved']) {
                $root->insertBefore($pageBreak, $support);
            } else {
                $root->removeChild($pageBreak);
                $root->removeChild($support);
            }
            foreach ($school['evidence'] as $file) {
                $paragraph = $document->createElementNS(self::WORD, 'w:p');
                $paragraph->appendChild($document->createElementNS(self::WORD, 'w:r'));
                $this->write($xpath, $paragraph, $file['reference'].'. '.$file['name'].(filled($file['description']) ? "\n".$file['description'] : ''));
                $root->appendChild($paragraph);
                if (isset($images[$file['image_id'] ?? $file['target_mov_id'] ?? null])) {
                    $drawing = new DOMDocument;
                    $xml = app(IpcrWordLayout::class)->image($images[$file['image_id'] ?? $file['target_mov_id']], ++$drawingId);
                    $drawing->loadXML('<w:body xmlns:w="'.self::WORD.'">'.$xml.'</w:body>', LIBXML_NONET);
                    $root->appendChild($document->importNode($drawing->documentElement->firstChild, true));
                }
            }

            $body[] = implode('', array_map($document->saveXML(...), iterator_to_array($root->childNodes)));
        }

        return implode('<w:p><w:r><w:br w:type="page"/></w:r></w:p>', $body);
    }

    private function appendRow(DOMXPath $xpath, DOMElement $table, DOMElement $prototype, array $values): void
    {
        $row = $prototype->cloneNode(true);
        $this->fillRow($xpath, $row, $values);
        if (count($values) >= 10) {
            foreach (array_slice(iterator_to_array($xpath->query('./w:tc', $row)), count($values) - 5, 4) as $cell) {
                $this->formatScore($xpath, $cell);
            }
        }
        $table->appendChild($row);
    }

    private function formatScore(DOMXPath $xpath, DOMElement $cell): void
    {
        $document = $cell->ownerDocument;
        $properties = $xpath->query('./w:tcPr', $cell)->item(0);
        $properties->appendChild($document->createElementNS(self::WORD, 'w:noWrap'));
        $margins = $document->createElementNS(self::WORD, 'w:tcMar');
        foreach (['left', 'right'] as $edge) {
            $margin = $document->createElementNS(self::WORD, 'w:'.$edge);
            $margin->setAttributeNS(self::WORD, 'w:w', '30');
            $margin->setAttributeNS(self::WORD, 'w:type', 'dxa');
            $margins->appendChild($margin);
        }
        $properties->appendChild($margins);
        $run = $xpath->query('./w:p/w:r', $cell)->item(0);
        $format = $xpath->query('./w:rPr', $run)->item(0) ?? $run->insertBefore($document->createElementNS(self::WORD, 'w:rPr'), $run->firstChild);
        $size = $xpath->query('./w:sz', $format)->item(0) ?? $format->appendChild($document->createElementNS(self::WORD, 'w:sz'));
        $size->setAttributeNS(self::WORD, 'w:val', '18');
    }

    private function fillRow(DOMXPath $xpath, DOMElement $row, array $values): void
    {
        $cells = $xpath->query('./w:tc', $row);
        foreach ($values as $index => $value) {
            $paragraph = $xpath->query('./w:p', $cells->item($index))->item(0);
            $this->write($xpath, $paragraph, (string) $value);
        }
    }

    private function write(DOMXPath $xpath, DOMElement $paragraph, string $value): void
    {
        $document = $paragraph->ownerDocument;
        $runs = $xpath->query('./w:r', $paragraph);
        $format = $runs->item(0)?->firstElementChild;
        foreach ($runs as $run) {
            $paragraph->removeChild($run);
        }
        $run = $document->createElementNS(self::WORD, 'w:r');
        if ($format?->localName === 'rPr') {
            $run->appendChild($format->cloneNode(true));
        }
        foreach (preg_split('/\R/u', $this->clean($value)) as $index => $line) {
            if ($index > 0) {
                $run->appendChild($document->createElementNS(self::WORD, 'w:br'));
            }
            $text = $document->createElementNS(self::WORD, 'w:t');
            $text->setAttribute('xml:space', 'preserve');
            $text->textContent = $line;
            $run->appendChild($text);
        }
        $paragraph->appendChild($run);
    }

    private function replace(DOMXPath $xpath, DOMElement $scope, array $values): void
    {
        foreach ($xpath->query('descendant-or-self::w:p', $scope) as $paragraph) {
            $texts = iterator_to_array($xpath->query('.//w:t', $paragraph));
            $original = implode('', array_map(fn ($text) => $text->textContent, $texts));
            $pattern = '/'.implode('|', array_map(fn ($token) => preg_quote($token, '/'), array_keys($values))).'/u';
            preg_match_all($pattern, $original, $matches, PREG_OFFSET_CAPTURE);
            foreach (array_reverse($matches[0]) as [$token, $position]) {
                $positionInParagraph = 0;
                $end = $position + strlen($token);
                foreach ($texts as $text) {
                    $value = $text->textContent;
                    $length = strlen($value);
                    $next = $positionInParagraph + $length;
                    if ($position < $next && $end > $positionInParagraph) {
                        $start = max(0, $position - $positionInParagraph);
                        $finish = min($length, $end - $positionInParagraph);
                        $replacement = $position >= $positionInParagraph ? $this->clean($values[$token]) : '';
                        $text->textContent = substr($value, 0, $start).$replacement.substr($value, $finish);
                    }
                    $positionInParagraph = $next;
                    if ($next >= $end) {
                        break;
                    }
                }
            }
        }
    }

    private function clean(string $value): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }
}
