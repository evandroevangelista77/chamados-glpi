<?php

/**
 * Ficha do chamado: cabeçalho com ações, faixa executiva (etapas do status + prazo do SLA), indicadores compactos (tempo, interações, histórico do
 * requerente, itens), descrição, caixa de resposta (acompanhamento / tarefa / solução), linha do tempo e, ao lado,
 * atores, classificação e datas. Tudo é lido e gravado pelas classes do GLPI, com os direitos do próprio GLPI.
 */

use Glpi\RichText\RichText;
use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Drawer;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\Pending;
use GlpiPlugin\Chamados\Settings;
use GlpiPlugin\Chamados\Tickets;
use GlpiPlugin\Chamados\Ui;

Menu::guard(Access::canUse());
$id = (int) ($_GET['id'] ?? 0);
$ticket = new Ticket();
if ($id <= 0 || !$ticket->getFromDB($id) || !$ticket->can($id, READ)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
unset($_SESSION['ch_native'][$id]);   // voltou à ficha: o próximo link para este chamado abre aqui

global $DB, $CFG_GLPI;
$t = $ticket->fields;
$e = fn ($v) => Ui::e($v);
$open = Tickets::isOpen($t);
$late = Tickets::isLate($t);
$pct = Tickets::slaPct($t);
[$sl, $sc, $si] = Tickets::status((int) $t['status']);
[$pl, $pc] = Tickets::priority((int) $t['priority']);
$actors = Tickets::actors([$id])[$id] ?? [];
$me = (int) Session::getLoginUserID();

// ---------------------------------------------------------------- o que a pessoa pode fazer
$canUpdate = $ticket->can($id, UPDATE) && !in_array((int) $t['status'], [6], true);
$canFollowup = $ticket->canAddFollowups();
$taskInput = ['tickets_id' => $id];
$canTask = (new TicketTask())->can(-1, CREATE, $taskInput) && $open;
$canSolve = $ticket->canSolve() && $open;
$canTake = $open && $ticket->canAssignToMe() && !in_array(['user', $me, ''], array_map(fn ($a) => [$a[0], $a[1], ''], $actors['tech'] ?? []), true);

// ---------------------------------------------------------------- contexto
$spent = (int) $t['actiontime'];
if (!$spent) {
    $spent = (int) ($DB->request(['SELECT' => ['SUM' => 'actiontime AS s'], 'FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => $id]])->current()['s'] ?? 0);
}
$fmtTime = fn (int $s) => $s >= HOUR_TIMESTAMP ? floor($s / HOUR_TIMESTAMP) . ' h' . ($s % HOUR_TIMESTAMP ? ' ' . floor(($s % HOUR_TIMESTAMP) / MINUTE_TIMESTAMP) . ' min' : '') : ($s ? floor($s / MINUTE_TIMESTAMP) . ' min' : '0');

$timeline = $ticket->getTimelineItems(['with_logs' => false, 'sort_by_date_desc' => true]);
// anexos de um acompanhamento/tarefa/solução: imagens em miniatura e arquivos em cartão; imagem e PDF abrem na
// pré-visualização (data-ch-preview), o resto baixa. O GLPI confere a permissão em document.send.php.
$docUrl = fn (int $docId) => $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $docId . '&itemtype=Ticket&items_id=' . $id;
$docIcon = function (string $mime, string $file): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return match (true) {
        $ext === 'pdf' => 'ti-file-type-pdf',
        in_array($ext, ['doc', 'docx', 'odt', 'rtf'], true) => 'ti-file-type-doc',
        in_array($ext, ['xls', 'xlsx', 'ods', 'csv'], true) => 'ti-file-spreadsheet',
        in_array($ext, ['ppt', 'pptx', 'odp'], true) => 'ti-presentation',
        in_array($ext, ['zip', 'rar', '7z', 'gz', 'tar'], true) => 'ti-file-zip',
        in_array($ext, ['txt', 'log'], true) => 'ti-file-text',
        str_starts_with($mime, 'video/') => 'ti-movie',
        str_starts_with($mime, 'audio/') => 'ti-music',
        default => 'ti-file',
    };
};
$attachHtml = function (array $docs, string $title = '') use ($docUrl, $docIcon, $e, $id): string {
    $tid = (int) $id;
    if (!$docs) {
        return '';
    }
    $imgs = '';
    $files = '';
    foreach ($docs as $d) {
        $doc = $d['item'] ?? [];
        $did = (int) ($doc['id'] ?? 0);
        if (!$did) {
            continue;
        }
        $name = (string) (($doc['filename'] ?? '') ?: ($doc['name'] ?? 'arquivo'));
        $url = $docUrl($did);
        $size = !empty($doc['filesize']) ? Toolbox::getSize((int) $doc['filesize']) : '';
        $mime = (string) ($doc['mime'] ?? '');
        $isPdf = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf' || $mime === 'application/pdf';
        $from = (string) ($d['_from'] ?? '');   // de onde veio (só na faixa "Anexos do chamado")
        $fromHtml = $from !== '' ? "<em class='ch-att-from'>" . $e($from) . '</em>' : '';
        if (!empty($d['_is_image'])) {
            $imgs .= "<a class='ch-att-img' href='" . $e($url) . "' target='_blank' rel='noopener' data-ch-preview='image' data-name='" . $e($name) . "' title='" . $e($name . ' · clique para ampliar') . "'>"
                . "<img src='" . $e($url) . "' alt='" . $e($name) . "' loading='lazy'><span>" . $e($name) . $fromHtml . '</span></a>';
        } else {
            $files .= "<div class='ch-att-file'><i class='ti " . $docIcon($mime, $name) . "'></i><span class='ch-att-name' title='" . $e($name) . "'>" . $e($name) . '<small>' . $e(trim($size . ($from !== '' ? ' · ' . $from : ''), ' ·')) . '</small></span>'
                . (($pk = $isPdf ? 'pdf' : \GlpiPlugin\Chamados\FilePreview::kind($name, $mime)) !== ''
                    ? "<a class='btn btn-sm btn-ghost-primary' href='" . $e($url) . "' target='_blank' rel='noopener' data-ch-preview='$pk' data-name='" . $e($name) . "' data-doc='$did' data-ticket='$tid'><i class='ti " . ($pk === 'audio' ? 'ti-player-play' : ($pk === 'video' ? 'ti-movie' : 'ti-eye')) . " me-1'></i>" . ($pk === 'audio' ? 'Ouvir' : ($pk === 'video' ? 'Assistir' : 'Ver')) . '</a>'
                    : "<span class='small text-secondary' title='Este formato não tem pré-visualização'>só baixar</span>")
                . "<a class='btn btn-sm btn-ghost-secondary' href='" . $e($url) . "' download title='Baixar'><i class='ti ti-download'></i></a></div>";
        }
    }
    $n = count($docs);
    return "<div class='ch-att'><div class='ch-att-h'><i class='ti ti-paperclip'></i>" . ($title !== '' ? $e($title) . ' · ' : '') . $n . ' anexo' . ($n > 1 ? 's' : '') . '</div>'
        . ($imgs !== '' ? "<div class='ch-att-imgs'>$imgs</div>" : '') . ($files !== '' ? "<div class='ch-att-files'>$files</div>" : '') . '</div>';
};

// todos os anexos do chamado (abertura/direto no chamado + acompanhamentos, tarefas e soluções), do mais recente ao mais antigo
$allDocs = [];
$fromLabel = ['ITILFollowup' => 'acompanhamento', 'TicketTask' => 'tarefa', 'ITILSolution' => 'solução', 'TicketValidation' => 'aprovação'];
foreach ($timeline as $it) {
    if ($it['type'] === 'Document_Item') {
        $allDocs[] = $it + ['_from' => 'no chamado'];
        continue;
    }
    foreach ($it['documents'] ?? [] as $d) {
        $who = Tickets::userName((int) ($it['item']['users_id'] ?? 0));
        $allDocs[] = $d + ['_from' => ($fromLabel[$it['type']] ?? 'resposta') . ($who !== '' ? ' de ' . $who : '') . ' · ' . Tickets::dt($it['item']['date'] ?? null, false)];
    }
}
$counts = ['ITILFollowup' => 0, 'TicketTask' => 0, 'Document_Item' => 0];
foreach ($timeline as $it) {
    $counts[$it['type']] = ($counts[$it['type']] ?? 0) + 1;
}

// outros chamados dos mesmos requerentes (dentro do que a pessoa pode ver)
$reqUsers = array_values(array_filter(array_map(fn ($a) => $a[0] === 'user' ? $a[1] : 0, $actors['req'] ?? [])));
$history = [];
if ($reqUsers) {
    $crit = Tickets::base();
    $crit['WHERE'][] = ['NOT' => ['glpi_tickets.id' => $id]];
    $crit['WHERE'][] = ['glpi_tickets.id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => 'glpi_tickets_users', 'WHERE' => ['type' => CommonITILActor::REQUESTER, 'users_id' => $reqUsers]])];
    $crit['SELECT'] = array_map(fn ($c) => "glpi_tickets.$c", Tickets::FIELDS);
    $crit['DISTINCT'] = true;
    $crit['ORDER'] = ['glpi_tickets.date DESC'];
    $crit['LIMIT'] = 30;
    foreach ($DB->request($crit) as $r) {
        $history[] = $r;
    }
}
$historyOpen = count(array_filter($history, fn ($r) => Tickets::isOpen($r)));

// itens vinculados (computador, equipamento...)
$linked = [];
foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $id], 'LIMIT' => 50]) as $r) {
    $item = getItemForItemtype($r['itemtype']);
    if ($item && $item->getFromDB((int) $r['items_id'])) {
        $linked[] = [$item->getName(), $item::getTypeName(1), '', $item->can($item->getID(), READ) ? $item->getLinkURL() : '', '#0ea5e9'];
    }
}

// escalonamento aberto (plugin Escalations, se ativo)
$escalated = false;
if (Plugin::isPluginActive('escalations') && $DB->tableExists('glpi_plugin_escalations_escalations')) {
    $escalated = countElementsInTable('glpi_plugin_escalations_escalations', ['source' => 'ticket', 'items_id' => $id, 'state' => ['open', 'acked']]) > 0;
}

// etiquetas do plugin Tag (se ativo): só leitura, com a cor da etiqueta
$tagsHtml = '';
if (Plugin::isPluginActive('tag') && $DB->tableExists('glpi_plugin_tag_tagitems') && $DB->tableExists('glpi_plugin_tag_tags')) {
    foreach ($DB->request(['SELECT' => ['glpi_plugin_tag_tags.name', 'glpi_plugin_tag_tags.color'], 'FROM' => 'glpi_plugin_tag_tagitems',
        'INNER JOIN' => ['glpi_plugin_tag_tags' => ['ON' => ['glpi_plugin_tag_tagitems' => 'plugin_tag_tags_id', 'glpi_plugin_tag_tags' => 'id']]],
        'WHERE' => ['glpi_plugin_tag_tagitems.itemtype' => 'Ticket', 'glpi_plugin_tag_tagitems.items_id' => $id, 'glpi_plugin_tag_tags.is_active' => 1], 'ORDER' => 'glpi_plugin_tag_tags.name', 'LIMIT' => 20]) as $tg) {
        $c = preg_match('/^#[0-9a-f]{3,8}$/i', (string) $tg['color']) ? $tg['color'] : '#94a3b8';
        $tagsHtml .= "<span class='ch-tag' style='--c:$c'><i class='ti ti-tag'></i>" . $e($tg['name']) . '</span>';
    }
}

// ---------------------------------------------------------------- gavetas
$ticketItem = function (array $r) {
    [$sl2, $sc2] = Tickets::status((int) $r['status']);
    [$pl2, $pc2] = Tickets::priority((int) $r['priority']);
    return ["#{$r['id']} · {$r['name']}", $sl2 . ' · aberto em ' . Tickets::dt($r['date'], false), Ui::badge($pl2, $pc2), Menu::ticketUrl((int) $r['id']), $sc2];
};
Drawer::add('hist', 'Outros chamados do requerente', 'ti-history', '#6366f1',
    Drawer::list(array_map($ticketItem, $history), 'Últimos chamados abertos pelos mesmos requerentes (até 30). Ajuda a ver se o problema é recorrente.', '', '', 'Nenhum outro chamado.'));
Drawer::add('items', 'Itens vinculados', 'ti-devices', '#0ea5e9', Drawer::list($linked, 'Equipamentos e outros itens do GLPI ligados a este chamado.', '', '', 'Nenhum item vinculado.'));
$slaHtml = "<div class='ch-facts'>"
    . '<div><span>Aberto em</span>' . $e(Tickets::dt($t['date'])) . '</div>'
    . '<div><span>Tempo para assumir</span>' . $e(Tickets::dt($t['time_to_own'])) . '</div>'
    . "<div><span>Prazo de solução</span><b" . ($late ? " class='text-danger'" : '') . '>' . $e(Tickets::dt($t['time_to_resolve'])) . '</b></div>'
    . '<div><span>Situação</span>' . $e(Tickets::dueText($t)) . '</div>'
    . ((int) $t['status'] === 4 && $t['begin_waiting_date'] ? '<div><span>Pendente desde</span>' . $e(Tickets::dt($t['begin_waiting_date'])) . '</div>' : '')
    . '<div><span>Solucionado em</span>' . $e(Tickets::dt($t['solvedate'])) . '</div>'
    . '<div><span>Tempo pendente</span>' . $e($fmtTime((int) $t['waiting_duration'])) . '</div>'
    . '<div><span>SLA</span>' . $e((int) $t['slas_id_ttr'] ? (string) Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_ttr']) : 'Nenhum (prazo manual)') . '</div>'
    . '<div><span>Conta em</span>' . $e(($calId = \GlpiPlugin\Chamados\BusinessTime::ticketCalendar($t)) ? 'horas úteis · ' . Dropdown::getDropdownName('glpi_calendars', $calId) : '24×7 (sem calendário)') . '</div>'
    . '</div>' . ($pct !== null ? Drawer::section('Prazo consumido (descontando fora do expediente e pendências)') . "<div class='d-flex align-items-center gap-2'>" . Ui::bar(min(100, $pct), Tickets::slaColor($pct)) . '<b>' . round($pct) . '%</b></div>' : '');
Drawer::add('sla', 'SLA do chamado', 'ti-alarm', Tickets::slaColor($pct), $slaHtml);

// motivo de pendência: período aberto, histórico e gaveta para escolher o motivo
$pendNow = (int) $t['status'] === 4 ? (Pending::current([$id])[$id] ?? null) : null;
[$pendName, $pendColor, $pendIcon] = $pendNow ? Pending::label((int) $pendNow['reasons_id']) : Pending::NO_REASON;
$pendHist = Pending::history($id);
$reasons = Pending::reasons();
$canPend = $ticket->can($id, UPDATE) && in_array((int) $t['status'], [1, 2, 3, 4], true);
if ($canPend) {
    $pendForm = "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-pend-form'>" . Menu::csrf()
        . "<input type='hidden' name='do' value='pending'><input type='hidden' name='tickets_id' value='$id'>"
        . Drawer::lead($pendNow ? 'O chamado já está pendente (' . $pendName . '). Escolha outro motivo para trocar; o tempo no motivo anterior fica registrado.'
            : (Pending::moreticket() ? 'O SLA para de contar enquanto o chamado estiver pendente. A espera é registrada pelo plugin moreticket (aba "Espera" do chamado).'
                : 'O SLA para de contar enquanto o chamado estiver pendente. O motivo e a justificativa entram como acompanhamento no chamado.'))
        . Pending::formFields('content', (bool) $pendNow)
        . (!Pending::moreticket() ? "<label class='form-check mt-2'><input class='form-check-input' type='checkbox' name='is_private' value='1'><span class='form-check-label'>Privado (o requerente não vê o acompanhamento)</span></label>" : '')
        . "<div class='ch-dr-actions'><button class='btn btn-warning' type='submit'><i class='ti ti-player-pause me-1'></i>" . ($pendNow ? 'Trocar motivo' : 'Marcar como pendente') . '</button></div>'
        . Html::closeForm(false);
    Drawer::add('pending', $pendNow ? 'Trocar motivo da pendência' : 'Pôr o chamado em pendente', 'ti-player-pause', '#f59e0b', $pendForm);
}


// ---------------------------------------------------------------- mudanças de status e de técnico (histórico do GLPI)
$logUser = function (string $s): string {
    if (preg_match('/^(.*)\s\((\d+)\)$/', trim($s), $m)) {
        return Tickets::userName((int) $m[2]) ?: $m[1];
    }
    return trim($s) !== '' ? trim($s) : 'Sistema';
};
$events = [];
$lastStatusAt = null;
foreach ($DB->request(['FROM' => 'glpi_logs', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id, 'id_search_option' => [5, 12]], 'ORDER' => 'id DESC', 'LIMIT' => 100]) as $l) {
    $who = $logUser((string) $l['user_name']);
    if ((int) $l['id_search_option'] === 12) {
        $lastStatusAt ??= $l['date_mod'];
        [$from] = Tickets::status((int) $l['old_value']);
        [$to, $toColor, $toIcon] = Tickets::status((int) $l['new_value']);
        $events[] = ['date' => $l['date_mod'], 'kind' => 'event', 'color' => $toColor, 'icon' => $toIcon,
            'html' => '<b>' . $e($who) . '</b> mudou o status de ' . $e($from) . " para <span class='ch-tl-to' style='--c:$toColor'>" . $e($to) . '</span>'];
    } elseif ((string) $l['new_value'] !== '') {
        $events[] = ['date' => $l['date_mod'], 'kind' => 'event', 'color' => '#0ea5e9', 'icon' => 'ti-user-check',
            'html' => '<b>' . $e($who) . '</b> atribuiu o chamado a <b>' . $e($logUser((string) $l['new_value'])) . '</b>'];
    } elseif ((string) $l['old_value'] !== '') {
        $events[] = ['date' => $l['date_mod'], 'kind' => 'event', 'color' => '#94a3b8', 'icon' => 'ti-user-minus',
            'html' => '<b>' . $e($who) . '</b> retirou <b>' . $e($logUser((string) $l['old_value'])) . '</b> do atendimento'];
    }
}

// ---------------------------------------------------------------- respostas rápidas (modelos do GLPI + sugestões)
$reqFirst = '';
foreach ($actors['req'] ?? [] as $a) {
    if ($a[0] === 'user' && $a[1] > 0) {
        $reqFirst = explode(' ', Tickets::userName((int) $a[1]))[0];
        break;
    }
}
$hello = $reqFirst !== '' ? "Olá $reqFirst, " : 'Olá, ';
$quick = [
    'followup' => [
        ['Recebido', $hello . 'recebemos seu chamado e já estamos analisando. Retornamos em breve.'],
        ['Pedir detalhes', $hello . 'para seguir preciso de mais detalhes: pode enviar um print da tela e o horário em que aconteceu?'],
        ['Pedir teste', $hello . 'aplicamos um ajuste. Pode testar novamente e confirmar se está tudo certo?'],
        ['Em andamento', $hello . 'seguimos trabalhando no seu chamado. A próxima atualização sai até o fim do dia.'],
    ],
    'task' => [
        ['Análise inicial', "Análise inicial:\n- \nPróximo passo: "],
        ['Contato com o requerente', 'Contato com o requerente: '],
        ['Encaminhado', 'Encaminhado para '],
    ],
    'solution' => [
        ['Resolvido', "Problema resolvido: \n\nSe voltar a acontecer, é só responder este chamado."],
        ['Orientação', 'Orientação passada ao requerente: '],
        ['Sem retorno', 'Chamado encerrado por falta de retorno do requerente após as tentativas de contato.'],
    ],
];
foreach (['followup' => 'glpi_itilfollowuptemplates', 'task' => 'glpi_tasktemplates', 'solution' => 'glpi_solutiontemplates'] as $kind => $table) {
    if (!$DB->tableExists($table)) {
        continue;
    }
    $mine = [];
    foreach ($DB->request(['SELECT' => ['name', 'content'], 'FROM' => $table, 'WHERE' => getEntitiesRestrictCriteria($table, '', (int) $t['entities_id'], true), 'ORDER' => 'name', 'LIMIT' => 12]) as $tpl) {
        $txt = trim(RichText::getTextFromHtml((string) $tpl['content'], false, false, false, true, true));
        if ($txt !== '') {
            $mine[] = [(string) $tpl['name'], $txt, true];
        }
    }
    $quick[$kind] = array_merge($mine, $quick[$kind]);
}

// ---------------------------------------------------------------- tela
Menu::header("Chamado #$id");
echo "<div class='ch-dash ch-ficha-page'>";

// painéis laterais de edição (ficam no DOM: o editor do GLPI e os campos do Fields funcionam dentro deles)
$sheets = [];
$sheet = function (string $sid, string $title, string $icon, string $body, string $lead = '') use (&$sheets, $e): void {
    $sheets[] = "<div class='ch-sheet' id='$sid' role='dialog' aria-modal='true' aria-labelledby='$sid-t' aria-hidden='true'><div class='ch-sheet-head'><i class='ti $icon'></i><h3 id='$sid-t'>" . $e($title) . '</h3>'
        . "<button type='button' class='btn-close' data-ch-sheet-close aria-label='Fechar'></button></div><div class='ch-sheet-body'>" . ($lead !== '' ? "<p class='ch-sheet-lead'>" . $e($lead) . '</p>' : '') . "$body</div></div>";
};
$editLink = fn (string $sid, string $label = 'Editar') => "<button type='button' class='ch-link' data-ch-sheet='$sid'><i class='ti ti-pencil'></i>" . $e($label) . '</button>';

// ---------------------------------------------------------------- cabeçalho de uma linha: título, status, técnico, prazo; no máximo duas ações + "⋯"
$pdfUrl = Menu::url('/front/pdf.php?id=' . $id);
$btn = '';
if ($canTake) {
    $btn .= Menu::actionForm('take', ['tickets_id' => $id], "<button class='btn btn-primary' type='submit'><i class='ti ti-hand-grab me-1'></i>Assumir</button>");
}
if ($canPend && (int) $t['status'] !== 4) {
    $btn .= "<button type='button' class='btn btn-outline-warning' data-drawer='pending' title='O SLA para de contar enquanto o chamado estiver pendente'><i class='ti ti-player-pause me-1'></i>Pendente</button>";
}
if ($canUpdate && (int) $t['status'] === 4) {
    $btn .= Menu::actionForm('resume', ['tickets_id' => $id], "<button class='btn " . ($canTake ? 'btn-outline-primary' : 'btn-primary') . "' type='submit'><i class='ti ti-player-play me-1'></i>Retomar</button>");
} elseif ($canSolve) {
    $btn .= "<a class='btn " . ($canTake ? 'btn-outline-secondary' : 'btn-primary') . "' href='#ch-reply' data-ch-solve><i class='ti ti-circle-check me-1'></i>Solucionar</a>";
} elseif (in_array((int) $t['status'], [5, 6], true)) {
    $btn .= "<a class='btn btn-outline-secondary' href='" . $e($pdfUrl) . "'><i class='ti ti-file-type-pdf me-1'></i>PDF do atendimento</a>";
}
$more = ($canPend && (int) $t['status'] !== 4 ? "<button type='button' class='dropdown-item' data-drawer='pending'><i class='ti ti-player-pause me-2'></i>Pôr em pendente</button>" : '')
    . ($canPend && (int) $t['status'] === 4 ? "<button type='button' class='dropdown-item' data-drawer='pending'><i class='ti ti-switch-horizontal me-2'></i>Trocar motivo da pendência</button>" : '')
    . ($canUpdate ? "<button type='button' class='dropdown-item' data-ch-sheet='ch-fields'><i class='ti ti-forms me-2'></i>Editar título, descrição e prazos</button>" : '')
    . "<a class='dropdown-item' href='" . $e($pdfUrl) . "'><i class='ti ti-file-type-pdf me-2'></i>Gerar PDF do chamado</a>"
    . "<button type='button' class='dropdown-item' data-drawer='sla'><i class='ti ti-alarm me-2'></i>Detalhes do SLA</button>"
    . ($history ? "<button type='button' class='dropdown-item' data-drawer='hist'><i class='ti ti-history me-2'></i>Outros chamados do requerente (" . count($history) . ')</button>' : '')
    . "<div class='dropdown-divider'></div>"
    . "<a class='dropdown-item' href='" . $e(Menu::nativeUrl($id)) . "'><i class='ti ti-external-link me-2'></i>Abrir no GLPI</a>"
    . "<a class='dropdown-item' href='" . $e(Menu::url('/front/painel.php')) . "'><i class='ti ti-arrow-left me-2'></i>Voltar ao painel</a>";
// ajuda nesta tela: todos os assuntos de uso da ficha, com "Mostrar na tela"
Drawer::add('guia', 'Ajuda nesta tela', 'ti-help-circle', '#0ea5e9', \GlpiPlugin\Chamados\Guide::drawer($id));
$btn .= "<button type='button' class='btn btn-ghost-secondary' data-drawer='guia' title='Onde fica cada coisa e o que fazer quando algo não funciona'><i class='ti ti-help-circle me-1'></i>Ajuda</button>";
$btn .= "<div class='dropdown'><button class='btn btn-icon btn-ghost-secondary' type='button' data-bs-toggle='dropdown' aria-expanded='false' aria-label='Mais ações' title='Mais ações'><i class='ti ti-dots'></i></button><div class='dropdown-menu dropdown-menu-end'>$more</div></div>";

// status (com o motivo, se pendente), técnico e prazo: o resto fica na lateral
$slaAlert = $late || ($pct !== null && $pct >= 75 && $open);
$slaColor = $late ? '#ef4444' : ($slaAlert ? '#f97316' : 'var(--tblr-secondary)');
$statusPill = $pendNow
    ? "<button type='button' class='ch-pill-status'" . ($canPend ? " data-drawer='pending' title='Trocar o motivo'" : '') . " style='--c:" . $e($pendColor) . "'><i class='ti " . $e($pendIcon) . "'></i>Pendente · " . $e($pendName) . '</button>'
    : "<span class='ch-pill-status' style='--c:$sc'><i class='ti $si'></i>" . $e($sl) . '</span>';
$techs = array_merge($actors['tech'] ?? [], $actors['techg'] ?? []);
$techName = $techs ? Tickets::actorName($techs[0]) . (count($techs) > 1 ? ' +' . (count($techs) - 1) : '') : '';
$techHtml = $techName !== ''
    ? "<span class='ch-head-who' title='Técnico'>" . ($techs[0][0] === 'user' ? Ui::avatar(Tickets::actorName($techs[0])) : "<span class='ch-av-ic'><i class='ti ti-users-group'></i></span>") . '<span>' . $e($techName) . '</span></span>'
    : "<span class='ch-head-who none' title='Técnico'><span class='ch-av none'>?</span><span>ninguém assumiu</span></span>";
// prazo, pendência e situação do SLA: o que precisa ser visto sem abrir nada
$paused = Tickets::isPaused($t);
$pendSince = (int) $t['status'] === 4 ? (string) ($t['begin_waiting_date'] ?: ($pendNow['date_begin'] ?? '')) : '';
[$slaLabel, $slaStateColor, $slaStateIcon] = Tickets::slaState($t);
if ($t['time_to_resolve']) {
    $dueWord = !Tickets::isOpen($t) ? 'Prazo era' : ($late && !$paused ? 'Venceu em' : 'Vence em');
    $dueRest = !Tickets::isOpen($t) || $paused ? '' : ' · ' . trim(preg_replace('/^(Vence em|Atrasado) /u', $late ? 'atrasado ' : 'faltam ', Tickets::dueText($t)));
    $dueHtml = "<button type='button' class='ch-head-due" . ($late ? ' late' : '') . ($slaAlert && !$paused ? ' alert' : '') . "' data-drawer='sla' style='--c:" . ($paused && !$late ? 'var(--tblr-secondary)' : $slaColor) . "' title='" . ($paused ? 'Prazo atual: quando o chamado voltar, o GLPI adia o prazo pelo tempo parado' : 'Prazo de solução') . "'>"
        . "<i class='ti " . ($late ? 'ti-alarm-off' : 'ti-calendar-due') . "'></i><span>" . $dueWord . ' <b>' . $e(Tickets::dt($t['time_to_resolve'])) . '</b>' . $e($dueRest) . '</span></button>';
} else {
    $dueHtml = "<button type='button' class='ch-head-due none' data-drawer='sla' title='Sem prazo de solução'><i class='ti ti-alarm'></i>sem prazo</button>";
}
if ($pendSince !== '') {
    $dueHtml .= "<span class='ch-head-since' title='Quando o chamado ficou pendente'><i class='ti ti-hourglass'></i><span>Pendente desde <b>" . $e(Tickets::dt($pendSince)) . '</b> (' . $e(Pending::ago(max(0, strtotime(Tickets::now()) - strtotime($pendSince)))) . ')</span></span>';
}
if ($paused || ((int) $t['status'] === 4 && !$t['time_to_resolve'])) {
    $dueHtml .= "<button type='button' class='ch-head-sla' data-drawer='sla' style='--c:" . ($paused ? $slaStateColor : '#94a3b8') . "' title='" . ($paused ? 'O relógio do SLA não corre enquanto o chamado está pendente' : 'Pendente, mas sem prazo de solução') . "'>"
        . "<i class='ti " . ($paused ? $slaStateIcon : 'ti-player-pause') . "'></i>" . $e($paused ? $slaLabel : 'Pendente (sem SLA)') . '</button>';
}

// avisos: um só botão discreto que abre a lista (nada de faixa de sinais na tela)
$lastAct = $timeline ? ($timeline[array_key_first($timeline)]['item']['date'] ?? $t['date_mod']) : null;
$interactions = $counts['ITILFollowup'] + $counts['TicketTask'];
$notes = [];
if ($open && !$interactions) {
    $notes[] = ['ti-message-exclamation', '#f59e0b', 'Ninguém respondeu ainda', 'O requerente aguarda um primeiro retorno desde ' . Tickets::dt($t['date']) . '.', "<a class='btn btn-sm btn-primary' href='#ch-reply' data-ch-focus>Responder</a>"];
}
if ($open && empty($actors['tech']) && empty($actors['techg'])) {
    $notes[] = ['ti-user-question', '#f59e0b', 'Ninguém assumiu', 'O chamado não tem técnico nem grupo responsável.', $canTake ? Menu::actionForm('take', ['tickets_id' => $id], "<button class='btn btn-sm btn-outline-primary' type='submit'>Assumir</button>") : ''];
}
if ($open && !(int) $t['itilcategories_id']) {
    $notes[] = ['ti-tag-off', '#94a3b8', 'Sem categoria', 'Definir a categoria ajuda nos relatórios e nas regras de SLA.', $canUpdate ? "<button type='button' class='btn btn-sm btn-outline-secondary' data-ch-sheet='ch-class'>Definir</button>" : ''];
}
if ($historyOpen) {
    $notes[] = ['ti-history', '#6366f1', "Requerente tem $historyOpen outro(s) em aberto", 'Pode ser o mesmo problema se repetindo.', "<button type='button' class='btn btn-sm btn-outline-secondary' data-drawer='hist'>Ver</button>"];
}
if ($escalated) {
    $notes[] = ['ti-urgent', '#ef4444', 'Escalonado', 'Há um escalonamento aberto para este chamado (plugin Escalations).', ''];
}
$noteHtml = '';
if ($notes) {
    $list = '';
    foreach ($notes as [$ic, $c, $title, $txt, $act]) {
        $list .= "<div class='ch-note' style='--c:$c'><i class='ti $ic'></i><div class='flex-fill'><b>" . $e($title) . "</b><div class='small text-secondary'>" . $e($txt) . "</div></div>$act</div>";
    }
    Drawer::add('avisos', 'Avisos do chamado', 'ti-bell', '#f59e0b', $list);
    $warn = (bool) array_filter($notes, fn ($n) => in_array($n[1], ['#f59e0b', '#ef4444'], true));
    $noteHtml = "<button type='button' class='ch-head-notes" . ($warn ? ' warn' : '') . "' data-drawer='avisos' title='Avisos do chamado'><i class='ti ti-bell'></i>" . count($notes) . ' aviso' . (count($notes) > 1 ? 's' : '') . '</button>';
}

// ---------------------------------------------------------------- relógios de SLA/OLA, próxima ação e etapas
$timers = \GlpiPlugin\Chamados\SlaTimers::for($t, $pendNow);
$worst = \GlpiPlugin\Chamados\SlaTimers::worst($timers);
$overdue = array_values(array_filter($timers, fn ($x) => in_array($x['state'], ['run', 'off'], true) && $x['left'] < 0));
$replyBtn = fn (string $label, string $cls = 'btn-primary') => "<a class='btn $cls' href='#ch-reply' data-ch-focus><i class='ti ti-message-reply me-1'></i>" . $e($label) . '</a>';
$nextLevel = 'info';
$nextIcon = 'ti-message-reply';
$nextTitle = 'Em atendimento';
$nextText = 'Registre o andamento para o requerente ou solucione quando estiver resolvido.';
$nextBtn = $canFollowup || $canTask ? $replyBtn('Registrar andamento') : '';
$statusNow = (int) $t['status'];
if ($statusNow === 6) {
    $nextLevel = '';
} elseif ($statusNow === 5) {
    [$nextLevel, $nextIcon, $nextTitle, $nextText, $nextBtn] = ['mute', 'ti-circle-check', 'Solucionado: aguardando o requerente', 'Se ele recusar a solução, o chamado volta para o atendimento. Sem retorno, o GLPI fecha sozinho no prazo configurado.', ''];
} elseif ($statusNow === 4) {
    
    $back = $pendNow && !empty($pendNow['date_report']) ? ' Retorno previsto: ' . Tickets::dt($pendNow['date_report']) . '.' : '';
    [$nextLevel, $nextIcon, $nextTitle] = ['mute', 'ti-player-pause', 'Aguardando: ' . $pendName];
    $nextText = 'Os relógios de SLA estão parados' . ($pendSince !== '' ? ' desde ' . Tickets::dt($pendSince) : '') . '. Quando houver retorno, retome o atendimento.' . $back;
    $nextBtn = $canUpdate ? Menu::actionForm('resume', ['tickets_id' => $id], "<button class='btn btn-primary' type='submit'><i class='ti ti-player-play me-1'></i>Retomar atendimento</button>") : '';
} elseif ($overdue) {
    $o = $overdue[0];
    [$nextLevel, $nextIcon] = ['crit', 'ti-flame'];
    $nextTitle = 'Prazo estourado: ' . $o['label'] . ' (' . $o['kind'] . ')';
    $nextText = ucfirst(\GlpiPlugin\Chamados\SlaTimers::leftText($o)) . '. Responda o requerente e registre o motivo do atraso.';
    $nextBtn = $replyBtn('Responder agora');
} elseif ($open && empty($actors['tech']) && empty($actors['techg'])) {
    [$nextLevel, $nextIcon, $nextTitle] = [$worst && $worst['left'] < 3600 ? 'crit' : 'warn', 'ti-user-question', 'Ninguém assumiu este chamado'];
    $nextText = $worst ? 'O prazo de ' . mb_strtolower($worst['label']) . ' (' . $worst['kind'] . ') acaba em ' . \GlpiPlugin\Chamados\SlaTimers::leftText($worst) . ' úteis.' : 'O requerente aguarda um técnico.';
    $nextBtn = ($canTake ? Menu::actionForm('take', ['tickets_id' => $id], "<button class='btn btn-primary' type='submit'><i class='ti ti-hand-grab me-1'></i>Assumir</button>") : '')
        . ($canUpdate ? "<button type='button' class='btn btn-outline-primary' data-ch-sheet='ch-people'><i class='ti ti-user-plus me-1'></i>Atribuir a outro</button>" : '');
} elseif ($open && !$interactions) {
    [$nextLevel, $nextIcon, $nextTitle] = [$worst && $worst['left'] < 3600 ? 'warn' : 'info', 'ti-message-exclamation', 'Responda ao requerente'];
    $nextText = 'Ninguém respondeu ainda.' . ($worst ? ' ' . $worst['kind'] . ' de ' . mb_strtolower($worst['label']) . ': faltam ' . \GlpiPlugin\Chamados\SlaTimers::leftText($worst) . ' úteis.' : '');
    $nextBtn = $replyBtn('Responder');
} elseif ($worst) {
    $nextText = 'Próximo prazo: ' . mb_strtolower($worst['label']) . ' (' . $worst['kind'] . ') em ' . \GlpiPlugin\Chamados\SlaTimers::leftText($worst) . ' úteis. Registre o andamento ou solucione.';
}
$nextHtml = $nextLevel !== '' ? "<div class='ch-nx ch-nx-$nextLevel'><span class='ch-nx-ic'><i class='ti $nextIcon'></i></span><div class='ch-nx-t'><div class='ch-nx-k'>Próxima ação</div><b>" . $e($nextTitle) . '</b><span>' . $e($nextText) . "</span></div>" . ($nextBtn !== '' ? "<div class='ch-nx-b'>$nextBtn</div>" : '') . '</div>' : '';
$stepDefs = [['Aberto', true], ['Atribuído', !empty($actors['tech']) || !empty($actors['techg'])], ['1ª resposta', $interactions > 0 || !empty($t['takeintoaccountdate'])], ['Solucionado', $statusNow >= 5]];
$stepHtml = "<ol class='ch-stp' aria-label='Etapas do atendimento'>";
$stepCur = true;
foreach ($stepDefs as [$sLabel, $sDone]) {
    $cls = $sDone ? 'done' : ($stepCur ? 'cur' : '');
    $stepCur = $stepCur && $sDone;
    $stepHtml .= "<li class='$cls'><i class='ti " . ($sDone ? 'ti-check' : 'ti-point') . "'></i>" . $e($sLabel) . '</li>';
}
$stepHtml .= '</ol>';

echo "<div class='ch-head'><div class='ch-head-main'><div class='ch-crumb'>Chamados</div><h2><span class='ch-head-id'>#$id</span> " . $e($t['name']) . '</h2>'
    . "<div class='ch-head-meta'>$statusPill$techHtml$dueHtml" . ($allDocs ? "<a class='ch-head-notes ch-head-att' href='#ch-anexos' title='Ver os anexos do chamado'><i class='ti ti-paperclip'></i>" . count($allDocs) . ' anexo' . (count($allDocs) > 1 ? 's' : '') . '</a>' : '') . ($escalated ? "<span class='ch-pill-status' style='--c:#ef4444'><i class='ti ti-urgent'></i>Escalonado</span>" : '') . "$noteHtml</div></div>"
    . "<div class='ch-head-actions'>$btn</div></div>";

// logo depois de solucionar: oferece o PDF do atendimento (uma vez)
if (!empty($_SESSION['ch_pdf_offer'][$id]) && in_array((int) $t['status'], [5, 6], true)) {
    unset($_SESSION['ch_pdf_offer'][$id]);
    $attach = Settings::get('pdf_attach') === '1' && $ticket->can($id, UPDATE);
    echo "<div class='ch-offer'><i class='ti ti-circle-check'></i><div><b>Chamado solucionado.</b> <span class='text-secondary'>Quer o relatório do atendimento para enviar ao cliente?"
        . ($attach ? ' Ele também fica anexado ao chamado.' : '') . '</span></div>'
        . ($attach
            ? "<form method='post' action='" . $e(Menu::url('/front/pdf.php')) . "' class='ms-auto'>" . Menu::csrf() . "<input type='hidden' name='id' value='$id'><input type='hidden' name='anexar' value='1'>"
              . "<button class='btn btn-primary' type='submit'><i class='ti ti-download me-1'></i>Baixar PDF do atendimento</button></form>"
            : "<a class='btn btn-primary ms-auto' href='" . $e($pdfUrl) . "'><i class='ti ti-download me-1'></i>Baixar PDF do atendimento</a>") . '</div>';
}
echo "<div class='ch-ficha ch-ficha3'>";
ob_start();   // coluna central: montada primeiro, ordenada com as laterais no final
echo "<div class='ch-main'>" . $nextHtml . $stepHtml;

// descrição
$author = (int) $t['users_id_recipient'];
$authorName = Tickets::userName($author) ?: 'Requerente';
echo "<section class='ch-desc'><div class='ch-desc-head'>" . Ui::avatar($authorName) . "<div><b>" . $e($authorName) . "</b>"
    . "<div class='small text-secondary' title='" . $e(Tickets::dt($t['date'])) . "'>abriu o chamado " . $e(Tickets::ago($t['date'])) . ' · ' . $e(Tickets::dt($t['date'])) . '</div></div>'
    . '</div>'
    . "<div class='ch-rich ch-desc-body'>" . RichText::getSafeHtml((string) $t['content']) . '</div></section>';
// anexos do chamado sempre à vista, logo abaixo da descrição (clique para ver; imagens e PDF abrem na pré-visualização)
if ($allDocs) {
    echo "<section class='ch-attach-all' id='ch-anexos'>" . $attachHtml($allDocs, 'Anexos do chamado') . '</section>';
}

// OLAs: no GLPI 11 ficam no chamado (olas_id_tto/ttr); no 12, em glpi_items_olas (várias por chamado)
$olaNames = [];
$olaInTicket = array_key_exists('olas_id_ttr', $t);
if ($olaInTicket) {
    foreach (['olas_id_tto', 'olas_id_ttr'] as $k) {
        if ((int) $t[$k]) {
            $olaNames[] = (string) Dropdown::getDropdownName('glpi_olas', (int) $t[$k]);
        }
    }
} elseif ($DB->tableExists('glpi_items_olas')) {
    foreach ($DB->request(['SELECT' => ['glpi_olas.name'], 'FROM' => 'glpi_items_olas', 'INNER JOIN' => ['glpi_olas' => ['ON' => ['glpi_items_olas' => 'olas_id', 'glpi_olas' => 'id']]],
        'WHERE' => ['glpi_items_olas.itemtype' => 'Ticket', 'glpi_items_olas.items_id' => $id]]) as $o) {
        $olaNames[] = (string) $o['name'];
    }
}

// campos do chamado (editáveis por quem pode alterar): título, descrição, entidade, origem, localização, SLA/OLA e prazos
if ($canUpdate) {
    $opt = function (string $table, array $where = [], string $label = 'name', bool $entity = true) use ($DB, $t): array {
        if (!$DB->tableExists($table)) {
            return [];
        }
        $w = $where + ($entity ? getEntitiesRestrictCriteria($table, '', (int) $t['entities_id'], true) : []);
        $out = [0 => '—'];
        foreach ($DB->request(['SELECT' => ['id', $label], 'FROM' => $table, 'WHERE' => $w, 'ORDER' => $label, 'LIMIT' => 1000]) as $r) {
            $out[(int) $r['id']] = (string) $r[$label];
        }
        return $out;
    };
    $keep = fn (array $opts, string $field, string $table) => $opts + [(int) $t[$field] => (string) Dropdown::getDropdownName($table, (int) $t[$field])];
    $dtl = fn (?string $d) => $d ? date('Y-m-d\TH:i', strtotime($d)) : '';
    $fld = fn (string $label, string $control, string $cols = 'col-md-6', string $hint = '') => "<div class='$cols'><label class='form-label'>" . $e($label)
        . ($hint !== '' ? " <span class='form-label-description'>" . $e($hint) . '</span>' : '') . "</label>$control</div>";
    $ents = Tickets::entityOptions();
    $html = "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "'>" . Menu::csrf()
        . "<input type='hidden' name='do' value='fields'><input type='hidden' name='tickets_id' value='$id'><div class='row g-3'>"
        . $fld('Título', "<input class='form-control' name='name' maxlength='255' required value='" . $e($t['name']) . "'>", 'col-12')
        . $fld('Descrição', Html::textarea(['name' => 'content', 'value' => (string) $t['content'], 'enable_richtext' => true, 'enable_images' => true, 'rows' => 8, 'display' => false]), 'col-12')
        . (count($ents) > 1 ? $fld('Entidade', Ui::select('entities_id', $ents + [(int) $t['entities_id'] => Tickets::entityName((int) $t['entities_id'])], (string) $t['entities_id']), 'col-md-6', 'mudar leva o chamado para outra entidade') : '')
        . $fld('Origem', Ui::select('requesttypes_id', $keep($opt('glpi_requesttypes', ['is_active' => 1], 'name', false), 'requesttypes_id', 'glpi_requesttypes'), (string) $t['requesttypes_id']))
        . $fld('Localização', Ui::select('locations_id', $keep($opt('glpi_locations', [], 'completename'), 'locations_id', 'glpi_locations'), (string) $t['locations_id']))
        . $fld('SLA de 1º atendimento', Ui::select('slas_id_tto', $keep($opt('glpi_slas', ['type' => SLM::TTO]), 'slas_id_tto', 'glpi_slas'), (string) $t['slas_id_tto']))
        . $fld('SLA de solução', Ui::select('slas_id_ttr', $keep($opt('glpi_slas', ['type' => SLM::TTR]), 'slas_id_ttr', 'glpi_slas'), (string) $t['slas_id_ttr']))
        . ($olaInTicket
            ? $fld('OLA de 1º atendimento', Ui::select('olas_id_tto', $keep($opt('glpi_olas', ['type' => SLM::TTO]), 'olas_id_tto', 'glpi_olas'), (string) $t['olas_id_tto']))
              . $fld('OLA de solução', Ui::select('olas_id_ttr', $keep($opt('glpi_olas', ['type' => SLM::TTR]), 'olas_id_ttr', 'glpi_olas'), (string) $t['olas_id_ttr']))
            : $fld('OLA', "<div class='form-control-plaintext'>" . $e($olaNames ? implode(' · ', $olaNames) : 'Nenhuma') . " <span class='small text-secondary'>(no GLPI 12, OLAs se editam em \"Todos os campos no GLPI\")</span></div>", 'col-12'))
        . $fld('1º atendimento até', "<input class='form-control' type='datetime-local' name='time_to_own' value='" . $dtl($t['time_to_own']) . "'" . ((int) $t['slas_id_tto'] ? ' disabled' : '') . '>', 'col-md-6', (int) $t['slas_id_tto'] ? 'definido pelo SLA' : 'sem SLA: ajuste à mão')
        . $fld('Prazo de solução', "<input class='form-control' type='datetime-local' name='time_to_resolve' value='" . $dtl($t['time_to_resolve']) . "'" . ((int) $t['slas_id_ttr'] ? ' disabled' : '') . '>', 'col-md-6', (int) $t['slas_id_ttr'] ? 'definido pelo SLA' : 'sem SLA: ajuste à mão')
        . "</div><div class='ch-sheet-foot'><a class='btn btn-ghost-secondary' href='" . $e(Menu::nativeUrl($id)) . "'><i class='ti ti-external-link me-1'></i>Todos os campos no GLPI</a>"
        . "<button class='btn btn-primary ms-auto' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar campos</button></div>" . Html::closeForm(false);
    $sheet('ch-fields', 'Campos do chamado', 'ti-forms', $html, 'Grava pelo GLPI: regras, SLA, notificações e histórico continuam valendo.');
}

// campos adicionais (plugin Fields): recolhidos, com um resumo; a edição abre no painel lateral
[$xfHtml, $xfSheets] = \GlpiPlugin\Chamados\ExtraFields::render($ticket, $canUpdate);   // vai para a aba "Campos" da lateral
foreach ($xfSheets as [$sid, $title, $body]) {
    $sheet($sid, $title, 'ti-list-details', $body);
}

// caixa de resposta
$tabs = [];
if ($canFollowup) {
    $tabs['followup'] = ['Acompanhamento', 'ti-message-circle', 'visível ao requerente'];
}
if ($canTask) {
    $tabs['task'] = ['Tarefa', 'ti-checkbox', 'registro interno com tempo'];
}
if ($canSolve) {
    $tabs['solution'] = ['Solução', 'ti-circle-check', 'encerra o atendimento'];
}
if ($tabs) {
    $meName = Tickets::userName($me) ?: 'Você';
    $opener = $open && !$interactions ? 'Ninguém respondeu ainda. Escreva o primeiro retorno ao requerente…' : (isset($tabs['followup']) ? 'Escreva um acompanhamento…' : 'Escreva aqui…');
    echo "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='card mb-3 ch-reply collapsed' id='ch-reply' data-ch-reply>" . Menu::csrf()
        . "<input type='hidden' name='tickets_id' value='$id'>"
        . "<button type='button' class='ch-reply-open' data-ch-open-reply>" . Ui::avatar($meName) . '<span>' . $e($opener) . '</span>'
        . (isset($tabs['task']) ? "<span class='ch-reply-open-k' data-ch-open-reply='task'><i class='ti ti-checkbox'></i>Tarefa</span>" : '') . '</button>'
        . "<div class='card-header ch-reply-tabs'>";
    $first = true;
    foreach ($tabs as $key => [$label, $icon, $hint]) {
        echo "<input type='radio' class='btn-check' name='do' id='ch-do-$key' value='$key'" . ($first ? ' checked' : '') . "><label class='btn btn-sm btn-ghost-secondary' for='ch-do-$key' title='" . $e($hint) . "'><i class='ti $icon me-1'></i>$label</label>";
        $first = false;
    }
    echo "<button type='button' class='btn-close ms-auto' data-ch-close-reply aria-label='Fechar a resposta' title='Fechar'></button></div><div class=\"card-body\">";
    foreach ($quick as $kind => $list) {
        if (!isset($tabs[$kind]) || !$list) {
            continue;
        }
        echo "<div class='ch-quick ch-only-$kind'><span class='ch-quick-l'><i class='ti ti-bolt'></i>Respostas rápidas</span>";
        foreach ($list as $q) {
            echo "<button type='button' class='ch-chip' data-ch-insert='" . $e($q[1]) . "' title='" . $e(mb_strimwidth($q[1], 0, 160, '…')) . "'>"
                . (!empty($q[2]) ? "<i class='ti ti-template me-1'></i>" : '') . $e($q[0]) . '</button>';
        }
        echo '</div>';
    }
    echo "<textarea class='form-control ch-reply-text' id='ch-reply-text' name='content' rows='4' required placeholder='" . (isset($tabs['followup']) ? 'Escreva o acompanhamento para o requerente... (arraste ou cole arquivos e imagens aqui)' : 'Escreva aqui...') . "'></textarea>"
        // anexos da resposta: escolher, arrastar sobre a caixa inteira ou colar (print) no texto; vão junto com o acompanhamento, a tarefa ou a solução
        . "<div class='ch-reply-files'><i class='ti ti-paperclip'></i>"
        . Html::file(['name' => 'filename', 'multiple' => true, 'display' => false, 'showtitle' => false, 'dropZone' => 'ch-reply', 'pasteZone' => 'ch-reply-text', 'rand' => mt_rand()])
        . '</div>'
        . "<div class='ch-reply-opts mt-2'>"
        . "<label class='form-check ch-only-followup ch-only-task'><input class='form-check-input' type='checkbox' name='is_private' value='1'><span class='form-check-label'><i class='ti ti-lock me-1'></i>Privado (só a equipe vê)</span></label>"
        . ($canUpdate && in_array((int) $t['status'], [1, 2, 3], true) && !Pending::needsDate() ? "<div class='ch-only-followup ch-reply-sel' title='Depois de enviar, o chamado fica Pendente com este motivo (o texto vale como justificativa)'><i class='ti ti-player-pause'></i><select class='form-select form-select-sm' name='then_pending' aria-label='Depois de enviar'>"
            . "<option value=''>Depois de enviar: manter status</option>" . implode('', array_map(fn ($r) => "<option value='" . (int) $r['id'] . "'>Aguardar: " . $e($r['name']) . '</option>', $reasons))
            . (!$reasons ? "<option value='-1'>Aguardar retorno (Pendente)</option>" : '') . '</select></div>' : '')
        . "<div class='ch-only-task ch-reply-sel'><i class='ti ti-clock'></i><select class='form-select form-select-sm' name='actiontime' aria-label='Duração'>"
        . implode('', array_map(fn ($m) => "<option value='" . ($m * 60) . "'>" . ($m === 0 ? 'Duração' : ($m >= 60 ? ($m / 60) . ' h' : "$m min")) . '</option>', [0, 15, 30, 45, 60, 90, 120, 180, 240, 480]))
        . "</select></div><div class='ch-only-task ch-reply-sel'><i class='ti ti-checkbox'></i><select class='form-select form-select-sm' name='state' aria-label='Situação'><option value='2'>Feita</option><option value='1'>A fazer</option></select></div>"
        . "<span class='ch-only-solution small text-secondary'><i class='ti ti-info-circle me-1'></i>O chamado passa para <b>&nbsp;Solucionado&nbsp;</b> e o requerente é convidado a aprovar.</span>"
        . "<span class='ms-auto small text-secondary ch-kbd'><kbd>Ctrl</kbd>+<kbd>Enter</kbd> envia</span>"
        . "<button class='btn btn-primary ch-reply-send' type='submit'><i class='ti ti-send me-1'></i>Enviar</button></div></div>";
    Html::closeForm();
}

// linha do tempo: interações + mudanças de status/técnico + abertura, agrupadas por dia
$kinds = [
    'ITILFollowup' => ['Acompanhamento', 'ti-message-circle', '#3b82f6', 'followup'],
    'TicketTask' => ['Tarefa', 'ti-checkbox', '#8b5cf6', 'task'],
    'ITILSolution' => ['Solução', 'ti-circle-check', '#22c55e', 'solution'],
    'TicketValidation' => ['Aprovação', 'ti-thumb-up', '#f59e0b', 'solution'],
    'Document_Item' => ['Documento', 'ti-paperclip', '#64748b', 'doc'],
];
$validationStatus = [1 => 'Sem aprovação', 2 => 'Aguardando', 3 => 'Aprovada', 4 => 'Recusada'];
$entries = $events;
foreach ($timeline as $it) {
    $type = $it['type'];
    $i = $it['item'];
    [$label, $icon, $color, $kind] = $kinds[$type] ?? [$type, 'ti-point', '#94a3b8', 'event'];
    $who = (int) ($i['users_id'] ?? 0);
    $name = Tickets::userName($who) ?: 'Sistema';
    $meta = [];
    switch ($type) {
        case 'TicketTask':
            $st = (int) ($i['state'] ?? 0);
            $meta[] = $st === 2 ? "<span class='ch-pill' style='--c:#22c55e'><i class='ti ti-check'></i>Feita</span>" : ($st === 1 ? "<span class='ch-pill' style='--c:#f59e0b'><i class='ti ti-hourglass'></i>A fazer</span>" : "<span class='ch-pill'>Informação</span>");
            if ((int) ($i['actiontime'] ?? 0)) {
                $meta[] = "<span class='ch-pill' style='--c:#8b5cf6'><i class='ti ti-clock'></i>" . $e($fmtTime((int) $i['actiontime'])) . '</span>';
            }
            if ((int) ($i['users_id_tech'] ?? 0) && (int) $i['users_id_tech'] !== $who) {
                $meta[] = 'técnico: ' . $e(Tickets::userName((int) $i['users_id_tech']));
            }
            $body = RichText::getSafeHtml((string) ($i['content'] ?? ''));
            break;
        case 'ITILSolution':
            $vs = (int) ($i['status'] ?? 0);
            $meta[] = "<span class='ch-pill' style='--c:" . ([3 => '#22c55e', 4 => '#ef4444', 2 => '#f59e0b'][$vs] ?? '#94a3b8') . "'>" . $e($validationStatus[$vs] ?? '') . '</span>';
            $body = RichText::getSafeHtml((string) ($i['content'] ?? ''));
            break;
        case 'TicketValidation':
            $meta[] = $e($validationStatus[(int) ($i['status'] ?? 0)] ?? '');
            $body = RichText::getSafeHtml((string) ($i['comment_submission'] ?? '')) . (!empty($i['comment_validation']) ? "<div class='ch-quote mt-2'>" . RichText::getSafeHtml((string) $i['comment_validation']) . '</div>' : '');
            break;
        case 'Document_Item':
            // documento anexado direto ao chamado: o mesmo cartão (miniatura para imagem, "Ver" para PDF)
            $body = $attachHtml([['item' => $i, '_is_image' => !empty($it['_is_image'])]]);
            break;
        default:
            $body = RichText::getSafeHtml((string) ($i['content'] ?? ''));
    }
    $private = !empty($i['is_private']);
    if ($private) {
        $meta[] = "<span class='ch-pill' style='--c:#f59e0b'><i class='ti ti-lock'></i>privado</span>";
    }
    $entries[] = ['date' => $i['date'] ?? $t['date'], 'kind' => $kind, 'color' => $color, 'icon' => $icon, 'card' => true,
        'html' => "<div class='ch-tl-card" . ($private ? ' private' : '') . "'><div class='ch-tl-meta'>" . Ui::avatar($name) . "<div class='flex-fill'><div><b>" . $e($name) . "</b> <span class='ch-tl-kind'>" . $e($label) . '</span> '
            . implode(' ', array_filter($meta)) . "</div><div class='small text-secondary' title='" . $e(Tickets::dt($i['date'] ?? null)) . "'>" . $e(Tickets::ago($i['date'] ?? null)) . ' · ' . $e(Tickets::dt($i['date'] ?? null)) . '</div></div></div>'
            . "<div class='ch-rich'>$body</div>" . $attachHtml($it['documents'] ?? []) . '</div>'];
}
$entries[] = ['date' => $t['date'], 'kind' => 'event', 'color' => $sc, 'icon' => 'ti-flag-3', 'order' => -1,
    'html' => '<b>' . $e($authorName) . '</b> abriu o chamado' . ((int) $t['requesttypes_id'] ? ' por ' . $e(Dropdown::getDropdownName('glpi_requesttypes', (int) $t['requesttypes_id'])) : '')];
usort($entries, fn ($a, $b) => [strtotime((string) $b['date']), $b['order'] ?? 0] <=> [strtotime((string) $a['date']), $a['order'] ?? 0]);

$kindCount = array_count_values(array_column($entries, 'kind'));
$filters = ['all' => ['Tudo', count($entries)], 'followup' => ['Acompanhamentos', $kindCount['followup'] ?? 0], 'task' => ['Tarefas', $kindCount['task'] ?? 0],
    'solution' => ['Soluções', $kindCount['solution'] ?? 0], 'doc' => ['Documentos', $kindCount['doc'] ?? 0], 'event' => ['Mudanças', $kindCount['event'] ?? 0]];
echo "<div class='ch-tl-head'><h3><i class='ti ti-timeline me-1'></i>Linha do tempo</h3><div class='ch-tl-filter' role='group' aria-label='Filtrar a linha do tempo'>";
foreach ($filters as $k => [$label, $n]) {
    if ($k === 'all' || $n) {
        echo "<button type='button' class='ch-chip" . ($k === 'all' ? ' on' : '') . "' data-ch-tl='$k'>" . $e($label) . " <em>$n</em></button>";
    }
}
echo '</div></div>';

echo "<div class='ch-tl-list'>";
$today = date('Y-m-d', strtotime(Tickets::now()));
$yesterday = date('Y-m-d', strtotime(Tickets::now()) - DAY_TIMESTAMP);
$weekdays = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
$lastDay = '';
foreach ($entries as $en) {
    $day = date('Y-m-d', strtotime((string) $en['date']));
    if ($day !== $lastDay) {
        $ts = strtotime($day);
        $dayLabel = $day === $today ? 'Hoje' : ($day === $yesterday ? 'Ontem' : $weekdays[(int) date('w', $ts)] . ', ' . date('d/m/Y', $ts));
        echo "<div class='ch-tl-day'><span>" . $e($dayLabel) . '</span></div>';
        $lastDay = $day;
    }
    if (!empty($en['card'])) {
        echo "<div class='ch-tl-item' data-kind='{$en['kind']}' style='--c:{$en['color']}'><div class='ch-tl-dot'><i class='ti {$en['icon']}'></i></div>{$en['html']}</div>";
    } else {
        echo "<div class='ch-tl-item ch-tl-event' data-kind='{$en['kind']}' style='--c:{$en['color']}'><div class='ch-tl-dot'><i class='ti {$en['icon']}'></i></div><div class='ch-tl-ev'><span>{$en['html']}</span>"
            . "<span class='text-secondary' title='" . $e(Tickets::dt($en['date'])) . "'>" . $e(Tickets::ago($en['date'])) . ' · ' . $e(date('H:i', strtotime((string) $en['date']))) . '</span></div></div>';
    }
}
echo '</div></div>';
$centerHtml = ob_get_clean();

// ---------------------------------------------------------------- coluna lateral: resumos em leitura; editar abre o painel lateral
// a lateral é uma só, em abas; cada aba tem um único "Editar" no topo
$panes = [];

// pessoas (com o id do vínculo, para retirar no painel)
$links = ['req' => [], 'tech' => [], 'obs' => []];
$roleKey = [CommonITILActor::REQUESTER => 'req', CommonITILActor::ASSIGN => 'tech', CommonITILActor::OBSERVER => 'obs'];
foreach ([['glpi_tickets_users', 'users_id', 'user'], ['glpi_groups_tickets', 'groups_id', 'group'], ['glpi_suppliers_tickets', 'suppliers_id', 'supplier']] as [$table, $fk, $kind]) {
    foreach ($DB->request(['FROM' => $table, 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'id']) as $r) {
        if (isset($roleKey[(int) $r['type']])) {
            $links[$roleKey[(int) $r['type']]][] = ['kind' => $kind, 'id' => (int) $r[$fk], 'link' => (int) $r['id'], 'mail' => (string) ($r['alternative_email'] ?? '')];
        }
    }
}
$hasMe = fn (array $list) => in_array($me, array_map(fn ($a) => $a['kind'] === 'user' ? $a['id'] : 0, $list), true);
$canAssign = $canUpdate && $ticket->canAssign();
$person = function (array $a, string $role, bool $withDel) use ($e, $me, $id, $canUpdate, $canAssign): string {
    $n = Tickets::actorName([$a['kind'], $a['id'], $a['mail']]);
    $ic = $a['kind'] === 'group' ? 'ti-users-group' : ($a['kind'] === 'supplier' ? 'ti-truck' : '');
    $sub = $a['kind'] === 'group' ? 'grupo' : ($a['kind'] === 'supplier' ? 'fornecedor' : ($a['id'] === $me ? 'você' : ($a['id'] === 0 && $a['mail'] !== '' ? 'e-mail avulso' : '')));
    $canDel = $withDel && $canUpdate && ($role !== 'tech' || $canAssign || ($a['kind'] === 'user' && $a['id'] === $me));
    return "<div class='ch-person'>" . ($ic ? "<span class='ch-av-ic'><i class='ti $ic'></i></span>" : Ui::avatar($n)) . '<span><span>' . $e($n) . '</span>' . ($sub !== '' ? '<small>' . $e($sub) . '</small>' : '') . '</span>'
        . ($canDel ? Menu::actionForm('actor_del', ['tickets_id' => $id, 'link' => $a['kind'], 'link_id' => $a['link']], "<button class='ch-x' type='submit' title='Retirar " . $e($n) . "' aria-label='Retirar " . $e($n) . "'><i class='ti ti-x'></i></button>", 'ms-auto', 'Retirar ' . $n . ' do chamado?') : '')
        . '</div>';
};
$roles = ['req' => 'Requerente', 'tech' => 'Técnico', 'obs' => 'Observador'];
$peopleRead = '';
foreach ($roles as $role => $label) {
    if ($role === 'obs' && !$links['obs']) {
        continue;   // sem observador: nem mostra a linha
    }
    $peopleRead .= "<div class='ch-role'><div class='ch-role-t'>" . $e($label) . (count($links[$role]) > 1 ? 's' : '') . '</div>'
        . ($links[$role] ? implode('', array_map(fn ($a) => $person($a, $role, false), $links[$role])) : "<div class='ch-person none'><span class='ch-av none'>?</span><span>Ninguém</span></div>") . '</div>';
}
$quickPeople = ($canTake ? Menu::actionForm('take', ['tickets_id' => $id], "<button class='ch-link' type='submit'><i class='ti ti-hand-grab'></i>Atribuir a mim</button>") : '')
    . ($canUpdate && !$hasMe(array_merge($links['obs'], $links['tech'], $links['req'])) ? Menu::actionForm('observer', ['tickets_id' => $id, 'users_id' => $me], "<button class='ch-link' type='submit'><i class='ti ti-eye'></i>Acompanhar</button>") : '');
$nPeople = count($links['req']) + count($links['tech']) + count($links['obs']);
$panes['people'] = ['Pessoas', 'ti-users', $nPeople, $peopleRead . ($quickPeople !== '' ? "<div class='ch-sec-quick'>$quickPeople</div>" : ''), $canUpdate ? $editLink('ch-people') : ''];
if ($canUpdate) {
    $groups = [];
    foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_groups', 'WHERE' => getEntitiesRestrictCriteria('glpi_groups', '', (int) $t['entities_id'], true), 'ORDER' => 'completename', 'LIMIT' => 500]) as $g) {
        $groups[(int) $g['id']] = $g['completename'];
    }
    $roleOpts = ['requester' => 'Requerente', 'observer' => 'Observador'] + ($canAssign ? ['assign' => 'Técnico'] : []);
    $body = '';
    foreach (['req' => 'Requerentes', 'tech' => 'Técnicos', 'obs' => 'Observadores'] as $role => $label) {
        $body .= "<div class='ch-role'><div class='ch-role-t'>" . $e($label) . '</div>' . ($links[$role] ? implode('', array_map(fn ($a) => $person($a, $role, true), $links[$role])) : "<div class='small text-secondary'>Ninguém</div>") . '</div>';
    }
    $body .= "<div class='ch-dr-sec mt-3'>Adicionar</div><form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-actor-add'>" . Menu::csrf()
        . "<input type='hidden' name='do' value='actor_add'><input type='hidden' name='tickets_id' value='$id'>"
        . "<label class='form-label'>Papel</label>" . Ui::select('role', $roleOpts, 'observer', "aria-label='Papel'")
        . "<label class='form-label mt-2'>Pessoa</label>" . Ui::select('users_id', Ui::users(), '', "aria-label='Pessoa'", '—')
        . "<label class='form-label mt-2'>ou grupo</label>" . Ui::select('groups_id', $groups, '', "aria-label='Grupo'", '—')
        . "<div class='ch-sheet-foot'><button class='btn btn-primary ms-auto' type='submit'><i class='ti ti-plus me-1'></i>Adicionar</button></div>" . Html::closeForm(false);
    $sheet('ch-people', 'Pessoas do chamado', 'ti-users', $body, 'Retire com o × ao lado do nome ou adicione alguém abaixo.');
}

// classificação: leitura enxuta; edição no painel
$allLevels = [5 => 'Muito alta', 4 => 'Alta', 3 => 'Média', 2 => 'Baixa', 1 => 'Muito baixa'];
$short = [5 => 'M. alta', 4 => 'Alta', 3 => 'Média', 2 => 'Baixa', 1 => 'M. baixa'];
$levelColor = [5 => '#ef4444', 4 => '#f97316', 3 => '#eab308', 2 => '#22c55e', 1 => '#64748b'];
if ($canUpdate) {
    $lvU = Tickets::levels('urgency_mask') + [(int) $t['urgency'] => $allLevels[(int) $t['urgency']] ?? '—'];
    $lvI = Tickets::levels('impact_mask') + [(int) $t['impact'] => $allLevels[(int) $t['impact']] ?? '—'];
    krsort($lvU);
    krsort($lvI);
    $cats = [0 => '-----'];
    foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_itilcategories',
        'WHERE' => getEntitiesRestrictCriteria('glpi_itilcategories', '', (int) $t['entities_id'], true) + [((int) $t['type'] === 1 ? 'is_incident' : 'is_request') => 1], 'ORDER' => 'completename', 'LIMIT' => 800]) as $c) {
        $cats[(int) $c['id']] = $c['completename'];
    }
    $cats[(int) $t['itilcategories_id']] ??= Tickets::categoryName((int) $t['itilcategories_id']);
    $matrix = [];
    foreach (array_keys($lvU) as $u) {
        foreach (array_keys($lvI) as $i) {
            $matrix[$u][$i] = Ticket::computePriority($u, $i);
        }
    }
    $seg = function (string $name, array $opts, int $value, string $cls = '') use ($e) {
        $html = "<div class='ch-scale $cls' role='radiogroup'>";
        foreach ($opts as $k => [$label, $color, $title]) {
            $html .= "<label class='ch-scale-opt' style='--c:$color' title='" . $e($title) . "'><input type='radio' name='$name' value='$k'" . ((int) $k === $value ? ' checked' : '') . '><span>' . $e($label) . '</span></label>';
        }
        return $html . '</div>';
    };
    $statusOpts = [];
    foreach ([1, 2, 3, 4] as $k) {
        $statusOpts[$k] = [Tickets::STATUS[$k][0], Tickets::STATUS[$k][1], Tickets::STATUS[$k][0]];
    }
    if (!isset($statusOpts[(int) $t['status']])) {
        $statusOpts[(int) $t['status']] = [$sl, $sc, $sl];
    }
    $levelSeg = fn (array $lv) => array_map(fn ($k) => [$short[$k] ?? $lv[$k], $levelColor[$k] ?? '#94a3b8', $allLevels[$k] ?? ''], array_combine(array_keys(array_reverse($lv, true)), array_keys(array_reverse($lv, true))));
    $body = "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-class-form' data-ch-class>" . Menu::csrf()
        . "<input type='hidden' name='do' value='update'><input type='hidden' name='tickets_id' value='$id'>"
        . "<label class='form-label'>Status</label>" . $seg('status', $statusOpts, (int) $t['status'], 'ch-scale-wrap')
        . ((int) $t['status'] !== 4 ? "<div class='ch-pend-extra'><div class='ch-dr-sec'>Motivo da pendência</div>" . Pending::formFields('pending_comment') . '</div>' : '')
        . "<label class='form-label mt-3'>Tipo</label>" . $seg('type', [1 => ['Incidente', '#ef4444', 'Algo parou ou está com defeito'], 2 => ['Requisição', '#3b82f6', 'Pedido de serviço ou acesso']], (int) $t['type'])
        . "<label class='form-label mt-3'>Categoria</label>" . Ui::select('itilcategories_id', array_map('strval', $cats), (string) $t['itilcategories_id'])
        . "<label class='form-label mt-3'>Urgência <span class='form-label-description'>quão rápido precisa</span></label>" . $seg('urgency', $levelSeg($lvU), (int) $t['urgency'])
        . "<label class='form-label mt-3'>Impacto <span class='form-label-description'>quantos são afetados</span></label>" . $seg('impact', $levelSeg($lvI), (int) $t['impact'])
        . "<div class='ch-prio mt-3' data-matrix='" . $e(json_encode($matrix)) . "' data-names='" . $e(json_encode(Tickets::PRIORITY)) . "'><i class='ti ti-flag'></i><span>Prioridade</span> <span data-ch-cprio-out>" . Ui::badge($pl, $pc) . '</span>'
        . ((int) $t['priority'] !== Ticket::computePriority((int) $t['urgency'], (int) $t['impact']) ? "<span class='ms-auto small text-secondary' title='Diferente da matriz urgência × impacto'><i class='ti ti-hand-finger me-1'></i>ajustada à mão</span>" : '') . '</div>'
        . "<details class='ch-prio-manual'><summary>Ajustar prioridade manualmente</summary>" . Ui::select('priority', array_map(fn ($p) => $p[0], Tickets::PRIORITY), (string) $t['priority'], "aria-label='Prioridade'")
        . "<div class='small text-secondary mt-1'>Sem ajuste manual, o GLPI recalcula pela matriz urgência × impacto.</div></details>"
        . "<div class='ch-sheet-foot'><button class='btn btn-primary ms-auto ch-class-save' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar classificação</button></div>" . Html::closeForm(false);
    $sheet('ch-class', 'Classificação', 'ti-adjustments', $body);
}

// pendência atual e histórico (só quando existe)
if ($pendHist) {
    $perReason = [];
    foreach ($pendHist as $p) {
        $perReason[(int) $p['reasons_id']] = ($perReason[(int) $p['reasons_id']] ?? 0) + max(0, strtotime($p['date_end'] ?: Tickets::now()) - strtotime((string) $p['date_begin']));
    }
    $body = '';
    foreach ($perReason as $rid => $secs) {
        [$n, $c, $ic] = Pending::label($rid);
        $body .= "<div class='ch-pend-sum' style='--c:$c'><i class='ti $ic'></i><span>" . $e($n) . '</span><b>' . $e(\GlpiPlugin\Chamados\BusinessTime::human($secs)) . '</b></div>';
    }
    $list = '';
    foreach ($pendHist as $p) {
        [$n, $c] = Pending::label((int) $p['reasons_id']);
        $list .= "<div class='ch-pend-item" . (!$p['date_end'] ? ' now' : '') . "' style='--c:$c'><b>" . $e($n) . '</b>' . (!$p['date_end'] ? " <span class='ch-pill' style='--c:$c'>atual</span>" : '')
            . "<div class='small text-secondary'>" . $e(Tickets::dt($p['date_begin'])) . ' → ' . ($p['date_end'] ? $e(Tickets::dt($p['date_end'])) : 'agora') . ' · ' . $e(Pending::duration($p['date_begin'], $p['date_end']))
            . ((int) ($p['users_id'] ?? 0) ? ' · ' . $e(Tickets::userName((int) $p['users_id'])) : '') . '</div>'
            . (trim((string) $p['comment']) !== '' ? "<div class='small'>" . $e(Tickets::plain($p['comment'], 160)) . '</div>' : '')
            . (!empty($p['date_report']) ? "<div class='small text-secondary'>retorno previsto: " . $e(Tickets::dt($p['date_report'])) . '</div>' : '') . '</div>';
    }
    $panes['pend'] = ['Pendência', 'ti-player-pause', 0, $body . "<div class='ch-dr-sec mt-2'>" . count($pendHist) . " período(s)</div><div class='ch-pend-list'>$list</div>",
        $canPend && $pendNow ? "<button type='button' class='ch-link' data-drawer='pending'><i class='ti ti-switch-horizontal'></i>Trocar motivo</button>" : ''];
}

// itens e anexos: lista curta; vincular/anexar/retirar no painel
$itemLinks = [];
foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $id], 'ORDER' => 'id', 'LIMIT' => 100]) as $r) {
    $obj = getItemForItemtype($r['itemtype']);
    if ($obj && $obj->getFromDB((int) $r['items_id'])) {
        $itemLinks[] = [$r, $obj];
    }
}
$docLinks = iterator_to_array($DB->request(['SELECT' => ['glpi_documents_items.id AS link', 'glpi_documents.*'],
    'FROM' => 'glpi_documents_items', 'INNER JOIN' => ['glpi_documents' => ['ON' => ['glpi_documents_items' => 'documents_id', 'glpi_documents' => 'id']]],
    'WHERE' => ['glpi_documents_items.itemtype' => 'Ticket', 'glpi_documents_items.items_id' => $id], 'ORDER' => 'glpi_documents_items.id DESC', 'LIMIT' => 100]), false);
$itemRow = function (array $r, $obj, bool $withDel) use ($e, $id, $canUpdate): string {
    $url = $obj->can($obj->getID(), READ) ? $obj->getLinkURL() : '';
    return "<div class='ch-person'><span class='ch-av-ic'><i class='ti " . $e($obj::getIcon() ?: 'ti-device-desktop') . "'></i></span><span><span>" . ($url ? "<a href='" . $e($url) . "'>" . $e($obj->getName()) . '</a>' : $e($obj->getName())) . '</span><small>' . $e($obj::getTypeName(1)) . '</small></span>'
        . ($withDel && $canUpdate ? Menu::actionForm('item_del', ['tickets_id' => $id, 'link_id' => (int) $r['id']], "<button class='ch-x' type='submit' title='Desvincular' aria-label='Desvincular " . $e($obj->getName()) . "'><i class='ti ti-x'></i></button>", 'ms-auto', 'Desvincular ' . $obj->getName() . '?') : '') . '</div>';
};
$docRow = function (array $d, bool $withDel) use ($e, $id, $canUpdate, $CFG_GLPI): string {
    $url = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . (int) $d['id'] . '&itemtype=Ticket&items_id=' . $id;
    return "<div class='ch-person'><span class='ch-av-ic'><i class='ti ti-file'></i></span><span><span><a href='" . $e($url) . "' target='_blank' rel='noopener'>" . $e($d['filename'] ?: $d['name']) . '</a></span>'
        . (!empty($d['filesize']) ? '<small>' . $e(Toolbox::getSize((int) $d['filesize'])) . '</small>' : '') . '</span>'
        . ($withDel && $canUpdate ? Menu::actionForm('doc_del', ['tickets_id' => $id, 'link_id' => (int) $d['link']], "<button class='ch-x' type='submit' title='Retirar do chamado' aria-label='Retirar " . $e($d['filename'] ?: $d['name']) . "'><i class='ti ti-x'></i></button>", 'ms-auto', 'Retirar o anexo do chamado? O documento continua no GLPI.') : '') . '</div>';
};
$read = implode('', array_map(fn ($x) => $itemRow($x[0], $x[1], false), array_slice($itemLinks, 0, 4))) . implode('', array_map(fn ($d) => $docRow($d, false), array_slice($docLinks, 0, 4)));
$extra = max(0, count($itemLinks) - 4) + max(0, count($docLinks) - 4);
$panes['items'] = ['Itens', 'ti-paperclip', count($itemLinks) + count($docLinks), ($read !== '' ? $read . ($extra ? "<div class='small text-secondary'>e mais $extra</div>" : '') : "<div class='small text-secondary'>Nenhum item ou anexo.</div>"),
    ($canUpdate || $canFollowup) ? $editLink('ch-items-sheet', $read !== '' ? 'Gerenciar' : 'Adicionar') : ''];
if ($canUpdate || $canFollowup) {
    $body = "<div class='ch-dr-sec'>Itens vinculados</div>" . ($itemLinks ? implode('', array_map(fn ($x) => $itemRow($x[0], $x[1], true), $itemLinks)) : "<div class='small text-secondary mb-2'>Nenhum equipamento ou item.</div>");
    if ($canUpdate) {
        $types = [];
        foreach ($CFG_GLPI['ticket_types'] ?? [] as $type) {
            if (getItemForItemtype($type) && $type::canView()) {
                $types[$type] = $type::getTypeName(1);
            }
        }
        asort($types);
        $body .= "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-sheet-box' data-ch-items='" . $e(Menu::url('/ajax/items.php')) . "'>" . Menu::csrf()
            . "<input type='hidden' name='do' value='item_add'><input type='hidden' name='tickets_id' value='$id'>"
            . Ui::select('itemtype', $types, '', "aria-label='Tipo' data-ch-itemtype required", 'Tipo de item...')
            . "<input class='form-control mt-2' type='search' placeholder='Buscar pelo nome ou número' data-ch-itemq aria-label='Buscar item'>"
            . "<select class='form-select mt-2' name='items_id' required aria-label='Item' data-ch-itemsel><option value=''>Escolha o tipo e busque...</option></select>"
            . "<button class='btn btn-outline-primary w-100 mt-2' type='submit'><i class='ti ti-link me-1'></i>Vincular</button>" . Html::closeForm(false);
    }
    $body .= "<div class='ch-dr-sec mt-3'>Anexos</div>" . ($docLinks ? implode('', array_map(fn ($d) => $docRow($d, true), $docLinks)) : "<div class='small text-secondary mb-2'>Nenhum documento.</div>")
        . "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-attach ch-sheet-box'>" . Menu::csrf()
        . "<input type='hidden' name='do' value='attach'><input type='hidden' name='tickets_id' value='$id'>"
        . Html::file(['name' => 'filename', 'multiple' => true, 'display' => false, 'showtitle' => false])
        . "<button class='btn btn-outline-primary w-100 mt-2' type='submit'><i class='ti ti-upload me-1'></i>Anexar ao chamado</button>" . Html::closeForm(false);
    $sheet('ch-items-sheet', 'Itens e anexos', 'ti-paperclip', $body);
}

// detalhes (o que não é do dia a dia)
$origin = (int) $t['requesttypes_id'] ? (string) Dropdown::getDropdownName('glpi_requesttypes', (int) $t['requesttypes_id']) : '—';
$location = (int) $t['locations_id'] ? (string) Dropdown::getDropdownName('glpi_locations', (int) $t['locations_id']) : '—';
$slaNames = implode(' · ', array_filter([(int) $t['slas_id_tto'] ? Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_tto']) : '', (int) $t['slas_id_ttr'] ? Dropdown::getDropdownName('glpi_slas', (int) $t['slas_id_ttr']) : '']));
$reqNames = implode(', ', array_map(fn ($a) => Tickets::actorName([$a['kind'], $a['id'], $a['mail']]), $links['req'])) ?: '—';
$dlRow = fn (array $x) => '<dt>' . $e($x[0]) . '</dt><dd>' . ($x[2] ?? false ? $x[1] : $e($x[1])) . '</dd>';
$essential = [['Requerente', $reqNames], ['Categoria', Tickets::categoryName((int) $t['itilcategories_id'])],
    ['Prioridade', "<span class='ch-dot' style='--c:$pc'></span>" . $e($pl), true], ['Origem', $origin], ['Entidade', Tickets::entityName((int) $t['entities_id'])]];
[$slaL, $slaC] = Tickets::slaState($t);
$essential[] = [Tickets::isOpen($t) && $late && !Tickets::isPaused($t) ? 'Venceu em' : 'Vence em', $t['time_to_resolve'] ? Tickets::dt($t['time_to_resolve']) : '—'];
if ((int) $t['status'] === 4 && ($since = (string) ($t['begin_waiting_date'] ?: ($pendNow['date_begin'] ?? ''))) !== '') {
    $essential[] = ['Pendente desde', Tickets::dt($since)];
}
$essential[] = ['Situação do SLA', "<span class='ch-sla-state' style='--c:$slaC'>" . $e($slaL) . '</span>', true];
$dl = [['Tipo', Tickets::typeName((int) $t['type'])], ['Urgência · impacto', ($allLevels[(int) $t['urgency']] ?? '—') . ' · ' . ($allLevels[(int) $t['impact']] ?? '—')],
    ['Localização', $location], ['Aberto em', Tickets::dt($t['date'])], ['1º atendimento até', Tickets::dt($t['time_to_own'])], ['SLA', $slaNames ?: '—']];
if ($olaNames) {
    $dl[] = ['OLA', implode(' · ', $olaNames)];
}
foreach ([['Solucionado em', $t['solvedate']], ['Fechado em', $t['closedate']]] as [$k, $v]) {
    if ($v) {
        $dl[] = [$k, Tickets::dt($v)];
    }
}
if (!empty($t['externalid'])) {
    $dl[] = ['ID externo', $t['externalid']];
}
if ($spent) {
    $dl[] = ['Tempo gasto', $fmtTime($spent)];
}
if ($tagsHtml !== '') {
    $dl[] = ['Etiquetas', $tagsHtml, true];
}
$dl[] = ['Última atualização', Tickets::dt($t['date_mod'])];
$detBody = "<dl class='ch-dl'>" . implode('', array_map($dlRow, $essential)) . '</dl>'
    . "<details class='ch-more'><summary>Mais detalhes</summary><dl class='ch-dl'>" . implode('', array_map($dlRow, array_merge($essential, $dl))) . '</dl>'
    . ($canUpdate ? "<div class='ch-sec-quick'>" . $editLink('ch-fields', 'Editar título, descrição e prazos') . '</div>' : '') . '</details>';
$panes = ['det' => ['Detalhes', 'ti-info-circle', 0, $detBody, $canUpdate ? $editLink('ch-class') : '']] + $panes;
if ($xfHtml !== '') {
    $panes['xf'] = ['Campos', 'ti-list-details', 0, str_replace("<details class='ch-xf-wrap'>", "<details class='ch-xf-wrap ch-xf-intab' open>", $xfHtml), ''];
}

// ---------------------------------------------------------------- colunas: esquerda (propriedades, solicitante, itens, artigos), centro, direita (prazos, pendência)
$kv = fn (string $label, string $val) => "<div class='ch-kv'><span>" . $e($label) . "</span><b>$val</b></div>";
$cardHead = fn (string $icon, string $title, string $action = '', string $count = '') => "<div class='ch-lc-h'><i class='ti $icon'></i><h3>" . $e($title) . ($count !== '' ? " <em>$count</em>" : '') . '</h3>' . ($action !== '' ? "<span class='ch-lc-a'>$action</span>" : '') . '</div>';
$techUsers = array_filter($links['tech'], fn ($a) => $a['kind'] === 'user');
$techGroups = array_filter($links['tech'], fn ($a) => $a['kind'] === 'group');
$nameOf = fn (array $a) => Tickets::actorName([$a['kind'], $a['id'], $a['mail']]);
$propRows = $kv('Status', $statusPill)
    . $kv('Prioridade', "<span class='ch-dot' style='--c:$pc'></span>" . $e($pl))
    . $kv('Tipo', $e(Tickets::typeName((int) $t['type'])))
    . $kv('Categoria', (int) $t['itilcategories_id'] ? $e(Tickets::categoryName((int) $t['itilcategories_id'])) : "<em class='ch-none'>Sem categoria</em>")
    . $kv('Entidade', $e(Tickets::entityName((int) $t['entities_id'])))
    . $kv('Origem', $e($origin))
    . ($location !== '—' ? $kv('Localização', $e($location)) : '')
    . $kv('Aberto', "<span title='" . $e(Tickets::dt($t['date'])) . "'>" . $e(Tickets::ago($t['date'])) . '</span>')
    . $kv('Atualizado', "<span title='" . $e(Tickets::dt($t['date_mod'])) . "'>" . $e(Tickets::ago($t['date_mod'])) . '</span>');
$left = "<section class='ch-lc' id='ch-card-props'>" . $cardHead('ti-adjustments-horizontal', 'Propriedades', $canUpdate ? $editLink('ch-class') : '')
    . "<div class='ch-lc-b ch-kvs'>$propRows</div>"
    . "<details class='ch-more ch-lc-more'><summary>Mais detalhes</summary><dl class='ch-dl'>" . implode('', array_map($dlRow, array_merge($essential, $dl))) . '</dl>'
    . ($canUpdate ? "<div class='ch-sec-quick'>" . $editLink('ch-fields', 'Editar título, descrição e prazos') . '</div>' : '') . '</details></section>';

// solicitante: contato, números e os últimos chamados dele
$reqBlocks = '';
foreach ($links['req'] as $a) {
    $n = $nameOf($a);
    $contact = '';
    if ($a['kind'] === 'user' && $a['id'] > 0) {
        $u = new User();
        if ($u->getFromDB($a['id'])) {
            $mail = (string) \UserEmail::getDefaultForUser($a['id']);
            $phone = trim((string) ($u->fields['mobile'] ?: $u->fields['phone']));
            $contact = ($mail !== '' ? "<a href='mailto:" . $e($mail) . "' title='Enviar e-mail'><i class='ti ti-mail'></i>" . $e($mail) . '</a>' : '')
                . ($phone !== '' ? "<span><i class='ti ti-phone'></i>" . $e($phone) . '</span>' : '');
        }
    } elseif ($a['mail'] !== '') {
        $contact = "<a href='mailto:" . $e($a['mail']) . "'><i class='ti ti-mail'></i>" . $e($a['mail']) . '</a>';
    }
    $ic = $a['kind'] === 'group' ? 'ti-users-group' : ($a['kind'] === 'supplier' ? 'ti-truck' : '');
    $reqBlocks .= "<div class='ch-rq'>" . ($ic ? "<span class='ch-av-ic'><i class='ti $ic'></i></span>" : Ui::avatar($n)) . "<div class='ch-rq-t'><b>" . $e($n) . '</b>' . ($contact !== '' ? "<div class='ch-rq-c'>$contact</div>" : '') . '</div></div>';
}
$obsNames = implode(', ', array_map($nameOf, $links['obs']));
$recent = '';
foreach (array_slice($history, 0, 3) as $h) {
    [$hl, $hc] = Tickets::status((int) $h['status']);
    $recent .= "<a class='ch-rl' href='" . $e(Menu::ticketUrl((int) $h['id'])) . "' style='--c:$hc'><span class='ch-dot'></span><span class='ch-rl-n'>#" . (int) $h['id'] . ' ' . $e(Tickets::plain((string) $h['name'], 60)) . '</span><em>' . $e($hl) . '</em></a>';
}
// equipe: quem atende, grupo e observadores, com o botão de atribuir
$teamRow = fn (string $title, array $list, string $role, string $empty) => "<div class='ch-role'><div class='ch-role-t'>" . $e($title) . '</div>'
    . ($list ? implode('', array_map(fn ($a) => $person($a, $role, false), $list)) : "<div class='ch-person none'><span class='ch-av none'>?</span><span>" . $e($empty) . '</span></div>') . '</div>';
$left .= "<section class='ch-lc' id='ch-card-team'>" . $cardHead('ti-users', 'Equipe', $canUpdate ? "<button type='button' class='btn btn-sm btn-primary' data-ch-sheet='ch-people'><i class='ti ti-user-plus me-1'></i>Atribuir</button>" : '')
    . "<div class='ch-lc-b'>" . $teamRow('Responsável', $techUsers, 'tech', 'Ninguém assumiu') . ($techGroups ? $teamRow('Grupo', $techGroups, 'tech', '') : '')
    . $teamRow('Observadores', $links['obs'], 'obs', 'Nenhum observador')
    . ($quickPeople !== '' ? "<div class='ch-sec-quick'>$quickPeople</div>" : '') . '</div></section>';

$left .= "<section class='ch-lc' id='ch-card-people'>" . $cardHead('ti-user-circle', 'Solicitante')
    . "<div class='ch-lc-b'>" . ($reqBlocks ?: "<div class='ch-none'>Sem solicitante</div>")
    . "<div class='ch-mini'><div><b>" . $historyOpen . '</b><span>outros em aberto</span></div><div><b>' . count($history) . '</b><span>chamados no histórico</span></div></div>'
    . ($recent !== '' ? "<div class='ch-rls'>$recent</div>" . ($history ? "<button type='button' class='ch-link mt-1' data-drawer='hist'><i class='ti ti-history'></i>Ver todos (" . count($history) . ')</button>' : '') : "<div class='small text-secondary'>É o primeiro chamado dele.</div>")
    . '</div></section>';

// itens vinculados e anexos
$left .= "<section class='ch-lc' id='ch-card-items' data-ch-items-pane>" . $cardHead('ti-devices', 'Itens vinculados', $panes['items'][4], (string) (count($itemLinks) + count($docLinks)) !== '0' ? (string) (count($itemLinks) + count($docLinks)) : '')
    . "<div class='ch-lc-b'>" . $panes['items'][3] . '</div></section>';

// artigos sugeridos pela Central de Ajuda (busca no navegador, pela categoria e pelo texto do chamado)
if (Plugin::isPluginActive('ajuda')) {
    $left .= "<section class='ch-lc ch-kb' id='ch-card-kb' data-ch-kb='" . $e($CFG_GLPI['root_doc'] . '/plugins/ajuda') . "' data-q='" . $e(mb_substr(trim($t['name'] . ' ' . Tickets::plain((string) $t['content'], 300)), 0, 400))
        . "' data-itil='" . (int) $t['itilcategories_id'] . "'>" . $cardHead('ti-bulb', 'Artigos sugeridos')
        . "<div class='ch-lc-b'><div class='small text-secondary' data-ch-kb-list>Buscando na Central de Ajuda...</div>"
        . "<div class='ch-kb-links'><a href='" . $e($CFG_GLPI['root_doc'] . '/plugins/ajuda/front/portal.php') . "' target='_blank' rel='noopener'><i class='ti ti-search'></i>Pesquisar na Central</a>"
        . "<a href='" . $e($CFG_GLPI['root_doc'] . '/plugins/ajuda/front/assistente.php') . "' target='_blank' rel='noopener'><i class='ti ti-message-chatbot'></i>Assistente</a></div></div></section>";
}
if ($xfHtml !== '') {
    $left .= "<section class='ch-lc' id='ch-card-xf'>" . $cardHead('ti-list-details', 'Campos adicionais') . "<div class='ch-lc-b'>" . str_replace("<details class='ch-xf-wrap'>", "<details class='ch-xf-wrap ch-xf-intab' open>", $xfHtml) . '</div></section>';
}

// direita: prazos (relógios compactos, sempre à vista), pendência e atividade
$right = "<section class='ch-lc ch-prz' id='ch-card-prazos'>" . $cardHead('ti-hourglass', 'Prazos', '', '') . "<div class='ch-lc-b'>";
if ($timers) {
    foreach ($timers as $x) {
        $goalTxt = Tickets::hours($x['goal']) . ($x['cal'] > 0 ? ' úteis' : '');
        $right .= "<div class='ch-tm' data-timer data-state='" . $e($x['state']) . "' data-goal='" . (int) $x['goal'] . "' data-left='" . (int) $x['left'] . "' title='" . $e('Prazo: ' . Tickets::dt(date('Y-m-d H:i:s', $x['due'])) . ($x['name'] !== '' ? ' · ' . $x['name'] : '')) . "'>"
            . "<div class='ch-tm-r'><span class='ch-kind ch-kind-" . strtolower($x['kind']) . "'>" . $e($x['kind']) . "</span><span class='ch-tm-l'>" . $e($x['label']) . "</span><span class='ch-tm-c' data-clock>—</span><span class='ch-tm-i' data-ic></span></div>"
            . "<div class='ch-bar4'><i data-fill></i></div>"
            . "<div class='ch-tm-s'><span data-sub>" . $e($x['note'] !== '' ? $x['note'] : $x['name']) . '</span><span>meta ' . $e($goalTxt) . '</span></div></div>';
    }
    $calId = \GlpiPlugin\Chamados\BusinessTime::ticketCalendar($t);
    $right .= "<div class='ch-prz-cal'><i class='ti ti-calendar'></i>" . ($calId ? 'Horas úteis · ' . $e(Dropdown::getDropdownName('glpi_calendars', $calId)) : '24×7 (sem calendário)') . '</div>';
} else {
    $right .= "<div class='ch-none'>Este chamado não tem SLA, OLA nem prazo definido.</div>" . ($canUpdate ? "<div class='ch-sec-quick'>" . $editLink('ch-fields', 'Definir prazos') . '</div>' : '');
}
$right .= '</div></section>';

// pendência: motivo atual (com retomar/trocar) ou os motivos à mão para pôr em pendente
if ($canPend || $pendNow || $pendHist) {
    $pb = '';
    if ($pendNow) {
        $since = (string) ($pendNow['date_begin'] ?? $pendSince);
        $report = !empty($pendNow['date_report']) ? (string) $pendNow['date_report'] : '';
        $pb .= "<div class='ch-pn-now' style='--c:" . $e($pendColor) . "'><i class='ti " . $e($pendIcon) . "'></i><div><b>" . $e($pendName) . '</b><span>desde ' . $e(Tickets::dt($since)) . ' · ' . $e(Pending::ago(max(0, strtotime(Tickets::now()) - strtotime($since)))) . '</span></div></div>'
            . (trim((string) ($pendNow['comment'] ?? '')) !== '' ? "<div class='ch-pn-why'>" . $e(Tickets::plain((string) $pendNow['comment'], 200)) . '</div>' : '')
            . ($report !== '' ? "<div class='ch-pn-back" . (strtotime($report) < strtotime(Tickets::now()) ? ' late' : '') . "'><i class='ti ti-calendar-event'></i>Retorno previsto: <b>" . $e(Tickets::dt($report)) . '</b></div>' : '')
            . "<div class='ch-pn-act'>" . ($canUpdate ? Menu::actionForm('resume', ['tickets_id' => $id], "<button class='btn btn-sm btn-primary' type='submit'><i class='ti ti-player-play me-1'></i>Retomar</button>") : '')
            . ($canPend ? "<button type='button' class='btn btn-sm btn-outline-secondary' data-drawer='pending'><i class='ti ti-switch-horizontal me-1'></i>Trocar motivo</button>" : '') . '</div>';
    } elseif ($canPend) {
        $pb .= "<div class='ch-pn-hint'>Pôr em pendente para o SLA parar de contar. Escolha o motivo:</div><div class='ch-rch'>";
        foreach (array_slice($reasons, 0, 8, true) as $rid => $r) {
            $pb .= "<button type='button' class='ch-rchip' style='--c:" . $e($r['color']) . "' data-drawer='pending' data-ch-pend-reason='" . (int) $rid . "'><i class='ti " . $e($r['icon']) . "'></i>" . $e($r['name']) . '</button>';
        }
        $pb .= (!$reasons ? "<button type='button' class='ch-rchip' data-drawer='pending'><i class='ti ti-player-pause'></i>Aguardando retorno</button>" : '') . '</div>';
    }
    if ($pendHist) {
        $pb .= "<details class='ch-more ch-lc-more'><summary>Histórico de pendências (" . count($pendHist) . ')</summary>' . $panes['pend'][3] . '</details>';
    }
    $right .= "<section class='ch-lc' id='ch-card-pend'>" . $cardHead('ti-player-pause', 'Pendência') . "<div class='ch-lc-b'>$pb</div></section>";
}

// atividade: números do atendimento
$right .= "<section class='ch-lc' id='ch-card-act'>" . $cardHead('ti-activity', 'Atividade') . "<div class='ch-lc-b'><div class='ch-mini ch-mini3'><div><b>" . $e($fmtTime($spent)) . '</b><span>tempo gasto</span></div><div><b>' . $interactions . '</b><span>interações</span></div><div><b>' . count($allDocs) . '</b><span>anexos</span></div></div></div></section>';

echo "<div class='ch-left'>$left</div>$centerHtml<div class='ch-right'>$right</div></div>";
echo "<div class='ch-sheet-backdrop' data-ch-sheet-close hidden></div>" . implode('', $sheets) . '</div>';
// "Mostrar na tela": os passos de cada assunto (public/js/chamados.js lê daqui)
echo "<script type='application/json' id='ch-guide-data'>" . json_encode(\GlpiPlugin\Chamados\Guide::tours(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
// assistente da Central de Ajuda nesta ficha, sabendo qual chamado está aberto
if (Plugin::isPluginActive('ajuda') && class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
    echo \GlpiPlugin\Ajuda\Embed::assistant(['label' => 'Dúvida nesta tela?', 'context' => ['subject' => 'chamados', 'ticket' => $id, 'screen' => 'ficha']]);
}
Menu::footer();
