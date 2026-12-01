<?php

namespace GlpiPlugin\Chamados;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Exportação da lista do painel (mesmos filtros e a mesma ordem da tela, todos os chamados do filtro, não só a página):
 * Excel (.xlsx, pela PhpSpreadsheet que vem com o GLPI) e PDF executivo (ListPdf).
 */
class Export
{
    /** Dados da exportação: chamados na ordem do painel, colunas e o contexto carregado. */
    public static function data(array $f, bool $all): array
    {
        $rows = Tickets::rows($f);
        $ids = array_keys($rows);
        $actors = Tickets::actors($ids);
        $pendAll = Pending::current(array_keys(array_filter($rows, fn ($r) => (int) $r['status'] === 4)));
        $grouped = Tickets::ordered($f, $rows, $actors, $pendAll);
        $catalog = Columns::catalog();
        $keys = $all ? array_keys($catalog) : Columns::chosen();
        $ctx = Columns::load($rows, array_unique(array_merge($keys, ['pend'])), $actors);
        return ['rows' => $rows, 'grouped' => $grouped, 'keys' => $keys, 'catalog' => $catalog, 'ctx' => $ctx, 'truncated' => count($rows) >= Tickets::LIST_LIMIT];
    }

    /** Filtros aplicados, em texto: [[rótulo, valor], ...]. */
    public static function filterSummary(array $f): array
    {
        $opts = Tickets::filterOptions();
        $out = [['Situação', Tickets::STATUS_FILTER[$f['status']] ?? $f['status']]];
        if ($f['q'] !== '') {
            $out[] = ['Busca', $f['q']];
        }
        if ($f['priority']) {
            $out[] = ['Prioridade', Tickets::priority($f['priority'])[0]];
        }
        if ($f['type']) {
            $out[] = ['Tipo', Tickets::typeName($f['type'])];
        }
        if ($f['tech']) {
            $out[] = ['Técnico', $opts['techs'][$f['tech']] ?? Tickets::userName($f['tech'])];
        }
        if ($f['group']) {
            $out[] = ['Grupo', $opts['groups'][$f['group']] ?? ('#' . $f['group'])];
        }
        if ($f['cat']) {
            $out[] = ['Categoria', Tickets::categoryName($f['cat'])];
        }
        if ($f['pend']) {
            $out[] = ['Motivo de pendência', $f['pend'] < 0 ? Pending::NO_REASON[0] : Pending::label($f['pend'])[0]];
        }
        if (!empty($f['ent'])) {
            $out[] = ['Cliente / entidade', Tickets::entityName($f['ent']) . ' (e abaixo)'];
        }
        if (!empty($f['req'])) {
            $out[] = ['Requerente', Tickets::userName($f['req'])];
        }
        if (!empty($f['origin'])) {
            $out[] = ['Origem', (string) \Dropdown::getDropdownName('glpi_requesttypes', $f['origin'])];
        }
        if (!empty($f['loc'])) {
            $out[] = ['Localização', (string) \Dropdown::getDropdownName('glpi_locations', $f['loc'])];
        }
        $out[] = ['Agrupado por', Tickets::GROUPS[$f['by']] ?? $f['by']];
        if (($f['sort'] ?? 'urgent') !== 'urgent') {
            $out[] = ['Ordem', Tickets::SORTS[$f['sort']]];
        }
        return $out;
    }

    public static function filename(string $ext): string
    {
        return 'chamados-' . date('Ymd-Hi') . '.' . $ext;
    }

    /** Endereço completo da ficha (para o link no Excel). */
    public static function absUrl(int $id): string
    {
        global $CFG_GLPI;
        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/chamados/front/ficha.php?id=' . $id;
    }

    private static function argb(string $hex): string
    {
        return 'FF' . strtoupper(substr(str_pad(ltrim($hex, '#'), 6, '0'), 0, 6));
    }

    // ------------------------------------------------------------------ Excel

    private const NAVY = 'FF0F172A';
    private const MUTED = 'FF64748B';

    private static function tint(string $hex, float $k = 0.82): string
    {
        $h = str_pad(ltrim($hex, '#'), 6, '0');
        $c = array_map(fn ($i) => (int) round(hexdec(substr($h, $i, 2)) + (255 - hexdec(substr($h, $i, 2))) * $k), [0, 2, 4]);
        return 'FF' . strtoupper(sprintf('%02x%02x%02x', ...$c));
    }

    private static function col(int $i): string
    {
        return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
    }

    /**
     * Planilha .xlsx (bytes), pronta para ler e imprimir:
     * - "Chamados": título, filtros e período no topo; tabela do Excel (faixas, filtro e ordenação em cada coluna),
     *   datas como data de verdade, durações em horas (número), contagens como número, status e prioridade
     *   coloridos, prazo vencido em vermelho, link do número para a ficha, larguras ajustadas, cabeçalho fixo e
     *   impressão em paisagem numa página de largura com o cabeçalho repetido;
     * - "Resumo": totais por status, prioridade, mês de abertura, cliente/entidade, técnico e agrupamento.
     */
    public static function xlsx(array $f, bool $all, string $author): string
    {
        $d = self::data($f, $all);
        $book = new Spreadsheet();
        $book->getProperties()->setCreator($author)->setTitle('Relatório de Chamados')->setCompany('Oakmont Group')->setDescription('Central de Chamados');
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sh = $book->getActiveSheet();
        $sh->setTitle('Chamados');
        $sh->setShowGridlines(false);

        // colunas: [rótulo, chave, tipo] (tipo: id, title, group, date, hours, num, text, long)
        $defs = [['Nº', '', 'id'], ['Título', '', 'title'], ['Grupo (' . (Tickets::GROUPS[$f['by']] ?? 'agrupamento') . ')', '', 'group']];
        foreach ($d['keys'] as $k) {
            $type = match (true) {
                in_array($k, ['date', 'date_mod', 'takeinto', 'solvedate', 'closedate', 'due', 'tto'], true) => 'date',
                in_array($k, ['waiting', 'solve_delay', 'actiontime'], true) => 'hours',
                in_array($k, ['n_fu', 'n_task', 'n_doc', 'satisfaction'], true) => 'num',
                (float) $d['catalog'][$k][2][1] >= 2 => 'long',
                default => 'text',
            };
            $defs[] = [$d['catalog'][$k][0] . ($type === 'hours' ? ' (h)' : ''), $k, $type];
        }
        $n = count($defs);
        $last = self::col($n);

        // topo
        $sh->setCellValue('A1', 'Relatório de Chamados');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setARGB(self::NAVY);
        $sh->getRowDimension(1)->setRowHeight(26);
        $sh->setCellValue('A2', 'Oakmont Group · Central de Chamados · gerado em ' . date('d/m/Y H:i') . ' por ' . $author . ' · ' . count($d['rows']) . ' chamados · Confidencial');
        $filters = self::filterSummary($f);
        if (($pt = Tickets::periodText($f)) !== '') {
            array_splice($filters, 1, 0, [['Período', $pt]]);
        }
        $sh->setCellValue('A3', implode('   ·   ', array_map(fn ($x) => $x[0] . ': ' . $x[1], $filters)));
        $sh->getStyle('A2:A3')->getFont()->setSize(9)->getColor()->setARGB(self::MUTED);
        if ($d['truncated']) {
            $sh->setCellValue('A4', 'Atenção: limite de ' . Tickets::LIST_LIMIT . ' chamados. Refine os filtros ou o período para extrair o restante.');
            $sh->getStyle('A4')->getFont()->setBold(true)->setSize(9)->getColor()->setARGB('FFDC2626');
        }
        $H = 5;
        foreach ($defs as $i => [$label]) {
            $sh->setCellValue(self::col($i + 1) . $H, $label);
        }
        $sh->getStyle("A$H:$last$H")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::NAVY]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sh->getRowDimension($H)->setRowHeight(30);

        // dados
        $widths = array_map(fn ($x) => mb_strlen($x[0]) + 2, $defs);
        $r = $H + 1;
        foreach ($d['grouped'] as $g) {
            foreach ($g['ids'] as $id) {
                $t = $d['rows'][$id];
                foreach ($defs as $i => [$label, $k, $type]) {
                    $cell = self::col($i + 1) . $r;
                    $st = $sh->getStyle($cell);
                    $txt = null;
                    switch ($type) {
                        case 'id':
                            $sh->setCellValueExplicit($cell, $id, DataType::TYPE_NUMERIC);
                            $sh->getCell($cell)->getHyperlink()->setUrl(self::absUrl($id))->setTooltip('Abrir a ficha do chamado');
                            $st->getFont()->setUnderline(true)->setBold(true)->getColor()->setARGB('FF2563EB');
                            $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                            break;
                        case 'title':
                            $txt = (string) $t['name'];
                            $st->getFont()->setBold(true);
                            break;
                        case 'group':
                            $txt = (string) $g['title'];
                            $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::tint($g['color'], 0.85));
                            break;
                        case 'date':
                            $raw = Columns::rawDate($k, $t);
                            if ($raw) {
                                $sh->setCellValue($cell, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime($raw)));
                                $st->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
                                $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                                $widths[$i] = max($widths[$i], 17);
                            }
                            break;
                        case 'hours':
                            $h = Columns::hours($k, $t);
                            if ($h !== null) {
                                $sh->setCellValueExplicit($cell, $h, DataType::TYPE_NUMERIC);
                                $st->getNumberFormat()->setFormatCode('#,##0.0');
                            }
                            break;
                        case 'num':
                            $v = Columns::number($k, $t, $d['ctx']);
                            if ($v !== null) {
                                $sh->setCellValueExplicit($cell, $v, DataType::TYPE_NUMERIC);
                                $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                            }
                            break;
                        default:
                            $txt = Columns::text($k, $t, $d['ctx'], true);
                    }
                    if ($txt !== null && $txt !== '') {
                        $sh->setCellValueExplicit($cell, $txt, DataType::TYPE_STRING);
                        $widths[$i] = max($widths[$i], min(60, mb_strlen($txt) + 2));
                    }
                    // cores
                    $color = match ($k) {
                        'status' => (int) $t['status'] === 4 && isset($d['ctx']['pend'][$id]) ? Pending::label((int) $d['ctx']['pend'][$id]['reasons_id'])[1] : Tickets::status((int) $t['status'])[1],
                        'priority' => Tickets::priority((int) $t['priority'])[1],
                        'due', 'sla' => Tickets::isLate($t) ? '#dc2626' : '',
                        'tto' => Columns::ttoLate($t) ? '#dc2626' : '',
                        default => '',
                    };
                    if ($color !== '') {
                        $st->getFont()->setBold(true)->getColor()->setARGB(self::argb($color));
                        $st->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::tint($color, 0.86));
                    }
                }
                $r++;
            }
        }
        $lastRow = max($H + 1, $r - 1);
        if ($r === $H + 1) {
            $sh->setCellValue('A' . ($H + 1), 'Nenhum chamado com esses filtros.');
        }
        // tabela do Excel: faixas alternadas, filtro e ordenação nos cabeçalhos
        if ($r > $H + 1) {
            $table = new \PhpOffice\PhpSpreadsheet\Worksheet\Table("A$H:$last$lastRow", 'Chamados');
            $style = new \PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle();
            $style->setTheme(\PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle::TABLE_STYLE_LIGHT1)->setShowRowStripes(true);
            $table->setStyle($style);
            $sh->addTable($table);
        }
        // larguras, quebra de linha e alinhamento
        foreach ($defs as $i => [, , $type]) {
            $c = self::col($i + 1);
            $w = match ($type) {
                'id' => 8,
                'title' => min(55, max(30, $widths[$i])),
                'long' => 50,
                'num', 'hours' => max(11, $widths[$i]),
                default => min(32, max(11, $widths[$i])),
            };
            $sh->getColumnDimension($c)->setWidth($w);
            if (in_array($type, ['title', 'long', 'text', 'group'], true)) {
                $sh->getStyle("{$c}" . ($H + 1) . ":$c$lastRow")->getAlignment()->setWrapText(true);
            }
        }
        $sh->getStyle('A' . ($H + 1) . ":$last$lastRow")->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
        $sh->getStyle("A$H:$last$lastRow")->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)->getColor()->setARGB('FFE2E8F0');
        $sh->freezePane('C' . ($H + 1));
        $sh->setSelectedCell('A' . ($H + 1));
        // impressão
        $ps = $sh->getPageSetup();
        $ps->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd($H, $H);
        $sh->getPageMargins()->setLeft(0.3)->setRight(0.3)->setTop(0.5)->setBottom(0.5);
        $sh->getHeaderFooter()->setOddHeader('&L&"-,Bold"Relatório de Chamados&R&D')->setOddFooter('&LOakmont Group · Confidencial&RPágina &P de &N');

        self::summarySheet($book, $d, $filters, $author);
        $book->setActiveSheetIndex(0);

        $tmp = tempnam(GLPI_TMP_DIR, 'chx');
        (new Xlsx($book))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $book->disconnectWorksheets();
        return $bytes;
    }

    /** Aba "Resumo": blocos de totais lado a lado, cada um com título, quantidade e %. */
    private static function summarySheet(Spreadsheet $book, array $d, array $filters, string $author): void
    {
        $sh = $book->createSheet();
        $sh->setTitle('Resumo');
        $sh->setShowGridlines(false);
        $sh->setCellValue('A1', 'Resumo dos chamados');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setARGB(self::NAVY);
        $sh->setCellValue('A2', 'Gerado em ' . date('d/m/Y H:i') . ' por ' . $author . ' · ' . count($d['rows']) . ' chamados');
        $sh->getStyle('A2')->getFont()->setSize(9)->getColor()->setARGB(self::MUTED);
        $row = 4;
        foreach ($filters as [$k, $v]) {
            $sh->setCellValue("A$row", $k);
            $sh->setCellValue("B$row", $v);
            $sh->getStyle("A$row")->getFont()->setBold(true);
            $row++;
        }
        $total = max(1, count($d['rows']));
        $blocks = [];
        $add = function (string $title, array $counts, array $colors = []) use (&$blocks) {
            $blocks[] = [$title, $counts, $colors];
        };
        $st = $pr = $mo = $en = $te = $late = [];
        $stc = $prc = [];
        foreach ($d['rows'] as $id => $t) {
            [$sl, $sc] = Tickets::status((int) $t['status']);
            $st[$sl] = ($st[$sl] ?? 0) + 1;
            $stc[$sl] = $sc;
            [$pl, $pc] = Tickets::priority((int) $t['priority']);
            $pr[(int) $t['priority']] = ($pr[(int) $t['priority']] ?? 0) + 1;
            $prc[$pl] = $pc;
            $m = substr((string) $t['date'], 0, 7);
            $mo[$m] = ($mo[$m] ?? 0) + 1;
            $en[Tickets::entityName((int) $t['entities_id'])] = ($en[Tickets::entityName((int) $t['entities_id'])] ?? 0) + 1;
            $tn = Tickets::firstActor($d['ctx']['actors'][$id] ?? [], 'tech') ?: 'Sem técnico';
            $te[$tn] = ($te[$tn] ?? 0) + 1;
            if (Tickets::isOpen($t) && Tickets::isLate($t)) {
                $late[$m] = ($late[$m] ?? 0) + 1;
            }
        }
        $order = array_flip(array_map(fn ($x) => $x[0], Tickets::STATUS));
        uksort($st, fn ($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
        krsort($pr);
        $prNamed = [];
        foreach ($pr as $p => $c) {
            $prNamed[Tickets::priority($p)[0]] = $c;
        }
        krsort($mo);
        $moNamed = [];
        foreach ($mo as $m => $c) {
            $moNamed[Tickets::monthName($m)] = $c;
        }
        arsort($en);
        arsort($te);
        $add('Por status', $st, $stc);
        $add('Por prioridade', $prNamed, $prc);
        $add('Por mês de abertura', $moNamed);
        $add('Por cliente / entidade', array_slice($en, 0, 25, true));
        $add('Por técnico', array_slice($te, 0, 25, true));
        $grp = [];
        $gc = [];
        foreach ($d['grouped'] as $g) {
            $grp[$g['title']] = count($g['ids']);
            $gc[$g['title']] = $g['color'];
        }
        $add('Pelo agrupamento da tela', $grp, $gc);

        // dois blocos por linha: colunas A–C e E–G
        $top = $row + 1;
        $y = [$top, $top];
        foreach ($blocks as $bi => [$title, $counts, $colors]) {
            $side = $bi % 2;
            $c0 = $side ? 5 : 1;
            $r0 = $y[$side];
            [$a, $b, $c] = [self::col($c0), self::col($c0 + 1), self::col($c0 + 2)];
            $sh->setCellValue("$a$r0", $title);
            $sh->getStyle("$a$r0")->getFont()->setBold(true)->setSize(12)->getColor()->setARGB(self::NAVY);
            $h = $r0 + 1;
            $sh->fromArray(['', 'Chamados', '%'], null, "$a$h");
            $sh->getStyle("$a$h:$c$h")->applyFromArray(['font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => self::NAVY]]]);
            $rr = $h + 1;
            foreach ($counts as $label => $cnt) {
                $sh->setCellValueExplicit("$a$rr", (string) $label, DataType::TYPE_STRING);
                $sh->setCellValueExplicit("$b$rr", $cnt, DataType::TYPE_NUMERIC);
                $sh->setCellValue("$c$rr", $cnt / $total);
                $sh->getStyle("$c$rr")->getNumberFormat()->setFormatCode('0.0%');
                if (!empty($colors[$label])) {
                    $sh->getStyle("$a$rr")->getFont()->setBold(true)->getColor()->setARGB(self::argb($colors[$label]));
                    $sh->getStyle("$a$rr")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::tint($colors[$label], 0.88));
                }
                $rr++;
            }
            $sh->setCellValue("$a$rr", 'Total');
            $sh->setCellValue("$b$rr", "=SUM($b" . ($h + 1) . ":$b" . ($rr - 1) . ')');
            $sh->getStyle("$a$rr:$c$rr")->getFont()->setBold(true);
            $sh->getStyle("$a$rr:$c$rr")->getBorders()->getTop()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            $sh->getStyle("$a$h:$c$rr")->getBorders()->getOutline()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)->getColor()->setARGB('FFCBD5E1');
            $y[$side] = $rr + 3;
        }
        foreach (['A' => 30, 'B' => 11, 'C' => 9, 'D' => 4, 'E' => 30, 'F' => 11, 'G' => 9] as $c => $w) {
            $sh->getColumnDimension($c)->setWidth($w);
        }
        $sh->getStyle('B4:B' . ($top - 1))->getAlignment()->setWrapText(false);
        $sh->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
    }

    /** PDF executivo da lista (bytes). */
    public static function pdf(array $f, bool $all, string $author): string
    {
        $filters = self::filterSummary($f);
        if (($pt = Tickets::periodText($f)) !== '') {
            array_splice($filters, 1, 0, [['Período', $pt]]);
        }
        return ListPdf::build(self::data($f, $all), $filters, $f, $author);
    }
}
