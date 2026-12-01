<?php

namespace GlpiPlugin\Chamados;

use Glpi\RichText\RichText;

/**
 * Faixa e rodapé do PDF (padrão OAK: logo em todas as páginas, rodapé com data, usuário, confidencial e "Página x de y").
 * A capa (página 1) tem o próprio desenho.
 */
class TicketPdfDoc extends \TCPDF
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
        $this->Rect(0, 0, 210, 18, 'F');
        $this->SetFillColor(...TicketPdf::BLUE);
        $this->Rect(0, 18, 210, 0.8, 'F');
        if ($this->logoData !== null) {
            $h = 14;
            $this->Image('@' . $this->logoData, 12, 2, $h * $this->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 10.5);
        $this->SetXY(38, 4.5);
        $this->Cell(80, 5, 'OAKMONT GROUP', 0, 0, 'L');
        $this->SetFont('helvetica', '', 7.5);
        $this->SetTextColor(148, 163, 184);
        $this->SetXY(38, 10);
        $this->Cell(80, 4, 'Relatório de atendimento', 0, 0, 'L');
        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(203, 213, 225);
        $this->SetXY(100, 7);
        $this->Cell(96, 4, $this->headerRight, 0, 0, 'R');
    }

    public function Footer()
    {
        if ($this->PageNo() === 1) {
            return;
        }
        $this->SetDrawColor(...TicketPdf::LINE);
        $this->SetLineWidth(0.2);
        $this->Line(14, 285, 196, 285);
        $this->SetY(-10.5);
        $this->SetFont('helvetica', '', 7.2);
        $this->SetTextColor(...TicketPdf::MUTED);
        $this->SetX(14);
        $this->Cell(146, 4, $this->footerText, 0, 0, 'L');
        $this->Cell(36, 4, 'Página ' . $this->getAliasNumPage() . ' de ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}

/**
 * PDF executivo do chamado (padrão OAK): capa, resumo, SLA, pessoas, descrição, linha do tempo, campos adicionais,
 * pendências, itens e anexos e o encerramento. Itens privados (acompanhamentos e tarefas) nunca entram: o PDF
 * costuma ir para o cliente.
 */
class TicketPdf
{
    public const NAVY = [15, 23, 42];
    public const BLUE = [37, 99, 235];
    public const MUTED = [100, 116, 139];
    public const LIGHT = [241, 245, 249];
    public const LINE = [203, 213, 225];
    private const L = 14;
    private const W = 182;
    private const BOTTOM = 272;

    private TicketPdfDoc $p;
    private array $t;
    private int $sec = 0;

    /** Gera o PDF do chamado (bytes). */
    public static function build(\Ticket $ticket, string $author): string
    {
        return (new self($ticket, $author))->render();
    }

    public static function filename(\Ticket $ticket): string
    {
        return 'chamado-' . (int) $ticket->getID() . '-' . date('Ymd-His') . '.pdf';
    }

    private function __construct(private \Ticket $ticket, private string $author)
    {
        $this->t = $ticket->fields;
        $this->p = new TicketPdfDoc('P', 'mm', 'A4', true, 'UTF-8');
        $f = dirname(__DIR__) . '/public/img/oak-tree.png';
        if (is_file($f) && ($bytes = @file_get_contents($f)) && ($info = @getimagesizefromstring($bytes))) {
            $this->p->logoData = $bytes;
            $this->p->logoRatio = $info[0] / max(1, $info[1]);
        }
    }

    // ------------------------------------------------------------------ utilidades de desenho

    /** Só caracteres que a fonte do PDF desenha (latin-1 + pontuação comum). */
    public static function t($v): string
    {
        $s = str_replace(['→', '≥', '≤', '−', '÷', '×', '★', '☆', "\u{00A0}"], ['>', '>=', '<=', '-', '/', 'x', '*', '', ' '], (string) $v);
        return (string) preg_replace('/[^\x{0009}\x{000A}\x{0020}-\x{00FF}\x{2013}\x{2014}\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2026}]/u', '', $s);
    }

    /** HTML do GLPI em texto corrido com quebras de linha. */
    private static function plain(?string $html): string
    {
        $txt = RichText::getTextFromHtml((string) $html, false, false, false, true, true);
        $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $txt)));
    }

    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        if (strlen($h) === 3) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        }
        return strlen($h) >= 6 ? [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))] : self::MUTED;
    }

    private function txt(float $x, float $y, float $w, string $text, float $size = 9, bool $bold = false, array $color = self::NAVY, string $align = 'L'): void
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $text = self::t($text);
        if ($p->GetStringWidth($text) > $w) {
            $cut = $text;
            while (mb_strlen($cut) > 1 && $p->GetStringWidth(rtrim($cut) . '...') > $w) {
                $cut = mb_substr($cut, 0, -1);
            }
            $text = rtrim($cut, ' ,;:-') . '...';
        }
        $p->SetTextColor(...$color);
        $p->SetXY($x, $y);
        $p->Cell($w, $size * 0.45, $text, 0, 0, $align);
    }

    /** Parágrafo com quebra de página automática; devolve o Y final. */
    private function para(float $x, float $w, string $text, float $size = 9, array $color = self::NAVY, bool $bold = false): float
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $p->SetTextColor(...$color);
        $p->SetX($x);
        $p->MultiCell($w, $size * 0.48, self::t($text), 0, 'L', false, 1);
        return $p->GetY();
    }

    /** Garante espaço; se não couber, nova página. */
    private function need(float $h): float
    {
        if ($this->p->GetY() + $h > self::BOTTOM) {
            $this->p->AddPage();
            $this->p->SetY(26);
        }
        return $this->p->GetY();
    }

    private function section(string $title): float
    {
        $y = $this->need(22) + 4;
        $this->sec++;
        $this->p->SetFillColor(...self::BLUE);
        $this->p->Rect(self::L, $y, 1.4, 6.2, 'F');
        $this->txt(self::L + 4, $y + 0.4, self::W - 4, $this->sec . '. ' . $title, 12.5, true);
        $this->p->SetY($y + 10);
        return $y + 10;
    }

    private function sub(string $title): void
    {
        $y = $this->need(14) + 1.5;
        $this->txt(self::L, $y, self::W, mb_strtoupper($title), 7.6, true, self::BLUE);
        $this->p->SetDrawColor(...self::LINE);
        $this->p->SetLineWidth(0.2);
        $this->p->Line(self::L, $y + 4.6, self::L + self::W, $y + 4.6);
        $this->p->SetY($y + 6.5);
    }

    /** Pares rótulo/valor em 2 colunas (valores longos ocupam a linha toda). */
    private function kv(array $pairs): void
    {
        $colW = self::W / 2;
        $pairs = array_values(array_filter($pairs, fn ($kv) => $kv !== null));
        $i = 0;
        while ($i < count($pairs)) {
            [$k, $v] = $pairs[$i];
            $v = self::t($v === '' || $v === null ? '—' : $v);
            $long = mb_strlen($v) > 44 || str_contains($v, "\n");
            $y = $this->need(9);
            if ($long) {
                $this->txt(self::L, $y, self::W, $k, 7.2, false, self::MUTED);
                $this->p->SetY($y + 3.8);
                $this->para(self::L, self::W, $v, 8.8);
                $this->p->SetY($this->p->GetY() + 1.6);
                $i++;
                continue;
            }
            $this->txt(self::L, $y, $colW - 4, $k, 7.2, false, self::MUTED);
            $this->txt(self::L, $y + 3.6, $colW - 4, $v, 9, $v !== '—', $v === '—' ? self::MUTED : self::NAVY);
            $next = $pairs[$i + 1] ?? null;
            if ($next !== null) {
                $nv = self::t($next[1] === '' || $next[1] === null ? '—' : $next[1]);
                if (mb_strlen($nv) <= 44 && !str_contains($nv, "\n")) {
                    $this->txt(self::L + $colW, $y, $colW - 4, $next[0], 7.2, false, self::MUTED);
                    $this->txt(self::L + $colW, $y + 3.6, $colW - 4, $nv, 9, $nv !== '—', $nv === '—' ? self::MUTED : self::NAVY);
                    $i++;
                }
            }
            $i++;
            $this->p->SetY($y + 9.6);
        }
    }

    /** Tabela simples: $cols = [[título, largura, alinhamento], ...]; repete o cabeçalho na quebra. */
    private function table(array $cols, array $rows, string $empty): void
    {
        $head = function () use ($cols): void {
            $y = $this->p->GetY();
            $this->p->SetFillColor(...self::LIGHT);
            $this->p->Rect(self::L, $y, self::W, 6, 'F');
            $x = self::L;
            foreach ($cols as [$t, $w, $al]) {
                $this->txt($x + 1.5, $y + 1.5, $w - 3, $t, 7, true, self::MUTED, $al);
                $x += $w;
            }
            $this->p->SetY($y + 6.5);
        };
        $this->need(14);
        $head();
        if (!$rows) {
            $y = $this->p->GetY();
            $this->txt(self::L + 1.5, $y + 1, self::W - 3, $empty, 8.5, false, self::MUTED);
            $this->p->SetY($y + 7);
            return;
        }
        foreach ($rows as $row) {
            if ($this->p->GetY() + 7 > self::BOTTOM) {
                $this->p->AddPage();
                $this->p->SetY(26);
                $head();
            }
            $y = $this->p->GetY();
            $x = self::L;
            foreach ($cols as $k => [, $w, $al]) {
                $this->txt($x + 1.5, $y + 1.2, $w - 3, (string) ($row[$k] ?? ''), 8.2, $k === 0, self::NAVY, $al);
                $x += $w;
            }
            $this->p->SetDrawColor(...self::LINE);
            $this->p->Line(self::L, $y + 6.2, self::L + self::W, $y + 6.2);
            $this->p->SetY($y + 6.6);
        }
        $this->p->SetY($this->p->GetY() + 2);
    }

    // ------------------------------------------------------------------ dados

    private function actors(): array
    {
        global $DB;
        $out = ['Requerente' => [], 'Técnico' => [], 'Observador' => []];
        $role = [\CommonITILActor::REQUESTER => 'Requerente', \CommonITILActor::ASSIGN => 'Técnico', \CommonITILActor::OBSERVER => 'Observador'];
        $id = (int) $this->t['id'];
        foreach ($DB->request(['FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'id']) as $r) {
            $out[$role[(int) $r['type']] ?? 'Observador'][] = (int) $r['users_id'] ? Tickets::userName((int) $r['users_id']) : (string) $r['alternative_email'];
        }
        foreach ($DB->request(['FROM' => 'glpi_groups_tickets', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'id']) as $r) {
            $out[$role[(int) $r['type']] ?? 'Observador'][] = 'Grupo ' . \Dropdown::getDropdownName('glpi_groups', (int) $r['groups_id']);
        }
        foreach ($DB->request(['FROM' => 'glpi_suppliers_tickets', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'id']) as $r) {
            $out[$role[(int) $r['type']] ?? 'Observador'][] = 'Fornecedor ' . \Dropdown::getDropdownName('glpi_suppliers', (int) $r['suppliers_id']);
        }
        return $out;
    }

    private static function dur(int $s): string
    {
        return $s <= 0 ? '—' : BusinessTime::human($s);
    }

    private function tags(): array
    {
        global $DB;
        if (!\Plugin::isPluginActive('tag') || !$DB->tableExists('glpi_plugin_tag_tagitems')) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['glpi_plugin_tag_tags.name'], 'FROM' => 'glpi_plugin_tag_tagitems',
            'INNER JOIN' => ['glpi_plugin_tag_tags' => ['ON' => ['glpi_plugin_tag_tagitems' => 'plugin_tag_tags_id', 'glpi_plugin_tag_tags' => 'id']]],
            'WHERE' => ['glpi_plugin_tag_tagitems.itemtype' => 'Ticket', 'glpi_plugin_tag_tagitems.items_id' => (int) $this->t['id'], 'glpi_plugin_tag_tags.is_active' => 1]]) as $r) {
            $out[] = (string) $r['name'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ montagem

    private function render(): string
    {
        $p = $this->p;
        $t = $this->t;
        $p->SetCreator('Central de Chamados');
        $p->SetAuthor(self::t($this->author));
        $p->SetTitle(self::t('Chamado #' . $t['id'] . ' - ' . $t['name']));
        $p->SetMargins(self::L, 26, 14);
        $p->SetAutoPageBreak(true, 25);
        $p->setFontSubsetting(true);
        $p->footerText = self::t('Oakmont Group · Central de Chamados · gerado em ' . date('d/m/Y H:i') . ' por ' . $this->author . ' · Confidencial');
        $p->headerRight = self::t('Chamado #' . $t['id'] . ' · ' . Tickets::status((int) $t['status'])[0]);

        $this->cover();
        $p->AddPage();
        $p->SetY(26);
        $this->summary();
        $this->people();
        $this->description();
        $this->timeline();
        $this->extraFields();
        $this->pendings();
        $this->itemsDocs();
        $this->closing();
        return $p->Output('chamado.pdf', 'S');
    }

    private function cover(): void
    {
        $p = $this->p;
        $t = $this->t;
        $p->AddPage();
        $p->SetAutoPageBreak(false);
        $p->SetFillColor(...self::NAVY);
        $p->Rect(0, 0, 210, 297, 'F');
        $p->SetFillColor(...self::BLUE);
        $p->Rect(0, 0, 210, 3, 'F');
        if ($p->logoData !== null) {
            $h = 54;
            $p->Image('@' . $p->logoData, 105 - $h * $p->logoRatio / 2, 36, $h * $p->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->txt(0, 106, 210, 'OAKMONT GROUP', 12, true, [148, 163, 184], 'C');
        $p->SetDrawColor(...self::BLUE);
        $p->SetLineWidth(0.6);
        $p->Line(80, 115, 130, 115);
        $this->txt(14, 124, 182, 'Relatório de Atendimento', 24, true, [255, 255, 255], 'C');
        $this->txt(14, 140, 182, 'Chamado #' . $t['id'], 15, false, [203, 213, 225], 'C');
        $p->SetFont('helvetica', 'B', 13);
        $p->SetTextColor(255, 255, 255);
        $p->SetXY(28, 152);
        $p->MultiCell(154, 6.5, self::t($t['name']), 0, 'C', false, 1, '', '', true, 0, false, true, 20, 'T', true);
        [$sl, $sc] = Tickets::status((int) $t['status']);
        $c = self::rgb($sc);
        $label = self::t($sl);
        $p->SetFont('helvetica', 'B', 9.5);
        $w = $p->GetStringWidth($label) + 12;
        $p->SetFillColor(...$c);
        $p->RoundedRect(105 - $w / 2, 178, $w, 7.5, 3.7, '1111', 'F');
        $this->txt(105 - $w / 2, 179.6, $w, $sl, 9.5, true, [255, 255, 255], 'C');
        $rows = [['Cliente / entidade', Tickets::entityName((int) $t['entities_id'])], ['Aberto em', Tickets::dt($t['date'])]];
        if ($t['solvedate']) {
            $rows[] = ['Solucionado em', Tickets::dt($t['solvedate'])];
        }
        if ($t['closedate']) {
            $rows[] = ['Fechado em', Tickets::dt($t['closedate'])];
        }
        $y = 198;
        foreach ($rows as [$k, $v]) {
            $this->txt(30, $y, 70, $k, 9, false, [148, 163, 184], 'R');
            $this->txt(104, $y, 80, $v, 9.5, true, [255, 255, 255], 'L');
            $y += 7;
        }
        $this->txt(14, 262, 182, 'Gerado em ' . date('d/m/Y H:i') . ' por ' . $this->author, 9, false, [148, 163, 184], 'C');
        $this->txt(14, 280, 182, 'Documento confidencial · Central de Chamados · Oakmont Group', 8, false, [100, 116, 139], 'C');
        $p->SetAutoPageBreak(true, 25);
    }

    private function summary(): void
    {
        $t = $this->t;
        $levels = [5 => 'Muito alta', 4 => 'Alta', 3 => 'Média', 2 => 'Baixa', 1 => 'Muito baixa'];
        $this->section('Resumo do chamado');
        $tags = $this->tags();
        $this->kv([
            ['Status', Tickets::status((int) $t['status'])[0]],
            ['Tipo', Tickets::typeName((int) $t['type'])],
            ['Categoria', Tickets::categoryName((int) $t['itilcategories_id'])],
            ['Prioridade', Tickets::priority((int) $t['priority'])[0]],
            ['Urgência', $levels[(int) $t['urgency']] ?? '—'],
            ['Impacto', $levels[(int) $t['impact']] ?? '—'],
            ['Origem', (int) $t['requesttypes_id'] ? (string) \Dropdown::getDropdownName('glpi_requesttypes', (int) $t['requesttypes_id']) : '—'],
            ['Localização', (int) $t['locations_id'] ? (string) \Dropdown::getDropdownName('glpi_locations', (int) $t['locations_id']) : '—'],
            ['Cliente / entidade', Tickets::entityName((int) $t['entities_id'])],
            $tags ? ['Etiquetas', implode(', ', $tags)] : null,
        ]);

        // SLA: prazos, se foi cumprido e tempos
        $this->sub('Prazos (SLA)');
        $end = $t['solvedate'] ?: ($t['closedate'] ?: null);
        $met = !$t['time_to_resolve'] ? 'Sem prazo de solução' : (Tickets::isLate($t) ? ($end ? 'Não cumprido' : 'Em atraso') : ($end ? 'Cumprido' : 'Dentro do prazo'));
        $total = max(0, strtotime($end ?: Tickets::now()) - strtotime((string) $t['date']));
        $slaNames = implode(' · ', array_filter([(int) $t['slas_id_tto'] ? \Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_tto']) : '', (int) $t['slas_id_ttr'] ? \Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_ttr']) : '']));
        global $DB;
        $spent = (int) $t['actiontime'] ?: (int) ($DB->request(['SELECT' => ['SUM' => 'actiontime AS s'], 'FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => (int) $t['id']]])->current()['s'] ?? 0);
        $this->kv([
            ['SLA', $slaNames ?: '—'],
            ['Situação do prazo', $met],
            ['1º atendimento até', Tickets::dt($t['time_to_own'])],
            ['Prazo de solução', Tickets::dt($t['time_to_resolve'])],
            ['Tempo total (abertura até ' . ($end ? 'a solução' : 'agora') . ')', self::dur($total)],
            ['Tempo em pendência', self::dur((int) $t['waiting_duration'])],
            ['Tempo gasto nas tarefas', self::dur($spent)],
        ]);
    }

    private function people(): void
    {
        $this->section('Pessoas envolvidas');
        $pairs = [];
        foreach ($this->actors() as $role => $names) {
            $pairs[] = [$role . (count($names) > 1 ? 's' : ''), $names ? implode(', ', $names) : '—'];
        }
        $this->kv($pairs);
    }

    private function description(): void
    {
        $this->section('Descrição');
        $who = Tickets::userName((int) $this->t['users_id_recipient']);
        $y = $this->need(10);
        $this->txt(self::L, $y, self::W, ($who ?: 'Requerente') . ' · ' . Tickets::dt($this->t['date']), 7.6, false, self::MUTED);
        $this->p->SetY($y + 4.5);
        $this->para(self::L, self::W, self::plain($this->t['content']) ?: 'Sem descrição.', 9.2);
    }

    private function timeline(): void
    {
        $this->section('Linha do tempo');
        $items = $this->ticket->getTimelineItems(['with_logs' => false, 'sort_by_date_desc' => false]);
        $kinds = ['ITILFollowup' => ['Acompanhamento', '#3b82f6'], 'TicketTask' => ['Tarefa', '#8b5cf6'], 'ITILSolution' => ['Solução', '#22c55e'], 'TicketValidation' => ['Aprovação', '#f59e0b']];
        $vs = [1 => 'sem aprovação', 2 => 'aguardando aprovação', 3 => 'aprovada', 4 => 'recusada'];
        $list = [];
        foreach ($items as $it) {
            $i = $it['item'];
            if (!isset($kinds[$it['type']]) || !empty($i['is_private'])) {
                continue;   // privados nunca entram no PDF
            }
            $list[] = $it;
        }
        usort($list, fn ($a, $b) => strtotime((string) ($a['item']['date'] ?? '')) <=> strtotime((string) ($b['item']['date'] ?? '')));
        if (!$list) {
            $this->para(self::L, self::W, 'Nenhuma interação registrada.', 9, self::MUTED);
            return;
        }
        foreach ($list as $it) {
            $i = $it['item'];
            [$label, $color] = $kinds[$it['type']];
            $meta = [];
            if ($it['type'] === 'TicketTask') {
                $meta[] = (int) ($i['state'] ?? 0) === 2 ? 'feita' : ((int) ($i['state'] ?? 0) === 1 ? 'a fazer' : 'informação');
                if ((int) ($i['actiontime'] ?? 0)) {
                    $meta[] = self::dur((int) $i['actiontime']);
                }
            }
            if ($it['type'] === 'ITILSolution' || $it['type'] === 'TicketValidation') {
                $meta[] = $vs[(int) ($i['status'] ?? 0)] ?? '';
            }
            $body = $it['type'] === 'TicketValidation' ? self::plain(($i['comment_submission'] ?? '') . "\n" . ($i['comment_validation'] ?? '')) : self::plain($i['content'] ?? '');
            $y = $this->need(16);
            $this->p->SetFillColor(...self::rgb($color));
            $this->p->Rect(self::L, $y + 0.6, 1.1, 3.6, 'F');
            $this->txt(self::L + 3, $y, 60, $label, 8.2, true, self::rgb($color));
            $who = Tickets::userName((int) ($i['users_id'] ?? 0)) ?: 'Sistema';
            $this->txt(self::L + 30, $y, 100, $who . ($meta ? ' · ' . implode(' · ', array_filter($meta)) : ''), 8.2, false, self::NAVY);
            $this->txt(self::L + 130, $y, 52, Tickets::dt($i['date'] ?? null), 8, false, self::MUTED, 'R');
            $this->p->SetY($y + 4.6);
            $this->para(self::L + 3, self::W - 3, $body !== '' ? $body : '—', 8.8);
            $this->p->SetY($this->p->GetY() + 2.6);
        }
        $this->para(self::L, self::W, 'Registros internos (privados) da equipe não fazem parte deste documento.', 7.2, self::MUTED);
    }

    private function extraFields(): void
    {
        $blocks = ExtraFields::blocks($this->ticket);
        if (!$blocks) {
            return;
        }
        $this->section('Campos adicionais');
        foreach ($blocks as $b) {
            if (count($blocks) > 1) {
                $this->sub($b['c']['label']);
            }
            foreach (ExtraFields::sections($b['fields']) as [$title, $fields]) {
                if ($title !== '') {
                    $this->sub($title);
                }
                $pairs = [];
                foreach ($fields as $f) {
                    $v = ExtraFields::value($f, $b['values']);
                    $v = preg_replace('#<span class=.ch-av[^>]*>.*?</span>#s', '', $v);
                    $v = preg_replace('#<br\s*/?>\s*\n#i', "\n", (string) $v);
                    $v = trim(html_entity_decode(strip_tags(preg_replace(['#<br\s*/?>#i', '#</p>#i'], ["\n", "\n"], $v)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $pairs[] = [(string) $f['label'], $v];
                }
                $this->kv($pairs);
            }
        }
    }

    private function pendings(): void
    {
        $hist = array_reverse(Pending::history((int) $this->t['id']));
        if (!$hist) {
            return;
        }
        $this->section('Pendências');
        $rows = [];
        foreach ($hist as $h) {
            $rows[] = [Pending::label((int) $h['reasons_id'])[0], Tickets::dt($h['date_begin']), $h['date_end'] ? Tickets::dt($h['date_end']) : 'em aberto',
                Pending::duration($h['date_begin'], $h['date_end']), Tickets::plain($h['comment'] ?? '', 120)];
        }
        $this->table([['Motivo', 44, 'L'], ['Início', 28, 'L'], ['Fim', 28, 'L'], ['Duração', 22, 'L'], ['Justificativa', 60, 'L']], $rows, 'Sem pendências.');
    }

    private function itemsDocs(): void
    {
        global $DB;
        $id = (int) $this->t['id'];
        $items = [];
        foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $id], 'LIMIT' => 200]) as $r) {
            $o = getItemForItemtype($r['itemtype']);
            if ($o && $o->getFromDB((int) $r['items_id'])) {
                $items[] = [$o->getName(), $o::getTypeName(1)];
            }
        }
        $docs = [];
        foreach ($DB->request(['SELECT' => ['glpi_documents.*', 'glpi_documents_items.date_creation AS linked'], 'FROM' => 'glpi_documents_items',
            'INNER JOIN' => ['glpi_documents' => ['ON' => ['glpi_documents_items' => 'documents_id', 'glpi_documents' => 'id']]],
            'WHERE' => ['glpi_documents_items.itemtype' => 'Ticket', 'glpi_documents_items.items_id' => $id], 'ORDER' => 'glpi_documents_items.id', 'LIMIT' => 200]) as $d) {
            $docs[] = [$d['filename'] ?: $d['name'], Tickets::dt($d['linked'] ?: $d['date_creation'])];
        }
        if (!$items && !$docs) {
            return;
        }
        $this->section('Itens e anexos');
        if ($items) {
            $this->sub('Itens vinculados');
            $this->table([['Item', 122, 'L'], ['Tipo', 60, 'L']], $items, '');
        }
        if ($docs) {
            $this->sub('Documentos anexados');
            $this->table([['Arquivo', 142, 'L'], ['Data', 40, 'L']], $docs, '');
        }
    }

    private function closing(): void
    {
        global $DB;
        $t = $this->t;
        $sol = $DB->request(['FROM' => 'glpi_itilsolutions', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => (int) $t['id']], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
        if (!$sol && !in_array((int) $t['status'], [5, 6], true)) {
            return;
        }
        $closedBy = '';
        foreach ($DB->request(['FROM' => 'glpi_logs', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => (int) $t['id'], 'id_search_option' => 12, 'new_value' => 6], 'ORDER' => 'id DESC', 'LIMIT' => 1]) as $l) {
            $closedBy = preg_match('/^(.*)\s\((\d+)\)$/', (string) $l['user_name'], $m) ? (Tickets::userName((int) $m[2]) ?: $m[1]) : (string) $l['user_name'];
        }
        $vs = [1 => 'Sem aprovação', 2 => 'Aguardando aprovação do requerente', 3 => 'Aprovada', 4 => 'Recusada'];
        $this->section('Encerramento');
        $this->kv([
            ['Solucionado por', $sol ? Tickets::userName((int) $sol['users_id']) : '—'],
            ['Solucionado em', Tickets::dt($t['solvedate'])],
            ['Aprovação da solução', $sol ? ($vs[(int) $sol['status']] ?? '—') . ((int) ($sol['users_id_approval'] ?? 0) ? ' por ' . Tickets::userName((int) $sol['users_id_approval']) : '') : '—'],
            ['Fechado em', Tickets::dt($t['closedate'])],
            ['Fechado por', $closedBy ?: ((int) $t['status'] === 6 ? 'fechamento automático' : '—')],
        ]);
        if ($sol) {
            $this->sub('Solução aplicada');
            $this->para(self::L, self::W, self::plain($sol['content']) ?: '—', 9.2);
        }
    }
}
