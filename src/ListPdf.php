<?php

namespace GlpiPlugin\Chamados;

/** Faixa do topo (logo da OAK em todas as páginas) e rodapé do PDF da lista, em paisagem. */
class ListPdfDoc extends \TCPDF
{
    public ?string $logoData = null;
    public float $logoRatio = 1.55;
    public string $footerText = '';
    public string $headerRight = '';

    public function Header()
    {
        if ($this->PageNo() === 1) {
            return;
        }
        $this->SetFillColor(...TicketPdf::NAVY);
        $this->Rect(0, 0, 297, 16, 'F');
        $this->SetFillColor(...TicketPdf::BLUE);
        $this->Rect(0, 16, 297, 0.8, 'F');
        if ($this->logoData !== null) {
            $h = 12;
            $this->Image('@' . $this->logoData, 10, 2, $h * $this->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 10);
        $this->SetXY(34, 3.8);
        $this->Cell(90, 5, 'OAKMONT GROUP', 0, 0, 'L');
        $this->SetFont('helvetica', '', 7.5);
        $this->SetTextColor(148, 163, 184);
        $this->SetXY(34, 9);
        $this->Cell(90, 4, 'Relatório de chamados', 0, 0, 'L');
        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(203, 213, 225);
        $this->SetXY(140, 6.5);
        $this->Cell(147, 4, $this->headerRight, 0, 0, 'R');
    }

    public function Footer()
    {
        if ($this->PageNo() === 1) {
            return;
        }
        $this->SetDrawColor(...TicketPdf::LINE);
        $this->SetLineWidth(0.2);
        $this->Line(10, 200, 287, 200);
        $this->SetY(-9);
        $this->SetFont('helvetica', '', 7);
        $this->SetTextColor(...TicketPdf::MUTED);
        $this->SetX(10);
        $this->Cell(240, 4, $this->footerText, 0, 0, 'L');
        $this->Cell(37, 4, 'Página ' . $this->getAliasNumPage() . ' de ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}

/**
 * PDF executivo da lista do painel (padrão OAK, A4 paisagem): capa com os números, resumo (por status, prioridade e
 * pelo agrupamento escolhido, mais os filtros usados) e a lista com as colunas escolhidas, em grupos como na tela.
 */
class ListPdf
{
    private const L = 10;
    private const W = 277;
    private const BOTTOM = 196;

    private ListPdfDoc $p;

    public static function build(array $d, array $filters, array $f, string $author): string
    {
        return (new self($d, $filters, $f, $author))->render();
    }

    private function __construct(private array $d, private array $filters, private array $f, private string $author)
    {
        $this->p = new ListPdfDoc('L', 'mm', 'A4', true, 'UTF-8');
        $file = dirname(__DIR__) . '/public/img/oak-tree.png';
        if (is_file($file) && ($bytes = @file_get_contents($file)) && ($info = @getimagesizefromstring($bytes))) {
            $this->p->logoData = $bytes;
            $this->p->logoRatio = $info[0] / max(1, $info[1]);
        }
    }

    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        return strlen($h) >= 6 ? [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))] : TicketPdf::MUTED;
    }

    /** Cor clara (mistura com branco) para fundos. */
    private static function tint(string $hex, float $k = 0.85): array
    {
        return array_map(fn ($c) => (int) round($c + (255 - $c) * $k), self::rgb($hex));
    }

    private function txt(float $x, float $y, float $w, string $text, float $size = 9, bool $bold = false, array $color = TicketPdf::NAVY, string $align = 'L'): void
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $text = TicketPdf::t($text);
        if ($p->GetStringWidth($text) > $w) {
            while (mb_strlen($text) > 1 && $p->GetStringWidth(rtrim($text) . '...') > $w) {
                $text = mb_substr($text, 0, -1);
            }
            $text = rtrim($text, ' ,;:-') . '...';
        }
        $p->SetTextColor(...$color);
        $p->SetXY($x, $y);
        $p->Cell($w, $size * 0.45, $text, 0, 0, $align);
    }

    private function section(string $n, string $title): void
    {
        $p = $this->p;
        $y = $p->GetY() + 2;
        $p->SetFillColor(...TicketPdf::BLUE);
        $p->Rect(self::L, $y, 1.4, 7, 'F');
        $this->txt(self::L + 4, $y + 0.8, 200, "$n. $title", 13, true);
        $p->SetY($y + 11);
    }

    // ------------------------------------------------------------------ montagem

    private function render(): string
    {
        $p = $this->p;
        $p->SetCreator('Central de Chamados');
        $p->SetAuthor(TicketPdf::t($this->author));
        $p->SetTitle('Relatório de chamados');
        $p->SetMargins(self::L, 22, self::L);
        $p->SetAutoPageBreak(false);
        $p->setFontSubsetting(true);
        $p->footerText = TicketPdf::t('Oakmont Group · Central de Chamados · gerado em ' . date('d/m/Y H:i') . ' por ' . $this->author . ' · Confidencial');
        $p->headerRight = TicketPdf::t(count($this->d['rows']) . ' chamados · ' . ($this->filters[0][1] ?? ''));
        $this->cover();
        $p->AddPage();
        $p->SetY(22);
        $this->summary();
        if ($p->GetY() > self::BOTTOM - 45) {
            $p->AddPage();
            $p->SetY(22);
        } else {
            $p->SetY($p->GetY() + 6);
        }
        $this->section('2', 'Chamados');
        $this->table();
        return $p->Output('chamados.pdf', 'S');
    }

    private function counts(): array
    {
        $rows = $this->d['rows'];
        $c = ['total' => count($rows), 'open' => 0, 'late' => 0, 'pend' => 0, 'notech' => 0, 'status' => [], 'prio' => []];
        foreach ($rows as $id => $t) {
            $open = Tickets::isOpen($t);
            $c['open'] += $open ? 1 : 0;
            $c['late'] += $open && Tickets::isLate($t) ? 1 : 0;
            $c['pend'] += (int) $t['status'] === 4 ? 1 : 0;
            $a = $this->d['ctx']['actors'][$id] ?? [];
            $c['notech'] += $open && empty($a['tech']) && empty($a['techg']) ? 1 : 0;
            $c['status'][(int) $t['status']] = ($c['status'][(int) $t['status']] ?? 0) + 1;
            $c['prio'][(int) $t['priority']] = ($c['prio'][(int) $t['priority']] ?? 0) + 1;
        }
        ksort($c['status']);
        krsort($c['prio']);
        return $c;
    }

    private function cover(): void
    {
        $p = $this->p;
        $p->AddPage();
        $p->SetFillColor(...TicketPdf::NAVY);
        $p->Rect(0, 0, 297, 210, 'F');
        $p->SetFillColor(...TicketPdf::BLUE);
        $p->Rect(0, 0, 297, 3, 'F');
        if ($p->logoData !== null) {
            $h = 40;
            $p->Image('@' . $p->logoData, 148.5 - $h * $p->logoRatio / 2, 20, $h * $p->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->txt(0, 66, 297, 'OAKMONT GROUP', 11, true, [148, 163, 184], 'C');
        $p->SetDrawColor(...TicketPdf::BLUE);
        $p->SetLineWidth(0.6);
        $p->Line(123, 74, 174, 74);
        $this->txt(10, 80, 277, 'Relatório de Chamados', 24, true, [255, 255, 255], 'C');
        $line = implode(' · ', array_map(fn ($x) => $x[0] . ': ' . $x[1], $this->filters));
        $this->txt(20, 94, 257, $line, 10, false, [203, 213, 225], 'C');

        $c = $this->counts();
        $tiles = [['Chamados', $c['total'], '#0ea5e9'], ['Em aberto', $c['open'], '#3b82f6'], ['Atrasados (SLA)', $c['late'], '#ef4444'], ['Pendentes', $c['pend'], '#f59e0b'], ['Sem técnico', $c['notech'], '#a855f7']];
        $w = 46;
        $gap = 6;
        $x = (297 - (count($tiles) * $w + (count($tiles) - 1) * $gap)) / 2;
        foreach ($tiles as [$label, $n, $color]) {
            $p->SetFillColor(30, 41, 59);
            $p->RoundedRect($x, 110, $w, 30, 2.5, '1111', 'F');
            $p->SetFillColor(...self::rgb($color));
            $p->Rect($x, 110, 1.6, 30, 'F');
            $this->txt($x + 5, 115, $w - 8, mb_strtoupper($label), 7.5, true, [148, 163, 184]);
            $this->txt($x + 5, 122, $w - 8, (string) $n, 22, true, [255, 255, 255]);
            $x += $w + $gap;
        }
        if ($this->d['truncated']) {
            $this->txt(20, 150, 257, 'Limite de ' . Tickets::LIST_LIMIT . ' chamados (os atualizados mais recentemente). Refine os filtros para o restante.', 9, false, [253, 186, 116], 'C');
        }
        $this->txt(10, 176, 277, 'Gerado em ' . date('d/m/Y H:i') . ' por ' . $this->author, 9, false, [148, 163, 184], 'C');
        $this->txt(10, 194, 277, 'Documento confidencial · Central de Chamados · Oakmont Group', 8, false, [100, 116, 139], 'C');
    }

    /** Barras horizontais: [[rótulo, n, cor], ...] numa caixa. */
    private function bars(float $x, float $y, float $w, string $title, array $items): float
    {
        $this->txt($x, $y, $w, $title, 9.5, true);
        $y += 7;
        $max = max(1, ...array_map(fn ($i) => $i[1], $items ?: [['', 1, '']]));
        foreach (array_slice($items, 0, 12) as [$label, $n, $color]) {
            $this->txt($x, $y, 44, $label, 8, false, TicketPdf::MUTED);
            $bw = ($w - 58) * $n / $max;
            $this->p->SetFillColor(...TicketPdf::LIGHT);
            $this->p->Rect($x + 46, $y + 0.4, $w - 58, 3.6, 'F');
            $this->p->SetFillColor(...self::rgb($color));
            $this->p->Rect($x + 46, $y + 0.4, max(0.6, $bw), 3.6, 'F');
            $this->txt($x + $w - 10, $y, 10, (string) $n, 8, true, TicketPdf::NAVY, 'R');
            $y += 6;
        }
        return $y;
    }

    private function summary(): void
    {
        $this->section('1', 'Resumo');
        $c = $this->counts();
        $y0 = $this->p->GetY();
        $st = [];
        foreach ($c['status'] as $s => $n) {
            [$l, $col] = Tickets::status($s);
            $st[] = [$l, $n, $col];
        }
        $pr = [];
        foreach ($c['prio'] as $s => $n) {
            [$l, $col] = Tickets::priority($s);
            $pr[] = [$l, $n, $col];
        }
        $gr = [];
        foreach ($this->d['grouped'] as $g) {
            $gr[] = [$g['title'], count($g['ids']), $g['color']];
        }
        $y1 = $this->bars(self::L, $y0, 88, 'Por status', $st);
        $y2 = $this->bars(self::L + 95, $y0, 88, 'Por prioridade', $pr);
        $y3 = $this->f['by'] === 'status' ? $y0 : $this->bars(self::L + 190, $y0, 87, 'Por ' . mb_strtolower(Tickets::GROUPS[$this->f['by']] ?? 'grupo'), $gr);
        $y = max($y1, $y2, $y3) + 6;

        $this->txt(self::L, $y, 200, 'Filtros e colunas', 9.5, true);
        $y += 7;
        $pairs = $this->filters;
        $pairs[] = ['Colunas', implode(', ', array_map(fn ($k) => $this->d['catalog'][$k][0], $this->d['keys']))];
        foreach ($pairs as [$k, $v]) {
            $this->txt(self::L, $y, 45, $k, 8.5, false, TicketPdf::MUTED);
            $this->p->SetFont('helvetica', '', 8.5);
            $this->p->SetTextColor(...TicketPdf::NAVY);
            $this->p->SetXY(self::L + 46, $y - 0.6);
            $this->p->MultiCell(self::W - 46, 4.2, TicketPdf::t($v), 0, 'L', false, 1, '', '', true, 0, false, true, 13, 'T');
            $y = max($y + 5.5, $this->p->GetY() + 1.2);
        }
    }

    // ------------------------------------------------------------------ tabela

    private array $cols = [];
    private float $fs = 7;

    private function header(): void
    {
        $p = $this->p;
        $y = $p->GetY();
        $p->SetFillColor(...TicketPdf::NAVY);
        $hf = $this->fs - 0.7;
        $p->SetFont('helvetica', 'B', $hf);
        $lh = $p->getStringHeight(50, 'Xg');
        $hh = 2 * $lh + 2.4;
        $p->Rect(self::L, $y, self::W, $hh, 'F');
        $x = self::L;
        foreach ($this->cols as [$label, $w]) {
            $p->SetFont('helvetica', 'B', $hf);
            $p->SetTextColor(255, 255, 255);
            $p->SetXY($x + 0.8, $y + 1.2);
            $p->MultiCell($w - 1.6, $lh, $this->fit(TicketPdf::t($label), $w - 1.6, 2), 0, 'L', false, 0);
            $x += $w;
        }
        $p->SetY($y + $hh);
    }

    /**
     * Quebra o texto em linhas que cabem na largura $w (na fonte atual), no máximo $max; a última ganha reticências
     * se sobrar texto. A quebra é feita aqui, palavra por palavra, porque a estimativa do TCPDF (getNumLines) erra
     * e a linha a mais invadia a de baixo. Devolve o texto com "\n" entre as linhas.
     */
    private function fit(string $txt, float $w, int $max): string
    {
        $p = $this->p;
        $avail = $w - 0.2;   // a tabela desenha sem padding interno (setCellPaddings(0...)), só a margem de 0,8 mm de cada lado
        $width = fn (string $s) => $p->GetStringWidth($s);
        $lines = [];
        $cur = '';
        $words = preg_split('/\s+/u', trim($txt)) ?: [];
        $cut = false;
        foreach ($words as $wi => $word) {
            $try = $cur === '' ? $word : "$cur $word";
            if ($width($try) <= $avail) {
                $cur = $try;
                continue;
            }
            if ($cur !== '') {
                $lines[] = $cur;
                $cur = '';
            }
            // palavra maior que a coluna: quebra por caracteres
            while ($width($word) > $avail && mb_strlen($word) > 1) {
                $n = mb_strlen($word);
                while ($n > 1 && $width(mb_substr($word, 0, $n)) > $avail) {
                    $n--;
                }
                $lines[] = mb_substr($word, 0, $n);
                $word = mb_substr($word, $n);
                if (count($lines) >= $max) {
                    break;
                }
            }
            $cur = $word;
            if (count($lines) >= $max) {
                $cut = true;
                break;
            }
        }
        if ($cur !== '' && count($lines) < $max) {
            $lines[] = $cur;
        } elseif ($cur !== '') {
            $cut = true;
        }
        if (count($lines) > $max) {
            $lines = array_slice($lines, 0, $max);
            $cut = true;
        }
        if ($cut && $lines) {
            $last = rtrim(array_pop($lines), ' ,;:-');
            while ($last !== '' && $width($last . '...') > $avail) {
                $last = rtrim(mb_substr($last, 0, -1));
            }
            $lines[] = $last . '...';
        }
        return implode("\n", $lines);
    }

    private function ensure(float $h, bool $withHead = true): void
    {
        if ($this->p->GetY() + $h > self::BOTTOM) {
            $this->p->AddPage();
            $this->p->SetY(22);
            if ($withHead) {
                $this->header();
            }
        }
    }

    private function table(): void
    {
        $p = $this->p;
        $d = $this->d;
        $n = count($d['keys']);
        $this->fs = $n <= 7 ? 7.6 : ($n <= 11 ? 6.9 : ($n <= 16 ? 6.1 : 5.4));
        $weights = [['Nº', 0.85, ''], ['Título', 3.8, '']];
        foreach ($d['keys'] as $k) {
            $weights[] = [$d['catalog'][$k][0], (float) $d['catalog'][$k][2][1], $k];
        }
        $sum = array_sum(array_column($weights, 1));
        $this->cols = array_map(fn ($c) => [$c[0], self::W * $c[1] / $sum, $c[2]], $weights);
        $p->setCellPaddings(0, 0, 0, 0);
        $this->header();
        $lh = $this->fs * 0.45;
        $p->SetFont('helvetica', 'B', $this->fs);
        $one = $p->getStringHeight(50, 'Xg');
        if (!$d['rows']) {
            $this->txt(self::L, $p->GetY() + 4, self::W, 'Nenhum chamado com esses filtros.', 9, false, TicketPdf::MUTED);
            return;
        }
        foreach ($d['grouped'] as $g) {
            $this->ensure(14);
            $y = $p->GetY() + 1.5;
            $p->SetFillColor(...self::tint($g['color'], 0.82));
            $p->Rect(self::L, $y, self::W, 6, 'F');
            $p->SetFillColor(...self::rgb($g['color']));
            $p->Rect(self::L, $y, 1.4, 6, 'F');
            $this->txt(self::L + 3.5, $y + 1.4, 200, $g['title'] . '  (' . count($g['ids']) . ')', 8.2, true);
            $p->SetY($y + 6.6);
            $zebra = false;
            foreach ($g['ids'] as $id) {
                $t = $d['rows'][$id];
                $cells = [];
                $lines = 0;
                foreach ($this->cols as $i => [$label, $w, $k]) {
                    $txt = $i === 0 ? '#' . $id : ($i === 1 ? (string) $t['name'] : Columns::text($k, $t, $d['ctx']));
                    $txt = TicketPdf::t(mb_substr($txt, 0, 260));
                    $bold = $i <= 1 || in_array($k, ['status', 'priority'], true);
                    $p->SetFont('helvetica', $bold ? 'B' : '', $this->fs);
                    $txt = $this->fit($txt, $w - 1.6, 3);
                    $lines = max($lines, substr_count($txt, "\n") + 1);
                    $color = match (true) {
                        $k === 'status' => self::rgb(Tickets::status((int) $t['status'])[1]),
                        $k === 'priority' => self::rgb(Tickets::priority((int) $t['priority'])[1]),
                        in_array($k, ['due', 'sla'], true) && Tickets::isLate($t) => [220, 38, 38],
                        $k === 'tto' && Columns::ttoLate($t) => [220, 38, 38],
                        $i === 0 => TicketPdf::BLUE,
                        default => TicketPdf::NAVY,
                    };
                    $cells[] = [$txt, $w, $bold, $color];
                }
                $h = max(1, $lines) * $one + 2.2;
                $this->ensure($h);
                $y = $p->GetY();
                if ($zebra) {
                    $p->SetFillColor(248, 250, 252);
                    $p->Rect(self::L, $y, self::W, $h, 'F');
                }
                $zebra = !$zebra;
                $x = self::L;
                foreach ($cells as $ci => [$txt, $w, $bold, $color]) {
                    $p->SetFont('helvetica', $bold ? 'B' : '', $this->fs);
                    $p->SetTextColor(...$color);
                    $p->SetXY($x + 0.8, $y + 1.1);
                    $p->MultiCell($w - 1.6, $one, $txt, 0, 'L', false, 0);
                    if ($ci === 0) {
                        $p->Link($x, $y, $w, $h, Export::absUrl((int) $id));
                    }
                    $x += $w;
                }
                $p->SetDrawColor(...TicketPdf::LINE);
                $p->SetLineWidth(0.1);
                $p->Line(self::L, $y + $h, self::L + self::W, $y + $h);
                $p->SetY($y + $h);
            }
        }
    }
}
