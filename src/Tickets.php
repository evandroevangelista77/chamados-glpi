<?php

namespace GlpiPlugin\Chamados;

use CommonITILActor;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Ticket;

/**
 * Leitura dos chamados para o painel: sempre dentro das entidades ativas e do que o perfil pode ver
 * (Ticket::getCriteriaFromProfile, a mesma regra da busca nativa).
 */
class Tickets
{
    public const OPEN = [1, 2, 3, 4];
    public const LIST_LIMIT = 3000;

    public const STATUS = [
        1 => ['Novo', '#22c55e', 'ti-circle-dot'],
        2 => ['Em atendimento', '#3b82f6', 'ti-player-play'],
        3 => ['Planejado', '#6366f1', 'ti-calendar-event'],
        4 => ['Pendente', '#f59e0b', 'ti-player-pause'],
        5 => ['Solucionado', '#14b8a6', 'ti-circle-check'],
        6 => ['Fechado', '#64748b', 'ti-archive'],
    ];

    public const PRIORITY = [
        6 => ['Maior', '#991b1b'],
        5 => ['Muito alta', '#ef4444'],
        4 => ['Alta', '#f97316'],
        3 => ['Média', '#eab308'],
        2 => ['Baixa', '#38bdf8'],
        1 => ['Muito baixa', '#94a3b8'],
    ];

    public const GROUPS = ['status' => 'Status', 'sla' => 'Prazo (SLA)', 'priority' => 'Prioridade', 'tech' => 'Técnico', 'pend' => 'Motivo de pendência'];

    public const STATUS_FILTER = [
        'open' => 'Em aberto (todos)', 'late' => 'Atrasados (SLA)', 'noassign' => 'Sem técnico', 'mine' => 'Atribuídos a mim',
        '1' => 'Novos', '2' => 'Em atendimento', '3' => 'Planejados', '4' => 'Pendentes', 'solved30' => 'Solucionados (30 dias)', 'closed30' => 'Fechados (30 dias)', 'all' => 'Todos',
    ];

    /** Data usada pelo período. */
    public const DATE_FIELDS = ['date' => 'Abertura', 'date_mod' => 'Última atualização', 'solvedate' => 'Solução', 'closedate' => 'Fechamento', 'time_to_resolve' => 'Prazo de solução'];

    public const SORTS = ['urgent' => 'Mais urgentes primeiro', 'oldest' => 'Mais antigos primeiro', 'newest' => 'Mais recentes primeiro', 'updated' => 'Atualizados há mais tempo'];

    /** Períodos prontos (os meses dos últimos 12 meses entram à parte, como "M2026-10"). */
    public const PERIODS = [
        'today' => 'Hoje', '7d' => 'Últimos 7 dias', '30d' => 'Últimos 30 dias', 'm0' => 'Este mês', 'm1' => 'Mês passado',
        'l3' => 'Últimos 3 meses', 'l6' => 'Últimos 6 meses', 'l12' => 'Últimos 12 meses', 'y0' => 'Este ano', 'y1' => 'Ano passado',
        'o30' => 'Mais antigos que 30 dias', 'o90' => 'Mais antigos que 90 dias', 'o180' => 'Mais antigos que 6 meses', 'o365' => 'Mais antigos que 1 ano',
        'custom' => 'Personalizado (de / até)',
    ];

    private static function validPeriod(string $p): string
    {
        return isset(self::PERIODS[$p]) || preg_match('/^M\d{4}-(0[1-9]|1[0-2])$/', $p) ? $p : '';
    }

    private static function validDate(string $d): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : '';
    }

    private const MONTHS = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    public static function monthName(string $ym): string
    {
        [$y, $m] = array_map('intval', explode('-', $ym));
        return ucfirst(self::MONTHS[$m] ?? '') . " de $y";
    }

    /** Os últimos $n meses (o atual primeiro): "M2026-11" => "Novembro de 2026". */
    public static function monthOptions(int $n = 24): array
    {
        $out = [];
        $base = strtotime(date('Y-m-01', strtotime(self::now())));
        for ($i = 0; $i < $n; $i++) {
            $ym = date('Y-m', strtotime("-$i month", $base));
            $out['M' . $ym] = self::monthName($ym);
        }
        return $out;
    }

    /** Intervalo do período: [início ou null, fim exclusivo ou null]. */
    public static function periodRange(array $f): array
    {
        $now = strtotime(self::now());
        $day = strtotime(date('Y-m-d', $now));
        $m0 = strtotime(date('Y-m-01', $now));
        $fmt = fn ($ts) => $ts === null ? null : date('Y-m-d H:i:s', $ts);
        $p = $f['period'] ?? '';
        if (str_starts_with($p, 'M')) {
            $a = strtotime(substr($p, 1) . '-01');
            return [$fmt($a), $fmt(strtotime('+1 month', $a))];
        }
        [$a, $b] = match ($p) {
            'today' => [$day, null],
            '7d' => [$now - 7 * DAY_TIMESTAMP, null],
            '30d' => [$now - 30 * DAY_TIMESTAMP, null],
            'm0' => [$m0, null],
            'm1' => [strtotime('-1 month', $m0), $m0],
            'l3' => [strtotime('-2 month', $m0), null],
            'l6' => [strtotime('-5 month', $m0), null],
            'l12' => [strtotime('-11 month', $m0), null],
            'y0' => [strtotime(date('Y-01-01', $now)), null],
            'y1' => [strtotime((date('Y', $now) - 1) . '-01-01'), strtotime(date('Y-01-01', $now))],
            'o30' => [null, $now - 30 * DAY_TIMESTAMP],
            'o90' => [null, $now - 90 * DAY_TIMESTAMP],
            'o180' => [null, strtotime('-6 month', $now)],
            'o365' => [null, strtotime('-1 year', $now)],
            'custom' => [($f['from'] ?? '') !== '' ? strtotime($f['from']) : null, ($f['to'] ?? '') !== '' ? strtotime($f['to']) + DAY_TIMESTAMP : null],
            default => [null, null],
        };
        return [$fmt($a), $fmt($b)];
    }

    /** Texto do período ("Outubro de 2026 · pela abertura"), ou '' sem período. */
    public static function periodText(array $f): string
    {
        $p = $f['period'] ?? '';
        if ($p === '') {
            return '';
        }
        $label = str_starts_with($p, 'M') ? self::monthName(substr($p, 1)) : (self::PERIODS[$p] ?? $p);
        if ($p === 'custom') {
            $label = ($f['from'] ? 'de ' . date('d/m/Y', strtotime($f['from'])) : 'até') . ($f['to'] ? ($f['from'] ? ' a ' : ' ') . date('d/m/Y', strtotime($f['to'])) : ' em diante');
        }
        return $label . ' · pela data de ' . mb_strtolower(self::DATE_FIELDS[$f['dfield'] ?? 'date'] ?? 'abertura');
    }

    public static function status(int $s): array
    {
        return self::STATUS[$s] ?? ['—', '#94a3b8', 'ti-help'];
    }

    public static function priority(int $p): array
    {
        return self::PRIORITY[$p] ?? ['—', '#94a3b8'];
    }

    public static function now(): string
    {
        return (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
    }

    // ------------------------------------------------------------------ filtros

    public static function filters(array $in): array
    {
        $status = (string) ($in['status'] ?? 'open');
        $tech = (string) ($in['tech'] ?? '');
        if ($tech === 'me') {
            $tech = (string) \Session::getLoginUserID();
        }
        return [
            'q'        => trim((string) ($in['q'] ?? '')),
            'status'   => isset(self::STATUS_FILTER[$status]) ? $status : 'open',
            'priority' => (int) ($in['priority'] ?? 0),
            'type'     => in_array((int) ($in['type'] ?? 0), [1, 2], true) ? (int) $in['type'] : 0,
            'tech'     => (int) $tech,
            'group'    => (int) ($in['group'] ?? 0),
            'cat'      => (int) ($in['cat'] ?? 0),
            'pend'     => (int) ($in['pend'] ?? 0),   // motivo de pendência (-1 = sem motivo informado)
            'by'       => isset(self::GROUPS[$in['by'] ?? '']) ? (string) $in['by'] : (Settings::get('default_group') ?: 'status'),
            // período e filtros extras (0.10)
            'period'   => self::validPeriod((string) ($in['period'] ?? '')),
            'from'     => self::validDate((string) ($in['from'] ?? '')),
            'to'       => self::validDate((string) ($in['to'] ?? '')),
            'dfield'   => isset(self::DATE_FIELDS[$in['dfield'] ?? '']) ? (string) $in['dfield'] : 'date',
            'ent'      => (int) ($in['ent'] ?? 0),
            'req'      => (int) ($in['req'] ?? 0),
            'origin'   => (int) ($in['origin'] ?? 0),
            'loc'      => (int) ($in['loc'] ?? 0),
            'sort'     => isset(self::SORTS[$in['sort'] ?? '']) ? (string) $in['sort'] : 'urgent',
            'page'     => max(1, (int) ($in['page'] ?? 1)),
        ];
    }

    /** Critério base: não excluídos, entidades ativas e o que o perfil pode ver. */
    public static function base(): array
    {
        $crit = ['FROM' => 'glpi_tickets', 'WHERE' => ['glpi_tickets.is_deleted' => 0] + getEntitiesRestrictCriteria('glpi_tickets')];
        $prof = Ticket::getCriteriaFromProfile();
        foreach ($prof['WHERE'] ?? [] as $w) {
            $crit['WHERE'][] = $w;
        }
        if (!empty($prof['LEFT JOIN'])) {
            $crit['LEFT JOIN'] = $prof['LEFT JOIN'];
        }
        return $crit;
    }

    private static function assignedSub(string $table, string $field, $value = null): QuerySubQuery
    {
        $where = ['type' => CommonITILActor::ASSIGN];
        if ($value !== null) {
            $where[$field] = $value;
        }
        return new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => $table, 'WHERE' => $where]);
    }

    /** Condições dos filtros (sem o de status quando $withStatus = false, para os indicadores). */
    public static function where(array $f, bool $withStatus = true): array
    {
        $w = [];
        if ($f['q'] !== '') {
            $q = $f['q'];
            $w[] = ctype_digit(ltrim($q, '#')) ? ['glpi_tickets.id' => (int) ltrim($q, '#')] : ['glpi_tickets.name' => ['LIKE', '%' . $q . '%']];
        }
        if ($f['priority']) {
            $w[] = ['glpi_tickets.priority' => $f['priority']];
        }
        if ($f['type']) {
            $w[] = ['glpi_tickets.type' => $f['type']];
        }
        if ($f['cat']) {
            $w[] = ['glpi_tickets.itilcategories_id' => $f['cat']];
        }
        if ($f['tech']) {
            $w[] = ['glpi_tickets.id' => self::assignedSub('glpi_tickets_users', 'users_id', $f['tech'])];
        }
        if (!empty($f['pend']) && (Pending::moreticket() || Pending::installed())) {
            $w[] = ['glpi_tickets.status' => \CommonITILObject::WAITING];
            $w[] = ['glpi_tickets.id' => Pending::moreticket()
                ? new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_plugin_moreticket_waitingtickets', 'WHERE' => ['date_end_suspension' => null, 'plugin_moreticket_waitingtypes_id' => $f['pend'] < 0 ? 0 : $f['pend']]])
                : new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => Pending::T_PERIODS, 'WHERE' => ['date_end' => null, 'reasons_id' => $f['pend'] < 0 ? 0 : $f['pend']]])];
        }
        if ($f['group']) {
            $w[] = ['glpi_tickets.id' => self::assignedSub('glpi_groups_tickets', 'groups_id', $f['group'])];
        }
        [$pa, $pb] = self::periodRange($f);
        $df = 'glpi_tickets.' . ($f['dfield'] ?? 'date');
        if ($pa !== null) {
            $w[] = [$df => ['>=', $pa]];
        }
        if ($pb !== null) {
            $w[] = [$df => ['<', $pb]];
        }
        if (!empty($f['ent'])) {
            $w[] = ['glpi_tickets.entities_id' => array_map('intval', getSonsOf('glpi_entities', (int) $f['ent']))];
        }
        if (!empty($f['req'])) {
            $w[] = ['glpi_tickets.id' => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => CommonITILActor::REQUESTER, 'users_id' => (int) $f['req']]])];
        }
        if (!empty($f['origin'])) {
            $w[] = ['glpi_tickets.requesttypes_id' => (int) $f['origin']];
        }
        if (!empty($f['loc'])) {
            $w[] = ['glpi_tickets.locations_id' => (int) $f['loc']];
        }
        if ($withStatus) {
            foreach (self::statusWhere($f['status']) as $c) {
                $w[] = $c;
            }
        }
        return $w;
    }

    public static function statusWhere(string $status): array
    {
        $now = self::now();
        $ago = date('Y-m-d H:i:s', strtotime($now) - 30 * DAY_TIMESTAMP);
        return match ($status) {
            'all' => [],
            // pendente só conta como atrasado se o prazo venceu antes de parar (o SLA fica pausado)
            'late' => [['glpi_tickets.status' => self::OPEN], ['NOT' => ['glpi_tickets.time_to_resolve' => null]], ['glpi_tickets.time_to_resolve' => ['<', $now]],
                ['OR' => [['NOT' => ['glpi_tickets.status' => 4]], ['glpi_tickets.begin_waiting_date' => null], [new \Glpi\DBAL\QueryExpression('`glpi_tickets`.`begin_waiting_date` > `glpi_tickets`.`time_to_resolve`')]]]],
            'noassign' => [['glpi_tickets.status' => self::OPEN], ['NOT' => ['glpi_tickets.id' => self::assignedSub('glpi_tickets_users', 'users_id')]],
                ['NOT' => ['glpi_tickets.id' => self::assignedSub('glpi_groups_tickets', 'groups_id')]]],
            'mine' => [['glpi_tickets.status' => self::OPEN], ['glpi_tickets.id' => self::assignedSub('glpi_tickets_users', 'users_id', (int) \Session::getLoginUserID())]],
            'solved30' => [['glpi_tickets.status' => 5], ['glpi_tickets.solvedate' => ['>=', $ago]]],
            'closed30' => [['glpi_tickets.status' => 6], ['glpi_tickets.closedate' => ['>=', $ago]]],
            '1', '2', '3', '4' => [['glpi_tickets.status' => (int) $status]],
            default => [['glpi_tickets.status' => self::OPEN]],
        };
    }

    // ------------------------------------------------------------------ consultas

    public const FIELDS = ['id', 'name', 'status', 'priority', 'type', 'entities_id', 'itilcategories_id', 'date', 'date_mod', 'time_to_resolve', 'solvedate', 'closedate', 'content',
        'slas_id_ttr', 'sla_waiting_duration', 'begin_waiting_date',
        // colunas extras do painel e das exportações (Columns)
        'slas_id_tto', 'time_to_own', 'takeintoaccountdate', 'requesttypes_id', 'locations_id', 'urgency', 'impact', 'users_id_recipient', 'users_id_lastupdater',
        'global_validation', 'waiting_duration', 'solve_delay_stat', 'actiontime', 'externalid'];

    /** Chamados que atendem aos filtros (até $limit), do mais urgente para o menos. */
    public static function rows(array $f, int $limit = self::LIST_LIMIT, ?string $status = null): array
    {
        global $DB;
        $crit = self::base();
        $g = $f;
        if ($status !== null) {
            $g['status'] = $status;
        }
        foreach (self::where($g) as $c) {
            $crit['WHERE'][] = $c;
        }
        $crit['SELECT'] = array_map(fn ($c) => "glpi_tickets.$c", self::FIELDS);
        $crit['DISTINCT'] = true;
        $crit['ORDER'] = match ($f['sort'] ?? 'urgent') {
            'oldest' => ['glpi_tickets.date ASC'],
            'updated' => ['glpi_tickets.date_mod ASC'],
            default => ['glpi_tickets.date_mod DESC'],
        };
        $crit['LIMIT'] = $limit;
        $out = [];
        foreach ($DB->request($crit) as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** Quantos chamados há em cada situação (respeitando os demais filtros). */
    public static function kpis(array $f): array
    {
        global $DB;
        $count = function (string $status) use ($DB, $f): int {
            $crit = self::base();
            foreach (self::where(['status' => $status] + $f) as $c) {
                $crit['WHERE'][] = $c;
            }
            $crit['SELECT'] = [new QueryExpression('COUNT(DISTINCT ' . $DB->quoteName('glpi_tickets.id') . ') AS n')];
            return (int) ($DB->request($crit)->current()['n'] ?? 0);
        };
        $out = [];
        foreach (['open', '1', '2', '3', '4', 'late', 'noassign', 'mine', 'solved30', 'closed30'] as $s) {
            $out[$s] = $count($s);
        }
        return $out;
    }

    /** Atores dos chamados: requerentes, observadores, técnicos e grupos (nomes), por chamado. */
    public static function actors(array $ids): array
    {
        global $DB;
        $out = [];
        if (!$ids) {
            return $out;
        }
        $map = [CommonITILActor::REQUESTER => 'req', CommonITILActor::OBSERVER => 'obs', CommonITILActor::ASSIGN => 'tech'];
        $users = [];
        foreach ($DB->request(['FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']][$map[(int) $r['type']] ?? 'obs'][] = ['user', (int) $r['users_id'], (string) ($r['alternative_email'] ?? '')];
            $users[(int) $r['users_id']] = true;
        }
        foreach ($DB->request(['FROM' => 'glpi_groups_tickets', 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']][($map[(int) $r['type']] ?? 'obs') . 'g'][] = ['group', (int) $r['groups_id'], ''];
        }
        foreach ($DB->request(['FROM' => 'glpi_suppliers_tickets', 'WHERE' => ['tickets_id' => $ids]]) as $r) {
            $out[(int) $r['tickets_id']][($map[(int) $r['type']] ?? 'obs') . 'g'][] = ['supplier', (int) $r['suppliers_id'], ''];
        }
        self::names(array_keys($users));
        return $out;
    }

    private static array $userNames = [];

    /** Nome legível dos usuários (carrega em lote). */
    public static function names(array $ids): array
    {
        global $DB;
        $missing = array_values(array_diff(array_filter(array_map('intval', $ids)), array_keys(self::$userNames)));
        if ($missing) {
            foreach ($DB->request(['SELECT' => ['id', 'name', 'realname', 'firstname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $missing]]) as $u) {
                $full = trim(($u['firstname'] ?? '') . ' ' . ($u['realname'] ?? ''));
                self::$userNames[(int) $u['id']] = $full !== '' ? $full : (string) $u['name'];
            }
        }
        return array_intersect_key(self::$userNames, array_flip($ids));
    }

    public static function userName(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        return self::names([$id])[$id] ?? ('#' . $id);
    }

    /** Nome de um ator: usuário, grupo, fornecedor ou e-mail avulso. */
    public static function actorName(array $a): string
    {
        [$kind, $id, $mail] = $a;
        return match ($kind) {
            'user' => $id > 0 ? self::userName($id) : ($mail !== '' ? $mail : '—'),
            'group' => (string) \Dropdown::getDropdownName('glpi_groups', $id),
            'supplier' => (string) \Dropdown::getDropdownName('glpi_suppliers', $id),
            default => '—',
        };
    }

    /** Primeiro nome de um papel (ex.: primeiro técnico), ou do grupo se não houver pessoa. */
    public static function firstActor(array $actors, string $role): string
    {
        if (!empty($actors[$role])) {
            return self::actorName($actors[$role][0]);
        }
        if (!empty($actors[$role . 'g'])) {
            return self::actorName($actors[$role . 'g'][0]);
        }
        return '';
    }

    /** Último acompanhamento público de cada chamado (texto curto). */
    public static function lastFollowups(array $ids): array
    {
        global $DB;
        $out = [];
        if (!$ids) {
            return $out;
        }
        $where = ['itemtype' => 'Ticket', 'items_id' => $ids];
        if (!\Session::haveRight('followup', \ITILFollowup::SEEPRIVATE)) {
            $where['is_private'] = 0;
        }
        foreach ($DB->request(['SELECT' => ['items_id', 'content', 'date', 'users_id'], 'FROM' => 'glpi_itilfollowups', 'WHERE' => $where, 'ORDER' => 'date DESC']) as $r) {
            $out[(int) $r['items_id']] ??= $r;
        }
        return $out;
    }

    // ------------------------------------------------------------------ SLA

    public static function isOpen(array $t): bool
    {
        return in_array((int) $t['status'], self::OPEN, true);
    }

    /**
     * Prazo pausado: chamado pendente com prazo de solução. O GLPI adia o prazo (com SLA ou manual) pelo tempo parado quando o
     * chamado volta; enquanto está pendente, o relógio não corre.
     */
    public static function isPaused(array $t): bool
    {
        return (int) ($t['status'] ?? 0) === 4 && !empty($t['time_to_resolve']) && !empty($t['begin_waiting_date']);
    }

    /**
     * Situação do prazo para exibir: [rótulo, cor, ícone]. Pausado (pendente), Vencido, No prazo, Cumprido, Não cumprido ou Sem prazo.
     */
    public static function slaState(array $t): array
    {
        if (empty($t['time_to_resolve'])) {
            return ['Sem prazo', '#94a3b8', 'ti-alarm'];
        }
        if (!self::isOpen($t)) {
            return self::isLate($t) ? ['Não cumprido', '#ef4444', 'ti-alarm-off'] : ['Cumprido', '#22c55e', 'ti-circle-check'];
        }
        if (self::isPaused($t)) {
            return self::isLate($t) ? ['SLA pausado (já vencido)', '#ef4444', 'ti-player-pause'] : ['SLA pausado', '#f59e0b', 'ti-player-pause'];
        }
        return self::isLate($t) ? ['SLA vencido', '#ef4444', 'ti-alarm-off'] : ['SLA em andamento', '#22c55e', 'ti-clock-play'];
    }

    public static function isLate(array $t): bool
    {
        $due = $t['time_to_resolve'] ?? null;
        if (!$due) {
            return false;
        }
        // pendente: só está atrasado se o prazo já tinha vencido quando parou
        if (self::isPaused($t)) {
            return strtotime((string) $t['begin_waiting_date']) > strtotime((string) $due);
        }
        $end = self::isOpen($t) ? self::now() : ($t['solvedate'] ?: ($t['closedate'] ?: self::now()));
        return strtotime((string) $end) > strtotime((string) $due);
    }

    /** Quanto do prazo já foi consumido, em horas úteis do calendário do SLA (0 a 100+), ou null sem prazo. */
    public static function slaPct(array $t): ?float
    {
        return BusinessTime::slaPct($t, strtotime(self::now()));
    }

    /** Cor da barra de SLA. */
    public static function slaColor(?float $pct): string
    {
        return $pct === null ? '#94a3b8' : ($pct >= 100 ? '#ef4444' : ($pct >= 75 ? '#f97316' : ($pct >= 50 ? '#eab308' : '#22c55e')));
    }

    /** O prazo conta pelo calendário (horas úteis) ou 24×7? */
    public static function usesCalendar(array $t): bool
    {
        return BusinessTime::ticketCalendar($t) > 0;
    }

    /** Texto do prazo em horas úteis quando há calendário: "Vence em 4 h úteis", "Atrasado 2 h úteis", "Sem SLA". */
    public static function dueText(array $t): string
    {
        $due = $t['time_to_resolve'] ?? null;
        if (!$due) {
            return 'Sem SLA';
        }
        if (!self::isOpen($t)) {
            return self::isLate($t) ? 'Fora do prazo' : 'No prazo';
        }
        if (self::isPaused($t)) {
            // tempo que restava quando o chamado parou
            $left = (int) BusinessTime::remaining($t, strtotime((string) $t['begin_waiting_date']));
            $txt = self::usesCalendar($t) ? self::hours(abs($left)) . ' úteis' : BusinessTime::human($left);
            return $left < 0 ? 'SLA pausado (atrasado ' . $txt . ')' : 'SLA pausado · restam ' . $txt;
        }
        $left = BusinessTime::remaining($t, strtotime(self::now()));
        $cal = self::usesCalendar($t);
        $txt = $cal ? self::hours(abs($left)) . ' úteis' : BusinessTime::human($left);
        if ($left < 0 || strtotime(self::now()) > strtotime((string) $due)) {
            return 'Atrasado ' . ($left === 0 ? BusinessTime::human(strtotime(self::now()) - strtotime((string) $due)) : $txt);
        }
        if ($cal && !BusinessTime::isWorking(BusinessTime::ticketCalendar($t), strtotime(self::now()))) {
            return "Vence em $txt (fora do expediente)";
        }
        return "Vence em $txt";
    }

    /** Horas úteis legíveis (sem "dias", que confundem com dias corridos): "13 h 20 min", "45 min". */
    public static function hours(int $s): string
    {
        $h = intdiv($s, HOUR_TIMESTAMP);
        $m = intdiv($s % HOUR_TIMESTAMP, MINUTE_TIMESTAMP);
        return $h ? "$h h" . ($m ? " $m min" : '') : max(1, $m) . ' min';
    }

    // ------------------------------------------------------------------ agrupamento

    /** Grupo da linha conforme o agrupamento escolhido: [chave de ordem, título, cor]. */
    public static function groupOf(array $t, string $by, array $actors): array
    {
        switch ($by) {
            case 'priority':
                $p = (int) $t['priority'];
                [$label, $color] = self::priority($p);
                return [sprintf('%02d', 10 - $p), "Prioridade $label", $color];
            case 'tech':
                $name = self::firstActor($actors, 'tech');
                return $name === '' ? ['0', 'Sem técnico', '#ef4444'] : ['1' . mb_strtolower($name), $name, '#' . substr(md5($name), 0, 6)];
            case 'sla':
                if (!self::isOpen($t)) {
                    return ['9', 'Encerrados', '#64748b'];
                }
                $due = $t['time_to_resolve'] ?? null;
                if (!$due) {
                    return ['5', 'Sem SLA', '#94a3b8'];
                }
                $now = strtotime(self::now());
                $dueTs = strtotime((string) $due);
                return match (true) {
                    $dueTs < $now => ['0', 'Atrasados', '#ef4444'],
                    date('Y-m-d', $dueTs) === date('Y-m-d', $now) => ['1', 'Vencem hoje', '#f97316'],
                    $dueTs < strtotime('+7 days', $now) => ['2', 'Vencem nos próximos 7 dias', '#eab308'],
                    default => ['3', 'No prazo', '#22c55e'],
                };
            default:
                $s = (int) $t['status'];
                [$label, $color] = self::status($s);
                return [(string) $s, $label, $color];
        }
    }

    /**
     * Linhas agrupadas e ordenadas como no painel: [chave => ['title', 'color', 'ids' => [id, ...]]].
     * $pendAll: pendências abertas (Pending::current) para o agrupamento por motivo.
     */
    public static function ordered(array $f, array $rows, array $actors, array $pendAll): array
    {
        $reasonOrder = array_flip(array_keys(Pending::reasons(false)));
        $grouped = [];
        foreach ($rows as $id => $t) {
            if ($f['by'] === 'pend') {
                if ((int) $t['status'] === 4) {
                    $rid = (int) ($pendAll[$id]['reasons_id'] ?? 0);
                    [$rn, $rc] = Pending::label($rid);
                    [$gkey, $gtitle, $gcolor] = [sprintf('%03d', $reasonOrder[$rid] ?? 998), 'Pendente · ' . $rn, $rc];
                } else {
                    [$gkey, $gtitle, $gcolor] = ['999', 'Não pendentes', '#94a3b8'];
                }
            } else {
                [$gkey, $gtitle, $gcolor] = self::groupOf($t, $f['by'], $actors[$id] ?? []);
            }
            $grouped[$gkey] ??= ['title' => $gtitle, 'color' => $gcolor, 'ids' => []];
            $sk = match ($f['sort'] ?? 'urgent') {
                'oldest' => sprintf('%010d', strtotime((string) $t['date'])),
                'newest' => sprintf('%010d', 9999999999 - strtotime((string) $t['date'])),
                'updated' => sprintf('%010d', strtotime((string) $t['date_mod'])),
                default => self::sortKey($t),
            };
            $grouped[$gkey]['ids'][$sk . '-' . $id] = (int) $id;
        }
        ksort($grouped, SORT_NATURAL);
        foreach ($grouped as &$g) {
            ksort($g['ids']);
            $g['ids'] = array_values($g['ids']);
        }
        return $grouped;
    }

    /** Ordem dentro do grupo: atrasados primeiro, depois o prazo mais próximo, depois prioridade e atualização. */
    public static function sortKey(array $t): string
    {
        $due = $t['time_to_resolve'] ? strtotime((string) $t['time_to_resolve']) : 9999999999;
        return sprintf('%d-%010d-%d-%010d', self::isLate($t) ? 0 : 1, $due, 9 - (int) $t['priority'], 9999999999 - strtotime((string) $t['date_mod']));
    }

    // ------------------------------------------------------------------ apoio

    /** Entidades ativas na sessão (id => nome completo). */
    public static function entityOptions(): array
    {
        $out = [];
        foreach (array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [0])) as $id) {
            $out[$id] = self::entityName($id);
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    public static function entityName(int $id): string
    {
        return (string) \Dropdown::getDropdownName('glpi_entities', $id);
    }

    public static function categoryName(int $id): string
    {
        return $id ? (string) \Dropdown::getDropdownName('glpi_itilcategories', $id) : 'Sem categoria';
    }

    public static function typeName(int $type): string
    {
        return $type === 1 ? 'Incidente' : ($type === 2 ? 'Requisição' : '—');
    }

    /** Texto puro de um conteúdo HTML do GLPI (para resumos). */
    public static function plain(?string $html, int $max = 220): string
    {
        $txt = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</div>'], ["\n<br", "\n</p>", "\n</div>"], (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return mb_strlen($txt) > $max ? rtrim(mb_substr($txt, 0, $max - 1)) . '…' : $txt;
    }

    public static function dt(?string $d, bool $time = true): string
    {
        return $d ? date($time ? 'd/m/Y H:i' : 'd/m/Y', strtotime($d)) : '—';
    }

    /** "há 3 h", "há 2 d". */
    public static function ago(?string $d): string
    {
        if (!$d) {
            return '—';
        }
        $s = max(0, strtotime(self::now()) - strtotime($d));
        return match (true) {
            $s < HOUR_TIMESTAMP => 'há ' . max(1, (int) floor($s / MINUTE_TIMESTAMP)) . ' min',
            $s < DAY_TIMESTAMP => 'há ' . (int) floor($s / HOUR_TIMESTAMP) . ' h',
            $s < 60 * DAY_TIMESTAMP => 'há ' . (int) floor($s / DAY_TIMESTAMP) . ' d',
            default => self::dt($d, false),
        };
    }

    /** Opções dos filtros: técnicos (quem tem chamado atribuído), grupos atribuídos e categorias usadas. */
    public static function filterOptions(): array
    {
        global $DB;
        $techs = [];
        foreach ($DB->request(['SELECT' => ['users_id'], 'DISTINCT' => true, 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => CommonITILActor::ASSIGN], 'LIMIT' => 500]) as $r) {
            $techs[] = (int) $r['users_id'];
        }
        $names = self::names($techs);
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $groups = [];
        foreach ($DB->request(['SELECT' => ['glpi_groups.id', 'glpi_groups.completename'], 'FROM' => 'glpi_groups', 'WHERE' => ['is_assign' => 1] + getEntitiesRestrictCriteria('glpi_groups', '', '', true), 'ORDER' => 'completename']) as $g) {
            $groups[(int) $g['id']] = $g['completename'];
        }
        $cats = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_itilcategories', 'WHERE' => getEntitiesRestrictCriteria('glpi_itilcategories', '', '', true), 'ORDER' => 'completename', 'LIMIT' => 800]) as $c) {
            $cats[(int) $c['id']] = $c['completename'];
        }
        // requerentes que têm chamado, origens e localizações em uso
        $reqs = [];
        foreach ($DB->request(['SELECT' => ['users_id'], 'DISTINCT' => true, 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => CommonITILActor::REQUESTER, 'users_id' => ['>', 0]], 'LIMIT' => 1500]) as $r) {
            $reqs[] = (int) $r['users_id'];
        }
        $reqNames = self::names($reqs);
        asort($reqNames, SORT_NATURAL | SORT_FLAG_CASE);
        $origins = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_requesttypes', 'ORDER' => 'name']) as $r) {
            $origins[(int) $r['id']] = (string) $r['name'];
        }
        $locs = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_locations', 'WHERE' => getEntitiesRestrictCriteria('glpi_locations', '', '', true), 'ORDER' => 'completename', 'LIMIT' => 800]) as $r) {
            $locs[(int) $r['id']] = (string) $r['completename'];
        }
        return ['techs' => $names, 'groups' => $groups, 'cats' => $cats, 'reqs' => $reqNames, 'origins' => $origins, 'locs' => $locs, 'ents' => self::entityOptions()];
    }

    // ------------------------------------------------------------------ abertura de chamado

    /** Urgência/impacto habilitados no GLPI (máscara da configuração geral), do mais alto ao mais baixo. */
    public static function levels(string $mask = 'urgency_mask'): array
    {
        global $CFG_GLPI;
        $all = [5 => 'Muito alta', 4 => 'Alta', 3 => 'Média', 2 => 'Baixa', 1 => 'Muito baixa'];
        $m = (int) ($CFG_GLPI[$mask] ?? 62);
        return array_filter($all, fn ($k) => $k === 3 || ($m & (1 << $k)), ARRAY_FILTER_USE_KEY);
    }

    /** Entidades em que a pessoa pode abrir chamado (as ativas na sessão). */
    public static function newTicketEntities(): array
    {
        return self::entityOptions();
    }

    /**
     * Categorias ITIL que valem em alguma entidade ativa: id, nome, se aceitam incidente/requisição e em quais
     * entidades ativas aparecem (a da categoria, ou as filhas se for recursiva). O filtro por tipo e entidade é feito
     * no navegador, sem recarregar a tela.
     */
    public static function newTicketCategories(array $entities): array
    {
        global $DB;
        $entities = array_map('intval', $entities);
        $anc = [];
        foreach ($entities as $eid) {
            $anc[$eid] = array_map('intval', array_keys(getAncestorsOf('glpi_entities', $eid)));
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename', 'entities_id', 'is_recursive', 'is_incident', 'is_request'], 'FROM' => 'glpi_itilcategories',
            'WHERE' => getEntitiesRestrictCriteria('glpi_itilcategories', '', $entities, true) + ['OR' => ['is_incident' => 1, 'is_request' => 1]],
            'ORDER' => 'completename', 'LIMIT' => 1500]) as $c) {
            $ents = [];
            foreach ($entities as $eid) {
                if ((int) $c['entities_id'] === $eid || ((int) $c['is_recursive'] && in_array((int) $c['entities_id'], $anc[$eid], true))) {
                    $ents[] = $eid;
                }
            }
            if ($ents) {
                $out[] = ['id' => (int) $c['id'], 'name' => (string) $c['completename'], 'incident' => (bool) $c['is_incident'], 'request' => (bool) $c['is_request'], 'ents' => $ents];
            }
        }
        return $out;
    }

    /**
     * Monta o input do Ticket::add a partir do formulário "Novo chamado". Atores no formato clássico do GLPI
     * (_users_id_requester etc.), anexos e imagens coladas como o GLPI manda (_filename, _content...), e o modelo de
     * chamado da categoria/tipo/entidade para o GLPI conferir os campos obrigatórios.
     */
    public static function newTicketInput(array $post, int $me, bool $canAssign, bool $canOwn): array
    {
        $type = (int) ($post['type'] ?? \Ticket::INCIDENT_TYPE) === \Ticket::DEMAND_TYPE ? \Ticket::DEMAND_TYPE : \Ticket::INCIDENT_TYPE;
        $entity = (int) ($post['entities_id'] ?? 0);
        if (!in_array($entity, array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])), true)) {
            $entity = (int) ($_SESSION['glpiactive_entity'] ?? 0);
        }
        $input = [
            'name' => trim((string) ($post['name'] ?? '')),
            'content' => (string) ($post['content'] ?? ''),
            'entities_id' => $entity,
            'type' => $type,
            'itilcategories_id' => (int) ($post['itilcategories_id'] ?? 0),
            'urgency' => max(1, min(5, (int) ($post['urgency'] ?? 3))),
            'impact' => max(1, min(5, (int) ($post['impact'] ?? 3))),
            'requesttypes_id' => (int) ($post['requesttypes_id'] ?? 0),
            'locations_id' => (int) ($post['locations_id'] ?? 0),
        ];
        $input['priority'] = \Ticket::computePriority($input['urgency'], $input['impact']);
        $req = (int) ($post['requester'] ?? 0);
        $input['_users_id_requester'] = $req > 0 ? [$req] : [];
        $input['_users_id_requester_notif'] = ['use_notification' => [$req > 0 ? 1 : 0], 'alternative_email' => ['']];
        if ((int) ($post['observer'] ?? 0) > 0) {
            $input['_users_id_observer'] = [(int) $post['observer']];
        }
        if ($canAssign && (int) ($post['tech'] ?? 0) > 0) {
            $input['_users_id_assign'] = [(int) $post['tech']];
        } elseif (!$canAssign && $canOwn && !empty($post['take'])) {
            $input['_users_id_assign'] = [$me];
        }
        if ($canAssign && (int) ($post['group'] ?? 0) > 0) {
            $input['_groups_id_assign'] = [(int) $post['group']];
        }
        // anexos (arrastados ou colados no editor), já enviados pelo upload do GLPI para a pasta temporária
        foreach (['_filename', '_tag_filename', '_prefix_filename', '_content', '_tag_content', '_prefix_content'] as $k) {
            if (isset($post[$k]) && is_array($post[$k])) {
                $input[$k] = array_values(array_map('strval', $post[$k]));
            }
        }
        $tt = (new \Ticket())->getITILTemplateToUse(0, $type, $input['itilcategories_id'], $entity);
        if ($tt && !$tt->isNewItem()) {
            $input['_tickettemplate'] = (int) $tt->getID();
        }
        return $input;
    }
}
