<?php

namespace GlpiPlugin\Chamados;

use Session;

/**
 * Motivos de pendência (cadastráveis em Configuração) e o histórico de cada período em que o chamado ficou Pendente.
 *
 *  glpi_plugin_chamados_pendingreasons: name, color, icon, is_active, rank, require_text
 *  glpi_plugin_chamados_pendings:       tickets_id, reasons_id (0 = sem motivo), users_id, comment, date_begin, date_end, users_id_end
 *
 * O período é aberto pela ficha (com motivo) ou, se o chamado for para Pendente por outra tela, pelo gancho de
 * atualização do Ticket (sem motivo). Ao sair de Pendente o período é encerrado, seja qual for a tela.
 */
class Pending
{
    public const T_REASONS = 'glpi_plugin_chamados_pendingreasons';
    public const T_PERIODS = 'glpi_plugin_chamados_pendings';

    public const DEFAULTS = [
        ['Aguardando usuário', '#f59e0b', 'ti-user-question', 1],
        ['Aguardando fornecedor', '#8b5cf6', 'ti-truck', 1],
        ['Aguardando aprovação', '#0ea5e9', 'ti-thumb-up', 0],
        ['Aguardando peça / compra', '#f97316', 'ti-shopping-cart', 1],
        ['Agendado', '#14b8a6', 'ti-calendar-event', 1],
    ];

    public const NO_REASON = ['Sem motivo informado', '#94a3b8', 'ti-player-pause'];

    private static ?array $cache = null;
    private static ?array $mt = null;

    // ------------------------------------------------------------------ plugin moreticket (InfotelGLPI)
    // Com o moreticket ativo e "usar espera" ligado, ele é a fonte do motivo: ao ir para Pendente, o Ticket::update
    // precisa levar reason / plugin_moreticket_waitingtypes_id / date_report (senão ele desfaz a troca de status).
    // Os "tipos de espera" dele viram os motivos daqui; o histórico vem de glpi_plugin_moreticket_waitingtickets.

    /** Configuração do moreticket quando ele está ativo com "usar espera" (null = não usar). */
    public static function moreticket(): ?array
    {
        global $DB;
        if (self::$mt === null) {
            self::$mt = [];
            if (\Plugin::isPluginActive('moreticket') && $DB->tableExists('glpi_plugin_moreticket_configs') && $DB->tableExists('glpi_plugin_moreticket_waitingtickets')) {
                $cfg = $DB->request(['FROM' => 'glpi_plugin_moreticket_configs', 'LIMIT' => 1])->current() ?: [];
                if (!empty($cfg['use_waiting'])) {
                    self::$mt = $cfg;
                }
            }
        }
        return self::$mt ?: null;
    }

    public static function backend(): string
    {
        return self::moreticket() ? 'moreticket' : 'own';
    }

    /** Pede data de retorno (moreticket com "data de adiamento obrigatória")? */
    public static function needsDate(): bool
    {
        return !empty(self::moreticket()['date_report_mandatory']);
    }

    public static function installed(): bool
    {
        global $DB;
        return $DB->tableExists(self::T_REASONS) && $DB->tableExists(self::T_PERIODS);
    }

    /** Cria as tabelas (se faltarem) e os motivos padrão na primeira instalação. */
    public static function install(): void
    {
        global $DB;
        $charset = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $key = \DBConnection::getDefaultPrimaryKeySignOption();
        if (!$DB->tableExists(self::T_REASONS)) {
            $DB->doQuery("CREATE TABLE `" . self::T_REASONS . "` (
                `id` int $key NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL DEFAULT '',
                `color` varchar(20) NOT NULL DEFAULT '#f59e0b',
                `icon` varchar(60) NOT NULL DEFAULT 'ti-player-pause',
                `is_active` tinyint NOT NULL DEFAULT 1,
                `rank` int NOT NULL DEFAULT 0,
                `require_text` tinyint NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC");
            $now = date('Y-m-d H:i:s');
            foreach (self::DEFAULTS as $i => [$name, $color, $icon, $req]) {
                $DB->insert(self::T_REASONS, ['name' => $name, 'color' => $color, 'icon' => $icon, 'rank' => ($i + 1) * 10, 'require_text' => $req, 'date_creation' => $now, 'date_mod' => $now]);
            }
        }
        if (!$DB->tableExists(self::T_PERIODS)) {
            $DB->doQuery("CREATE TABLE `" . self::T_PERIODS . "` (
                `id` int $key NOT NULL AUTO_INCREMENT,
                `tickets_id` int $key NOT NULL DEFAULT 0,
                `reasons_id` int $key NOT NULL DEFAULT 0,
                `users_id` int $key NOT NULL DEFAULT 0,
                `comment` text,
                `date_begin` timestamp NULL DEFAULT NULL,
                `date_end` timestamp NULL DEFAULT NULL,
                `date_report` timestamp NULL DEFAULT NULL,
                `users_id_end` int $key NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`), KEY `tickets_id` (`tickets_id`), KEY `reasons_id` (`reasons_id`), KEY `date_end` (`date_end`)
            ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC");
            // chamados que já estavam pendentes ganham um período "sem motivo" desde que entraram em espera
            foreach ($DB->request(['SELECT' => ['id', 'begin_waiting_date', 'date_mod'], 'FROM' => 'glpi_tickets', 'WHERE' => ['status' => 4, 'is_deleted' => 0]]) as $t) {
                $DB->insert(self::T_PERIODS, ['tickets_id' => $t['id'], 'reasons_id' => 0, 'date_begin' => $t['begin_waiting_date'] ?: $t['date_mod']]);
            }
        }
    }

    /** Migrações das tabelas já existentes (rodam na instalação/atualização). */
    public static function migrate(): void
    {
        global $DB;
        if ($DB->tableExists(self::T_PERIODS) && !$DB->fieldExists(self::T_PERIODS, 'date_report')) {
            $DB->doQuery('ALTER TABLE `' . self::T_PERIODS . '` ADD `date_report` timestamp NULL DEFAULT NULL AFTER `date_end`');
        }
    }

    public const STALE_DAYS = 7;   // pendente há 7 dias = âmbar; 14 dias ou retorno vencido = vermelho

    /**
     * Situação de um período aberto: [nome, cor, ícone, segundos pendente, data de retorno|null, nível ''|'warn'|'late'].
     */
    public static function info(array $row): array
    {
        [$n, $c, $ic] = self::label((int) ($row['reasons_id'] ?? 0));
        $since = max(0, strtotime(Tickets::now()) - strtotime((string) $row['date_begin']));
        $ret = !empty($row['date_report']) && !str_starts_with((string) $row['date_report'], '0000') ? (string) $row['date_report'] : null;
        $overdue = $ret !== null && strtotime($ret) < strtotime(Tickets::now());
        $level = ($overdue || $since >= 2 * self::STALE_DAYS * DAY_TIMESTAMP) ? 'late' : ($since >= self::STALE_DAYS * DAY_TIMESTAMP ? 'warn' : '');
        return [$n, $c, $ic, $since, $ret, $level, $overdue];
    }

    /** "há 3 d", "há 5 h". */
    public static function ago(int $secs): string
    {
        return $secs >= DAY_TIMESTAMP ? 'há ' . intdiv($secs, DAY_TIMESTAMP) . ' d' : ($secs >= HOUR_TIMESTAMP ? 'há ' . intdiv($secs, HOUR_TIMESTAMP) . ' h' : 'há ' . max(1, intdiv($secs, MINUTE_TIMESTAMP)) . ' min');
    }

    public static function uninstall(): void
    {
        global $DB;
        foreach ([self::T_REASONS, self::T_PERIODS] as $t) {
            if ($DB->tableExists($t)) {
                $DB->doQuery("DROP TABLE `$t`");
            }
        }
    }

    /** Motivos (id => linha), na ordem do cadastro. */
    public static function reasons(bool $activeOnly = true): array
    {
        global $DB;
        if (($mt = self::moreticket()) !== null) {
            if (self::$cache === null) {
                self::$cache = [];
                $palette = ['#f59e0b', '#8b5cf6', '#0ea5e9', '#f97316', '#14b8a6', '#ec4899', '#84cc16', '#64748b'];
                if (!empty($mt['use_waitingtype']) && $DB->tableExists('glpi_plugin_moreticket_waitingtypes')) {
                    $i = 0;
                    foreach ($DB->request(['FROM' => 'glpi_plugin_moreticket_waitingtypes', 'ORDER' => 'name']) as $r) {
                        self::$cache[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => (string) ($r['completename'] ?? '') ?: (string) $r['name'], 'color' => $palette[$i++ % count($palette)],
                            'icon' => 'ti-player-pause', 'is_active' => 1, 'rank' => $i, 'require_text' => (int) !empty($mt['waitingreason_mandatory'])];
                    }
                }
            }
            return self::$cache;
        }
        if (!self::installed()) {
            return [];
        }
        if (self::$cache === null) {
            self::$cache = [];
            foreach ($DB->request(['FROM' => self::T_REASONS, 'ORDER' => ['rank', 'name']]) as $r) {
                self::$cache[(int) $r['id']] = $r;
            }
        }
        return $activeOnly ? array_filter(self::$cache, fn ($r) => (int) $r['is_active'] === 1) : self::$cache;
    }

    /** [nome, cor, ícone] de um motivo (0 ou apagado = "Sem motivo informado"). */
    public static function label(int $reasonId): array
    {
        $r = self::reasons(false)[$reasonId] ?? null;
        return $r ? [$r['name'], $r['color'], $r['icon']] : self::NO_REASON;
    }

    /** Período aberto de cada chamado (tickets_id => linha). */
    /** Linha do moreticket no formato dos períodos daqui. */
    private static function fromMt(array $r): array
    {
        return ['id' => (int) $r['id'], 'tickets_id' => (int) $r['tickets_id'], 'reasons_id' => (int) ($r['plugin_moreticket_waitingtypes_id'] ?? 0), 'users_id' => 0,
            'comment' => (string) ($r['reason'] ?? ''), 'date_begin' => $r['date_suspension'], 'date_end' => $r['date_end_suspension'] ?: null,
            'date_report' => ($r['date_report'] ?? null) && !str_starts_with((string) $r['date_report'], '0000') ? $r['date_report'] : null];
    }

    public static function current(array $ticketIds): array
    {
        global $DB;
        $ticketIds = array_values(array_filter(array_map('intval', $ticketIds)));
        if ($ticketIds && self::moreticket()) {
            $out = [];
            foreach ($DB->request(['FROM' => 'glpi_plugin_moreticket_waitingtickets', 'WHERE' => ['tickets_id' => $ticketIds, 'date_end_suspension' => null], 'ORDER' => 'date_suspension DESC']) as $r) {
                $out[(int) $r['tickets_id']] ??= self::fromMt($r);
            }
            return $out;
        }
        if (!$ticketIds || !self::installed()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::T_PERIODS, 'WHERE' => ['tickets_id' => $ticketIds, 'date_end' => null], 'ORDER' => 'id DESC']) as $r) {
            $out[(int) $r['tickets_id']] ??= $r;
        }
        return $out;
    }

    /** Todos os períodos de um chamado, do mais recente ao mais antigo. */
    public static function history(int $ticketId): array
    {
        global $DB;
        if (self::moreticket()) {
            return array_map([self::class, 'fromMt'], iterator_to_array($DB->request(['FROM' => 'glpi_plugin_moreticket_waitingtickets', 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => 'date_suspension DESC']), false));
        }
        if (!self::installed()) {
            return [];
        }
        return iterator_to_array($DB->request(['FROM' => self::T_PERIODS, 'WHERE' => ['tickets_id' => $ticketId], 'ORDER' => 'id DESC']), false);
    }

    /** Abre um período (fecha antes o que estiver aberto). Devolve o id. */
    public static function start(int $ticketId, int $reasonId, string $comment = '', string $dateReport = ''): int
    {
        global $DB;
        self::close($ticketId);
        $ret = trim($dateReport) !== '' && strtotime(str_replace('T', ' ', $dateReport)) ? date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $dateReport))) : null;
        $DB->insert(self::T_PERIODS, ['tickets_id' => $ticketId, 'reasons_id' => $reasonId, 'users_id' => (int) Session::getLoginUserID(),
            'comment' => $comment, 'date_begin' => Tickets::now(), 'date_report' => $ret]);
        return (int) $DB->insertId();
    }

    public static function close(int $ticketId): void
    {
        global $DB;
        if (self::installed()) {
            $DB->update(self::T_PERIODS, ['date_end' => Tickets::now(), 'users_id_end' => (int) Session::getLoginUserID()], ['tickets_id' => $ticketId, 'date_end' => null]);
        }
    }

    public static function discard(int $periodId): void
    {
        global $DB;
        $DB->delete(self::T_PERIODS, ['id' => $periodId]);
    }

    /** Gancho do Ticket: entrou em Pendente sem passar pela ficha = período sem motivo; saiu de Pendente = encerra. */
    public static function sync(\CommonDBTM $ticket): void
    {
        if (self::moreticket() || !self::installed() || !$ticket->getID()) {
            return;   // com o moreticket, quem registra a espera é ele
        }
        $id = (int) $ticket->getID();
        if ((int) ($ticket->fields['status'] ?? 0) === \CommonITILObject::WAITING) {
            if (!self::current([$id])) {
                self::start($id, 0);
            }
        } elseif (self::current([$id])) {
            self::close($id);
        }
    }

    /** Duração legível de um período (corrido). */
    public static function duration(?string $begin, ?string $end): string
    {
        $s = max(0, strtotime($end ?: Tickets::now()) - strtotime((string) $begin));
        return \GlpiPlugin\Chamados\BusinessTime::human($s);
    }

    /** Valida o motivo e a justificativa; devolve a mensagem de erro ou ''. */
    public static function validate(int $reasonId, string $comment, string $dateReport = ''): string
    {
        $reasons = self::reasons();
        if (($mt = self::moreticket()) !== null) {
            if (!empty($mt['date_report_mandatory']) && ($dateReport === '' || strtotime($dateReport) <= time())) {
                return 'Informe a data prevista de retorno (no futuro): o moreticket exige.';
            }
            if (!empty($mt['waitingreason_mandatory']) && trim($comment) === '') {
                return 'Escreva o motivo da espera: o moreticket exige.';
            }
            if (!empty($mt['use_waitingtype']) && !empty($mt['waitingtype_mandatory']) && !isset($reasons[$reasonId])) {
                return 'Escolha o tipo de espera.';
            }
            return '';
        }
        if (!$reasons) {
            return '';
        }
        if (!isset($reasons[$reasonId])) {
            return 'Escolha o motivo da pendência.';
        }
        if ((int) $reasons[$reasonId]['require_text'] && trim($comment) === '') {
            return 'O motivo "' . $reasons[$reasonId]['name'] . '" pede uma justificativa.';
        }
        return '';
    }

    /** Texto do acompanhamento que registra a pendência no histórico nativo do GLPI. */
    public static function followupHtml(int $reasonId, string $comment): string
    {
        [$name] = self::label($reasonId);
        return '<p><strong>Chamado pendente: ' . htmlspecialchars($name, ENT_QUOTES) . '</strong></p>'
            . (trim($comment) !== '' ? '<p>' . nl2br(htmlspecialchars(trim($comment), ENT_QUOTES)) . '</p>' : '');
    }

    /**
     * Põe o chamado em Pendente (ou troca o motivo), pelo cadastro daqui ou pelo moreticket.
     * @return string '' se deu certo, senão a mensagem de erro
     */
    public static function goPending(\Ticket $ticket, int $reasonId, string $comment, string $dateReport = '', bool $private = false, bool $followup = true): string
    {
        $id = (int) $ticket->getID();
        if (($why = self::validate($reasonId, $comment, $dateReport)) !== '') {
            return $why;
        }
        $wasPending = (int) $ticket->fields['status'] === \CommonITILObject::WAITING;
        if (self::moreticket()) {
            // o moreticket grava a espera no próprio update (e recusa sem os obrigatórios)
            $input = ['id' => $id, 'status' => \CommonITILObject::WAITING, 'reason' => trim($comment), 'plugin_moreticket_waitingtypes_id' => isset(self::reasons()[$reasonId]) ? $reasonId : 0,
                'date_report' => $dateReport !== '' ? date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $dateReport))) : 'NULL'];
            $ticket->update($input);
            $ticket->getFromDB($id);
            return (int) $ticket->fields['status'] === \CommonITILObject::WAITING ? '' : 'O moreticket não aceitou a pendência (veja o aviso).';
        }
        if ($followup && self::reasons()) {
            (new \ITILFollowup())->add(['itemtype' => 'Ticket', 'items_id' => $id, 'content' => self::followupHtml($reasonId, $comment), 'is_private' => $private ? 1 : 0]);
        }
        $pid = self::start($id, isset(self::reasons()[$reasonId]) ? $reasonId : 0, $comment, $dateReport);
        if ($wasPending || $ticket->update(['id' => $id, 'status' => \CommonITILObject::WAITING])) {
            return '';
        }
        self::discard($pid);
        return 'O GLPI não aceitou a mudança de status.';
    }

    /** Campos do formulário de pendência (motivo, justificativa e, com moreticket, data de retorno). */
    public static function formFields(string $commentName = 'content', bool $current = false): string
    {
        $reasons = self::reasons();
        $mt = self::moreticket();
        $first = $reasons ? reset($reasons) : null;
        $needText = $mt ? !empty($mt['waitingreason_mandatory']) : ($first && !$current && (int) $first['require_text']);
        return ($reasons ? "<div class='ch-dr-sec'>" . ($mt ? 'Tipo de espera' : 'Motivo') . '</div>' . self::picker('reason_id', $current ? 0 : (int) array_key_first($reasons)) : '')
            . "<div class='ch-dr-sec'>" . ($mt ? 'Motivo da espera' : 'Justificativa') . '</div>'
            . "<textarea class='form-control' name='" . Ui::e($commentName) . "' rows='3'" . ($needText ? " required placeholder='Obrigatório: o que falta, de quem e até quando...'" : " placeholder='O que falta, de quem e até quando...'") . '></textarea>'
            . "<div class='ch-dr-sec'>Retorno previsto" . (!empty($mt['date_report_mandatory']) ? ' *' : ' <span class=\'text-secondary fw-normal\'>(opcional)</span>') . "</div><input class='form-control' type='datetime-local' name='date_report'"
                . (!empty($mt['date_report_mandatory']) ? ' required' : '') . " min='" . date('Y-m-d\TH:i') . "'>";
    }

    /** Formulário de escolha do motivo (cartões coloridos), usado na gaveta "Pendente" e na classificação. */
    public static function picker(string $name = 'reason_id', int $selected = 0): string
    {
        $html = "<div class='ch-reasons' role='radiogroup'>";
        foreach (self::reasons() as $id => $r) {
            $html .= "<label class='ch-reason' style='--c:" . Ui::e($r['color']) . "'><input type='radio' name='" . Ui::e($name) . "' value='$id'" . ($id === $selected ? ' checked' : '')
                . (((int) $r['require_text']) ? " data-require-text='1'" : '') . "><i class='ti " . Ui::e($r['icon']) . "'></i><span>" . Ui::e($r['name'])
                . ((int) $r['require_text'] ? "<small>pede justificativa</small>" : '') . '</span></label>';
        }
        return $html . '</div>';
    }
}
