<?php
/**
 * Casos [Demo] de chamados com SLA/OLA para ver os relógios da ficha. Roda depois de demo_sla.php. Idempotente: apaga os
 * chamados "[Demo SLA]" e recria. Ajusta datas direto no banco para fixar o cenário (o GLPI só calcula pelo "agora").
 */
require __DIR__ . '/cli.php';
$find = fn (string $t, string $n) => (int) (($DB->request(['SELECT' => 'id', 'FROM' => $t, 'WHERE' => ['name' => $n]])->current()['id'] ?? 0));
$tto = $find('glpi_slas', '[Demo] SLA 1º atendimento 30 min');
$ttr = $find('glpi_slas', '[Demo] SLA solução 4 h');
$ola = $find('glpi_olas', '[Demo] OLA solução 2 h');
if (!$tto || !$ttr) {
    exit("Rode antes tools/demo_sla.php\n");
}
// níveis 24×7 para os casos contarem a qualquer hora; o calendário comercial fica só no último caso
$slm24 = $find('glpi_slms', '[Demo] SLM 24x7') ?: (int) (new SLM())->add(['name' => '[Demo] SLM 24x7', 'entities_id' => 0, 'is_recursive' => 1, 'calendars_id' => 0]);
$grp = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_groups', 'LIMIT' => 1])->current()['id'] ?? 0);
$mk = fn (string $cls, string $t, string $n, int $type, int $num, string $def) => $find($t, $n) ?: (int) (new $cls())->add(($cls === 'OLA' ? ['groups_id' => $grp] : []) + ['name' => $n, 'slms_id' => $slm24, 'entities_id' => 0, 'is_recursive' => 1, 'type' => $type, 'number_time' => $num, 'definition_time' => $def]);
$tto24 = $mk('SLA', 'glpi_slas', '[Demo] SLA 24x7 1º atendimento 30 min', SLM::TTO, 30, 'minute');
$ttr24 = $mk('SLA', 'glpi_slas', '[Demo] SLA 24x7 solução 4 h', SLM::TTR, 4, 'hour');
$ola24 = $mk('OLA', 'glpi_olas', '[Demo] OLA 24x7 solução 2 h', SLM::TTR, 2, 'hour');
foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['name' => ['LIKE', '[Demo SLA]%']]]) as $r) {
    (new Ticket())->delete(['id' => $r['id']], true);
}
$tech = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['name' => 'glpi']])->current()['id'] ?? 2);
$laOf = fn (int $o) => $DB->fieldExists('glpi_tickets', 'olas_id_ttr') ? ['olas_id_ttr' => $o] : ['_la_update' => 1, '_olas_id' => [$o]];
$ago = fn (int $min) => date('Y-m-d H:i:s', time() - $min * 60);
$ahead = fn (int $min) => date('Y-m-d H:i:s', time() + $min * 60);

// [título, aberto há N min, 1º atendimento vence em N min (negativo = passou), solução vence em N min, status, atribuído?, resposta há N min]
$casos = [
    ['No prazo (acabou de abrir)',            1, 29, 239, 1, false, null],
    ['Atenção: 1º atendimento em 25 min',     5, 25, 235, 1, false, null],
    ['Crítico: 1º atendimento em 8 min',     22,  8, 218, 1, false, null],
    ['1º atendimento estourado há 40 min',   70, -40, 170, 1, false, null],
    ['Solução estourada há 2 h',            360, -330, -120, 2, true, 330],
    ['Atribuído: 1º atendimento cumprido',   45, -15, 195, 2, true, 40],
    ['Pendente: SLA pausado',               100, -70, 140, 4, true, 90],
    ['Solucionado dentro do prazo',         120, -90, 120, 5, true, 100],
    ['Solucionado fora do prazo',           400, -370, -160, 5, true, 300],
    ['Calendário comercial (fora do expediente à noite)', 5, 25, 235, 1, false, null, true],
];
foreach ($casos as $c) {
    [$nome, $open, $dTto, $dTtr, $status, $assign, $reply] = $c;
    $comercial = $c[7] ?? false;
    $input = ['name' => "[Demo SLA] $nome", 'content' => 'Caso de teste dos relógios de SLA/OLA.', 'entities_id' => 0, 'slas_id_tto' => $comercial ? $tto : $tto24, 'slas_id_ttr' => $comercial ? $ttr : $ttr24, '_users_id_requester' => 2] + $laOf($comercial ? $ola : $ola24);
    if ($assign) {
        $input['_users_id_assign'] = $tech;
    }
    $t = new Ticket();
    $id = (int) $t->add($input);
    if (!$id) {
        echo "FALHOU: $nome\n";
        continue;
    }
    $set = ['date' => $ago($open), 'date_creation' => $ago($open), 'time_to_own' => $ahead($dTto), 'time_to_resolve' => $ahead($dTtr), 'status' => $status, 'takeintoaccountdate' => $reply === null ? null : $ago((int) $reply)];
    if ($status === 4) {
        $set['begin_waiting_date'] = $ago(30);
    }
    if ($status === 5) {
        $set['solvedate'] = $ago(20);
    }
    $DB->update('glpi_tickets', $set, ['id' => $id]);
    if ($DB->tableExists('glpi_items_olas')) {
        $DB->update('glpi_items_olas', ['start_time' => $ago($open), 'due_time' => $ahead($dTtr - 120)] + ($status === 4 ? ['waiting_start' => $ago(30)] : []) + ($status === 5 ? ['end_time' => $ago(20)] : []), ['itemtype' => 'Ticket', 'items_id' => $id, 'ola_type' => 0]);
    }
    echo "#$id $nome\n";
}
