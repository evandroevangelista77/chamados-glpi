<?php

/**
 * Painel de chamados: indicadores (cada um abre a gaveta com a lista), filtros e a Tabela principal agrupada
 * por status, prazo do SLA, prioridade ou técnico. Clicar numa linha abre a gaveta com o resumo do chamado.
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Columns;
use GlpiPlugin\Chamados\Drawer;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\Pending;
use GlpiPlugin\Chamados\Tickets;
use GlpiPlugin\Chamados\Ui;

Menu::guard(Access::canUse());
$f = Tickets::filters($_GET);
$k = Tickets::kpis($f);
$opts = Tickets::filterOptions();
$e = fn ($v) => Ui::e($v);
$perPage = 50;

// ---------------------------------------------------------------- dados da lista
$rows = Tickets::rows($f);
$truncated = count($rows) >= Tickets::LIST_LIMIT;
$actors = Tickets::actors(array_keys($rows));
// pendências abertas de todas as linhas pendentes (motivo, desde quando, retorno previsto)
$pendAll = Pending::current(array_keys(array_filter($rows, fn ($r) => (int) $r['status'] === 4)));
$grouped = Tickets::ordered($f, $rows, $actors, $pendAll);
$flat = [];
foreach ($grouped as $gkey => $g) {
    foreach ($g['ids'] as $id) {
        $flat[] = [$gkey, $id];
    }
}
$total = count($flat);
$page = min($f['page'], max(1, (int) ceil($total / $perPage)));
$slice = array_slice($flat, ($page - 1) * $perPage, $perPage);
$pageIds = array_column($slice, 1);
$cols = Columns::chosen();
$catalog = Columns::catalog();
$hasPend = (bool) array_filter($pageIds, fn ($i) => (int) $rows[$i]['status'] === 4);
$showCols = array_values(array_filter($cols, fn ($k) => $k !== 'pend' || $hasPend));
$ctx = Columns::load(array_intersect_key($rows, array_flip($pageIds)), $showCols, $actors);
$last = $ctx['last'] ?: Tickets::lastFollowups($pageIds);
$pendNow = array_intersect_key($pendAll, array_flip($pageIds));

// ---------------------------------------------------------------- gavetas das linhas
$ticketItem = function (array $t) {
    [$sl, $sc] = Tickets::status((int) $t['status']);
    [$pl, $pc] = Tickets::priority((int) $t['priority']);
    return ["#{$t['id']} · {$t['name']}", $sl . ' · ' . Tickets::entityName((int) $t['entities_id']) . ' · ' . Tickets::dueText($t),
        Ui::badge($pl, $pc), Menu::ticketUrl((int) $t['id']), Tickets::isLate($t) ? '#ef4444' : $sc];
};
$tables = [];
foreach ($slice as [$gkey, $id]) {
    $t = $rows[$id];
    $a = $actors[$id] ?? [];
    [$sl, $sc] = Tickets::status((int) $t['status']);
    [$pl, $pc] = Tickets::priority((int) $t['priority']);
    $pct = Tickets::slaPct($t);
    $late = Tickets::isLate($t);
    $req = Tickets::firstActor($a, 'req');
    $tech = Tickets::firstActor($a, 'tech');

    // pendência: motivo, há quanto tempo, retorno previsto e a gaveta com o detalhe e o histórico
    $pend = null;
    $pendCell = '';
    $pendDrawer = '';
    if ((int) $t['status'] === 4) {
        $prow = $pendNow[$id] ?? ['reasons_id' => 0, 'date_begin' => $t['begin_waiting_date'] ?: $t['date_mod'], 'comment' => '', 'users_id' => 0];
        $pend = Pending::info($prow);
        [$pn, $pcol, $pic, $psince, $pret, $plevel, $poverdue] = $pend;
        $pendCell = "<button type='button' class='ch-pend-cell" . ($plevel ? " $plevel" : '') . "' data-drawer='p$id' style='--c:" . $e($pcol) . "' title='" . $e('Pendente: ' . $pn . ' (ver detalhes)') . "'>"
            . "<span class='ch-pend-pill'><i class='ti " . $e($pic) . "'></i>" . $e($pn) . '</span>'
            . "<small>" . $e(Pending::ago($psince)) . ($pret ? ' · ' . ($poverdue ? '<b>retorno vencido ' . $e(date('d/m', strtotime($pret))) . '</b>' : 'retorno ' . $e(date('d/m', strtotime($pret)))) : '') . '</small></button>';
        $hist = '';
        foreach (Pending::history($id) as $h) {
            [$hn, $hc] = Pending::label((int) $h['reasons_id']);
            $hist .= Drawer::item($hn, Tickets::dt($h['date_begin']) . ' → ' . ($h['date_end'] ? Tickets::dt($h['date_end']) : 'agora') . ' · ' . Pending::duration($h['date_begin'], $h['date_end'])
                . (trim((string) $h['comment']) !== '' ? ' · ' . Tickets::plain($h['comment'], 90) : ''), '', '', $hc);
        }
        $pendDrawer = "<div class='ch-facts'>"
            . '<div><span>Motivo</span>' . Ui::badge($pn, $pcol, $pic) . '</div>'
            . '<div><span>Pendente desde</span>' . $e(Tickets::dt($prow['date_begin'])) . ' <small class="text-secondary">(' . $e(Pending::ago($psince)) . ')</small></div>'
            . '<div><span>Retorno previsto</span>' . ($pret ? "<b" . ($poverdue ? " class='text-danger'" : '') . '>' . $e(Tickets::dt($pret)) . ($poverdue ? ' · vencido' : '') . '</b>' : '—') . '</div>'
            . '<div><span>Quem colocou</span>' . $e((int) ($prow['users_id'] ?? 0) ? Tickets::userName((int) $prow['users_id']) : '—') . '</div>'
            . '</div>' . Drawer::section('Justificativa') . "<div class='ch-quote'>" . nl2br($e(trim((string) ($prow['comment'] ?? '')) !== '' ? Tickets::plain($prow['comment'], 2000) : 'Sem justificativa registrada.')) . '</div>'
            . ($hist !== '' ? Drawer::section('Histórico de pendências') . $hist : '');
        Drawer::add("p$id", "Pendência · #$id", 'ti-player-pause', $pcol, Drawer::lead($t['name']) . $pendDrawer
            . Drawer::actions([['Abrir ficha', Menu::ticketUrl($id), 'ti-layout-sidebar-right', 'btn-primary']]));
    }
    $facts = "<div class='ch-facts'>"
        . "<div><span>Status</span>" . ($pend ? Ui::badge('Pendente · ' . $pend[0], $pend[1], $pend[2]) : Ui::badge($sl, $sc)) . '</div>'
        . "<div><span>Prioridade</span>" . Ui::badge($pl, $pc) . '</div>'
        . "<div><span>Tipo</span>" . $e(Tickets::typeName((int) $t['type'])) . '</div>'
        . "<div><span>Entidade</span>" . $e(Tickets::entityName((int) $t['entities_id'])) . '</div>'
        . "<div><span>Categoria</span>" . $e(Tickets::categoryName((int) $t['itilcategories_id'])) . '</div>'
        . "<div><span>Requerente</span>" . $e($req ?: '—') . '</div>'
        . "<div><span>Técnico</span>" . $e($tech ?: 'Sem técnico') . '</div>'
        . "<div><span>Aberto em</span>" . $e(Tickets::dt($t['date'])) . '</div>'
        . "<div><span>Prazo de solução</span><b" . ($late ? " class='text-danger'" : '') . '>' . $e(Tickets::dt($t['time_to_resolve'])) . '</b></div>'
        . '</div>';
    $sla = $pct === null ? '' : Drawer::section('SLA') . "<div class='d-flex align-items-center gap-2'>" . Ui::bar(min(100, $pct), Tickets::slaColor($pct)) . "<b>" . $e(Tickets::dueText($t)) . '</b></div>';
    $desc = Drawer::section('Descrição') . "<div class='ch-quote'>" . $e(Tickets::plain($t['content'], 500) ?: 'Sem descrição.') . '</div>';
    $fu = isset($last[$id]) ? Drawer::section('Último acompanhamento') . "<div class='ch-quote'><small>" . $e(Tickets::userName((int) $last[$id]['users_id']) . ' · ' . Tickets::ago($last[$id]['date'])) . '</small><br>' . $e(Tickets::plain($last[$id]['content'], 300)) . '</div>' : '';
    Drawer::add("t$id", "#$id · " . $t['name'], 'ti-ticket', $late ? '#ef4444' : $sc, $facts . ($pendDrawer !== '' ? Drawer::section('Pendência') . $pendDrawer : '') . $sla . $desc . $fu
        . Drawer::actions([['Abrir ficha', Menu::ticketUrl($id), 'ti-layout-sidebar-right', 'btn-primary'], ['Formulário do GLPI', Menu::nativeUrl($id), 'ti-external-link', 'btn-outline-secondary']]));

    // subtítulo: no pendente, a justificativa resumida entra junto
    $sub = Tickets::entityName((int) $t['entities_id']) . ' · ' . Tickets::categoryName((int) $t['itilcategories_id']);
    if ($pend && trim((string) ($pendNow[$id]['comment'] ?? '')) !== '') {
        $sub .= ' · ' . $pend[0] . ': ' . Tickets::plain($pendNow[$id]['comment'], 70);
    }
    $cells = [];
    foreach ($showCols as $ck) {
        $cells[] = Columns::cell($ck, $t, $ctx, $pendCell);
    }

    $tables[$gkey] ??= ['title' => $grouped[$gkey]['title'], 'color' => $grouped[$gkey]['color'], 'rows' => []];
    $tables[$gkey]['rows'][] = ['num' => $id, 'name' => $t['name'], 'sub' => $sub, 'url' => Menu::ticketUrl($id), 'drawer' => "t$id", 'late' => $late || ($pend && $pend[5] === 'late'), 'cells' => $cells];
}

// ---------------------------------------------------------------- gavetas dos indicadores
$kpiDrawer = function (string $key, string $title, string $icon, string $color, string $lead) use ($f, $ticketItem) {
    $list = Tickets::rows($f, 40, $key);
    $items = array_map($ticketItem, array_values($list));
    $more = Ui::button('Ver na tabela', '?' . http_build_query(['status' => $key] + array_diff_key($f, ['status' => 1, 'page' => 1])), 'ti-table', 'btn-outline-primary');
    Drawer::add("k-$key", $title, $icon, $color, Drawer::list($items, $lead, '', '', 'Nenhum chamado aqui.') . "<div class='ch-dr-actions'>$more</div>");
};
$kpiDrawer('open', 'Chamados em aberto', 'ti-inbox', '#0ea5e9', 'Novos, em atendimento, planejados e pendentes, do mais recente para o mais antigo (até 40).');
$kpiDrawer('1', 'Chamados novos', 'ti-circle-dot', '#22c55e', 'Ainda sem atendimento iniciado.');
$kpiDrawer('2', 'Em atendimento', 'ti-player-play', '#3b82f6', 'Atribuídos e em andamento.');
// pendentes por motivo (respeitando os demais filtros): vira a gaveta do indicador "Pendentes"
$pendRows = Tickets::rows(['pend' => 0] + $f, Tickets::LIST_LIMIT, '4');
$byReason = [];
$sumSecs = 0;
$pendOpen = Pending::current(array_keys($pendRows));
foreach ($pendRows as $tid => $r) {
    $p = $pendOpen[$tid] ?? null;
    $rid = (int) ($p['reasons_id'] ?? 0);
    $secs = max(0, strtotime(Tickets::now()) - strtotime((string) ($p['date_begin'] ?? ($r['begin_waiting_date'] ?? null) ?: $r['date_mod'])));
    $byReason[$rid] ??= ['n' => 0, 'secs' => 0, 'max' => 0];
    $byReason[$rid]['n']++;
    $byReason[$rid]['secs'] += $secs;
    $byReason[$rid]['max'] = max($byReason[$rid]['max'], $secs);
    $sumSecs += $secs;
}
uasort($byReason, fn ($a, $b) => $b['n'] <=> $a['n']);
$reasonItems = [];
foreach ($byReason as $rid => $info) {
    [$rn, $rc] = Pending::label($rid);
    $reasonItems[] = [$rn, 'média ' . \GlpiPlugin\Chamados\BusinessTime::human(intdiv($info['secs'], max(1, $info['n']))) . ' · mais antigo ' . Pending::ago($info['max']), "<b>{$info['n']}</b>",
        '?' . http_build_query(['status' => '4', 'pend' => $rid ?: -1] + array_diff_key($f, ['status' => 1, 'page' => 1, 'pend' => 1])), $rc];
}
$avgPend = $pendRows ? \GlpiPlugin\Chamados\BusinessTime::human(intdiv($sumSecs, count($pendRows))) : '';
$topReason = $byReason ? Pending::label((int) array_key_first($byReason))[0] : '';
$pendList = array_map($ticketItem, array_values(Tickets::rows($f, 40, '4')));
Drawer::add('k-4', 'Pendentes', 'ti-player-pause', '#f59e0b',
    Drawer::section('Por motivo') . Drawer::list($reasonItems, 'Clique num motivo para filtrar a tabela. Cadastre os motivos em Configuração.', '', '', 'Nenhum chamado pendente.')
    . Drawer::section('Chamados pendentes') . Drawer::list($pendList, '', '', '', 'Nenhum chamado aqui.')
    . "<div class='ch-dr-actions'>" . Ui::button('Ver na tabela', '?' . http_build_query(['status' => '4'] + array_diff_key($f, ['status' => 1, 'page' => 1])), 'ti-table', 'btn-outline-primary') . '</div>');
$kpiDrawer('late', 'Atrasados no SLA', 'ti-alarm', '#ef4444', 'Chamados em aberto que já passaram do prazo de solução.');
$kpiDrawer('noassign', 'Sem técnico', 'ti-user-question', '#a855f7', 'Chamados em aberto sem técnico nem grupo atribuído.');
$kpiDrawer('mine', 'Atribuídos a mim', 'ti-user-check', '#14b8a6', 'Chamados em aberto em que você é o técnico.');
$kpiDrawer('solved30', 'Solucionados (30 dias)', 'ti-circle-check', '#14b8a6', 'Solucionados nos últimos 30 dias, aguardando o fechamento.');

// ---------------------------------------------------------------- tela
Menu::header('Central de Chamados');
echo "<div class='ch-dash'>";
$newUrl = Menu::url('/front/novo.php');
echo Ui::title('Central de Chamados', 'Fila de atendimento com SLA. Clique num indicador para ver a lista e numa linha para o resumo do chamado.',
    Ui::button('Novo chamado', $newUrl, 'ti-plus', 'btn-primary')
    . Ui::button('Visão clássica', Menu::nativeListUrl(), 'ti-list', 'btn-outline-secondary')
    . (Access::canConfigure() ? Ui::button('Diagnóstico de SLA', Menu::url('/front/sla.php'), 'ti-stethoscope', 'btn-outline-secondary') . Ui::button('Configuração', Menu::url('/front/config.php'), 'ti-settings', 'btn-outline-secondary') : ''), 'Chamados');

echo "<div class='ch-kpis'>"
    . Ui::kpi('Em aberto', (string) $k['open'], 'novos, em atendimento, pendentes', '#0ea5e9', 'k-open')
    . Ui::kpi('Novos', (string) $k['1'], 'aguardando início', '#22c55e', 'k-1')
    . Ui::kpi('Em atendimento', (string) ($k['2'] + $k['3']), $k['3'] ? "{$k['3']} planejados" : 'atribuídos', '#3b82f6', 'k-2')
    . Ui::kpi('Pendentes', (string) $k['4'], $topReason !== '' ? 'média ' . $avgPend . ' · ' . $topReason : 'aguardando terceiros', '#f59e0b', 'k-4')
    . Ui::kpi('Atrasados (SLA)', (string) $k['late'], $k['open'] ? round($k['late'] / max(1, $k['open']) * 100) . '% dos abertos' : 'nenhum em aberto', '#ef4444', 'k-late')
    . Ui::kpi('Sem técnico', (string) $k['noassign'], 'sem pessoa nem grupo', '#a855f7', 'k-noassign')
    . Ui::kpi('Meus chamados', (string) $k['mine'], 'atribuídos a mim', '#14b8a6', 'k-mine')
    . Ui::kpi('Solucionados', (string) $k['solved30'], "últimos 30 dias · {$k['closed30']} fechados", '#64748b', 'k-solved30')
    . '</div>';

$sel = fn (string $name, array $options, $value, string $blank = '') => Ui::select($name, array_map('strval', $options), (string) $value, '', $blank);
// período: prontos + os últimos 24 meses
$periodSelect = function (string $value) use ($e): string {
    $h = "<select class='form-select' name='period'><option value=''>Qualquer data</option><optgroup label='Períodos'>";
    foreach (Tickets::PERIODS as $k => $l) {
        $h .= "<option value='$k'" . ($k === $value ? ' selected' : '') . '>' . $e($l) . '</option>';
    }
    $h .= "</optgroup><optgroup label='Mês'>";
    foreach (Tickets::monthOptions() as $k => $l) {
        $h .= "<option value='" . $e($k) . "'" . ($k === $value ? ' selected' : '') . '>' . $e($l) . '</option>';
    }
    return $h . '</optgroup></select>';
};
$periodFields = fn (array $v) => Ui::filter('Período', $periodSelect($v['period']), 'min-width:200px')
    . "<div class='ch-custom'>" . Ui::filter('De', "<input class='form-control' type='date' name='from' value='" . $e($v['from']) . "'>") . '</div>'
    . "<div class='ch-custom'>" . Ui::filter('Até', "<input class='form-control' type='date' name='to' value='" . $e($v['to']) . "'>") . '</div>'
    . Ui::filter('Data de referência', $sel('dfield', Tickets::DATE_FIELDS, $v['dfield']), 'min-width:170px');
$moreOn = $f['ent'] || $f['req'] || $f['origin'] || $f['loc'] || $f['sort'] !== 'urgent' || $f['dfield'] !== 'date' || $f['priority'] || $f['type'] || $f['pend'];
$moreCount = count(array_filter([$f['ent'], $f['req'], $f['origin'], $f['loc'], $f['priority'], $f['type'], $f['pend'], $f['sort'] !== 'urgent']));
echo "<form method='get' class='card mb-3'><div class='card-body'><div class='ch-filters'>"
    . Ui::filter('Buscar', "<input class='form-control' type='search' name='q' placeholder='Número ou título' value='" . $e($f['q']) . "'>", 'min-width:220px;flex:1')
    . Ui::filter('Situação', $sel('status', Tickets::STATUS_FILTER, $f['status']), 'min-width:190px')
    . $periodFields($f)
    . Ui::filter('Técnico', $sel('tech', $opts['techs'], $f['tech'] ?: '', 'Todos'), 'min-width:180px')
    . Ui::filter('Grupo', $sel('group', $opts['groups'], $f['group'] ?: '', 'Todos'), 'min-width:180px')
    . Ui::filter('Categoria', $sel('cat', $opts['cats'], $f['cat'] ?: '', 'Todas'), 'min-width:200px')
    . Ui::filter('Agrupar por', $sel('by', Tickets::GROUPS, $f['by']))
    . "<div><button class='btn btn-primary' type='submit'><i class='ti ti-search me-1'></i>Filtrar</button></div></div>"
    . "<details class='ch-more'" . ($moreOn ? ' open' : '') . "><summary><i class='ti ti-adjustments-horizontal me-1'></i>Mais filtros" . ($moreCount ? " <span class='badge bg-primary-lt ms-1'>$moreCount</span>" : '') . "</summary><div class='ch-filters mt-2'>"
    . Ui::filter('Cliente / entidade', $sel('ent', $opts['ents'], $f['ent'] ?: '', 'Todas'), 'min-width:220px')
    . Ui::filter('Requerente', $sel('req', $opts['reqs'], $f['req'] ?: '', 'Todos'), 'min-width:200px')
    . Ui::filter('Origem', $sel('origin', $opts['origins'], $f['origin'] ?: '', 'Todas'), 'min-width:160px')
    . ($opts['locs'] ? Ui::filter('Localização', $sel('loc', $opts['locs'], $f['loc'] ?: '', 'Todas'), 'min-width:180px') : '')
    . Ui::filter('Prioridade', $sel('priority', array_map(fn ($p) => $p[0], Tickets::PRIORITY), $f['priority'] ?: '', 'Todas'))
    . Ui::filter('Tipo', $sel('type', [1 => 'Incidente', 2 => 'Requisição'], $f['type'] ?: '', 'Todos'))
    . (Pending::reasons(false) ? Ui::filter('Motivo de pendência', $sel('pend', array_map(fn ($r) => $r['name'], Pending::reasons(false)) + [-1 => Pending::NO_REASON[0]], $f['pend'] ?: '', 'Todos'), 'min-width:190px') : '')
    . Ui::filter('Ordenar', $sel('sort', Tickets::SORTS, $f['sort']), 'min-width:200px')
    . "<div><a class='btn btn-link' href='?'><i class='ti ti-eraser me-1'></i>Limpar filtros</a></div>"
    . '</div></details></div></form>';
if (($pt = Tickets::periodText($f)) !== '') {
    echo "<div class='ch-period-note'><i class='ti ti-calendar-event'></i>Período: <b>" . $e($pt) . "</b> <a href='?" . $e(http_build_query(array_diff_key($f, ['period' => 1, 'from' => 1, 'to' => 1, 'page' => 1]))) . "'>tirar</a></div>";
}

if ($truncated) {
    echo "<div class='alert alert-warning'>Mostrando os " . Tickets::LIST_LIMIT . " chamados atualizados mais recentemente. Use os filtros para refinar.</div>";
}

// ---------------------------------------------------------------- colunas (gaveta) e exportação
$params = array_diff_key($f, ['page' => 1]);
$qs = http_build_query($params);
$byGroup = [];
foreach ($catalog as $ck => [$cl, $cg, , $cd]) {
    $byGroup[$cg][$ck] = [$cl, $cd];
}
$onList = '';
foreach ($cols as $ck) {
    $onList .= "<li data-key='" . $e($ck) . "' draggable='true'><i class='ti ti-grip-vertical ch-colpick-grip'></i><span>" . $e($catalog[$ck][0]) . "</span>"
        . "<input type='hidden' name='cols[]' value='" . $e($ck) . "'>"
        . "<button type='button' class='ch-link' data-ch-colmove='-1' title='Subir' aria-label='Subir'><i class='ti ti-arrow-up'></i></button>"
        . "<button type='button' class='ch-link' data-ch-colmove='1' title='Descer' aria-label='Descer'><i class='ti ti-arrow-down'></i></button>"
        . "<button type='button' class='ch-link text-danger' data-ch-colmove='0' title='Tirar da tela' aria-label='Tirar da tela'><i class='ti ti-x'></i></button></li>";
}
$pick = '';
foreach ($byGroup as $gname => $list) {
    $pick .= "<fieldset class='ch-colpick-grp'><legend>" . $e($gname) . ($gname === 'Campos adicionais' ? " <small>(plugin Fields)</small>" : '') . '</legend>';
    foreach ($list as $ck => [$cl, $cd]) {
        $pick .= "<label class='ch-colpick-opt' data-search='" . $e(mb_strtolower($cl . ' ' . $cd . ' ' . $gname)) . "'><input type='checkbox' class='form-check-input' data-ch-col='" . $e($ck) . "' data-label='" . $e($cl) . "'"
            . (in_array($ck, $cols, true) ? ' checked' : '') . "><span><b>" . $e($cl) . '</b>' . ($cd !== '' ? '<small>' . $e($cd) . '</small>' : '') . '</span></label>';
    }
    $pick .= '</fieldset>';
}
Drawer::add('cols', 'Colunas da tabela', 'ti-columns-3', '#0ea5e9',
    Drawer::lead('Escolha as informações que aparecem em cada chamado e a ordem delas. Vale para você; o Excel e o PDF "da tela" saem com as mesmas colunas.')
    . "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-colpick'>" . Menu::csrf()
    . "<input type='hidden' name='do' value='cols_save'><input type='hidden' name='back' value='" . $e($qs) . "'>"
    . Drawer::section('Na tela, nesta ordem') . "<ol class='ch-colpick-on' data-ch-colorder>$onList</ol>"
    . "<div class='ch-colpick-empty small text-secondary'>Nenhuma coluna: a tabela mostra só o título.</div>"
    . Drawer::section('Adicionar informações')
    . "<input type='search' class='form-control form-control-sm mb-2' placeholder='Procurar campo (ex.: origem, satisfação, parceiro)' data-ch-colfilter aria-label='Procurar campo'>"
    . "<div class='ch-colpick-list'>$pick</div>"
    . (Access::canConfigure() ? "<label class='form-check mt-3'><input class='form-check-input' type='checkbox' name='for_all' value='1'><span class='form-check-label'>Usar também como padrão de quem ainda não escolheu as colunas</span></label>" : '')
    . "<div class='ch-dr-actions'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Aplicar</button>"
    . (Columns::customized() ? "<button class='btn btn-outline-secondary' type='submit' name='reset' value='1'><i class='ti ti-restore me-1'></i>Voltar ao padrão</button>" : '') . '</div>'
    . Html::closeForm(false));

// gaveta "Extrair relatório": formato, período, situação e ordem; os demais filtros da tela vão junto
$hidden = '';
foreach (array_diff_key($params, array_flip(['period', 'from', 'to', 'dfield', 'status', 'sort'])) as $hk => $hv) {
    if ($hv !== '' && $hv !== 0 && $hv !== null) {
        $hidden .= "<input type='hidden' name='" . $e($hk) . "' value='" . $e($hv) . "'>";
    }
}
$fmtCard = fn (string $val, string $icon, string $color, string $title, string $sub, bool $on = false) => "<label class='ch-fmt'><input type='radio' name='fmt' value='$val'" . ($on ? ' checked' : '') . ">"
    . "<span><i class='ti $icon' style='color:$color'></i><b>" . $e($title) . '</b><small>' . $e($sub) . '</small></span></label>';
$active = array_filter([Tickets::STATUS_FILTER[$f['status']] ?? '', $f['tech'] ? 'técnico' : '', $f['group'] ? 'grupo' : '', $f['cat'] ? 'categoria' : '', $f['ent'] ? 'entidade' : '', $f['req'] ? 'requerente' : '', $f['origin'] ? 'origem' : '', $f['q'] !== '' ? 'busca' : '']);
Drawer::add('export', 'Extrair relatório', 'ti-download', '#22c55e',
    Drawer::lead('Escolha o formato e o período. Saem todos os chamados do filtro (até ' . number_format(Tickets::LIST_LIMIT, 0, ',', '.') . '), não só a página.')
    . "<form method='get' action='" . $e(Menu::url('/front/exportar.php')) . "' class='ch-export'>" . $hidden
    . Drawer::section('Formato')
    . "<div class='ch-fmts'>" . $fmtCard('xlsx', 'ti-file-spreadsheet', '#16a34a', 'Excel', 'colunas da tela', true)
    . $fmtCard('xlsx_all', 'ti-table-export', '#16a34a', 'Excel completo', 'todas as ' . count($catalog) . ' colunas')
    . $fmtCard('pdf', 'ti-file-type-pdf', '#dc2626', 'PDF executivo', 'capa, resumo e lista') . '</div>'
    . Drawer::section('Período') . "<div class='ch-quick' data-ch-quick>"
    . implode('', array_map(fn ($k, $l) => "<button type='button' class='btn btn-sm btn-outline-secondary' data-period='$k'>" . $e($l) . '</button>', ['', 'm0', 'm1', 'l3', 'l6', 'l12', 'y0', 'o90'], ['Qualquer data', 'Este mês', 'Mês passado', 'Últimos 3 meses', 'Últimos 6 meses', 'Últimos 12 meses', 'Este ano', 'Mais antigos que 90 dias']))
    . "</div><div class='ch-filters ch-filters-col'>" . $periodFields($f) . '</div>'
    . Drawer::section('Quais chamados') . "<div class='ch-filters ch-filters-col'>"
    . Ui::filter('Situação', $sel('status', Tickets::STATUS_FILTER, $f['status']))
    . Ui::filter('Ordenar', $sel('sort', Tickets::SORTS, $f['sort']))
    . '</div>'
    . ($active ? "<div class='small text-secondary mt-2'><i class='ti ti-filter me-1'></i>Também valem os filtros da tela: " . $e(implode(', ', $active)) . '.</div>' : '')
    . "<div class='ch-dr-actions'><button class='btn btn-success' type='submit'><i class='ti ti-download me-1'></i>Baixar</button></div></form>");

echo "<div class='ch-toolbar'><span class='small text-secondary'>" . ($total ? "<b>$total</b> chamado" . ($total > 1 ? 's' : '') . ' · exibindo ' . (($page - 1) * $perPage + 1) . ' a ' . min($total, $page * $perPage) : '') . '</span>'
    . "<div class='ch-toolbar-actions'>"
    . "<button type='button' class='btn btn-outline-secondary' data-drawer='cols'><i class='ti ti-columns-3 me-1'></i>Colunas <span class='badge bg-secondary-lt ms-1'>" . count($cols) . '</span></button>'
    . "<button type='button' class='btn btn-outline-success' data-drawer='export'><i class='ti ti-download me-1'></i>Extrair relatório</button>"
    . '</div></div>';

$head = [];
foreach ($showCols as $ck) {
    $head[] = [$catalog[$ck][0], $catalog[$ck][2][0]];
}
echo Ui::mainTable($head, array_values($tables), 'Nenhum chamado com esses filtros.', 'minmax(380px, 2fr)');

echo Ui::pager($total, $page, $perPage, $params);
echo '</div>';
if (\Plugin::isPluginActive('ajuda') && class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
    echo \GlpiPlugin\Ajuda\Embed::assistant(['context' => ['subject' => 'chamados', 'screen' => 'painel']]);
}
Menu::footer();
