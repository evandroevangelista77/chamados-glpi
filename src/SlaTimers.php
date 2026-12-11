<?php

namespace GlpiPlugin\Chamados;

/**
 * Relógios de SLA e OLA (SLO interno) de um chamado, para a ficha: um por prazo (1º atendimento, solução), em horas úteis
 * do calendário de cada nível, com pausa quando o chamado está pendente e "fora do expediente" quando o calendário não
 * está contando. Lê o que o GLPI gravou (time_to_own, time_to_resolve, OLAs); não recalcula prazos.
 *
 * OLA: no GLPI 11 fica no chamado (olas_id_tto/ttr, internal_time_to_own/resolve); no 12, em glpi_items_olas (várias).
 *
 * Cada relógio: kind (SLA|OLA|Prazo), label, name (nível), goal (meta em segundos úteis), left (segundos úteis até o prazo;
 * negativo = estourado), state (run|pause|off|met|missed), note, due (timestamp), cal (calendário, 0 = 24×7).
 */
class SlaTimers
{
    /** @return list<array<string,mixed>> */
    public static function for(array $t, ?array $pending = null, ?int $now = null): array
    {
        global $DB;
        $now ??= strtotime(Tickets::now());
        $entity = (int) ($t['entities_id'] ?? 0);
        $status = (int) ($t['status'] ?? 1);
        $open = in_array($status, [1, 2, 3, 4], true);
        $start = strtotime((string) $t['date']);
        $out = [];

        // 1º atendimento termina quando o GLPI registra a tomada em conta ou quando um responsável (técnico/grupo) é atribuído
        $own = ($t['takeintoaccountdate'] ?? null) ?: (!$open ? (($t['solvedate'] ?? null) ?: ($t['closedate'] ?? null)) : null);
        if (!$own && $open) {
            $assigned = countElementsInTable('glpi_tickets_users', ['tickets_id' => (int) $t['id'], 'type' => \CommonITILActor::ASSIGN])
                + countElementsInTable('glpi_groups_tickets', ['tickets_id' => (int) $t['id'], 'type' => \CommonITILActor::ASSIGN]);
            if ($assigned > 0) {
                $own = (string) ($t['date_mod'] ?: Tickets::now());
            }
        }
        $res = !$open ? (($t['solvedate'] ?? null) ?: ($t['closedate'] ?? null)) : null;
        $waitFrom = $status === 4 && !empty($t['begin_waiting_date']) ? strtotime((string) $t['begin_waiting_date']) : null;
        $reason = $pending ? Pending::label((int) ($pending['reasons_id'] ?? 0))[0] : '';

        $slaName = fn (int $id, string $table) => $id > 0 ? (string) \Dropdown::getDropdownName($table, $id) : '';

        // SLA: 1º atendimento e solução (com SLA gravado ou só o prazo digitado à mão)
        if (!empty($t['time_to_own'])) {
            $id = (int) ($t['slas_id_tto'] ?? 0);
            $out[] = self::build($id > 0 ? 'SLA' : 'Prazo', '1º atendimento', $slaName($id, 'glpi_slas'), self::cal($id, $entity, 'glpi_slas'), $start, strtotime((string) $t['time_to_own']), $own ? strtotime((string) $own) : null, null, '', $now);
        }
        if (!empty($t['time_to_resolve'])) {
            $id = (int) ($t['slas_id_ttr'] ?? 0);
            $out[] = self::build($id > 0 ? 'SLA' : 'Prazo', 'Solução', $slaName($id, 'glpi_slas'), self::cal($id, $entity, 'glpi_slas'), $start, strtotime((string) $t['time_to_resolve']), $res ? strtotime((string) $res) : null, $waitFrom, $reason, $now);
        }

        // OLA no GLPI 11 (colunas do chamado)
        if (array_key_exists('olas_id_ttr', $t)) {
            foreach (['tto' => ['olas_id_tto', 'internal_time_to_own', '1º atendimento interno', $own, null], 'ttr' => ['olas_id_ttr', 'internal_time_to_resolve', 'Solução interna', $res, $waitFrom]] as [$idKey, $dueKey, $label, $end, $wait]) {
                if ((int) ($t[$idKey] ?? 0) > 0 && !empty($t[$dueKey])) {
                    $id = (int) $t[$idKey];
                    $out[] = self::build('OLA', $label, $slaName($id, 'glpi_olas'), self::cal($id, $entity, 'glpi_olas'), $start, strtotime((string) $t[$dueKey]), $end ? strtotime((string) $end) : null, $wait, $reason, $now);
                }
            }
        } elseif ($DB->tableExists('glpi_items_olas')) {
            // GLPI 12: uma linha por OLA (ola_type: 1 = 1º atendimento, 0 = solução)
            foreach ($DB->request(['FROM' => 'glpi_items_olas', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => (int) $t['id']], 'ORDER' => 'id']) as $o) {
                if (empty($o['due_time'])) {
                    continue;
                }
                $id = (int) $o['olas_id'];
                $isTto = (int) $o['ola_type'] === 1;
                $startAt = !empty($o['start_time']) ? strtotime((string) $o['start_time']) : $start;
                $wait = !empty($o['waiting_start']) ? strtotime((string) $o['waiting_start']) : null;
                $out[] = self::build('OLA', $isTto ? '1º atendimento interno' : 'Solução interna', $slaName($id, 'glpi_olas'), self::cal($id, $entity, 'glpi_olas'), $startAt, strtotime((string) $o['due_time']),
                    !empty($o['end_time']) ? strtotime((string) $o['end_time']) : null, $wait, $reason, $now);
            }
        }
        return $out;
    }

    private static function cal(int $levelId, int $entity, string $table): int
    {
        if ($levelId > 0) {
            return BusinessTime::slaCalendar($levelId, $entity, $table);
        }
        $cid = BusinessTime::entityCalendar($entity);
        return BusinessTime::load($cid) === null ? 0 : $cid;
    }

    private static function build(string $kind, string $label, string $name, int $cal, int $start, int $due, ?int $end, ?int $waitFrom, string $reason, int $now): array
    {
        $goal = max(60, BusinessTime::seconds($cal, $start, $due));
        $base = ['kind' => $kind, 'label' => $label, 'name' => $name, 'goal' => $goal, 'due' => $due, 'cal' => $cal, 'start' => $start];
        if ($end !== null) {
            $used = BusinessTime::seconds($cal, $start, $end);
            $ok = $end <= $due;
            return $base + ['left' => $ok ? 0 : -BusinessTime::seconds($cal, $due, $end), 'state' => $ok ? 'met' : 'missed',
                'note' => ($ok ? 'Cumprido em ' : 'Estourou: levou ') . Tickets::hours($used) . ' (meta ' . Tickets::hours($goal) . ')'];
        }
        if ($waitFrom !== null) {
            $left = $waitFrom <= $due ? BusinessTime::seconds($cal, $waitFrom, $due) : -BusinessTime::seconds($cal, $due, $waitFrom);
            return $base + ['left' => $left, 'state' => 'pause', 'note' => 'Pausado' . ($reason !== '' ? ': ' . $reason : ' (chamado pendente)')];
        }
        $left = $now <= $due ? BusinessTime::seconds($cal, $now, $due) : -BusinessTime::seconds($cal, $due, $now);
        if ($left >= 0 && $cal > 0 && !BusinessTime::isWorking($cal, $now)) {
            return $base + ['left' => $left, 'state' => 'off', 'note' => 'Fora do expediente · volta a contar ' . self::nextWork($cal, $now)];
        }
        return $base + ['left' => $left, 'state' => 'run', 'note' => ''];
    }

    /** Quando o calendário volta a contar: "hoje 08:00", "amanhã 08:00", "segunda 08:00". */
    public static function nextWork(int $cal, int $now): string
    {
        $ts = $now;
        for ($i = 0; $i < 14 * 96 && !BusinessTime::isWorking($cal, $ts); $i++) {
            $ts += 900;
        }
        while (BusinessTime::isWorking($cal, $ts - 60)) {
            $ts -= 60;
        }
        $days = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
        $d = date('Y-m-d', $ts);
        $word = $d === date('Y-m-d', $now) ? 'hoje' : ($d === date('Y-m-d', $now + DAY_TIMESTAMP) ? 'amanhã' : $days[(int) date('w', $ts)] . ' ' . date('d/m', $ts));
        return $word . ' ' . date('H:i', $ts);
    }

    /** O mais urgente que ainda corre (para a "próxima ação"): menor tempo restante entre os relógios abertos. */
    public static function worst(array $timers): ?array
    {
        $live = array_filter($timers, fn ($x) => in_array($x['state'], ['run', 'off'], true));
        if (!$live) {
            return null;
        }
        usort($live, fn ($a, $b) => $a['left'] <=> $b['left']);
        return $live[0];
    }

    /** Texto curto de um tempo restante em horas úteis: "52 min", "3 h 20 min", "estourou há 18 min". */
    public static function leftText(array $x): string
    {
        return $x['left'] < 0 ? 'estourou há ' . Tickets::hours(abs($x['left'])) : Tickets::hours($x['left']);
    }
}
