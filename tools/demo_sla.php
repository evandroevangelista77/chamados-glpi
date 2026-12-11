<?php
/** Dados [Demo]: calendário seg-sex 08-17, SLM, SLA (1º atendimento 30 min, solução 4 h) e OLA (solução 2 h), aplicados a um chamado novo. Idempotente por nome. */
require __DIR__ . '/cli.php';
$find = fn (string $t, string $n) => (int) (($DB->request(['SELECT' => 'id', 'FROM' => $t, 'WHERE' => ['name' => $n]])->current()['id'] ?? 0));
$cid = $find('glpi_calendars', '[Demo] seg-sex 08-17');
if (!$cid) {
    $cid = (int) (new Calendar())->add(['name' => '[Demo] seg-sex 08-17', 'entities_id' => 0, 'is_recursive' => 1]);
    for ($d = 1; $d <= 5; $d++) {
        (new CalendarSegment())->add(['calendars_id' => $cid, 'entities_id' => 0, 'day' => $d, 'begin' => '08:00:00', 'end' => '17:00:00']);
    }
}
$slm = $find('glpi_slms', '[Demo] SLM') ?: (int) (new SLM())->add(['name' => '[Demo] SLM', 'entities_id' => 0, 'is_recursive' => 1, 'calendars_id' => $cid]);
$grp = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_groups', 'LIMIT' => 1])->current()['id'] ?? 0);
$mk = fn (string $cls, string $t, string $n, int $type, int $num, string $def) => $find($t, $n) ?: (int) (new $cls())->add(($cls === 'OLA' ? ['groups_id' => $grp] : []) + ['name' => $n, 'slms_id' => $slm, 'entities_id' => 0, 'is_recursive' => 1, 'type' => $type, 'number_time' => $num, 'definition_time' => $def]);
$tto = $mk('SLA', 'glpi_slas', '[Demo] SLA 1º atendimento 30 min', SLM::TTO, 30, 'minute');
$ttr = $mk('SLA', 'glpi_slas', '[Demo] SLA solução 4 h', SLM::TTR, 4, 'hour');
$ola = $mk('OLA', 'glpi_olas', '[Demo] OLA solução 2 h', SLM::TTR, 2, 'hour');
$t = new Ticket();
$id = (int) $t->add(['name' => '[Demo] Chamado com SLA e OLA', 'content' => 'Teste visual dos relógios de prazo.', 'entities_id' => 0, 'slas_id_tto' => $tto, 'slas_id_ttr' => $ttr, ...(array_key_exists('olas_id_ttr', (new Ticket())->fields ?: []) || $DB->fieldExists('glpi_tickets', 'olas_id_ttr') ? ['olas_id_ttr' => $ola] : ['_la_update' => 1, '_olas_id' => [$ola]]), '_users_id_requester' => 2]);
echo "calendário $cid · SLM $slm · SLA $tto/$ttr · OLA $ola · chamado #$id\n";
