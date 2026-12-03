<?php

namespace App\Services\Letters;

use Dompdf\Dompdf;
use Dompdf\Options;
use InvalidArgumentException;

/** Turns a letter template into a PDF with dompdf. The layout uses only tables and blocks, which dompdf handles. */
class PdfLetterWriter
{
    private LetterValues $values;

    /** @param  array<string, mixed>  $template  from LetterTemplates::get() */
    public function write(array $template, LetterValues $values): string
    {
        $this->values = $values;

        // Nothing remote is ever loaded and no code inside a document ever runs.
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([resource_path('letters')]);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4');
        $html = $this->html($template);
        // The built-in Helvetica covers Western European text only; anything else needs the Unicode font.
        $font = @iconv('UTF-8', 'Windows-1252', $this->plainText($html)) === false ? 'DejaVu Sans' : 'Helvetica';
        $dompdf->loadHtml(str_replace('__FONT__', $font, $html), 'UTF-8');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $face = $metrics->getFont($font);
        $width = $metrics->getTextWidth('Page 0 of 0', $face, 8);
        // Right-aligned on the footer line: 20 mm from the right edge, A4 is 595 x 842 points.
        $canvas->page_text(595.28 - 56.7 - $width, 804,'Page {PAGE_NUM} of {PAGE_COUNT}', $face, 8, [0.357, 0.42, 0.439]);

        return (string) $dompdf->output();
    }

    private function plainText(string $html): string
    {
        $body = substr($html, (int) strpos($html, '<body'));

        return html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Template text with its values filled in, escaped for HTML. */
    private function t(string $text): string
    {
        $out = '';
        foreach ($this->values->runs($text) as $run) {
            $part = e($run['text']);
            if ($run['nowrap']) {
                $part = '<span class="nowrap">'.$part.'</span>';
            }
            $out .= $run['bold'] ? "<strong>{$part}</strong>" : $part;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $template */
    private function html(array $template): string
    {
        $logo = base64_encode((string) file_get_contents(resource_path('letters/logo.jpg')));
        $body = $this->blocks($template['blocks']);
        // Phone and email appear only when they have been supplied.
        $reach = implode(' &nbsp;·&nbsp; ', array_map('e', array_filter([$this->values->get('company.phone'), $this->values->get('company.email')])));
        $contact = implode('<br>', array_filter([$this->t('{{company.address}}'), $reach, $this->t('{{company.website}}')]));
        $reference = $this->t($template['reference']);
        $title = e($template['name']);
        $css = $this->css();

        return <<<HTML
        <!doctype html><html lang="en"><head><meta charset="utf-8"><title>{$title}</title><style>{$css}</style></head><body>
        <div class="header">
            <table><tr><td class="logo"><img src="data:image/jpeg;base64,{$logo}" alt="DigiKon Solutions"></td><td class="contact">{$contact}</td></tr></table>
            <table class="rule"><tr><td class="accent"></td><td class="ink"></td></tr></table>
        </div>
        <div class="footer"><div class="footline">Confidential &nbsp;·&nbsp; {$reference}</div></div>
        {$body}
        </body></html>
        HTML;
    }

    /** Keeps a heading with what follows it, and the whole signature area on one page. @param list<array<string, mixed>> $blocks */
    private function blocks(array $blocks): string
    {
        $out = '';
        $clause = 0;
        $sub = 0;
        $count = count($blocks);

        for ($i = 0; $i < $count; $i++) {
            $block = $blocks[$i];
            if (isset($block['group'])) {
                $group = '';
                while ($i < $count && ($blocks[$i]['group'] ?? null) === $block['group']) {
                    $group .= $this->block($blocks[$i++], $clause, $sub);
                }
                $i--;
                $out .= "<div class=\"keep\">{$group}</div>";
            } elseif (($blocks[$i + 1]['type'] ?? null) === 'bullets' && in_array($block['type'], ['h', 'sub'], true)) {
                // A long list may run over the page; only its first line has to stay with the sentence above it.
                $head = $this->block($block, $clause, $sub);
                $list = $blocks[++$i];
                $out .= '<div class="keep">'.$head.$this->block([...$list, 'items' => array_slice($list['items'], 0, 1)], $clause, $sub).'</div>';
                $out .= $this->block([...$list, 'items' => array_slice($list['items'], 1)], $clause, $sub);
            } elseif (in_array($block['type'], ['h', 'clause'], true) && $i + 1 < $count) {
                $head = $this->block($block, $clause, $sub);
                $out .= '<div class="keep">'.$head.$this->block($blocks[++$i], $clause, $sub).'</div>';
            } else {
                $out .= $this->block($block, $clause, $sub);
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $b */
    private function block(array $b, int &$clause, int &$sub): string
    {
        switch ($b['type']) {
            case 'meta':
                [$left, $right] = $b['rows'];

                return '<table class="meta"><tr><td><span class="muted">'.e($left[0]).'</span> '.$this->t($left[1])
                    .'</td><td class="right"><span class="muted">'.e($right[0]).'</span> '.$this->t($right[1]).'</td></tr></table>';
            case 'address':
                return '<div class="address">'.implode('', array_map(fn (string $line): string => '<div>'.$this->t($line).'</div>', $b['lines'])).'</div>';
            case 'title':
                return '<div class="title"><h1>'.$this->t($b['text']).'</h1><div class="muted">'.$this->t($b['sub']).'</div></div>';
            case 'p':
                return '<p>'.$this->t($b['text']).'</p>';
            case 'h':
                return '<h2>'.$this->t($b['text']).'</h2>';
            case 'clause':
                $clause++;
                $sub = 0;

                return '<table class="clause"><tr><td class="n">'.$clause.'.</td><td>'.$this->t($b['title']).'</td></tr></table>';
            case 'sub':
                $sub++;

                return '<table class="sub"><tr><td class="n">'.$clause.'.'.$sub.'</td><td>'.$this->t($b['text']).'</td></tr></table>';
            case 'bullets':
                $class = empty($b['indent']) ? 'bullet' : 'bullet indent';

                return implode('', array_map(fn (string $item): string => '<table class="'.$class.'"><tr>'.(empty($b['indent']) ? '' : '<td class="pad"></td>').'<td class="dot">•</td><td>'.$this->t($item).'</td></tr></table>', $b['items']));
            case 'checklist':
                // The box is drawn, not typed: the built-in fonts have no empty-box character.
                return implode('', array_map(fn (string $item): string => '<table class="check"><tr><td class="box"><div></div></td><td>'.$this->t($item).'</td></tr></table>', $b['items']));
            case 'terms':
                return '<table class="terms">'.implode('', array_map(fn (array $row): string => '<tr><th>'.e($row[0]).'</th><td>'.$this->t($row[1]).'</td></tr>', $b['rows'])).'</table>';
            case 'pay':
                return '<table class="pay"><tr><td>'.e($b['label']).'</td><td class="right">'.$this->t($b['amount']).'</td></tr></table>';
            case 'signatures':
                $cells = array_map(function (array $party): string {
                    $rows = implode('', array_map(function (array $field): string {
                        $class = trim(($field[1] === '' ? 'blank' : '').($field[0] === 'Signature' ? ' sign' : ''));

                        return '<tr><th>'.e($field[0]).'</th><td class="'.$class.'">'.($field[1] === '' ? '&nbsp;' : $this->t($field[1])).'</td></tr>';
                    }, $party['fields']));
                    $intro = isset($party['intro']) ? '<div class="intro">'.$this->t($party['intro']).'</div>' : '';

                    return '<td class="party"><div class="party-head">'.$this->t($party['heading']).'</div>'.$intro.'<table>'.$rows.'</table></td>';
                }, $b['parties']);

                return '<table class="signatures"><tr>'.implode('<td class="gap"></td>', $cells).'</tr></table>';
        }

        throw new InvalidArgumentException("Unknown letter block {$b['type']}.");
    }

    private function css(): string
    {
        return <<<'CSS'
        @page { margin: 36mm 20mm 22mm 20mm; }
        body { margin: 0; font-family: __FONT__, sans-serif; font-size: 9.6pt; line-height: 1.22; color: #22333a; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; vertical-align: top; text-align: left; }
        p { margin: 0 0 7pt; }
        strong { color: #1d3338; }
        .nowrap { white-space: nowrap; }
        .muted { color: #5b6b70; }
        .right { text-align: right; }
        .keep { page-break-inside: avoid; }
        .header { position: fixed; top: -30mm; left: 0; right: 0; }
        .header .logo { vertical-align: bottom; }
        .header .logo img { width: 46mm; height: 12.76mm; }
        .header .contact { vertical-align: bottom; text-align: right; font-size: 7.6pt; line-height: 1.25; color: #5b6b70; }
        .rule { margin-top: 5pt; }
        .rule td { height: 0; font-size: 0; line-height: 0; }
        .rule .accent { width: 26%; border-top: 2.25pt solid #7dd77f; }
        .rule .ink { border-top: 2.25pt solid #1d3338; }
        .footer { position: fixed; bottom: -15mm; left: 0; right: 0; height: 10mm; font-size: 8pt; color: #5b6b70; }
        .footline { position: absolute; left: 0; right: 0; top: 2mm; border-top: 0.75pt solid #d9e2e0; padding-top: 3pt; }
        .meta { margin-bottom: 10pt; }
        .address { margin-bottom: 12pt; line-height: 1.2; }
        .title { margin: 0 0 11pt; padding-bottom: 6pt; border-bottom: 0.75pt solid #d9e2e0; }
        h1 { margin: 0; font-family: Times-Roman, 'DejaVu Serif', serif; font-weight: normal; font-size: 21pt; line-height: 1.1; color: #1d3338; }
        h2 { margin: 10pt 0 7pt; padding-left: 7pt; border-left: 3pt solid #7dd77f; font-size: 11pt; line-height: 1.15; color: #1d3338; }
        .clause { margin: 8pt 0 4pt; font-size: 10.2pt; font-weight: bold; color: #1d3338; }
        .clause .n, .sub .n { width: 26pt; }
        .sub { margin-bottom: 4pt; }
        .sub .n { color: #5b6b70; }
        .bullet { margin-bottom: 3pt; }
        .bullet .dot { width: 13pt; color: #4fae55; }
        .bullet .pad { width: 26pt; }
        .check { margin-bottom: 4pt; page-break-inside: avoid; }
        .check .box { width: 17pt; }
        .check .box div { width: 7pt; height: 7pt; margin-top: 1.5pt; border: 0.9pt solid #1d3338; }
        .terms { margin-bottom: 9pt; }
        .terms th, .terms td { border-top: 0.75pt solid #d9e2e0; border-bottom: 0.75pt solid #d9e2e0; padding: 3pt 7pt; }
        .terms th { width: 28%; background-color: #f3f7f6; color: #1d3338; }
        .pay { margin-bottom: 9pt; page-break-inside: avoid; }
        .pay td { background-color: #e7f6e7; border-bottom: 1.5pt solid #7dd77f; padding: 7pt; font-size: 11pt; font-weight: bold; color: #1d3338; }
        .signatures { margin-top: 8pt; table-layout: fixed; page-break-inside: avoid; }
        .party { width: 48%; border-top: 1.5pt solid #1d3338; padding-top: 5pt; }
        .gap { width: 4%; }
        .party-head { margin-bottom: 3pt; font-weight: bold; color: #1d3338; }
        .intro { margin-bottom: 3pt; font-size: 8.8pt; color: #5b6b70; }
        .party th { width: 30%; padding: 4pt 0 1pt; font-weight: normal; color: #5b6b70; vertical-align: bottom; }
        .party td { padding: 4pt 0 1pt; vertical-align: bottom; }
        .party td.blank { border-bottom: 0.75pt solid #9aabaf; height: 13pt; }
        .party td.sign { height: 24pt; }
        CSS;
    }
}
