<?php

namespace GlpiPlugin\Chamados;

/**
 * Pré-visualização dos anexos dentro da ficha, sem baixar o arquivo. Mostra o CONTEÚDO (não o layout exato), com o que
 * o GLPI já traz (PhpSpreadsheet, zip, xml), sem LibreOffice nem serviço de fora:
 *  - planilhas (xlsx, xls, ods, csv): uma tabela por aba (até 300 linhas × 40 colunas por aba);
 *  - Word (docx) e OpenDocument (odt): parágrafos, títulos, negrito/itálico, listas e tabelas;
 *  - PowerPoint (pptx) e odp: o texto de cada slide;
 *  - texto (txt, log, json, xml, md, ini, sql, yml...): o texto (JSON formatado), até 512 KB;
 *  - e-mail (eml): remetente, destinatários, assunto, data e o corpo em texto;
 *  - zip: a lista dos arquivos de dentro.
 * Imagem e PDF o navegador mostra direto; áudio e vídeo tocam no próprio player (não passam por aqui).
 * Tudo sai como HTML montado aqui, com o texto escapado (nada do arquivo vira HTML ativo).
 */
class FilePreview
{
    public const MAX_BYTES = 15 * 1024 * 1024;
    private const MAX_ROWS = 300;
    private const MAX_COLS = 40;
    private const MAX_TEXT = 512 * 1024;

    public const SHEETS = ['xlsx', 'xlsm', 'xls', 'ods', 'csv'];
    public const WORDS = ['docx', 'docm', 'odt'];
    public const SLIDES = ['pptx', 'odp'];
    public const TEXTS = ['txt', 'log', 'json', 'xml', 'md', 'ini', 'conf', 'cfg', 'sql', 'yml', 'yaml', 'sh', 'ps1', 'bat', 'cmd', 'py', 'php', 'js', 'css', 'htm', 'html', 'tsv', 'nfo', 'properties'];
    public const MAILS = ['eml'];
    public const ARCHIVES = ['zip'];
    public const VIDEOS = ['mp4', 'webm', 'ogv', 'mov', 'm4v'];
    public const AUDIOS = ['mp3', 'wav', 'ogg', 'oga', 'm4a', 'aac', 'flac', 'opus'];

    /** Como a tela abre o arquivo: image, pdf, video, audio, doc (passa por aqui) ou '' (só baixar). */
    public static function kind(string $filename, string $mime = '', bool $isImage = false): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match (true) {
            $isImage || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'], true) => 'image',
            $ext === 'pdf' || $mime === 'application/pdf' => 'pdf',
            in_array($ext, self::VIDEOS, true) => 'video',
            in_array($ext, self::AUDIOS, true) => 'audio',
            in_array($ext, array_merge(self::SHEETS, self::WORDS, self::SLIDES, self::TEXTS, self::MAILS, self::ARCHIVES), true) => 'doc',
            default => '',
        };
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Texto em UTF-8 (arquivos antigos do Windows vêm em CP1252). */
    private static function utf8(string $s): string
    {
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        } elseif (str_starts_with($s, "\xFF\xFE") || str_starts_with($s, "\xFE\xFF")) {
            $s = (string) mb_convert_encoding($s, 'UTF-8', 'UTF-16');
        }
        return mb_check_encoding($s, 'UTF-8') ? $s : (string) mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    /**
     * Pré-visualização de um arquivo do disco.
     * @return array{ok:bool, kind:string, html:string, note:string}
     */
    public static function render(string $path, string $filename): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $fail = fn (string $why) => ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => $why];
        if (!is_file($path) || !is_readable($path)) {
            return $fail('O arquivo não foi encontrado no servidor.');
        }
        if (filesize($path) > self::MAX_BYTES) {
            return $fail('O arquivo é grande demais para pré-visualizar (' . \Toolbox::getSize((int) filesize($path)) . '). Use "Baixar".');
        }
        try {
            return match (true) {
                $ext === 'csv' || $ext === 'tsv' => self::csv($path),
                in_array($ext, self::SHEETS, true) => self::sheet($path),
                in_array($ext, ['docx', 'docm'], true) => self::docx($path),
                $ext === 'odt' => self::odt($path),
                $ext === 'pptx' => self::pptx($path),
                $ext === 'odp' => self::odp($path),
                in_array($ext, self::MAILS, true) => self::eml($path),
                in_array($ext, self::ARCHIVES, true) => self::zip($path),
                in_array($ext, self::TEXTS, true) => self::text($path, $ext),
                default => $fail('Este tipo de arquivo (.' . $ext . ') não tem pré-visualização. Use "Baixar".'),
            };
        } catch (\Throwable $e) {
            return $fail('Não foi possível ler o arquivo (ele pode estar protegido por senha ou corrompido). Use "Baixar".');
        }
    }

    private static function ok(string $kind, string $html, string $note = ''): array
    {
        return ['ok' => true, 'kind' => $kind, 'html' => $html, 'note' => $note];
    }

    // ------------------------------------------------------------------ planilhas

    /** Tabela HTML a partir de linhas (a primeira linha em destaque). */
    private static function table(array $rows, bool $head = true): string
    {
        if (!$rows) {
            return "<div class='ch-pvd-empty'>Planilha vazia.</div>";
        }
        $h = "<div class='ch-pvd-scroll'><table class='ch-pvd-table'>";
        foreach (array_values($rows) as $i => $r) {
            $tag = $head && $i === 0 ? 'th' : 'td';
            $h .= '<tr>' . implode('', array_map(fn ($c) => "<$tag>" . nl2br(self::e($c)) . "</$tag>", $r)) . '</tr>';
        }
        return $h . '</table></div>';
    }

    private static function sheet(string $path): array
    {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(false);
        $book = $reader->load($path);
        $tabs = '';
        $panes = '';
        $note = '';
        foreach ($book->getWorksheetIterator() as $n => $ws) {
            if ($n >= 12) {
                $note = 'Mostrando as 12 primeiras abas.';
                break;
            }
            $maxRow = min($ws->getHighestDataRow(), self::MAX_ROWS);
            $maxColIdx = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestDataColumn()), self::MAX_COLS);
            $range = 'A1:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, $maxColIdx)) . max(1, $maxRow);
            $rows = $ws->rangeToArray($range, '', true, true, false);
            // tira linhas e colunas vazias do fim
            while ($rows && !array_filter(end($rows), fn ($v) => $v !== '' && $v !== null)) {
                array_pop($rows);
            }
            $more = $ws->getHighestDataRow() > self::MAX_ROWS ? "<div class='ch-pvd-note'>Mostrando as " . self::MAX_ROWS . ' primeiras linhas de ' . $ws->getHighestDataRow() . '.</div>' : '';
            $tabs .= "<button type='button' class='ch-pvd-tab" . ($n === 0 ? ' on' : '') . "' data-ch-sheet='$n'>" . self::e($ws->getTitle()) . '</button>';
            $panes .= "<div class='ch-pvd-pane' data-ch-pane='$n'" . ($n === 0 ? '' : ' hidden') . '>' . self::table($rows) . $more . '</div>';
        }
        $book->disconnectWorksheets();
        return self::ok('sheet', ($tabs !== '' ? "<div class='ch-pvd-tabs'>$tabs</div>" : '') . $panes, $note);
    }

    private static function csv(string $path): array
    {
        $raw = self::utf8((string) file_get_contents($path, false, null, 0, self::MAX_TEXT * 4));
        $first = strtok($raw, "\n") ?: '';
        $counts = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t"), '|' => substr_count($first, '|')];
        arsort($counts);
        $sep = (string) array_key_first($counts);
        $rows = [];
        $h = fopen('php://memory', 'r+');
        fwrite($h, $raw);
        rewind($h);
        while (($r = fgetcsv($h, 0, $sep, '"', '\\')) !== false && count($rows) < self::MAX_ROWS) {
            $rows[] = array_slice($r, 0, self::MAX_COLS);
        }
        fclose($h);
        return self::ok('sheet', self::table($rows));
    }

    // ------------------------------------------------------------------ Word / OpenDocument

    private static function zipXml(string $path, string $entry): ?\DOMDocument
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        $xml = $zip->getFromName($entry);
        $zip->close();
        if ($xml === false) {
            return null;
        }
        $dom = new \DOMDocument();
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        return $dom;
    }

    private static function docx(string $path): array
    {
        $dom = self::zipXml($path, 'word/document.xml');
        if (!$dom) {
            return ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => 'Não encontrei o texto do documento. Use "Baixar".'];
        }
        $W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', $W);
        $para = function (\DOMElement $p) use ($xp): string {
            $out = '';
            foreach ($xp->query('.//w:r|.//w:hyperlink/w:r', $p) as $r) {
                if ($r->parentNode->localName === 'hyperlink' && $r->parentNode->parentNode !== $p) {
                    continue;
                }
                $txt = '';
                foreach ($r->childNodes as $c) {
                    $txt .= match ($c->localName) {
                        't' => $c->textContent,
                        'tab' => "\t",
                        'br', 'cr' => "\n",
                        default => '',
                    };
                }
                if ($txt === '') {
                    continue;
                }
                $t = nl2br(self::e($txt));
                if ($xp->query('w:rPr/w:b[not(@w:val="0") and not(@w:val="false")]', $r)->length) {
                    $t = "<b>$t</b>";
                }
                if ($xp->query('w:rPr/w:i[not(@w:val="0") and not(@w:val="false")]', $r)->length) {
                    $t = "<i>$t</i>";
                }
                if ($xp->query('w:rPr/w:u[not(@w:val="none")]', $r)->length) {
                    $t = "<u>$t</u>";
                }
                $out .= $t;
            }
            return $out;
        };
        $html = '';
        $n = 0;
        $body = $xp->query('/w:document/w:body')->item(0);
        foreach ($body ? $body->childNodes : [] as $node) {
            if (++$n > 4000) {
                $html .= "<div class='ch-pvd-note'>Documento longo: mostrando o começo.</div>";
                break;
            }
            if ($node->localName === 'p') {
                $style = strtolower((string) ($xp->query('w:pPr/w:pStyle/@w:val', $node)->item(0)?->nodeValue ?? ''));
                $list = $xp->query('w:pPr/w:numPr', $node)->length > 0;
                $txt = $para($node);
                if (trim(strip_tags($txt)) === '') {
                    $html .= "<div class='ch-pvd-gap'></div>";
                    continue;
                }
                if (preg_match('/^(heading|t[ií]tulo|title)\s*([1-6])?/u', $style, $m) || $style === 'title') {
                    $lvl = min(6, max(3, 2 + (int) ($m[2] ?? 1)));
                    $html .= "<h$lvl>$txt</h$lvl>";
                } elseif ($list) {
                    $html .= "<div class='ch-pvd-li'>• $txt</div>";
                } else {
                    $html .= "<p>$txt</p>";
                }
            } elseif ($node->localName === 'tbl') {
                $rows = [];
                foreach ($xp->query('w:tr', $node) as $tr) {
                    $cells = [];
                    foreach ($xp->query('w:tc', $tr) as $tc) {
                        $parts = [];
                        foreach ($xp->query('w:p', $tc) as $p) {
                            $parts[] = trim(strip_tags($para($p)));
                        }
                        $cells[] = html_entity_decode(implode("\n", array_filter($parts, 'strlen')), ENT_QUOTES, 'UTF-8');
                    }
                    $rows[] = $cells;
                }
                $html .= self::table($rows, false);
            }
        }
        return self::ok('doc', "<div class='ch-pvd-page'>" . ($html !== '' ? $html : "<div class='ch-pvd-empty'>Documento sem texto.</div>") . '</div>');
    }

    private static function odt(string $path): array
    {
        $dom = self::zipXml($path, 'content.xml');
        if (!$dom) {
            return ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => 'Não encontrei o texto do documento. Use "Baixar".'];
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
        $xp->registerNamespace('table', 'urn:oasis:names:tc:opendocument:xmlns:table:1.0');
        $xp->registerNamespace('office', 'urn:oasis:names:tc:opendocument:xmlns:office:1.0');
        $html = '';
        foreach ($xp->query('//office:text/*') as $node) {
            if ($node->localName === 'h') {
                $html .= '<h4>' . self::e($node->textContent) . '</h4>';
            } elseif ($node->localName === 'p') {
                $html .= trim($node->textContent) === '' ? "<div class='ch-pvd-gap'></div>" : '<p>' . self::e($node->textContent) . '</p>';
            } elseif ($node->localName === 'list') {
                foreach ($xp->query('.//text:p', $node) as $p) {
                    $html .= "<div class='ch-pvd-li'>• " . self::e($p->textContent) . '</div>';
                }
            } elseif ($node->localName === 'table') {
                $rows = [];
                foreach ($xp->query('.//table:table-row', $node) as $tr) {
                    $rows[] = array_map(fn ($c) => $c->textContent, iterator_to_array($xp->query('table:table-cell', $tr)));
                }
                $html .= self::table($rows, false);
            }
        }
        return self::ok('doc', "<div class='ch-pvd-page'>" . ($html !== '' ? $html : "<div class='ch-pvd-empty'>Documento sem texto.</div>") . '</div>');
    }

    // ------------------------------------------------------------------ apresentações

    private static function pptx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => 'Não consegui abrir a apresentação. Use "Baixar".'];
        }
        $slides = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                $slides[(int) $m[1]] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        ksort($slides);
        $html = '';
        foreach (array_slice($slides, 0, 200, true) as $n => $xml) {
            $dom = new \DOMDocument();
            $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
            $xp = new \DOMXPath($dom);
            $xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            $lines = [];
            foreach ($xp->query('//a:p') as $p) {
                $t = trim(implode('', array_map(fn ($x) => $x->textContent, iterator_to_array($xp->query('.//a:t', $p)))));
                if ($t !== '') {
                    $lines[] = $t;
                }
            }
            $html .= "<div class='ch-pvd-slide'><div class='ch-pvd-slide-n'>Slide $n</div>"
                . ($lines ? '<h4>' . self::e(array_shift($lines)) . '</h4>' . implode('', array_map(fn ($l) => '<p>' . self::e($l) . '</p>', $lines)) : "<div class='ch-pvd-empty'>Sem texto (só imagens).</div>")
                . '</div>';
        }
        return self::ok('slides', $html !== '' ? $html : "<div class='ch-pvd-empty'>Apresentação sem slides.</div>", count($slides) . ' slide' . (count($slides) === 1 ? '' : 's') . ' · só o texto (as imagens dos slides não aparecem)');
    }

    private static function odp(string $path): array
    {
        $dom = self::zipXml($path, 'content.xml');
        if (!$dom) {
            return ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => 'Não consegui abrir a apresentação. Use "Baixar".'];
        }
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('draw', 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0');
        $xp->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
        $html = '';
        foreach ($xp->query('//draw:page') as $n => $page) {
            $lines = array_values(array_filter(array_map(fn ($p) => trim($p->textContent), iterator_to_array($xp->query('.//text:p', $page))), 'strlen'));
            $html .= "<div class='ch-pvd-slide'><div class='ch-pvd-slide-n'>Slide " . ($n + 1) . '</div>'
                . ($lines ? '<h4>' . self::e(array_shift($lines)) . '</h4>' . implode('', array_map(fn ($l) => '<p>' . self::e($l) . '</p>', $lines)) : "<div class='ch-pvd-empty'>Sem texto.</div>") . '</div>';
        }
        return self::ok('slides', $html !== '' ? $html : "<div class='ch-pvd-empty'>Apresentação sem slides.</div>", 'só o texto dos slides');
    }

    // ------------------------------------------------------------------ texto, e-mail e zip

    private static function text(string $path, string $ext): array
    {
        $raw = (string) file_get_contents($path, false, null, 0, self::MAX_TEXT + 1);
        $cut = strlen($raw) > self::MAX_TEXT;
        $raw = self::utf8(substr($raw, 0, self::MAX_TEXT));
        if ($ext === 'json' && !$cut && ($j = json_decode($raw, true)) !== null) {
            $raw = (string) json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return self::ok('text', "<pre class='ch-pvd-pre'>" . self::e($raw) . '</pre>', $cut ? 'Arquivo longo: mostrando os primeiros 512 KB.' : '');
    }

    private static function decodePart(string $headers, string $body): string
    {
        if (preg_match('/content-transfer-encoding:\s*base64/i', $headers)) {
            $body = (string) base64_decode(preg_replace('/\s+/', '', $body));
        } elseif (preg_match('/content-transfer-encoding:\s*quoted-printable/i', $headers)) {
            $body = quoted_printable_decode($body);
        }
        if (preg_match('/charset="?([\w\-]+)"?/i', $headers, $m) && strtolower($m[1]) !== 'utf-8') {
            $conv = @mb_convert_encoding($body, 'UTF-8', $m[1]);
            $body = $conv !== false ? (string) $conv : $body;
        }
        return self::utf8($body);
    }

    private static function eml(string $path): array
    {
        $raw = str_replace("\r\n", "\n", (string) file_get_contents($path, false, null, 0, 5 * 1024 * 1024));
        [$head, $body] = array_pad(explode("\n\n", $raw, 2), 2, '');
        $unfold = preg_replace("/\n[ \t]+/", ' ', $head);
        $hdr = function (string $name) use ($unfold): string {
            if (!preg_match('/^' . preg_quote($name, '/') . ':\s*(.*)$/mi', (string) $unfold, $m)) {
                return '';
            }
            $v = trim($m[1]);
            return function_exists('iconv_mime_decode') ? (string) (@iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $v) : $v;
        };
        $text = '';
        $files = [];
        if (preg_match('/boundary="?([^";\n]+)"?/i', (string) $unfold, $m)) {
            $html = '';
            $walk = function (string $content, string $boundary) use (&$walk, &$text, &$html, &$files): void {
                foreach (explode('--' . $boundary, $content) as $part) {
                    [$ph, $pb] = array_pad(explode("\n\n", ltrim($part, "\n"), 2), 2, '');
                    $phu = preg_replace("/\n[ \t]+/", ' ', $ph);
                    if (preg_match('/boundary="?([^";\n]+)"?/i', (string) $phu, $mm)) {
                        $walk($pb, $mm[1]);
                    } elseif (preg_match('/filename="?([^";\n]+)"?/i', (string) $phu, $fm)) {
                        $files[] = trim($fm[1]);
                    } elseif ($text === '' && preg_match('/content-type:\s*text\/plain/i', (string) $phu)) {
                        $text = self::decodePart((string) $phu, $pb);
                    } elseif ($html === '' && preg_match('/content-type:\s*text\/html/i', (string) $phu)) {
                        $html = self::decodePart((string) $phu, $pb);
                    }
                }
            };
            $walk($body, trim($m[1]));
            if ($text === '' && $html !== '') {
                $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/tr)[^>]*>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
            }
        } else {
            $text = self::decodePart((string) $unfold, $body);
            if (preg_match('/content-type:\s*text\/html/i', (string) $unfold)) {
                $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/tr)[^>]*>/i', "\n", $text)), ENT_QUOTES, 'UTF-8'));
            }
        }
        $rows = '';
        foreach (['De' => 'From', 'Para' => 'To', 'Cópia' => 'Cc', 'Assunto' => 'Subject', 'Data' => 'Date'] as $label => $h) {
            if (($v = $hdr($h)) !== '') {
                $rows .= '<div><span>' . $label . '</span>' . self::e($v) . '</div>';
            }
        }
        return self::ok('mail', "<div class='ch-pvd-mail'>$rows" . ($files ? '<div><span>Anexos</span>' . self::e(implode(', ', $files)) . '</div>' : '') . '</div>'
            . "<pre class='ch-pvd-pre'>" . self::e(trim(preg_replace("/\n{3,}/", "\n\n", (string) $text))) . '</pre>');
    }

    private static function zip(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return ['ok' => false, 'kind' => 'none', 'html' => '', 'note' => 'Não consegui abrir o arquivo compactado. Use "Baixar".'];
        }
        $rows = [['Arquivo', 'Tamanho']];
        for ($i = 0; $i < min($zip->numFiles, 500); $i++) {
            $st = $zip->statIndex($i);
            if ($st && !str_ends_with($st['name'], '/')) {
                $rows[] = [$st['name'], \Toolbox::getSize((int) $st['size'])];
            }
        }
        $n = $zip->numFiles;
        $zip->close();
        return self::ok('sheet', self::table($rows), $n . ' ite' . ($n === 1 ? 'm' : 'ns') . ' dentro do arquivo compactado');
    }
}
