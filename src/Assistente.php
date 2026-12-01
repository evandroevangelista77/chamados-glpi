<?php

namespace GlpiPlugin\Chamados;

/**
 * Assistente da Central de Chamados (Central de Ajuda, gancho ajuda_assist) como assunto próprio "Chamados".
 *
 *  - Nas telas do plugin (painel e ficha) o chat abre fechado no assunto Chamados: ensina a usar a ficha (Guide: onde está o anexo,
 *    como pôr pendente, SLA, erros comuns, com "Mostrar na tela"), informa o momento da fila (abertos, pendentes e SLA vencido, seus
 *    e das suas áreas, status por número) e, na ficha, responde sobre o chamado aberto. Outros assuntos (CRM, Customer 360...) recebem aviso.
 *  - Sem resposta exata, mostra o que está acontecendo agora na fila (nunca em branco): vem do 'snapshot'.
 *  - Na conversa geral do Portal continua como antes (só a orientação da ficha; o status por número é do núcleo).
 *  Os dados vêm das consultas do núcleo da Central (TicketStatus), sempre com as permissões de quem pergunta.
 */
class Assistente
{
    public const KEY = 'chamados_guia';
    public const SUBJECT = 'chamados';

    private static function ctxTicket(): int
    {
        return class_exists(\GlpiPlugin\Ajuda\Integrations::class) && method_exists(\GlpiPlugin\Ajuda\Integrations::class, 'context')
            ? (int) (\GlpiPlugin\Ajuda\Integrations::context()['ticket'] ?? 0) : 0;
    }

    public static function registration(): array
    {
        return [
            'key' => self::KEY, 'subject' => self::SUBJECT, 'subject_name' => 'Chamados', 'name' => 'Central de Chamados: como usar e o que está acontecendo', 'icon' => 'ti-ticket', 'color' => '#0ea5e9', 'first' => true,
            'desc' => 'Onde fica cada coisa na ficha do chamado (anexos, status, SLA, pessoas, campos), o que fazer quando algo não funciona ("Mostrar na tela" destaca o lugar) '
                . 'e, nas telas da Central de Chamados, o momento da fila: abertos, pendentes e SLA vencido, status por número e o chamado aberto na tela.',
            'answer' => fn (string $q, bool $strict = false): ?array => self::answer($q, $strict),
            'claims' => fn (string $q): bool => (bool) preg_match('/\b(chamad\w*|tickets?|sla|pendente\w*|ficha do chamado)\b/', Guide::fold($q)),
            'examples' => fn (): array => self::examples(),
            'snapshot' => fn (): ?array => self::snapshot(),
            'pulse' => fn (): string => self::pulse(),
        ];
    }

    public static function answer(string $q, bool $strict = false): ?array
    {
        $ticket = self::ctxTicket();
        // "como aprendo a usar a Central de Chamados?": a trilha de aprendizado (artigos da base)
        if (class_exists(\GlpiPlugin\Ajuda\Training::class) && \GlpiPlugin\Ajuda\Training::isLearn($q) && ($strict || preg_match('/central de chamados/', Guide::fold($q)))) {
            return \GlpiPlugin\Ajuda\Training::learn('chamados');
        }
        // pedido de dados ("quais chamados estão com SLA vencido?", "meus chamados") é consulta ao vivo, antes da orientação de uso
        if ($strict && class_exists(\GlpiPlugin\Ajuda\TicketStatus::class) && preg_match('/\b(quais|quantos?|quantas?|quanto|quem|lista\w*|mostr\w*|meus|minhas|me de)\b/', Guide::fold($q))
            && !preg_match('/\b(onde|como)\b/', Guide::fold($q)) && ($tq = \GlpiPlugin\Ajuda\TicketStatus::detect($q))) {
            return \GlpiPlugin\Ajuda\TicketStatus::answer($tq);
        }
        if (($r = Guide::answer($q, $ticket))) {
            return $r;
        }
        if (!$strict || !class_exists(\GlpiPlugin\Ajuda\TicketStatus::class)) {
            return null;
        }
        $f = Guide::fold($q);
        // "como está este chamado?" na ficha
        if ($ticket > 0 && !preg_match('/\b\d{3,}\b/', $f) && preg_match('/\b(este|esse|deste|desse|o) chamado\b|\bcomo esta isso\b|\bstatus\b|\bsituacao\b|\bandamento\b|\bo que (esta )?acontecendo\b|\bresumo\b/', $f)) {
            return \GlpiPlugin\Ajuda\TicketStatus::answer(['type' => 'one', 'id' => $ticket]);
        }
        if (($tq = \GlpiPlugin\Ajuda\TicketStatus::detect($q))) {
            return \GlpiPlugin\Ajuda\TicketStatus::answer($tq);
        }
        return null;
    }

    /** O que está acontecendo agora: o chamado aberto (se houver), os seus e os das suas áreas, e os com SLA vencido. */
    public static function snapshot(): ?array
    {
        if (!class_exists(\GlpiPlugin\Ajuda\TicketStatus::class) || !Access::canUse()) {
            return null;
        }
        $T = \GlpiPlugin\Ajuda\TicketStatus::class;
        $text = '';
        $actions = [];
        if (($id = self::ctxTicket()) > 0 && ($one = $T::answer(['type' => 'one', 'id' => $id]))) {
            $text .= $one[0] . "\n\n";
            $actions = array_merge($actions, $one[1]);
        }
        [$mine] = $T::answer(['type' => 'list', 'filter' => 'open', 'mine' => true, 'entities' => []]);
        [$all, $a2] = $T::answer(['type' => 'list', 'filter' => 'late', 'mine' => false, 'entities' => []]);
        $text .= $mine . "\n\n" . $all;
        return [$text, array_slice(array_merge($actions, $a2), 0, 6), []];
    }

    public static function pulse(): string
    {
        if (!class_exists(\GlpiPlugin\Ajuda\TicketStatus::class) || !Access::canUse()) {
            return '';
        }
        $c = \GlpiPlugin\Ajuda\TicketStatus::list('open', [], false, 1)['counts'];
        $m = \GlpiPlugin\Ajuda\TicketStatus::list('open', [], true, 1)['counts'];
        return $c['open'] . ' chamado(s) em aberto nas suas áreas (' . $c['pending'] . ' pendentes, ' . $c['late'] . ' com SLA vencido) · seus: ' . $m['open'] . ' em aberto';
    }

    public static function examples(): array
    {
        $T = Guide::topics();
        $pick = [];
        foreach (['achar', 'responder', 'status', 'erros'] as $g) {
            foreach ($T as $k => $t) {
                if ($t[0] === $g && count(array_filter($pick, fn ($p) => $p[0] === $g)) < 2) {
                    $pick[] = [$g, $t[1]];
                }
            }
        }
        $how = array_map(fn ($p) => ['label' => mb_substr($p[1], 0, 44), 'icon' => Guide::GROUPS[$p[0]][1] ?? 'ti-help-circle', 'ask' => $p[1]], $pick);
        return [
            ['title' => 'Consultar agora', 'icon' => 'ti-search', 'chips' => [
                ['label' => 'O que está acontecendo', 'icon' => 'ti-activity', 'ask' => 'O que está acontecendo agora?'],
                ['label' => 'Meus chamados', 'icon' => 'ti-user', 'ask' => 'Quais são os meus chamados abertos?'],
                ['label' => 'SLA vencido', 'icon' => 'ti-alarm', 'ask' => 'Quais chamados estão com SLA vencido?'],
                ['label' => 'Pendentes', 'icon' => 'ti-player-pause', 'ask' => 'Quais chamados estão pendentes?'],
            ]],
            ['title' => 'Como usar a Central de Chamados', 'icon' => 'ti-help-circle', 'chips' => $how],
        ];
    }
}
