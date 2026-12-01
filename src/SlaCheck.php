<?php

namespace GlpiPlugin\Chamados;

use SLA;

/**
 * Diagnóstico de SLA: procura o que faz o prazo do GLPI ignorar o calendário e oferece a correção.
 *
 *  1. Fuso horário: PHP e banco com relógios diferentes, ou PHP em UTC (o expediente 08–17 vira 05–14 em Brasília).
 *  2. Nível de SLA/OLA com calendário diferente do SLM: a lista do SLM mostra o calendário do SLM, mas o GLPI calcula
 *     pelo calendário gravado no nível (glpi_slas / glpi_olas). Se o nível ficou com 0, conta 24×7 sem aviso.
 *  3. SLM em 24×7 (sem calendário) ou com calendário sem nenhum dia útil (o GLPI cai para 24×7 em silêncio).
 *  4. "Calendário do chamado" com entidade sem calendário (Entidade → Assistência): 24×7 para os chamados dela.
 *  5. Cache de duração do calendário desatualizado (o GLPI usa no SLA em dias) e calendário sem feriados futuros.
 *  6. Chamados em aberto cujo prazo gravado não bate com o que o GLPI calcularia hoje (configuração corrigida depois).
 */
class SlaCheck
{
    public const SEV = [3 => ['Crítico', '#ef4444'], 2 => ['Atenção', '#f59e0b'], 1 => ['Informação', '#3b82f6'], 0 => ['OK', '#22c55e']];

    /** Uma constatação: [área, severidade, título, detalhe, ação (do, campos) ou null]. */
    private static function f(string $area, int $sev, string $title, string $detail, ?array $fix = null): array
    {
        return compact('area', 'sev', 'title', 'detail', 'fix');
    }

    public static function calName(int $id): string
    {
        return $id > 0 ? (string) \Dropdown::getDropdownName('glpi_calendars', $id) : '24×7';
    }

    /** Modo de contagem legível de um SLM ou nível. */
    public static function mode(array $row): string
    {
        if ((int) $row['use_ticket_calendar']) {
            return 'calendário do chamado (entidade)';
        }
        return (int) $row['calendars_id'] > 0 ? 'calendário "' . self::calName((int) $row['calendars_id']) . '"' : '24×7 (sem calendário)';
    }

    public static function run(): array
    {
        return array_merge(self::timezone(), self::levels(), self::calendars(), self::entities());
    }

    // ------------------------------------------------------------------ 1. fuso horário
    public static function timezone(): array
    {
        global $DB;
        $out = [];
        $php = date_default_timezone_get();
        $row = $DB->doQuery('SELECT NOW() AS n, @@session.time_zone AS s, @@system_time_zone AS y')->fetch_assoc();
        $diff = abs(time() - strtotime((string) $row['n']));
        if ($diff > 120) {
            $out[] = self::f('Fuso horário', 3, 'Relógio do banco e do PHP diferem ' . BusinessTime::human($diff),
                "PHP ($php) marca " . date('d/m/Y H:i') . ' e o banco marca ' . date('d/m/Y H:i', strtotime((string) $row['n'])) . ' (fuso do banco: ' . $row['s'] . '/' . $row['y'] . '). '
                . 'O chamado é gravado num fuso e o calendário é lido em outro, deslocando o início e o fim do expediente. Acerte o fuso do PHP (date.timezone, web e CLI) e do banco, ou ative o suporte a fusos do GLPI (php bin/console database:enable_timezones).');
        }
        if (in_array($php, ['UTC', 'Etc/UTC', 'GMT'], true)) {
            $out[] = self::f('Fuso horário', 3, 'PHP está em UTC',
                'O expediente do calendário (ex.: 08:00–17:00) é comparado com a hora UTC: em Brasília vira 05:00–14:00. Configure date.timezone = America/Sao_Paulo no php.ini do Apache e da linha de comando (cron).');
        }
        if (!$out) {
            $out[] = self::f('Fuso horário', 0, "PHP e banco no mesmo horário ($php)", 'Hora do PHP ' . date('d/m/Y H:i') . ' = hora do banco.');
        }
        return $out;
    }

    // ------------------------------------------------------------------ 2 e 3. SLM e níveis
    public static function levels(): array
    {
        global $DB;
        $out = [];
        $slms = [];
        foreach ($DB->request(['FROM' => 'glpi_slms']) as $s) {
            $slms[(int) $s['id']] = $s;
        }
        if (!$slms) {
            return [self::f('SLA', 1, 'Nenhum SLM cadastrado', 'Sem SLM/SLA, os prazos são digitados à mão e não seguem calendário algum.')];
        }
        foreach ($slms as $slm) {
            if (!(int) $slm['use_ticket_calendar'] && !(int) $slm['calendars_id']) {
                $out[] = self::f('SLA', 2, "SLM \"{$slm['name']}\" conta 24×7",
                    'O SLM está sem calendário: noites, fins de semana e feriados contam no prazo. Se o cliente atende em horário comercial, escolha o calendário no SLM (ou "Calendário do chamado").');
            } elseif (!(int) $slm['use_ticket_calendar'] && BusinessTime::load((int) $slm['calendars_id']) === null) {
                $out[] = self::f('SLA', 3, "SLM \"{$slm['name']}\": calendário sem dia útil",
                    'O calendário "' . self::calName((int) $slm['calendars_id']) . '" não tem nenhuma faixa de horário. Nesse caso o GLPI ignora o calendário e conta 24×7, sem avisar.');
            }
        }
        foreach (['glpi_slas' => 'SLA', 'glpi_olas' => 'OLA'] as $table => $kind) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            foreach ($DB->request(['FROM' => $table]) as $l) {
                $slm = $slms[(int) $l['slms_id']] ?? null;
                if (!$slm) {
                    continue;
                }
                $same = (int) $l['use_ticket_calendar'] === (int) $slm['use_ticket_calendar']
                    && ((int) $l['use_ticket_calendar'] || (int) $l['calendars_id'] === (int) $slm['calendars_id']);
                if (!$same) {
                    $out[] = self::f('SLA', 3, "$kind \"{$l['name']}\" calcula com outro calendário",
                        'A tela do SLM "' . $slm['name'] . '" mostra ' . self::mode($slm) . ', mas o prazo é calculado pelo nível, que está com ' . self::mode($l)
                        . '. Acontece com níveis criados em versões antigas ou importados. A correção copia o calendário do SLM para o nível (prazos já gravados não mudam: recalcule-os depois).',
                        ['do' => 'sla_align', 'table' => $table, 'level' => (int) $l['id']]);
                }
                if ((int) $l['end_of_working_day'] && !in_array($l['definition_time'], ['day', 'month'], true)) {
                    $out[] = self::f('SLA', 1, "$kind \"{$l['name']}\": \"fim do expediente\" ignorado", 'A opção só vale para prazos em dias ou meses.');
                }
            }
        }
        if (!$out) {
            $out[] = self::f('SLA', 0, 'SLMs e níveis usam o mesmo calendário', count($slms) . ' SLM(s) conferido(s).');
        }
        return $out;
    }

    // ------------------------------------------------------------------ 5. calendários
    public static function calendars(): array
    {
        global $DB;
        $out = [];
        $year = date('Y');
        foreach ($DB->request(['FROM' => 'glpi_calendars']) as $c) {
            $id = (int) $c['id'];
            $cal = BusinessTime::load($id);
            if ($cal === null) {
                $out[] = self::f('Calendários', 2, "Calendário \"{$c['name']}\" sem horário", 'Sem faixas de horário: qualquer SLA que o use conta 24×7.');
                continue;
            }
            // cache de duração por dia da semana (o GLPI usa no SLA em dias)
            $expected = array_fill(0, 7, 0);
            foreach ($cal['seg'] as $dow => $segs) {
                foreach ($segs as [$b, $e]) {
                    $expected[$dow] += strtotime("2000-01-01 $e") - strtotime("2000-01-01 $b");
                }
            }
            $stored = json_decode((string) $c['cache_duration'], true);
            if (!is_array($stored) || array_map('intval', $stored) !== $expected) {
                $out[] = self::f('Calendários', 3, "Calendário \"{$c['name']}\": cache de duração desatualizado",
                    'O GLPI guarda quantas horas úteis cada dia tem e usa isso nos SLAs em dias. O guardado (' . json_encode($stored) . ') não bate com as faixas (' . json_encode($expected) . '). Acontece quando as faixas são alteradas direto no banco ou importadas.',
                    ['do' => 'cal_cache', 'calendar' => $id]);
            }
            $future = 0;
            foreach ($cal['hol'] as [$b, $e, $perpetual]) {
                if ($perpetual || $e >= "$year-01-01") {
                    $future++;
                }
            }
            if (!$future) {
                $out[] = self::f('Calendários', 2, "Calendário \"{$c['name']}\" sem feriados em $year",
                    'Feriados nacionais e locais contam como dia útil no prazo. Cadastre-os em Configurar → Listas suspensas → Feriados e ligue ao calendário (aba Feriados); os fixos podem ser "perpétuos".');
            }
            $days = implode(', ', array_map(fn ($d) => ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][$d] . ' ' . implode('/', array_map(fn ($s) => substr($s[0], 0, 5) . '–' . substr($s[1], 0, 5), $cal['seg'][$d])), array_keys($cal['seg'])));
            $out[] = self::f('Calendários', 0, "Calendário \"{$c['name']}\"", "Expediente: $days · " . count($cal['hol']) . ' feriado(s) ligado(s).');
        }
        return $out;
    }

    // ------------------------------------------------------------------ 4. entidades ("calendário do chamado")
    public static function entities(): array
    {
        global $DB;
        $out = [];
        $uses = countElementsInTable('glpi_slms', ['use_ticket_calendar' => 1]) > 0;
        if (!$uses) {
            return [];
        }
        $missing = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_entities', 'ORDER' => 'completename']) as $e) {
            if (BusinessTime::load(BusinessTime::entityCalendar((int) $e['id'])) === null) {
                $missing[] = $e['completename'];
            }
        }
        if ($missing) {
            $out[] = self::f('Entidades', 3, count($missing) . ' entidade(s) sem calendário',
                'Há SLM com "calendário do chamado", e estas entidades (com a herança aplicada) não têm calendário: os chamados delas contam 24×7. '
                . 'Defina em Entidade → Assistência → Calendário: ' . implode('; ', array_slice($missing, 0, 15)) . (count($missing) > 15 ? '…' : '') . '.');
        } else {
            $out[] = self::f('Entidades', 0, 'Todas as entidades têm calendário', 'Os SLMs com "calendário do chamado" usam o calendário da entidade.');
        }
        return $out;
    }

    // ------------------------------------------------------------------ 6. chamados com prazo divergente

    /** Prazo que o GLPI calcularia hoje para o SLA do chamado (mesma conta de Ticket::getDatasToAddSLA). */
    public static function expected(array $t, string $type = 'ttr'): ?string
    {
        $slaId = (int) ($type === 'ttr' ? $t['slas_id_ttr'] : $t['slas_id_tto']);
        $sla = new SLA();
        if ($slaId <= 0 || !$sla->getFromDB($slaId)) {
            return null;
        }
        $sla->setTicketCalendar(BusinessTime::entityCalendar((int) $t['entities_id']));
        return $sla->computeDate((string) $t['date'], (int) ($t['sla_waiting_duration'] ?? 0));
    }

    /** Chamados em aberto (das entidades ativas) com prazo gravado diferente do calculado. */
    public static function mismatches(int $limit = 500): array
    {
        global $DB;
        $out = [];
        $crit = Tickets::base();
        $crit['WHERE'][] = ['glpi_tickets.status' => Tickets::OPEN];
        $crit['WHERE'][] = ['OR' => [['glpi_tickets.slas_id_ttr' => ['>', 0]], ['glpi_tickets.slas_id_tto' => ['>', 0]]]];
        $crit['SELECT'] = array_map(fn ($c) => "glpi_tickets.$c", ['id', 'name', 'entities_id', 'date', 'status', 'slas_id_ttr', 'slas_id_tto', 'time_to_resolve', 'time_to_own', 'sla_waiting_duration', 'takeintoaccount_delay_stat']);
        $crit['DISTINCT'] = true;
        $crit['ORDER'] = ['glpi_tickets.date DESC'];
        $crit['LIMIT'] = 3000;
        foreach ($DB->request($crit) as $t) {
            $row = null;
            foreach (['ttr' => 'time_to_resolve', 'tto' => 'time_to_own'] as $type => $field) {
                if ($type === 'tto' && (int) $t['takeintoaccount_delay_stat'] > 0) {
                    continue;   // já assumido: o prazo de atendimento não importa mais
                }
                $exp = self::expected($t, $type);
                if ($exp !== null && $t[$field] && abs(strtotime($exp) - strtotime((string) $t[$field])) > 60) {
                    $row ??= $t + ['diff' => []];
                    $row['diff'][$type] = [(string) $t[$field], $exp];
                }
            }
            if ($row) {
                $out[(int) $t['id']] = $row;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** Regrava os prazos do chamado com o cálculo atual do GLPI e refaz os níveis de escalonamento do SLA. */
    public static function recalc(int $id): bool
    {
        global $DB;
        $ticket = new \Ticket();
        if (!$ticket->getFromDB($id) || !in_array((int) $ticket->fields['status'], Tickets::OPEN, true)) {
            return false;
        }
        $t = $ticket->fields;
        $set = [];
        $log = [];
        foreach (['ttr' => ['time_to_resolve', \SLM::TTR, 'Prazo de solução'], 'tto' => ['time_to_own', \SLM::TTO, 'Prazo para assumir']] as $type => [$field, $slmType, $label]) {
            $exp = self::expected($t, $type);
            if ($exp !== null && $exp !== $t[$field]) {
                $set[$field] = $exp;
                $log[] = "$label recalculado pelo calendário: " . Tickets::dt($t[$field]) . ' → ' . Tickets::dt($exp);
            }
        }
        if (!$set) {
            return false;
        }
        $DB->update('glpi_tickets', $set, ['id' => $id]);
        if (isset($set['time_to_resolve']) && (int) $t['slas_id_ttr'] > 0) {
            $ticket->getFromDB($id);
            SLA::deleteLevelsToDo($ticket);
            $ticket->manageSlaLevel((int) $t['slas_id_ttr']);
        }
        foreach ($log as $msg) {
            \Log::history($id, 'Ticket', [0, '', $msg . ' (Central de Chamados)'], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
        return true;
    }

    /** Simulador: em que dia/hora o SLA venceria para um chamado aberto em $start (na entidade $entity). */
    public static function simulate(int $slaId, string $start, int $entity): ?array
    {
        $sla = new SLA();
        if (!$sla->getFromDB($slaId)) {
            return null;
        }
        $entCal = BusinessTime::entityCalendar($entity);
        $sla->setTicketCalendar($entCal);
        $cid = (int) $sla->fields['calendars_id'];
        $usable = $cid > 0 && BusinessTime::load($cid) !== null;
        $due = $sla->computeDate($start, 0);
        $startTs = strtotime($start);
        $first = $startTs;
        if ($usable && !BusinessTime::isWorking($cid, $startTs)) {
            for ($t = $startTs - $startTs % 60; $t < $startTs + 40 * DAY_TIMESTAMP; $t += 60) {
                if (BusinessTime::isWorking($cid, $t)) {
                    $first = $t;
                    break;
                }
            }
        }
        return [
            'due' => $due, 'calendar' => $usable ? self::calName($cid) : '24×7', 'mode' => self::mode($sla->fields + ['use_ticket_calendar' => $sla->fields['use_ticket_calendar']]),
            'starts' => date('Y-m-d H:i:s', $first), 'delay' => (int) $sla->getTime(), 'definition' => $sla->fields['number_time'] . ' ' . $sla->fields['definition_time'],
            'business' => $due ? BusinessTime::seconds($usable ? $cid : 0, $startTs, strtotime($due)) : 0, 'wall' => $due ? strtotime($due) - $startTs : 0,
        ];
    }
}
