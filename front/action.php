<?php

/**
 * Ações da ficha do chamado (POST). O CSRF é validado pelo GLPI. Toda gravação passa pelas classes do GLPI
 * (ITILFollowup, TicketTask, ITILSolution, Ticket_User, Ticket), então regras, SLA, notificações e direitos valem.
 * Atenção (GLPI 12): Html::redirect() lança exceção; o destino fica em $go e o redirecionamento é feito fora do try.
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Columns;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\Pending;
use GlpiPlugin\Chamados\Settings;

global $DB, $CFG_GLPI;
Session::checkLoginUser();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
Access::require(Access::canUse());

$do = (string) ($_POST['do'] ?? '');
$id = (int) ($_POST['tickets_id'] ?? 0);
$go = $id ? Menu::ticketUrl($id) : Menu::url('/front/painel.php');
$msg = '';
$type = INFO;

$deny = function (string $why) use (&$msg, &$type): void {
    $msg = $why;
    $type = ERROR;
};

if (in_array($do, ['sla_align', 'cal_cache', 'sla_recalc', 'sla_recalc_all'], true)) {
    Access::require(Access::canConfigure());
    $go = Menu::url('/front/sla.php');
    switch ($do) {
        case 'sla_align':
            $table = $_POST['table'] === 'glpi_olas' ? 'glpi_olas' : 'glpi_slas';
            $class = $table === 'glpi_olas' ? OLA::class : SLA::class;
            $level = new $class();
            $slm = new SLM();
            if (!Session::haveRight('slm', UPDATE)) {
                $deny('Você precisa do direito de alterar SLM.');
            } elseif ($level->getFromDB((int) $_POST['level']) && $slm->getFromDB((int) $level->fields['slms_id'])) {
                $DB->update($table, ['calendars_id' => (int) $slm->fields['calendars_id'], 'use_ticket_calendar' => (int) $slm->fields['use_ticket_calendar']], ['id' => (int) $level->getID()]);
                $msg = 'Nível "' . $level->fields['name'] . '" agora usa o mesmo calendário do SLM. Recalcule os chamados divergentes abaixo.';
            }
            break;
        case 'cal_cache':
            $cal = new Calendar();
            if (!Session::haveRight('calendar', UPDATE)) {
                $deny('Você precisa do direito de alterar calendários.');
            } elseif ($cal->getFromDB((int) $_POST['calendar'])) {
                $cal->updateDurationCache((int) $cal->getID());
                $msg = 'Cache do calendário "' . $cal->fields['name'] . '" refeito.';
            }
            break;
        case 'sla_recalc':
            $tk = new Ticket();
            if (!$tk->getFromDB($id) || !$tk->can($id, UPDATE)) {
                $deny('Você não pode alterar este chamado.');
            } else {
                $msg = \GlpiPlugin\Chamados\SlaCheck::recalc($id) ? "Prazo do chamado #$id recalculado." : "O chamado #$id já estava com o prazo certo.";
            }
            break;
        case 'sla_recalc_all':
            $n = 0;
            foreach (array_keys(\GlpiPlugin\Chamados\SlaCheck::mismatches()) as $tid) {
                $tk = new Ticket();
                if ($tk->getFromDB($tid) && $tk->can($tid, UPDATE) && \GlpiPlugin\Chamados\SlaCheck::recalc($tid)) {
                    $n++;
                }
            }
            $msg = "$n chamado(s) com o prazo recalculado pelo calendário atual.";
            break;
    }
} elseif ($do === 'create') {
    // abertura pelo "Novo chamado": Ticket::add confere direitos, modelo (obrigatórios), regras, SLA e notificações
    $go = Menu::url('/front/novo.php');
    $input = \GlpiPlugin\Chamados\Tickets::newTicketInput($_POST, (int) Session::getLoginUserID(),
        Session::haveRight('ticket', Ticket::ASSIGN), Session::haveRight('ticket', Ticket::OWN));
    // campos adicionais (plugin Fields): vão junto no add (obrigatórios) e, depois, bloco a bloco com c_id
    $xfBlocks = array_filter(\GlpiPlugin\Chamados\ExtraFields::blocks(new Ticket()), fn ($b) => $b['right'] > READ);
    $input += array_intersect_key($_POST, array_flip(\GlpiPlugin\Chamados\ExtraFields::inputKeys($xfBlocks)));
    $ticket = new Ticket();
    if (!Session::haveRight('ticket', CREATE)) {
        $deny('Você não tem permissão para abrir chamados.');
    } elseif ($input['name'] === '' && trim(strip_tags($input['content'])) === '') {
        $deny('Escreva o título ou a descrição do chamado.');
    } elseif (($newId = $ticket->add($input))) {
        $msg = "Chamado #$newId aberto.";
        foreach ($xfBlocks as $b) {
            $vals = array_intersect_key($_POST, array_flip(\GlpiPlugin\Chamados\ExtraFields::inputKeys([$b])));
            if ($vals && $ticket->getFromDB((int) $newId)) {
                $ticket->update(['id' => (int) $newId, 'c_id' => (int) $b['c']['id']] + $vals);
            }
        }
        $go = Menu::ticketUrl((int) $newId);
    } else {
        $deny('O chamado não foi aberto. Confira o aviso acima e tente de novo: o que você escreveu foi mantido.');
    }
    if ($type === ERROR) {
        // guarda o que foi digitado (sem anexos: o upload temporário precisa ser refeito)
        $_SESSION['ch_new_draft'] = array_intersect_key($_POST, array_flip(['name', 'content', 'entities_id', 'type', 'itilcategories_id', 'urgency', 'impact',
            'requesttypes_id', 'locations_id', 'requester', 'observer', 'tech', 'group', 'take']))
            + array_intersect_key($_POST, array_flip(\GlpiPlugin\Chamados\ExtraFields::inputKeys($xfBlocks)));
    }
} elseif ($do === 'reason_save' || $do === 'reason_delete') {
    Access::require(Access::canConfigure());
    $go = Menu::url('/front/config.php#motivos');
    $rid = (int) ($_POST['id'] ?? 0);
    if ($do === 'reason_delete') {
        if ($rid && countElementsInTable(Pending::T_PERIODS, ['reasons_id' => $rid])) {
            $DB->update(Pending::T_REASONS, ['is_active' => 0, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $rid]);
            $msg = 'O motivo já foi usado em chamados: foi desativado (o histórico continua com o nome dele).';
        } elseif ($rid) {
            $DB->delete(Pending::T_REASONS, ['id' => $rid]);
            $msg = 'Motivo excluído.';
        }
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $color = preg_match('/^#[0-9a-f]{6}$/i', (string) ($_POST['color'] ?? '')) ? $_POST['color'] : '#f59e0b';
        $icon = preg_match('/^ti-[a-z0-9-]+$/', (string) ($_POST['icon'] ?? '')) ? $_POST['icon'] : 'ti-player-pause';
        $row = ['name' => mb_substr($name, 0, 255), 'color' => $color, 'icon' => $icon, 'rank' => (int) ($_POST['rank'] ?? 0),
            'is_active' => empty($_POST['is_active']) ? 0 : 1, 'require_text' => empty($_POST['require_text']) ? 0 : 1, 'date_mod' => date('Y-m-d H:i:s')];
        if ($name === '') {
            $deny('Dê um nome ao motivo.');
        } elseif ($rid) {
            $DB->update(Pending::T_REASONS, $row, ['id' => $rid]);
            $msg = "Motivo \"$name\" salvo.";
        } else {
            $DB->insert(Pending::T_REASONS, $row + ['date_creation' => $row['date_mod']]);
            $msg = "Motivo \"$name\" criado.";
        }
    }
} elseif ($do === 'cols_save') {
    // colunas do painel (por pessoa); "Voltar ao padrão" apaga a escolha
    $back = (string) ($_POST['back'] ?? '');
    $go = Menu::url('/front/painel.php') . (preg_match('/^[\w%=&.\-\[\]+]*$/', $back) && $back !== '' ? '?' . $back : '');
    if (!empty($_POST['reset'])) {
        Columns::save([]);
        $msg = 'Colunas de volta ao padrão.';
    } else {
        $keys = Columns::save((array) ($_POST['cols'] ?? []), null, !empty($_POST['for_all']) && Access::canConfigure());
        $msg = count($keys) . ' coluna(s) na tabela.' . (!empty($_POST['for_all']) && Access::canConfigure() ? ' Também é o padrão de quem ainda não escolheu.' : '');
    }
} elseif ($do === 'config') {
    Access::require(Access::canConfigure());
    Settings::set([
        'replace_list' => empty($_POST['replace_list']) ? '0' : '1',
        'replace_form' => empty($_POST['replace_form']) ? '0' : '1',
        'replace_new' => empty($_POST['replace_new']) ? '0' : '1',
        'native_banner' => empty($_POST['native_banner']) ? '0' : '1',
        'pdf_attach' => empty($_POST['pdf_attach']) ? '0' : '1',
        'default_group' => (string) ($_POST['default_group'] ?? 'status'),
        'xf_groups' => mb_substr(trim((string) ($_POST['xf_groups'] ?? '')), 0, 4000),
        'xf_summary' => mb_substr(trim((string) ($_POST['xf_summary'] ?? '')), 0, 500),
    ]);
    $msg = 'Configuração salva.';
    $go = Menu::url('/front/config.php');
} else {
    $ticket = new Ticket();
    if ($id <= 0 || !$ticket->getFromDB($id) || !$ticket->can($id, READ)) {
        throw new \Glpi\Exception\Http\AccessDeniedHttpException();
    }
    $text = trim((string) ($_POST['content'] ?? ''));
    // anexos enviados junto com a resposta (upload do GLPI: _filename, _prefix_filename, _tag_filename)
    $files = array_values(array_filter(array_map('strval', (array) ($_POST['_filename'] ?? []))));
    $fileInput = $files ? ['_filename' => $files, '_prefix_filename' => array_map('strval', (array) ($_POST['_prefix_filename'] ?? [])), '_tag_filename' => array_map('strval', (array) ($_POST['_tag_filename'] ?? []))] : [];
    if ($text === '' && $files && in_array($do, ['followup', 'task', 'solution'], true)) {
        $text = count($files) === 1 ? 'Segue anexo.' : 'Seguem ' . count($files) . ' anexos.';
    }
    $html = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES)) . '</p>';
    $attached = $files ? ' com ' . count($files) . ' anexo' . (count($files) > 1 ? 's' : '') : '';
    $private = empty($_POST['is_private']) ? 0 : 1;
    $open = in_array((int) $ticket->fields['status'], [1, 2, 3, 4], true);

    switch ($do) {
        case 'followup':
            $input = ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => $html, 'is_private' => $private] + $fileInput;
            $fup = new ITILFollowup();
            if ($text === '') {
                $deny('Escreva o acompanhamento antes de enviar.');
            } elseif (!$ticket->canAddFollowups() || !$fup->can(-1, CREATE, $input)) {
                $deny('Você não tem permissão para acompanhar este chamado.');
            } elseif ($fup->add($input)) {
                $msg = 'Acompanhamento registrado' . $attached . '.';
                // "Aguardar retorno": depois de perguntar algo ao requerente, o chamado fica Pendente (o SLA para de contar)
                $reason = (int) ($_POST['then_pending'] ?? 0);
                if ($reason && $ticket->getFromDB($id) && in_array((int) $ticket->fields['status'], [1, 2, 3], true) && $ticket->can($id, UPDATE)) {
                    // o texto do acompanhamento vale como justificativa (sem repetir em outro acompanhamento)
                    $err = Pending::goPending($ticket, $reason, $text, (string) ($_POST['date_report'] ?? ''), (bool) $private, false);
                    $msg = $err === '' ? 'Acompanhamento registrado e chamado pendente (' . Pending::label($reason)[0] . ').' : 'Acompanhamento registrado, mas o chamado não ficou pendente: ' . $err;
                }
            } else {
                $deny('O GLPI não aceitou o acompanhamento.');
            }
            break;

        case 'task':
            $input = ['tickets_id' => $id, 'content' => $html, 'is_private' => $private, 'actiontime' => max(0, (int) ($_POST['actiontime'] ?? 0)),
                'state' => ((int) ($_POST['state'] ?? 2)) === 1 ? Planning::TODO : Planning::DONE, 'users_id_tech' => (int) Session::getLoginUserID()] + $fileInput;
            $task = new TicketTask();
            if ($text === '') {
                $deny('Descreva a tarefa antes de enviar.');
            } elseif (!$open || !$task->can(-1, CREATE, $input)) {
                $deny('Você não tem permissão para incluir tarefa neste chamado.');
            } elseif ($task->add($input)) {
                $msg = 'Tarefa registrada' . $attached . '.';
            } else {
                $deny('O GLPI não aceitou a tarefa.');
            }
            break;

        case 'solution':
            $input = ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => $html] + $fileInput;
            $sol = new ITILSolution();
            if ($text === '') {
                $deny('Descreva a solução antes de enviar.');
            } elseif (!$open || !$ticket->canSolve()) {
                $deny('Você não tem permissão para solucionar este chamado.');
            } elseif ($sol->add($input)) {
                $msg = 'Solução registrada' . $attached . '. O chamado foi para Solucionado.';
                $_SESSION['ch_pdf_offer'][$id] = 1;   // a ficha oferece o PDF do atendimento logo em seguida
            } else {
                $deny('O GLPI não aceitou a solução.');
            }
            break;

        case 'take':
            if (!$open || !$ticket->canAssignToMe()) {
                $deny('Você não pode assumir este chamado.');
            } else {
                $tu = new Ticket_User();
                if ($tu->add(['tickets_id' => $id, 'users_id' => (int) Session::getLoginUserID(), 'type' => CommonITILActor::ASSIGN])) {
                    $msg = 'Você assumiu o chamado.';
                } else {
                    $deny('O GLPI não aceitou a atribuição.');
                }
            }
            break;

        case 'fields':
            // campos do chamado pela ficha: só o que mudou vai para Ticket::update (regras, SLA e histórico do GLPI valem)
            if (!$ticket->can($id, UPDATE)) {
                $deny('Você não pode alterar este chamado.');
                break;
            }
            $f = $ticket->fields;
            $input = ['id' => $id];
            $name = trim((string) ($_POST['name'] ?? $f['name']));
            if ($name === '') {
                $deny('O título não pode ficar vazio.');
                break;
            }
            if ($name !== $f['name']) {
                $input['name'] = $name;
            }
            // o editor reformata o HTML: só grava a descrição se o texto (ou as imagens) mudou de verdade
            $newContent = (string) ($_POST['content'] ?? '');
            $plain = fn (string $h) => preg_replace('/\s+/u', ' ', trim(\Glpi\RichText\RichText::getTextFromHtml($h, false, true)));
            if (trim(strip_tags($newContent, '<img>')) !== '' && ($plain($newContent) !== $plain((string) $f['content'])
                || substr_count($newContent, '<img') !== substr_count((string) $f['content'], '<img'))) {
                $input['content'] = $newContent;
            }
            foreach (['requesttypes_id', 'locations_id', 'slas_id_tto', 'slas_id_ttr', 'olas_id_tto', 'olas_id_ttr'] as $k) {
                if (isset($_POST[$k]) && array_key_exists($k, $f) && (int) $_POST[$k] !== (int) $f[$k]) {
                    $input[$k] = (int) $_POST[$k];
                }
            }
            if (isset($_POST['entities_id']) && (int) $_POST['entities_id'] !== (int) $f['entities_id']) {
                if (!Session::haveAccessToEntity((int) $_POST['entities_id'])) {
                    $deny('Você não tem acesso à entidade escolhida.');
                    break;
                }
                $input['entities_id'] = (int) $_POST['entities_id'];
            }
            // prazos à mão só valem sem SLA daquele tipo (com SLA, o GLPI calcula)
            foreach (['time_to_own' => 'slas_id_tto', 'time_to_resolve' => 'slas_id_ttr'] as $k => $sla) {
                if (!isset($_POST[$k]) || (int) ($input[$sla] ?? $f[$sla])) {
                    continue;
                }
                $v = trim((string) $_POST[$k]);
                $new = $v === '' ? null : date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $v)));
                if ($new !== ($f[$k] ? date('Y-m-d H:i:s', strtotime($f[$k])) : null)) {
                    $input[$k] = $new ?? 'NULL';
                }
            }
            foreach (['_filename', '_prefix_filename', '_tag_filename', '_content', '_prefix_content', '_tag_content'] as $k) {
                if (!empty($_POST[$k])) {
                    $input[$k] = $_POST[$k];
                }
            }
            if (count($input) === 1) {
                $msg = 'Nada mudou.';
            } elseif ($ticket->update($input)) {
                $msg = 'Campos do chamado salvos.';
            } else {
                $deny('O GLPI não aceitou a alteração.');
            }
            break;

        case 'attach':
            $files = array_filter((array) ($_POST['_filename'] ?? []));
            if (!$ticket->can($id, UPDATE) && !$ticket->canAddFollowups()) {
                $deny('Você não pode anexar documentos a este chamado.');
            } elseif (!$files) {
                $deny('Escolha ao menos um arquivo.');
            } elseif ($ticket->update(['id' => $id, '_filename' => $files, '_prefix_filename' => (array) ($_POST['_prefix_filename'] ?? []), '_tag_filename' => (array) ($_POST['_tag_filename'] ?? [])])) {
                $msg = count($files) . ' anexo(s) incluído(s) no chamado.';
            } else {
                $deny('O GLPI não aceitou o anexo.');
            }
            break;

        case 'doc_del':
            $di = new Document_Item();
            if (!$ticket->can($id, UPDATE) || !$di->getFromDB((int) ($_POST['link_id'] ?? 0)) || $di->fields['itemtype'] !== 'Ticket' || (int) $di->fields['items_id'] !== $id) {
                $deny('Você não pode retirar este anexo.');
            } elseif ($di->delete(['id' => $di->getID()], true)) {
                $msg = 'Anexo retirado do chamado (o documento continua no GLPI).';
            } else {
                $deny('O GLPI não aceitou retirar o anexo.');
            }
            break;

        case 'item_add':
            $type = (string) ($_POST['itemtype'] ?? '');
            $iid = (int) ($_POST['items_id'] ?? 0);
            $obj = in_array($type, $CFG_GLPI['ticket_types'] ?? [], true) ? getItemForItemtype($type) : null;
            $it = new Item_Ticket();
            if (!$ticket->can($id, UPDATE)) {
                $deny('Você não pode vincular itens a este chamado.');
            } elseif (!$obj || !$iid || !$obj->getFromDB($iid) || !$obj->can($iid, READ)) {
                $deny('Escolha o tipo e o item.');
            } elseif (countElementsInTable('glpi_items_tickets', ['tickets_id' => $id, 'itemtype' => $type, 'items_id' => $iid])) {
                $msg = 'Esse item já está vinculado.';
            } elseif ($it->add(['tickets_id' => $id, 'itemtype' => $type, 'items_id' => $iid])) {
                $msg = $obj->getName() . ' vinculado ao chamado.';
            } else {
                $deny('O GLPI não aceitou o vínculo.');
            }
            break;

        case 'item_del':
            $it = new Item_Ticket();
            if (!$ticket->can($id, UPDATE) || !$it->getFromDB((int) ($_POST['link_id'] ?? 0)) || (int) $it->fields['tickets_id'] !== $id) {
                $deny('Você não pode desvincular este item.');
            } elseif ($it->delete(['id' => $it->getID()], true)) {
                $msg = 'Item desvinculado.';
            } else {
                $deny('O GLPI não aceitou desvincular.');
            }
            break;

        case 'actor_add':
            $roles = ['requester' => CommonITILActor::REQUESTER, 'observer' => CommonITILActor::OBSERVER, 'assign' => CommonITILActor::ASSIGN];
            $role = $roles[(string) ($_POST['role'] ?? '')] ?? 0;
            $uid = (int) ($_POST['users_id'] ?? 0);
            $gid = (int) ($_POST['groups_id'] ?? 0);
            if (!$role || (!$uid && !$gid)) {
                $deny('Escolha o papel e a pessoa ou o grupo.');
            } elseif (!$ticket->can($id, UPDATE) || ($role === CommonITILActor::ASSIGN && !$ticket->canAssign())) {
                $deny('Você não pode alterar os atores deste chamado.');
            } else {
                $added = 0;
                if ($uid && !countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $uid, 'type' => $role])) {
                    $added += (new Ticket_User())->add(['tickets_id' => $id, 'users_id' => $uid, 'type' => $role]) ? 1 : 0;
                }
                if ($gid && !countElementsInTable('glpi_groups_tickets', ['tickets_id' => $id, 'groups_id' => $gid, 'type' => $role])) {
                    $added += (new Group_Ticket())->add(['tickets_id' => $id, 'groups_id' => $gid, 'type' => $role]) ? 1 : 0;
                }
                $msg = $added ? 'Ator adicionado.' : 'Nada mudou (já estava no chamado).';
            }
            break;

        case 'actor_del':
            $link = match ((string) ($_POST['link'] ?? '')) { 'user' => new Ticket_User(), 'group' => new Group_Ticket(), 'supplier' => new Supplier_Ticket(), default => null };
            if (!$link || !$link->getFromDB((int) ($_POST['link_id'] ?? 0)) || (int) $link->fields['tickets_id'] !== $id) {
                $deny('Ator não encontrado.');
            } elseif (!$ticket->can($id, UPDATE) || ((int) $link->fields['type'] === CommonITILActor::ASSIGN && !$ticket->canAssign() && (int) ($link->fields['users_id'] ?? 0) !== (int) Session::getLoginUserID())) {
                $deny('Você não pode retirar este ator.');
            } elseif ($link->delete(['id' => $link->getID()], true)) {
                $msg = 'Ator retirado do chamado.';
            } else {
                $deny('O GLPI não aceitou retirar o ator.');
            }
            break;

        case 'xfields':
            // campos adicionais (plugin Fields): Ticket::update com c_id, os ganchos do Fields validam e gravam
            $cid = (int) ($_POST['c_id'] ?? 0);
            $block = array_values(array_filter(\GlpiPlugin\Chamados\ExtraFields::blocks($ticket), fn ($b) => (int) $b['c']['id'] === $cid))[0] ?? null;
            if (!$block || $block['right'] <= READ || !$ticket->can($id, UPDATE)) {
                $deny('Você não pode alterar estes campos.');
                break;
            }
            $input = ['id' => $id, 'c_id' => $cid] + array_intersect_key($_POST, array_flip(\GlpiPlugin\Chamados\ExtraFields::inputKeys([$block])));
            if ($ticket->update($input)) {
                $msg = $block['c']['label'] . ' salvo.';
            } else {
                $deny('Os campos adicionais não foram salvos. Confira o aviso acima (campo obrigatório?).');
            }
            break;

        case 'observer':
            $uid = (int) ($_POST['users_id'] ?? 0);
            $tu = new Ticket_User();
            if (!$ticket->can($id, UPDATE)) {
                $deny('Você não pode alterar os atores deste chamado.');
            } elseif ($uid <= 0) {
                $deny('Escolha quem vai observar o chamado.');
            } elseif (countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $uid, 'type' => CommonITILActor::OBSERVER]) > 0) {
                $msg = 'Essa pessoa já observa o chamado.';
            } elseif ($tu->add(['tickets_id' => $id, 'users_id' => $uid, 'type' => CommonITILActor::OBSERVER])) {
                $msg = $uid === (int) Session::getLoginUserID() ? 'Agora você acompanha este chamado.' : 'Observador adicionado.';
            } else {
                $deny('O GLPI não aceitou o observador.');
            }
            break;

        case 'pending':
            // motivo + justificativa (cadastro daqui ou moreticket); com o cadastro daqui vira acompanhamento antes da troca
            if (!$ticket->can($id, UPDATE) || !in_array((int) $ticket->fields['status'], [1, 2, 3, 4], true)) {
                $deny('Você não pode alterar este chamado.');
            } elseif (($err = Pending::goPending($ticket, (int) ($_POST['reason_id'] ?? 0), $text, (string) ($_POST['date_report'] ?? ''), (bool) $private)) !== '') {
                $deny($err);
            } else {
                $msg = 'Chamado pendente: ' . Pending::label((int) ($_POST['reason_id'] ?? 0))[0] . '.';
            }
            break;

        case 'resume':
            if (!$ticket->can($id, UPDATE)) {
                $deny('Você não pode alterar este chamado.');
            } elseif ($ticket->update(['id' => $id, 'status' => CommonITILObject::ASSIGNED])) {
                $msg = 'Atendimento retomado.';
            } else {
                $deny('O GLPI não aceitou a mudança de status.');
            }
            break;

        case 'update':
            if (!$ticket->can($id, UPDATE)) {
                $deny('Você não pode alterar este chamado.');
                break;
            }
            $input = ['id' => $id];
            foreach (['status', 'type', 'itilcategories_id', 'urgency', 'impact'] as $field) {
                if (isset($_POST[$field]) && (int) $_POST[$field] !== (int) $ticket->fields[$field]) {
                    $input[$field] = (int) $_POST[$field];
                }
            }
            // prioridade escolhida à mão só vale se a pessoa mexeu nela (senão o GLPI recalcula pela matriz)
            if (isset($_POST['priority']) && (int) $_POST['priority'] !== (int) $ticket->fields['priority']) {
                $input['priority'] = (int) $_POST['priority'];
            }
            // indo para Pendente pela classificação: o motivo vem junto (cadastro daqui ou moreticket)
            if (($input['status'] ?? 0) === CommonITILObject::WAITING) {
                unset($input['status']);
                if (count($input) > 1 && !$ticket->update($input)) {
                    $deny('O GLPI não aceitou a alteração.');
                    break;
                }
                $ticket->getFromDB($id);
                $err = Pending::goPending($ticket, (int) ($_POST['reason_id'] ?? 0), trim((string) ($_POST['pending_comment'] ?? '')), (string) ($_POST['date_report'] ?? ''));
                $err === '' ? $msg = 'Classificação atualizada e chamado pendente.' : $deny($err);
                break;
            }
            if (count($input) === 1) {
                $msg = 'Nada mudou.';
            } elseif ($ticket->update($input)) {
                $msg = 'Classificação atualizada.';
            } else {
                $deny('O GLPI não aceitou a alteração.');
            }
            break;

        default:
            $deny('Ação desconhecida.');
    }
}

if ($msg !== '') {
    Session::addMessageAfterRedirect(htmlspecialchars($msg, ENT_QUOTES), false, $type);
}
Html::redirect($go);
