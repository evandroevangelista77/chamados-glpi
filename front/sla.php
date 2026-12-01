<?php

/**
 * Diagnóstico de SLA: por que o prazo não respeita o calendário (fuso, nível de SLA com outro calendário, SLM 24×7,
 * entidade sem calendário, cache do calendário, feriados) e quais chamados em aberto estão com o prazo divergente.
 * Inclui um simulador: "chamado aberto em X com o SLA Y vence quando?".
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\BusinessTime;
use GlpiPlugin\Chamados\Drawer;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\SlaCheck;
use GlpiPlugin\Chamados\Tickets;
use GlpiPlugin\Chamados\Ui;

Menu::guard(Access::canConfigure());
global $DB;
$e = fn ($v) => Ui::e($v);
$findings = SlaCheck::run();
$bad = SlaCheck::mismatches();
$sev = array_count_values(array_column($findings, 'sev')) + [3 => 0, 2 => 0, 1 => 0, 0 => 0];

// ---------------------------------------------------------------- simulador
$slas = [];
foreach ($DB->request(['SELECT' => ['glpi_slas.id', 'glpi_slas.name', 'glpi_slas.type', 'glpi_slms.name AS slm'], 'FROM' => 'glpi_slas',
    'LEFT JOIN' => ['glpi_slms' => ['ON' => ['glpi_slas' => 'slms_id', 'glpi_slms' => 'id']]], 'ORDER' => ['glpi_slms.name', 'glpi_slas.name']]) as $s) {
    $slas[(int) $s['id']] = $s['slm'] . ' › ' . $s['name'] . ((int) $s['type'] === SLM::TTR ? ' (solução)' : ' (assumir)');
}
$simSla = (int) ($_GET['sim_sla'] ?? array_key_first($slas) ?? 0);
$simStart = (string) ($_GET['sim_start'] ?? date('Y-m-d\TH:i', strtotime('next friday 17:01')));
$simEntity = (int) ($_GET['sim_entity'] ?? ($_SESSION['glpiactive_entity'] ?? 0));
$sim = $simSla && isset($_GET['sim']) ? SlaCheck::simulate($simSla, date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $simStart))), $simEntity) : null;
$days = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
$when = fn (?string $d) => $d ? $days[(int) date('w', strtotime($d))] . ', ' . date('d/m/Y H:i', strtotime($d)) : '—';

// ---------------------------------------------------------------- gavetas
$probItems = fn (array $list) => array_map(fn ($f) => [$f['title'], $f['area'] . ' · ' . mb_strimwidth($f['detail'], 0, 140, '…'), Ui::badge(SlaCheck::SEV[$f['sev']][0], SlaCheck::SEV[$f['sev']][1]), '', SlaCheck::SEV[$f['sev']][1]], $list);
Drawer::add('crit', 'Problemas críticos', 'ti-alert-octagon', '#ef4444', Drawer::list($probItems(array_filter($findings, fn ($f) => $f['sev'] === 3)), 'Fazem o prazo ignorar o calendário. Corrija primeiro.', '', '', 'Nenhum problema crítico.'));
Drawer::add('warn', 'Pontos de atenção', 'ti-alert-triangle', '#f59e0b', Drawer::list($probItems(array_filter($findings, fn ($f) => $f['sev'] === 2)), 'Podem ser intencionais (ex.: SLA 24×7 para incidente crítico), mas confira.', '', '', 'Nada aqui.'));
Drawer::add('tk', 'Chamados com prazo divergente', 'ti-clock-exclamation', '#a855f7', Drawer::list(array_map(fn ($t) => ["#{$t['id']} · {$t['name']}",
    'gravado ' . Tickets::dt($t['diff']['ttr'][0] ?? $t['diff']['tto'][0]) . ' · calculado ' . Tickets::dt($t['diff']['ttr'][1] ?? $t['diff']['tto'][1]), '', Menu::ticketUrl((int) $t['id']), '#a855f7'], array_values($bad)),
    'Em aberto, com o prazo gravado diferente do que o GLPI calcula hoje com o calendário atual.', '', '', 'Nenhum chamado divergente.'));

// ---------------------------------------------------------------- tela
Menu::header('Diagnóstico de SLA');
echo "<div class='ch-dash'>";
echo Ui::title('Diagnóstico de SLA', 'Por que o prazo não respeita o calendário do cliente, e quais chamados estão com o prazo errado. Nada é alterado sem você clicar em corrigir.',
    Ui::button('Painel', Menu::url('/front/painel.php'), 'ti-arrow-left', 'btn-outline-secondary') . Ui::button('Configuração', Menu::url('/front/config.php'), 'ti-settings', 'btn-outline-secondary'), 'Chamados');

echo "<div class='ch-kpis'>"
    . Ui::kpi('Críticos', (string) $sev[3], 'fazem o SLA ignorar o calendário', '#ef4444', 'crit')
    . Ui::kpi('Atenção', (string) $sev[2], '24×7, feriados, entidades', '#f59e0b', 'warn')
    . Ui::kpi('Prazos divergentes', (string) count($bad), 'chamados em aberto', '#a855f7', 'tk')
    . Ui::kpi('Hora do servidor', date('H:i'), date_default_timezone_get(), '#0ea5e9')
    . '</div>';

// simulador
echo "<form method='get' class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-calculator me-1'></i>Simulador: quando o SLA vence?</h3></div><div class='card-body ch-filters'>"
    . "<input type='hidden' name='sim' value='1'>"
    . Ui::filter('SLA', Ui::select('sim_sla', array_map('strval', $slas), (string) $simSla), 'min-width:280px;flex:1')
    . Ui::filter('Chamado aberto em', "<input class='form-control' type='datetime-local' name='sim_start' value='" . $e($simStart) . "'>")
    . Ui::filter('Entidade do chamado', Ui::select('sim_entity', array_map('strval', Tickets::entityOptions()), (string) $simEntity), 'min-width:220px')
    . "<div><button class='btn btn-primary' type='submit'><i class='ti ti-search me-1'></i>Simular</button></div></div>";
if ($sim) {
    $ok = $sim['calendar'] !== '24×7';
    echo "<div class='card-body border-top'><div class='ch-sim'>"
        . "<div class='ch-sim-step'><span>Abertura</span><b>" . $e($when(date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $simStart))))) . '</b></div><i class="ti ti-arrow-right"></i>'
        . "<div class='ch-sim-step'><span>Começa a contar</span><b>" . $e($when($sim['starts'])) . '</b></div><i class="ti ti-arrow-right"></i>'
        . "<div class='ch-sim-step due'><span>Vence</span><b>" . $e($when($sim['due'])) . '</b></div></div>'
        . "<div class='small text-secondary mt-2'>Conta pelo " . $e($sim['mode']) . ($ok ? ' → calendário <b>' . $e($sim['calendar']) . '</b>' : ' → <b class="text-danger">24×7</b>')
        . ' · SLA de ' . $e($sim['definition']) . ' · ' . $e(Tickets::hours($sim['business'])) . ' úteis em ' . $e(BusinessTime::human($sim['wall'])) . ' corridos. Cálculo feito pelo próprio GLPI (SLA::computeDate).</div></div>';
} elseif (!$slas) {
    echo "<div class='card-body border-top text-secondary'>Nenhum SLA cadastrado.</div>";
}
echo '</form>';

// constatações em Tabela principal
$groups = [];
foreach ($findings as $i => $f) {
    $groups[$f['area']] ??= ['title' => $f['area'], 'color' => ['Fuso horário' => '#0ea5e9', 'SLA' => '#6366f1', 'Calendários' => '#14b8a6', 'Entidades' => '#f97316'][$f['area']] ?? '#64748b', 'rows' => []];
    [$sl, $sc] = SlaCheck::SEV[$f['sev']];
    $fix = $f['fix'] ? Menu::actionForm($f['fix']['do'], array_diff_key($f['fix'], ['do' => 1]), "<button class='btn btn-sm btn-primary' type='submit'><i class='ti ti-tool me-1'></i>Corrigir</button>", 'd-inline', 'Aplicar a correção agora?') : '';
    $groups[$f['area']]['rows'][] = ['name' => $f['title'], 'sub' => $f['detail'], 'url' => '', 'late' => $f['sev'] === 3, 'cells' => [[Ui::stCell($sl, $sc), 'ch-cell-st'], [$fix, '']]];
}
echo "<h3 class='mt-4 mb-2'>Configuração</h3>";
echo Ui::mainTable([['Situação', '140px'], ['Ação', '130px']], array_values($groups), 'Nada para verificar.');

// chamados divergentes
echo "<div class='d-flex justify-content-between align-items-end mt-4 mb-2'><div><h3 class='mb-0'>Chamados com prazo divergente</h3><div class='small text-secondary'>Em aberto, com o prazo gravado diferente do que o GLPI calcula hoje. Depois de corrigir a configuração acima, recalcule aqui.</div></div>"
    . ($bad ? Menu::actionForm('sla_recalc_all', [], "<button class='btn btn-primary' type='submit'><i class='ti ti-refresh me-1'></i>Recalcular todos (" . count($bad) . ')</button>', 'd-inline', 'Regravar o prazo de ' . count($bad) . ' chamado(s) com o calendário atual? Fica registrado no histórico de cada chamado.') : '') . '</div>';
$rows = [];
foreach ($bad as $id => $t) {
    [$old, $new] = $t['diff']['ttr'] ?? $t['diff']['tto'];
    $label = isset($t['diff']['ttr']) ? 'Solução' : 'Assumir';
    $rows[] = ['name' => $t['name'], 'sub' => "#$id · " . Tickets::entityName((int) $t['entities_id']) . ' · aberto ' . $when($t['date']), 'url' => Menu::ticketUrl($id), 'late' => strtotime($new) < strtotime($old),
        'cells' => [[$e($label), 'small'], ["<span class='text-secondary'>" . $e(Tickets::dt($old)) . '</span>', 'small'], ['<b>' . $e(Tickets::dt($new)) . '</b>', 'small'],
            [Menu::actionForm('sla_recalc', ['tickets_id' => $id], "<button class='btn btn-sm btn-outline-primary' type='submit'><i class='ti ti-refresh me-1'></i>Recalcular</button>"), '']]];
}
echo Ui::mainTable([['Prazo', '90px'], ['Gravado', '140px'], ['Calculado hoje', '140px'], ['', '130px']], $rows ? [['title' => 'Divergentes', 'color' => '#a855f7', 'rows' => $rows]] : [], 'Nenhum chamado em aberto com prazo divergente.');
echo '</div>';
Menu::footer();
