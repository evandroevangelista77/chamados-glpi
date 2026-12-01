<?php

namespace GlpiPlugin\Chamados;

use Config;

/**
 * Colunas do painel (Tabela principal) e das exportações (Excel e PDF).
 *
 * Cada pessoa escolhe quais colunas vê e em que ordem (gaveta "Colunas"); o administrador define o padrão de quem
 * ainda não escolheu. O catálogo tem os campos do chamado que a "Visão clássica" do GLPI mostra (pessoas, prazos,
 * datas, origem, localização, validação, satisfação...), contagens do atendimento e os campos adicionais do plugin
 * Fields que o perfil pode ver.
 *
 * Os dados extras são carregados em lote (load) só para as colunas escolhidas, então a tela continua leve.
 */
class Columns
{
    public const CONTEXT = 'plugin:chamados:cols';
    public const DEFAULT = ['req', 'tech', 'status', 'pend', 'priority', 'sla', 'due', 'date_mod'];

    // largura na tela, peso no PDF
    private const W_AV = ['96px', 1.3];
    private const W_PILL = ['140px', 1.2];
    private const W_TXT = ['160px', 1.5];
    private const W_LONG = ['260px', 2.6];
    private const W_DATE = ['125px', 1.15];
    private const W_NUM = ['105px', 0.95];

    /** Catálogo: chave => [rótulo, grupo, [largura, peso no PDF], descrição]. */
    public static function catalog(): array
    {
        static $base = null;
        $base ??= [
            'req'         => ['Requerente', 'Pessoas', self::W_AV, 'Quem pediu (todos os requerentes no Excel e no PDF).'],
            'reqg'        => ['Grupo requerente', 'Pessoas', self::W_TXT, ''],
            'tech'        => ['Técnico', 'Pessoas', self::W_AV, 'Técnicos atribuídos.'],
            'techg'       => ['Grupo técnico', 'Pessoas', self::W_TXT, 'Grupos atribuídos.'],
            'supplier'    => ['Fornecedor', 'Pessoas', self::W_TXT, 'Fornecedor atribuído.'],
            'obs'         => ['Observadores', 'Pessoas', self::W_TXT, 'Pessoas e grupos observadores.'],
            'recipient'   => ['Aberto por', 'Pessoas', self::W_TXT, 'Quem registrou o chamado.'],
            'lastupdater' => ['Última alteração por', 'Pessoas', self::W_TXT, ''],
            'status'      => ['Status', 'Situação', self::W_PILL, ''],
            'pend'        => ['Pendência', 'Situação', ['190px', 1.8], 'Motivo, desde quando e retorno previsto (só aparece quando há pendentes).'],
            'priority'    => ['Prioridade', 'Situação', ['110px', 1], ''],
            'urgency'     => ['Urgência', 'Situação', ['110px', 1], ''],
            'impact'      => ['Impacto', 'Situação', ['110px', 1], ''],
            'type'        => ['Tipo', 'Situação', ['110px', 1], 'Incidente ou requisição.'],
            'validation'  => ['Aprovação', 'Situação', ['120px', 1.1], 'Situação da validação do chamado.'],
            'sla'         => ['SLA', 'Prazos e SLA', ['130px', 1.3], 'Quanto do prazo já foi usado (horas úteis quando há calendário).'],
            'due'         => ['Prazo', 'Prazos e SLA', ['130px', 1.3], 'Prazo de solução, com o que falta ou o atraso.'],
            'tto'         => ['Prazo de atendimento', 'Prazos e SLA', self::W_DATE, 'Tempo para assumir (TTO); em vermelho se estourou.'],
            'sla_name'    => ['SLA de solução', 'Prazos e SLA', self::W_TXT, 'Nome do SLA aplicado.'],
            'sla_tto'     => ['SLA de atendimento', 'Prazos e SLA', self::W_TXT, ''],
            'age'         => ['Idade', 'Prazos e SLA', self::W_NUM, 'Tempo desde a abertura.'],
            'waiting'     => ['Tempo em espera', 'Prazos e SLA', self::W_NUM, 'Tempo total em Pendente.'],
            'entity'      => ['Entidade', 'Classificação', self::W_TXT, 'Cliente / entidade.'],
            'category'    => ['Categoria', 'Classificação', ['200px', 2], ''],
            'origin'      => ['Origem', 'Classificação', ['120px', 1.1], 'Origem da requisição (e-mail, telefone, formulário...).'],
            'location'    => ['Localização', 'Classificação', self::W_TXT, ''],
            'externalid'  => ['ID externo', 'Classificação', ['120px', 1.1], ''],
            'date'        => ['Aberto em', 'Datas', self::W_DATE, ''],
            'date_mod'    => ['Atualizado', 'Datas', ['100px', 1.15], ''],
            'takeinto'    => ['Assumido em', 'Datas', self::W_DATE, 'Quando o atendimento começou.'],
            'solvedate'   => ['Solucionado em', 'Datas', self::W_DATE, ''],
            'closedate'   => ['Fechado em', 'Datas', self::W_DATE, ''],
            'solve_delay' => ['Tempo até a solução', 'Datas', self::W_NUM, ''],
            'n_fu'        => ['Acompanhamentos', 'Atendimento', self::W_NUM, 'Quantidade (os privados só para quem pode vê-los).'],
            'n_task'      => ['Tarefas', 'Atendimento', self::W_NUM, ''],
            'actiontime'  => ['Tempo das tarefas', 'Atendimento', self::W_NUM, 'Duração somada das tarefas.'],
            'n_doc'       => ['Anexos', 'Atendimento', self::W_NUM, ''],
            'items'       => ['Itens associados', 'Atendimento', self::W_TXT, 'Computadores, equipamentos e outros itens.'],
            'last_fu'     => ['Último acompanhamento', 'Atendimento', self::W_LONG, 'Texto, autor e quando.'],
            'solution'    => ['Solução', 'Atendimento', self::W_LONG, 'Texto da solução aplicada.'],
            'satisfaction' => ['Satisfação', 'Atendimento', ['110px', 1], 'Nota da pesquisa de satisfação.'],
            'content'     => ['Descrição', 'Atendimento', self::W_LONG, 'Começo da descrição do chamado.'],
        ];
        return $base + self::fieldColumns();
    }

    /** Campos do plugin Fields (Campos adicionais) ligados a chamado que o perfil pode ver: xf<id>. */
    public static function fieldColumns(): array
    {
        static $out = null;
        if ($out !== null) {
            return $out;
        }
        $out = [];
        foreach (ExtraFields::listFields() as $fid => $f) {
            $wide = in_array($f['type'], ['textarea', 'richtext'], true);
            $out['xf' . $fid] = [(string) $f['label'], 'Campos adicionais', $wide ? self::W_LONG : self::W_TXT, 'Bloco "' . $f['container'] . '"'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ escolha

    /** Colunas da pessoa (na ordem escolhida); sem escolha, o padrão do administrador. */
    public static function chosen(?int $userId = null): array
    {
        $userId ??= (int) \Session::getLoginUserID();
        $cat = self::catalog();
        $raw = Config::getConfigurationValues(self::CONTEXT, ['u' . $userId])['u' . $userId] ?? '';
        $list = $raw !== '' ? (json_decode($raw, true) ?: []) : self::defaults();
        $list = array_values(array_unique(array_filter(array_map('strval', $list), fn ($k) => isset($cat[$k]))));
        return $list ?: array_values(array_intersect(self::DEFAULT, array_keys($cat)));
    }

    /** A pessoa já personalizou as colunas? */
    public static function customized(?int $userId = null): bool
    {
        $userId ??= (int) \Session::getLoginUserID();
        return (Config::getConfigurationValues(self::CONTEXT, ['u' . $userId])['u' . $userId] ?? '') !== '';
    }

    /** Padrão do administrador (Configuração), ou o padrão do plugin. */
    public static function defaults(): array
    {
        $raw = Settings::get('cols_default');
        $list = $raw !== '' ? array_filter(array_map('trim', explode(',', $raw))) : self::DEFAULT;
        return array_values($list);
    }

    /** Grava a escolha da pessoa ([] apaga e volta ao padrão); com $forAll também vira o padrão de todos. */
    public static function save(array $keys, ?int $userId = null, bool $forAll = false): array
    {
        $userId ??= (int) \Session::getLoginUserID();
        $cat = self::catalog();
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), fn ($k) => isset($cat[$k]))));
        Config::setConfigurationValues(self::CONTEXT, ['u' . $userId => $keys ? json_encode($keys) : '']);
        if ($forAll && $keys) {
            Settings::set(['cols_default' => implode(',', $keys)]);
        }
        return $keys;
    }

    // ------------------------------------------------------------------ dados

    /** Carrega em lote o que as colunas pedem para os chamados ($rows: id => linha de Tickets::rows). */
    public static function load(array $rows, array $keys, array $actors = []): array
    {
        global $DB;
        $ids = array_map('intval', array_keys($rows));
        $need = array_flip($keys);
        $ctx = ['actors' => $actors, 'pend' => [], 'last' => [], 'fu' => [], 'task' => [], 'doc' => [], 'items' => [], 'sat' => [], 'sol' => [], 'xf' => []];
        if (!$ids) {
            return $ctx;
        }
        if (!$actors && array_intersect_key($need, array_flip(['req', 'reqg', 'tech', 'techg', 'supplier', 'obs']))) {
            $ctx['actors'] = Tickets::actors($ids);
        }
        if (isset($need['pend'])) {
            $ctx['pend'] = Pending::current(array_keys(array_filter($rows, fn ($r) => (int) $r['status'] === 4)));
        }
        if (isset($need['last_fu'])) {
            $ctx['last'] = Tickets::lastFollowups($ids);
        }
        $count = function (string $table, array $where, string $col) use ($DB): array {
            $out = [];
            foreach ($DB->request(['SELECT' => [$col, 'COUNT' => 'id AS n'], 'FROM' => $table, 'WHERE' => $where, 'GROUPBY' => $col]) as $r) {
                $out[(int) $r[$col]] = (int) $r['n'];
            }
            return $out;
        };
        if (isset($need['n_fu'])) {
            $w = ['itemtype' => 'Ticket', 'items_id' => $ids];
            if (!\Session::haveRight('followup', \ITILFollowup::SEEPRIVATE)) {
                $w['is_private'] = 0;
            }
            $ctx['fu'] = $count('glpi_itilfollowups', $w, 'items_id');
        }
        if (isset($need['n_task'])) {
            $w = ['tickets_id' => $ids];
            if (!\Session::haveRight('task', \CommonITILTask::SEEPRIVATE)) {
                $w['is_private'] = 0;
            }
            $ctx['task'] = $count('glpi_tickettasks', $w, 'tickets_id');
        }
        if (isset($need['n_doc'])) {
            $ctx['doc'] = $count('glpi_documents_items', ['itemtype' => 'Ticket', 'items_id' => $ids], 'items_id');
        }
        if (isset($need['items'])) {
            $byType = [];
            foreach ($DB->request(['SELECT' => ['tickets_id', 'itemtype', 'items_id'], 'FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $ids]]) as $r) {
                $byType[(string) $r['itemtype']][(int) $r['items_id']][] = (int) $r['tickets_id'];
            }
            foreach ($byType as $itemtype => $list) {
                if (!class_exists($itemtype) || !is_subclass_of($itemtype, 'CommonDBTM')) {
                    continue;
                }
                $table = $itemtype::getTable();
                $names = [];
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table, 'WHERE' => ['id' => array_keys($list)]]) as $r) {
                    $names[(int) $r['id']] = (string) $r['name'];
                }
                foreach ($list as $iid => $tids) {
                    foreach ($tids as $tid) {
                        $ctx['items'][$tid][] = ($names[$iid] ?? "#$iid") . ' (' . $itemtype::getTypeName(1) . ')';
                    }
                }
            }
        }
        if (isset($need['satisfaction']) && $DB->tableExists('glpi_ticketsatisfactions')) {
            foreach ($DB->request(['SELECT' => ['tickets_id', 'satisfaction'], 'FROM' => 'glpi_ticketsatisfactions', 'WHERE' => ['tickets_id' => $ids]]) as $r) {
                if ($r['satisfaction'] !== null) {
                    $ctx['sat'][(int) $r['tickets_id']] = (int) $r['satisfaction'];
                }
            }
        }
        if (isset($need['solution'])) {
            foreach ($DB->request(['SELECT' => ['items_id', 'content'], 'FROM' => 'glpi_itilsolutions', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ids], 'ORDER' => 'id DESC']) as $r) {
                $ctx['sol'][(int) $r['items_id']] ??= (string) $r['content'];
            }
        }
        $xf = array_map(fn ($k) => (int) substr($k, 2), array_filter($keys, fn ($k) => str_starts_with($k, 'xf')));
        if ($xf) {
            $ctx['xf'] = ExtraFields::listValues($rows, $xf);
        }
        return $ctx;
    }

    // ------------------------------------------------------------------ valores

    private static function names(array $actors, string $role, ?string $kind = null): array
    {
        $out = [];
        foreach ($actors[$role] ?? [] as $a) {
            if ($kind === null || $a[0] === $kind) {
                $n = Tickets::actorName($a);
                if ($n !== '' && $n !== '—') {
                    $out[] = $n;
                }
            }
        }
        return array_values(array_unique($out));
    }

    private const LEVEL = [5 => ['Muito alta', '#ef4444'], 4 => ['Alta', '#f97316'], 3 => ['Média', '#eab308'], 2 => ['Baixa', '#38bdf8'], 1 => ['Muito baixa', '#94a3b8']];
    private const VALIDATION = [2 => ['Aguardando', '#f59e0b'], 3 => ['Aprovada', '#22c55e'], 4 => ['Recusada', '#ef4444']];

    /** Prazo de atendimento (TTO) estourado? */
    public static function ttoLate(array $t): bool
    {
        if (empty($t['time_to_own'])) {
            return false;
        }
        $took = $t['takeintoaccountdate'] ?? null;
        $end = $took ?: (Tickets::isOpen($t) ? Tickets::now() : null);
        return $end !== null && strtotime((string) $end) > strtotime((string) $t['time_to_own']);
    }

    /** Valor em texto puro (Excel, PDF e dica da célula). */
    public static function text(string $key, array $t, array $ctx, bool $long = false): string
    {
        $id = (int) $t['id'];
        $a = $ctx['actors'][$id] ?? [];
        $list = fn (array $l) => implode(', ', $l);
        $sec = fn ($s) => (int) $s > 0 ? BusinessTime::human((int) $s) : '';
        switch ($key) {
            case 'req': return $list(self::names($a, 'req'));
            case 'reqg': return $list(self::names($a, 'reqg', 'group'));
            case 'tech': return $list(self::names($a, 'tech'));
            case 'techg': return $list(self::names($a, 'techg', 'group'));
            case 'supplier': return $list(self::names($a, 'techg', 'supplier'));
            case 'obs': return $list(array_merge(self::names($a, 'obs'), self::names($a, 'obsg')));
            case 'recipient': return Tickets::userName((int) ($t['users_id_recipient'] ?? 0));
            case 'lastupdater': return Tickets::userName((int) ($t['users_id_lastupdater'] ?? 0));
            case 'status': return Tickets::status((int) $t['status'])[0];
            case 'pend':
                if ((int) $t['status'] !== 4) {
                    return '';
                }
                $p = Pending::info($ctx['pend'][$id] ?? ['reasons_id' => 0, 'date_begin' => $t['begin_waiting_date'] ?: $t['date_mod'], 'comment' => '', 'users_id' => 0]);
                $c = trim((string) ($ctx['pend'][$id]['comment'] ?? ''));
                return $p[0] . ' · ' . Pending::ago($p[3]) . ($p[4] ? ' · retorno ' . date('d/m/Y', strtotime($p[4])) . ($p[6] ? ' (vencido)' : '') : '')
                    . ($c !== '' ? ' · ' . Tickets::plain($c, $long ? 500 : 80) : '');
            case 'priority': return Tickets::priority((int) $t['priority'])[0];
            case 'urgency': return self::LEVEL[(int) ($t['urgency'] ?? 0)][0] ?? '';
            case 'impact': return self::LEVEL[(int) ($t['impact'] ?? 0)][0] ?? '';
            case 'type': return Tickets::typeName((int) $t['type']);
            case 'validation': return self::VALIDATION[(int) ($t['global_validation'] ?? 1)][0] ?? 'Sem aprovação';
            case 'sla':
                $pct = Tickets::slaPct($t);
                return $pct === null ? 'Sem SLA' : round($pct) . '% · ' . Tickets::dueText($t);
            case 'due': return $t['time_to_resolve'] ? Tickets::dt($t['time_to_resolve']) : 'Sem SLA';
            case 'tto': return !empty($t['time_to_own']) ? Tickets::dt($t['time_to_own']) . (self::ttoLate($t) ? ' (estourado)' : '') : '';
            case 'sla_name': return (int) ($t['slas_id_ttr'] ?? 0) ? (string) \Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_ttr']) : '';
            case 'sla_tto': return (int) ($t['slas_id_tto'] ?? 0) ? (string) \Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_tto']) : '';
            case 'age':
                $end = Tickets::isOpen($t) ? Tickets::now() : ($t['solvedate'] ?: ($t['closedate'] ?: Tickets::now()));
                return BusinessTime::human(max(0, strtotime((string) $end) - strtotime((string) $t['date'])));
            case 'waiting': return $sec($t['waiting_duration'] ?? 0);
            case 'entity': return Tickets::entityName((int) $t['entities_id']);
            case 'category': return Tickets::categoryName((int) $t['itilcategories_id']);
            case 'origin': return (int) ($t['requesttypes_id'] ?? 0) ? (string) \Dropdown::getDropdownName('glpi_requesttypes', (int) $t['requesttypes_id']) : '';
            case 'location': return (int) ($t['locations_id'] ?? 0) ? (string) \Dropdown::getDropdownName('glpi_locations', (int) $t['locations_id']) : '';
            case 'externalid': return (string) ($t['externalid'] ?? '');
            case 'date': return Tickets::dt($t['date']);
            case 'date_mod': return Tickets::dt($t['date_mod']);
            case 'takeinto': return ($t['takeintoaccountdate'] ?? null) ? Tickets::dt($t['takeintoaccountdate']) : '';
            case 'solvedate': return $t['solvedate'] ? Tickets::dt($t['solvedate']) : '';
            case 'closedate': return $t['closedate'] ? Tickets::dt($t['closedate']) : '';
            case 'solve_delay': return $sec($t['solve_delay_stat'] ?? 0);
            case 'n_fu': return (string) ($ctx['fu'][$id] ?? 0);
            case 'n_task': return (string) ($ctx['task'][$id] ?? 0);
            case 'n_doc': return (string) ($ctx['doc'][$id] ?? 0);
            case 'actiontime': return $sec($t['actiontime'] ?? 0);
            case 'items': return $list($ctx['items'][$id] ?? []);
            case 'last_fu':
                $l = $ctx['last'][$id] ?? null;
                return $l ? Tickets::plain($l['content'], $long ? 1000 : 160) . ' — ' . Tickets::userName((int) $l['users_id']) . ', ' . Tickets::dt($l['date']) : '';
            case 'solution': return isset($ctx['sol'][$id]) ? Tickets::plain($ctx['sol'][$id], $long ? 1500 : 160) : '';
            case 'satisfaction': return isset($ctx['sat'][$id]) ? $ctx['sat'][$id] . ' de 5' : '';
            case 'content': return Tickets::plain($t['content'], $long ? 2000 : 160);
        }
        if (str_starts_with($key, 'xf')) {
            $html = $ctx['xf'][$id][(int) substr($key, 2)] ?? '';
            return trim(html_entity_decode(strip_tags(str_replace(['</span><span', '<br'], ['</span>, <span', ' <br'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        return '';
    }

    /** Data/hora crua para o Excel gravar como data de verdade (ordenável e filtrável), ou null. */
    public static function rawDate(string $key, array $t): ?string
    {
        $col = ['date' => 'date', 'date_mod' => 'date_mod', 'takeinto' => 'takeintoaccountdate', 'solvedate' => 'solvedate', 'closedate' => 'closedate', 'due' => 'time_to_resolve', 'tto' => 'time_to_own'][$key] ?? null;
        $v = $col ? ($t[$col] ?? null) : null;
        return $v ? (string) $v : null;
    }

    /** Duração em horas (número) para o Excel somar, ou null. */
    public static function hours(string $key, array $t): ?float
    {
        $col = ['waiting' => 'waiting_duration', 'solve_delay' => 'solve_delay_stat', 'actiontime' => 'actiontime'][$key] ?? null;
        return $col && (int) ($t[$col] ?? 0) > 0 ? round((int) $t[$col] / 3600, 2) : null;
    }

    /** Valor numérico para o Excel (contagens), ou null. */
    public static function number(string $key, array $t, array $ctx): ?int
    {
        $id = (int) $t['id'];
        return match ($key) {
            'n_fu' => $ctx['fu'][$id] ?? 0,
            'n_task' => $ctx['task'][$id] ?? 0,
            'n_doc' => $ctx['doc'][$id] ?? 0,
            'satisfaction' => $ctx['sat'][$id] ?? null,
            default => null,
        };
    }

    /** Célula da Tabela principal: [html, classe]. A pendência vem pronta do painel ($pendCell). */
    public static function cell(string $key, array $t, array $ctx, string $pendCell = ''): array
    {
        $e = fn ($v) => Ui::e($v);
        $id = (int) $t['id'];
        $a = $ctx['actors'][$id] ?? [];
        $pill = fn (string $label, string $color) => "<span class='ch-st-pill' style='--c:$color'>" . $e($label) . '</span>';
        $lvl = function (?array $l) use ($e) {
            return $l ? "<span class='ch-prio-pill' style='--c:{$l[1]}'>" . $e($l[0]) . '</span>' : '';
        };
        switch ($key) {
            case 'req':
            case 'tech':
                $first = Tickets::firstActor($a, $key);
                $all = self::text($key, $t, $ctx) ?: self::text($key . 'g', $t, $ctx);
                $label = $key === 'req' ? 'Requerente' : 'Técnico';
                $more = max(0, count(self::names($a, $key)) - 1);
                return [Ui::avatar($first, $first !== '' ? "$label: " . ($all ?: $first) : ($key === 'req' ? 'Sem requerente' : 'Sem técnico')) . ($more ? "<small class='ch-av-more'>+$more</small>" : ''), ''];
            case 'status':
                [$sl, $sc] = Tickets::status((int) $t['status']);
                return [$pill($sl, $sc), 'ch-cell-st'];
            case 'pend':
                return [$pendCell, 'ch-cell-pend'];
            case 'priority':
                [$pl, $pc] = Tickets::priority((int) $t['priority']);
                return ["<span class='ch-prio-pill" . ((int) $t['priority'] >= 5 ? ' strong' : '') . "' style='--c:$pc'>" . $e($pl) . '</span>', 'ch-cell-st'];
            case 'urgency':
            case 'impact':
                return [$lvl(self::LEVEL[(int) ($t[$key] ?? 0)] ?? null), 'ch-cell-st'];
            case 'validation':
                $v = self::VALIDATION[(int) ($t['global_validation'] ?? 1)] ?? null;
                return [$v ? $pill($v[0], $v[1]) : "<span class='ch-muted'>—</span>", 'ch-cell-st'];
            case 'sla':
                $pct = Tickets::slaPct($t);
                return [$pct === null ? '' : "<div class='ch-sla' title='" . $e(round($pct) . '% do prazo' . (Tickets::usesCalendar($t) ? ' (horas úteis)' : ' (24×7)')) . "'>" . Ui::bar(min(100, $pct), Tickets::slaColor($pct)) . '</div>', 'ch-cell-tl'];
            case 'due':
                return [$t['time_to_resolve'] ? "<span title='" . $e(Tickets::dt($t['time_to_resolve'])) . "'>" . $e(Tickets::dueText($t)) . '</span>' : "<span class='ch-muted'>Sem SLA</span>", 'ch-cell-dl' . (Tickets::isLate($t) ? ' late' : '')];
            case 'tto':
                $txt = ($t['time_to_own'] ?? null) ? Tickets::dt($t['time_to_own']) : '';
                return [$txt === '' ? "<span class='ch-muted'>—</span>" : "<span title='" . $e(self::ttoLate($t) ? 'Prazo de atendimento estourado' : 'Prazo de atendimento') . "'>" . $e($txt) . '</span>', 'ch-cell-tx ch-cell-c' . (self::ttoLate($t) ? ' late' : '')];
            case 'date_mod':
                return ["<span class='small text-secondary' title='" . $e(Tickets::dt($t['date_mod'])) . "'>" . $e(Tickets::ago($t['date_mod'])) . '</span>', ''];
            case 'satisfaction':
                return [isset($ctx['sat'][$id]) ? Ui::stars($ctx['sat'][$id], $ctx['sat'][$id] . ' de 5') : "<span class='ch-muted'>—</span>", ''];
            case 'n_fu':
            case 'n_task':
            case 'n_doc':
                $n = (int) self::text($key, $t, $ctx);
                return ["<span class='ch-num" . ($n ? '' : ' zero') . "'>$n</span>", ''];
        }
        if (str_starts_with($key, 'xf')) {
            $html = $ctx['xf'][$id][(int) substr($key, 2)] ?? '';
            return [$html !== '' ? "<div class='ch-cell-xf' title='" . $e(self::text($key, $t, $ctx)) . "'>$html</div>" : "<span class='ch-muted'>—</span>", 'ch-cell-tx'];
        }
        $txt = self::text($key, $t, $ctx);
        $center = in_array($key, ['date', 'takeinto', 'solvedate', 'closedate', 'age', 'waiting', 'solve_delay', 'actiontime', 'type', 'origin', 'externalid'], true);
        return [$txt === '' ? "<span class='ch-muted'>—</span>" : "<span class='ch-tx' title='" . $e($txt) . "'>" . $e($txt) . '</span>', 'ch-cell-tx' . ($center ? ' ch-cell-c' : '')];
    }
}
