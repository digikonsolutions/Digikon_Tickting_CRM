<?php

namespace App\Services\Letters;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Writes a letter template as a Word file. A .docx is a zip of XML parts; writing them directly keeps the
 * approved design exactly and needs no extra library. Word is strict about the order of elements.
 */
class WordLetterWriter
{
    private const WIDTH = 9638; // text width in twentieths of a point: A4 minus 20 mm margins

    private const INK = '1D3338';

    private const GREEN = '7DD77F';

    private const MUTED = '5B6B70';

    private const LINE = 'D9E2E0';

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    private const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private LetterValues $values;

    /** @param  array<string, mixed>  $template  from LetterTemplates::get() */
    public function write(array $template, LetterValues $values): string
    {
        $this->values = $values;
        $office = 'application/vnd.openxmlformats-officedocument.wordprocessingml';
        $overrides = '';
        foreach (['document' => 'document.main', 'styles' => 'styles', 'numbering' => 'numbering', 'settings' => 'settings', 'header1' => 'header', 'footer1' => 'footer'] as $part => $type) {
            $overrides .= "<Override PartName=\"/word/{$part}.xml\" ContentType=\"{$office}.{$type}+xml\"/>";
        }
        $section = '<w:sectPr><w:headerReference w:type="default" r:id="rId4"/><w:footerReference w:type="default" r:id="rId5"/><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1928" w:right="1134" w:bottom="1361" w:left="1134" w:header="397" w:footer="397" w:gutter="0"/></w:sectPr>';
        $title = $this->xml($template['name']);

        return $this->zip([
            '[Content_Types].xml' => self::XML.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpg" ContentType="image/jpeg"/>'.$overrides.'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>',
            '_rels/.rels' => $this->relationships([['rId1', self::REL.'/officeDocument', 'word/document.xml'], ['rId2', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml']]),
            'docProps/core.xml' => self::XML.'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>'.$title.'</dc:title><dc:creator>DigiKon Solutions</dc:creator></cp:coreProperties>',
            'word/document.xml' => self::XML.'<w:document '.self::NS.'><w:body>'.$this->body($template['blocks']).$section.'</w:body></w:document>',
            'word/_rels/document.xml.rels' => $this->relationships([['rId1', self::REL.'/styles', 'styles.xml'], ['rId2', self::REL.'/numbering', 'numbering.xml'], ['rId3', self::REL.'/settings', 'settings.xml'], ['rId4', self::REL.'/header', 'header1.xml'], ['rId5', self::REL.'/footer', 'footer1.xml']]),
            'word/styles.xml' => $this->styles(),
            'word/numbering.xml' => $this->numbering(),
            'word/settings.xml' => self::XML.'<w:settings '.self::NS.'><w:defaultTabStop w:val="720"/><w:characterSpacingControl w:val="doNotCompress"/><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>',
            'word/header1.xml' => $this->header(),
            'word/_rels/header1.xml.rels' => $this->relationships([['rId1', self::REL.'/image', 'media/logo.jpg']]),
            'word/footer1.xml' => $this->footer($template),
            'word/media/logo.jpg' => (string) file_get_contents(resource_path('letters/logo.jpg')),
        ]);
    }

    /** @param  array<string, string>  $parts */
    private function zip(array $parts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'letter');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Word file could not be created.');
        }
        try {
            foreach ($parts as $name => $content) {
                $zip->addFromString($name, $content);
            }
            if (! $zip->close()) {
                throw new RuntimeException('The Word file could not be created.');
            }

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $list */
    private function relationships(array $list): string
    {
        $rows = implode('', array_map(fn (array $r): string => "<Relationship Id=\"{$r[0]}\" Type=\"{$r[1]}\" Target=\"{$r[2]}\"/>", $list));

        return self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rows.'</Relationships>';
    }

    /** Escapes text and drops characters XML cannot carry, which would make Word reject the file. */
    private function xml(string $text): string
    {
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text, 'UTF-8'));

        return htmlspecialchars((string) $clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param  array{bold?: bool, italic?: bool, color?: string, size?: int, nowrap?: bool}  $o */
    private function run(string $text, array $o = []): string
    {
        $props = (empty($o['bold']) ? '' : '<w:b/><w:bCs/>')
            .(empty($o['italic']) ? '' : '<w:i/><w:iCs/>')
            .(isset($o['color']) ? "<w:color w:val=\"{$o['color']}\"/>" : '')
            .(isset($o['size']) ? "<w:sz w:val=\"{$o['size']}\"/><w:szCs w:val=\"{$o['size']}\"/>" : '');
        $pieces = empty($o['nowrap']) ? [$text] : explode('-', $text);
        $body = implode('<w:noBreakHyphen/>', array_map(fn (string $piece): string => '<w:t xml:space="preserve">'.$this->xml($piece).'</w:t>', $pieces));

        return '<w:r>'.($props === '' ? '' : "<w:rPr>{$props}</w:rPr>").$body.'</w:r>';
    }

    /** Template text with its values filled in, as Word runs. */
    private function t(string $text, array $extra = []): string
    {
        $out = '';
        foreach ($this->values->runs($text) as $run) {
            $out .= $this->run($run['text'], [...$extra, 'bold' => $run['bold'] || ! empty($extra['bold']), 'nowrap' => $run['nowrap']]);
        }

        return $out;
    }

    /** @param  array{style?: string, keepNext?: bool, num?: array{0: int, 1: int}, border?: string, tabs?: string, spacing?: string, jc?: ?string}  $o */
    private function para(string $content, array $o = []): string
    {
        $props = (isset($o['style']) ? "<w:pStyle w:val=\"{$o['style']}\"/>" : '')
            .(empty($o['keepNext']) ? '' : '<w:keepNext/>')
            .(isset($o['num']) ? "<w:numPr><w:ilvl w:val=\"{$o['num'][1]}\"/><w:numId w:val=\"{$o['num'][0]}\"/></w:numPr>" : '')
            .(isset($o['border']) ? "<w:pBdr>{$o['border']}</w:pBdr>" : '')
            .(isset($o['tabs']) ? "<w:tabs>{$o['tabs']}</w:tabs>" : '')
            .(isset($o['spacing']) ? "<w:spacing {$o['spacing']}/>" : '')
            .(empty($o['jc']) ? '' : "<w:jc w:val=\"{$o['jc']}\"/>");

        return '<w:p>'.($props === '' ? '' : "<w:pPr>{$props}</w:pPr>").$content.'</w:p>';
    }

    /** @param  array{fill?: string, top?: array{0: string, 1?: int}, bottom?: array{0: string, 1?: int}, vAlign?: string}  $o */
    private function cell(int $width, string $content, array $o = []): string
    {
        $borders = '';
        foreach (['top', 'bottom'] as $side) {
            if (isset($o[$side])) {
                $size = $o[$side][1] ?? 6;
                $borders .= "<w:{$side} w:val=\"single\" w:sz=\"{$size}\" w:space=\"0\" w:color=\"{$o[$side][0]}\"/>";
            }
        }

        return "<w:tc><w:tcPr><w:tcW w:w=\"{$width}\" w:type=\"dxa\"/>"
            .($borders === '' ? '' : "<w:tcBorders>{$borders}</w:tcBorders>")
            .(isset($o['fill']) ? "<w:shd w:val=\"clear\" w:color=\"auto\" w:fill=\"{$o['fill']}\"/>" : '')
            .(isset($o['vAlign']) ? "<w:vAlign w:val=\"{$o['vAlign']}\"/>" : '')
            ."</w:tcPr>{$content}</w:tc>";
    }

    /** @param  list<int>  $widths  @param  list<string>  $rows */
    private function table(array $widths, array $rows, int $margin = 100): string
    {
        $none = implode('', array_map(fn (string $side): string => "<w:{$side} w:val=\"nil\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']));
        $grid = implode('', array_map(fn (int $w): string => "<w:gridCol w:w=\"{$w}\"/>", $widths));
        $body = implode('', array_map(fn (string $cells): string => "<w:tr><w:trPr><w:cantSplit/></w:trPr>{$cells}</w:tr>", $rows));

        return '<w:tbl><w:tblPr><w:tblW w:w="'.array_sum($widths).'" w:type="dxa"/><w:tblBorders>'.$none.'</w:tblBorders><w:tblLayout w:type="fixed"/>'
            ."<w:tblCellMar><w:top w:w=\"40\" w:type=\"dxa\"/><w:left w:w=\"{$margin}\" w:type=\"dxa\"/><w:bottom w:w=\"40\" w:type=\"dxa\"/><w:right w:w=\"{$margin}\" w:type=\"dxa\"/></w:tblCellMar></w:tblPr>"
            ."<w:tblGrid>{$grid}</w:tblGrid>{$body}</w:tbl>";
    }

    private function spacer(bool $keepNext = false, int $size = 80): string
    {
        return $this->para('', ['keepNext' => $keepNext, 'spacing' => "w:before=\"0\" w:after=\"0\" w:line=\"{$size}\" w:lineRule=\"exact\""]);
    }

    /** @param  list<array<string, mixed>>  $blocks */
    private function body(array $blocks): string
    {
        $out = '';
        foreach ($blocks as $index => $b) {
            $keepGroup = isset($b['group']) && ($blocks[$index + 1]['group'] ?? null) === $b['group'];
            $out .= match ($b['type']) {
                'meta' => $this->para(
                    $this->run($b['rows'][0][0].' ', ['color' => self::MUTED]).$this->t($b['rows'][0][1])
                        .'<w:r><w:tab/></w:r>'.$this->run($b['rows'][1][0].' ', ['color' => self::MUTED]).$this->t($b['rows'][1][1]),
                    ['tabs' => '<w:tab w:val="right" w:pos="'.self::WIDTH.'"/>', 'spacing' => 'w:after="220"'],
                ),
                'address' => implode('', array_map(
                    fn (string $line, int $i): string => $this->para($this->t($line), ['spacing' => 'w:after="'.($i === count($b['lines']) - 1 ? 260 : 0).'"']),
                    $b['lines'], array_keys($b['lines']),
                )),
                'title' => $this->para($this->t($b['text']), ['style' => 'Title']).$this->para($this->t($b['sub']), ['style' => 'Subtitle']),
                'p' => $this->para($this->t($b['text']), ['keepNext' => $keepGroup]),
                'h' => $this->para($this->t($b['text']), ['style' => 'Heading1']),
                'clause' => $this->para($this->t($b['title']), ['style' => 'Heading2', 'num' => [1, 0]]),
                'sub' => $this->para($this->t($b['text']), ['style' => 'ClauseText', 'num' => [1, 1], 'keepNext' => ($blocks[$index + 1]['type'] ?? null) === 'bullets']),
                // List 3 is the same bullet, indented to sit under a numbered clause.
                'bullets' => implode('', array_map(fn (string $item): string => $this->para($this->t($item), ['style' => 'Bullet', 'num' => [empty($b['indent']) ? 2 : 3, 0]]), $b['items'])),
                // List 4 uses an empty box in place of the bullet, to be ticked by hand.
                'checklist' => implode('', array_map(fn (string $item): string => $this->para($this->t($item), ['style' => 'Bullet', 'num' => [4, 0]]), $b['items'])),
                'terms' => $this->terms($b['rows']),
                'pay' => $this->pay($b, $keepGroup),
                'signatures' => $this->signatures($b['parties'], $keepGroup),
                default => throw new InvalidArgumentException("Unknown letter block {$b['type']}."),
            };
        }

        return $out;
    }

    /** @param  list<array{0: string, 1: string}>  $rows */
    private function terms(array $rows): string
    {
        $widths = [2891, self::WIDTH - 2891];
        $out = [];
        foreach ($rows as $i => [$label, $value]) {
            $lines = ['bottom' => [self::LINE], ...($i === 0 ? ['top' => [self::LINE]] : [])];
            $keep = $i < count($rows) - 1;
            $out[] = $this->cell($widths[0], $this->para($this->run($label, ['bold' => true, 'color' => self::INK]), ['style' => 'TableText', 'keepNext' => $keep]), ['fill' => 'F3F7F6', ...$lines])
                .$this->cell($widths[1], $this->para($this->t($value), ['style' => 'TableText', 'keepNext' => $keep]), $lines);
        }

        return $this->table($widths, $out).$this->spacer(false, 160);
    }

    /** @param  array<string, mixed>  $b */
    private function pay(array $b, bool $keepGroup): string
    {
        $widths = [self::WIDTH - 2891, 2891];
        $cells = '';
        foreach ([$b['label'], $b['amount']] as $i => $text) {
            $cells .= $this->cell($widths[$i], $this->para(
                $this->t($text, ['bold' => true, 'color' => self::INK, 'size' => 23]),
                ['style' => 'TableText', 'keepNext' => $keepGroup, 'spacing' => 'w:before="80" w:after="80"', 'jc' => $i ? 'right' : null],
            ), ['fill' => 'E7F6E7', 'bottom' => [self::GREEN, 12]]);
        }

        return $this->table($widths, [$cells]).$this->spacer($keepGroup, 160);
    }

    /** @param  list<array<string, mixed>>  $parties */
    private function signatures(array $parties, bool $keepGroup): string
    {
        $widths = [4620, self::WIDTH - 9240, 4620];
        $columns = array_map(function (array $party) use ($widths, $keepGroup): string {
            $content = $this->para($this->t($party['heading'], ['bold' => true, 'color' => self::INK]), ['style' => 'TableText', 'keepNext' => true]);
            if (isset($party['intro'])) {
                $content .= $this->para($this->t($party['intro'], ['italic' => true, 'color' => self::MUTED, 'size' => 19]), ['style' => 'TableText', 'keepNext' => true]);
            }
            foreach ($party['fields'] as $i => [$label, $value]) {
                $filled = $value === '' ? '<w:r><w:rPr><w:u w:val="single" w:color="9AABAF"/></w:rPr><w:tab/></w:r>' : $this->t($value);
                $content .= $this->para($this->run($label, ['color' => self::MUTED]).'<w:r><w:tab/></w:r>'.$filled, [
                    'style' => 'TableText',
                    'keepNext' => $keepGroup || $i < count($party['fields']) - 1,
                    'tabs' => '<w:tab w:val="left" w:pos="1247"/><w:tab w:val="right" w:pos="'.($widths[0] - 120).'"/>',
                    'spacing' => 'w:before="'.($label === 'Signature' ? 300 : 100).'" w:after="0"',
                ]);
            }

            return $this->cell($widths[0], $content, ['top' => [self::INK, 12]]);
        }, $parties);

        $gap = $this->cell($widths[1], $this->para('', ['style' => 'TableText', 'keepNext' => $keepGroup]));

        return $this->table($widths, [implode($gap, $columns)], 0).$this->spacer($keepGroup, 200);
    }

    private function header(): string
    {
        $small = fn (string $text): string => $this->t($text, ['color' => self::MUTED, 'size' => 16]);
        $cx = 46 * 36000;
        $cy = (int) round($cx * 96 / 346);
        $drawing = "<w:r><w:drawing><wp:inline distT=\"0\" distB=\"0\" distL=\"0\" distR=\"0\"><wp:extent cx=\"{$cx}\" cy=\"{$cy}\"/><wp:docPr id=\"1\" name=\"DigiKon Solutions logo\" descr=\"DigiKon Solutions\"/><a:graphic><a:graphicData uri=\"http://schemas.openxmlformats.org/drawingml/2006/picture\"><pic:pic><pic:nvPicPr><pic:cNvPr id=\"1\" name=\"logo.jpg\"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed=\"rId1\"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>";

        $widths = [2900, self::WIDTH - 2900];
        $right = fn (string $content): string => $this->para($content, ['style' => 'HeaderText', 'jc' => 'right']);
        // Phone and email appear only when they have been supplied.
        $reach = implode('  ·  ', array_filter([$this->values->get('company.phone'), $this->values->get('company.email')]));
        $contact = $right($small('{{company.address}}'))
            .($reach === '' ? '' : $right($this->run($reach, ['color' => self::MUTED, 'size' => 16])))
            .$right($small('{{company.website}}'));
        $table = $this->table($widths, [
            $this->cell($widths[0], $this->para($drawing, ['style' => 'HeaderText']), ['bottom' => [self::GREEN, 18], 'vAlign' => 'bottom'])
                .$this->cell($widths[1], $contact, ['bottom' => [self::INK, 18], 'vAlign' => 'bottom']),
        ], 0);
        // A header must end with a paragraph after a table.
        return self::XML.'<w:hdr '.self::NS.'>'.$table.$this->para('', ['style' => 'HeaderText']).'</w:hdr>';
    }

    /** @param  array<string, mixed>  $template */
    private function footer(array $template): string
    {
        $small = ['color' => self::MUTED, 'size' => 16];
        $field = fn (string $name): string => "<w:fldSimple w:instr=\" {$name} \">".$this->run('1', $small).'</w:fldSimple>';
        $line = $this->para(
            $this->run('Confidential  ·  ', $small).$this->t($template['reference'], $small).'<w:r><w:tab/></w:r>'
                .$this->run('Page ', $small).$field('PAGE').$this->run(' of ', $small).$field('NUMPAGES'),
            [
                'style' => 'HeaderText',
                'border' => '<w:top w:val="single" w:sz="6" w:space="4" w:color="'.self::LINE.'"/>',
                'tabs' => '<w:tab w:val="right" w:pos="'.self::WIDTH.'"/>',
            ],
        );

        return self::XML.'<w:ftr '.self::NS.'>'.$line.'</w:ftr>';
    }

    private function styles(): string
    {
        $style = fn (string $id, string $name, string $pPr, string $rPr = '', string $next = 'Normal'): string => "<w:style w:type=\"paragraph\" w:styleId=\"{$id}\"><w:name w:val=\"{$name}\"/><w:basedOn w:val=\"Normal\"/><w:next w:val=\"{$next}\"/><w:qFormat/><w:pPr>{$pPr}</w:pPr><w:rPr>{$rPr}</w:rPr></w:style>";
        $size = fn (int $half): string => "<w:sz w:val=\"{$half}\"/><w:szCs w:val=\"{$half}\"/>";
        $bold = '<w:b/><w:bCs/>';
        $ink = '<w:color w:val="'.self::INK.'"/>';
        $styles = $style('Title', 'Title', '<w:keepNext/><w:spacing w:after="20" w:line="240" w:lineRule="auto"/>', '<w:rFonts w:ascii="Georgia" w:hAnsi="Georgia"/>'.$ink.$size(40))
            .$style('Subtitle', 'Subtitle', '<w:keepNext/><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="6" w:color="'.self::LINE.'"/></w:pBdr><w:spacing w:after="220"/>', '<w:color w:val="'.self::MUTED.'"/>')
            .$style('Heading1', 'heading 1', '<w:keepNext/><w:keepLines/><w:pBdr><w:left w:val="single" w:sz="24" w:space="7" w:color="'.self::GREEN.'"/></w:pBdr><w:spacing w:before="200" w:after="130"/><w:ind w:left="200"/><w:outlineLvl w:val="0"/>', $bold.$ink.$size(24))
            .$style('Heading2', 'heading 2', '<w:keepNext/><w:keepLines/><w:spacing w:before="180" w:after="90"/><w:outlineLvl w:val="1"/>', $bold.$ink.$size(22), 'ClauseText')
            .$style('ClauseText', 'Clause text', '<w:keepLines/><w:spacing w:after="90"/>')
            .$style('Bullet', 'Bullet text', '<w:keepLines/><w:spacing w:after="60"/>')
            .$style('TableText', 'Table text', '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>')
            .$style('HeaderText', 'Header and footer text', '<w:spacing w:after="0" w:line="240" w:lineRule="auto"/>', $size(16));

        return self::XML.'<w:styles '.self::NS.'><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:color w:val="22333A"/>'.$size(21).'<w:lang w:val="en-GB"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="130" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'.$styles.'</w:styles>';
    }

    private function numbering(): string
    {
        $level = fn (int $ilvl, string $format, string $text, int $indent, string $rPr = ''): string => "<w:lvl w:ilvl=\"{$ilvl}\"><w:start w:val=\"1\"/><w:numFmt w:val=\"{$format}\"/><w:lvlText w:val=\"{$text}\"/><w:lvlJc w:val=\"left\"/><w:pPr><w:ind w:left=\"{$indent}\" w:hanging=\"".($indent > 400 ? 520 : 280).'"/></w:pPr>'.($rPr === '' ? '' : "<w:rPr>{$rPr}</w:rPr>").'</w:lvl>';

        return self::XML.'<w:numbering '.self::NS.'><w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="multilevel"/>'
            .$level(0, 'decimal', '%1.', 520).$level(1, 'decimal', '%1.%2', 520, '<w:color w:val="'.self::MUTED.'"/>')
            .'</w:abstractNum><w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="singleLevel"/>'
            .$level(0, 'bullet', '•', 300, '<w:color w:val="4FAE55"/>')
            .'</w:abstractNum><w:abstractNum w:abstractNumId="2"><w:multiLevelType w:val="singleLevel"/>'
            .'<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="820" w:hanging="280"/></w:pPr><w:rPr><w:color w:val="4FAE55"/></w:rPr></w:lvl>'
            .'</w:abstractNum><w:abstractNum w:abstractNumId="3"><w:multiLevelType w:val="singleLevel"/>'
            .$level(0, 'bullet', '☐', 340, '<w:rFonts w:ascii="Segoe UI Symbol" w:hAnsi="Segoe UI Symbol"/>')
            .'</w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num><w:num w:numId="3"><w:abstractNumId w:val="2"/></w:num><w:num w:numId="4"><w:abstractNumId w:val="3"/></w:num></w:numbering>';
    }
}
