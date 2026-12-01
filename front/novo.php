<?php

/**
 * Abertura de chamado no padrão OAK: o que aconteceu (título, descrição com anexos) à esquerda; classificação e
 * pessoas à direita; artigos da Central de Ajuda que podem resolver sem chamado (pela categoria e pelo texto) e o assistente em janela. Grava em action.php (do=create)
 * pelo Ticket::add do GLPI, então modelo de chamado (campos obrigatórios), regras, SLA e notificações valem.
 * Depois de criar, leva à ficha do chamado. Campos menos usados (data de abertura, itens, vários atores) ficam no
 * formulário completo do GLPI, a um clique.
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\Tickets;
use GlpiPlugin\Chamados\Ui;

Menu::guard(Access::canUse() && Session::haveRight('ticket', CREATE));

global $CFG_GLPI;
$e = fn ($v) => Ui::e($v);
$me = (int) Session::getLoginUserID();

// rascunho de uma tentativa que o GLPI recusou (campo obrigatório do modelo, por exemplo): nada se perde
$d = $_SESSION['ch_new_draft'] ?? [];
unset($_SESSION['ch_new_draft']);
$v = fn (string $k, $default = '') => $d[$k] ?? $default;

$entities = Tickets::newTicketEntities();
$entity = (int) $v('entities_id', $_SESSION['glpiactive_entity'] ?? array_key_first($entities));
if (!isset($entities[$entity])) {
    $entity = (int) array_key_first($entities);
}
$type = (int) $v('type', Ticket::INCIDENT_TYPE);
$cats = Tickets::newTicketCategories(array_keys($entities));
$levels = Tickets::levels();
$canAssign = Session::haveRight('ticket', Ticket::ASSIGN);
$canOwn = Session::haveRight('ticket', Ticket::OWN);
$ajuda = Plugin::isPluginActive('ajuda');

$prio = Ticket::computePriority((int) $v('urgency', 3), (int) $v('impact', 3));
[$pl, $pc] = Tickets::priority($prio);
$matrix = [];
foreach (array_keys($levels) as $u) {
    foreach (array_keys($levels) as $i) {
        $matrix[$u][$i] = Ticket::computePriority($u, $i);
    }
}
$levelColor = [5 => '#ef4444', 4 => '#f97316', 3 => '#eab308', 2 => '#22c55e', 1 => '#64748b'];
$users = array_keys($entities);

// pedaços reutilizados
$step = fn (int $n, string $title, string $hint, string $icon) => "<div class='card-header ch-step'><span class='ch-step-n'>$n</span><div><h3 class='card-title'>"
    . $e($title) . "</h3><div class='ch-step-h'>" . $e($hint) . "</div></div><i class='ti $icon ch-step-i'></i></div>";
$lbl = fn (string $text, bool $req = false, string $help = '') => "<label class='form-label'>" . $e($text) . ($req ? " <span class='text-danger'>*</span>" : '')
    . ($help !== '' ? " <span class='form-label-description'>" . $e($help) . '</span>' : '') . '</label>';
$scale = function (string $name, int $value) use ($levels, $levelColor, $e): string {
    $html = "<div class='ch-scale' role='radiogroup'>";
    foreach (array_reverse($levels, true) as $k => $label) {
        $html .= "<label class='ch-scale-opt' style='--c:{$levelColor[$k]}'><input type='radio' name='$name' value='$k' data-ch-prio" . ($k === $value ? ' checked' : '')
            . "><span>" . $e($label) . '</span></label>';
    }
    return $html . '</div>';
};

// ---------------------------------------------------------------- tela
Menu::header('Central de Chamados · Novo chamado');
echo "<div class='ch-dash ch-newpage'>";
echo Ui::title('Novo chamado', 'Três passos: descreva, classifique e diga quem está envolvido. Ao abrir, você segue para a ficha do chamado.',
    Ui::button('Voltar ao painel', Menu::url('/front/painel.php'), 'ti-arrow-left', 'btn-outline-secondary')
    . Ui::button('Formulário completo do GLPI', $CFG_GLPI['root_doc'] . '/front/ticket.form.php?nativo=1', 'ti-forms', 'btn-outline-secondary'), 'Chamados');

echo "<form method='post' action='" . $e(Menu::url('/front/action.php')) . "' class='ch-new' enctype='multipart/form-data' data-ch-new>"
    . Menu::csrf() . "<input type='hidden' name='do' value='create'>";
echo "<div class='ch-new-grid'><div class='ch-new-main'>";

// 1. descreva
echo "<div class='card ch-new-card'>" . $step(1, 'Descreva o problema', 'Um bom título e os detalhes certos encurtam o atendimento.', 'ti-message-report')
    . "<div class='card-body'><div class='mb-3'>" . $lbl('Título', true, 'aparece na fila e nos e-mails')
    . "<div class='input-icon'><span class='input-icon-addon'><i class='ti ti-pencil'></i></span>"
    . Ui::input('name', $v('name'), 'text', "required maxlength='250' placeholder='Ex.: Impressora do financeiro não imprime desde ontem' autofocus data-ch-title") . '</div>'
    . "<div class='ch-count'><span data-ch-count>0</span>/250</div></div>"
    . '<div>' . $lbl('Descrição', true)
    . "<div class='ch-tips'><span><i class='ti ti-clock'></i>Desde quando</span><span><i class='ti ti-users'></i>Quem é afetado</span><span><i class='ti ti-alert-circle'></i>Mensagem de erro</span><span><i class='ti ti-tool'></i>O que já tentou</span></div>"
    . Html::textarea(['name' => 'content', 'value' => $v('content'), 'enable_richtext' => true, 'enable_fileupload' => true, 'enable_images' => true, 'rows' => 10, 'display' => false])
    . '</div></div></div>';

// 2. classifique
$catOpts = "<option value='0'>— Sem categoria —</option>";
foreach ($cats as $c) {
    $catOpts .= "<option value='{$c['id']}' data-types='" . ($c['incident'] ? '1' : '') . ($c['request'] ? '2' : '') . "' data-ents='" . implode(',', $c['ents']) . "'"
        . ((int) $v('itilcategories_id') === $c['id'] ? ' selected' : '') . '>' . $e($c['name']) . '</option>';
}
$typeCard = fn (int $val, string $title, string $desc, string $icon, string $color) => "<label class='ch-type' style='--c:$color'><input type='radio' name='type' value='$val' data-ch-type"
    . ($type === $val ? ' checked' : '') . "><span class='ch-type-i'><i class='ti $icon'></i></span><span><b>" . $e($title) . '</b><small>' . $e($desc) . '</small></span><i class="ti ti-circle-check ch-type-ok"></i></label>';
echo "<div class='card ch-new-card'>" . $step(2, 'Classifique', 'Define a fila, a prioridade e o prazo (SLA) do atendimento.', 'ti-tags')
    . "<div class='card-body'><div class='row g-3'>"
    . "<div class='col-12'>" . $lbl('Tipo', true) . "<div class='ch-types'>"
    . $typeCard(Ticket::INCIDENT_TYPE, 'Incidente', 'Algo parou ou está falhando', 'ti-alert-triangle', '#ef4444')
    . $typeCard(Ticket::DEMAND_TYPE, 'Requisição', 'Pedido de serviço, acesso ou instalação', 'ti-clipboard-list', '#0ea5e9') . '</div></div>'
    . (count($entities) > 1 ? "<div class='col-md-6'>" . $lbl('Entidade (cliente)', true) . Ui::select('entities_id', $entities, (string) $entity, 'data-ch-entity') . '</div>'
        : "<input type='hidden' name='entities_id' value='$entity' data-ch-entity>")
    . "<div class='" . (count($entities) > 1 ? 'col-md-6' : 'col-12') . "'>" . $lbl('Categoria', false, 'recomendado') . "<select class='form-select' name='itilcategories_id' data-ch-cat>$catOpts</select></div>"
    . "<div class='col-md-6'>" . $lbl('Urgência', false, 'quão rápido precisa') . $scale('urgency', (int) $v('urgency', 3)) . '</div>'
    . "<div class='col-md-6'>" . $lbl('Impacto', false, 'quantos são afetados') . $scale('impact', (int) $v('impact', 3)) . '</div>'
    . "<div class='col-12'><div class='ch-prio' data-matrix='" . $e(json_encode($matrix)) . "' data-names='" . $e(json_encode(Tickets::PRIORITY)) . "'>"
    . "<i class='ti ti-flag'></i><span>Prioridade calculada</span> <span data-ch-prio-out>" . Ui::badge($pl, $pc) . "</span><span class='ms-auto small text-secondary'>pela matriz urgência × impacto do GLPI</span></div></div>"
    . "<div class='col-md-6'>" . $lbl('Origem') . RequestType::dropdown(['name' => 'requesttypes_id', 'value' => (int) $v('requesttypes_id', RequestType::getDefault('helpdesk')), 'condition' => ['is_active' => 1, 'is_ticketheader' => 1], 'display' => false, 'width' => '100%']) . '</div>'
    . "<div class='col-md-6'>" . $lbl('Localização') . Location::dropdown(['name' => 'locations_id', 'value' => (int) $v('locations_id', 0), 'entity' => $users, 'display' => false, 'width' => '100%']) . '</div>'
    . '</div></div></div>';

// 3. pessoas
echo "<div class='card ch-new-card'>" . $step(3, 'Quem está envolvido', 'Quem pediu, quem acompanha e quem vai atender.', 'ti-users')
    . "<div class='card-body'><div class='row g-3'>"
    . "<div class='col-md-6'>" . $lbl('Requerente', true) . User::dropdown(['name' => 'requester', 'value' => (int) $v('requester', $me), 'right' => 'all', 'entity' => $users, 'display' => false, 'width' => '100%']) . '</div>'
    . "<div class='col-md-6'>" . $lbl('Observador', false, 'opcional') . User::dropdown(['name' => 'observer', 'value' => (int) $v('observer', 0), 'right' => 'all', 'entity' => $users, 'display' => false, 'width' => '100%']) . '</div>';
if ($canAssign) {
    echo "<div class='col-md-6'>" . $lbl('Técnico', false, 'opcional') . User::dropdown(['name' => 'tech', 'value' => (int) $v('tech', 0), 'right' => 'own_ticket', 'entity' => $users, 'display' => false, 'width' => '100%']) . '</div>'
        . "<div class='col-md-6'>" . $lbl('Grupo técnico', false, 'opcional') . Group::dropdown(['name' => 'group', 'value' => (int) $v('group', 0), 'condition' => ['is_assign' => 1], 'entity' => $users, 'display' => false, 'width' => '100%']) . '</div>';
} elseif ($canOwn) {
    echo "<div class='col-12'><label class='form-check form-switch'><input class='form-check-input' type='checkbox' name='take' value='1'" . ($v('take') ? ' checked' : '') . "><span class='form-check-label'>Eu mesmo vou atender este chamado</span></label></div>";
}
echo "<div class='col-12 ch-new-note'><i class='ti ti-info-circle'></i>Vários requerentes, fornecedor ou itens vinculados: use o formulário completo do GLPI ou inclua depois, na ficha.</div>"
    . '</div></div></div>';

// 4. campos adicionais (plugin Fields): os obrigatórios precisam vir no Ticket::add, senão o Fields recusa a abertura
$xf = \GlpiPlugin\Chamados\ExtraFields::newTicketHtml();
if ($xf !== '') {
    echo "<div class='card ch-new-card'>" . $step(4, 'Campos adicionais', 'Informações que a sua empresa pede em todo chamado (os marcados com * são obrigatórios).', 'ti-list-details')
        . "<div class='card-body ch-xf-newbody'>$xf</div></div>";
}
echo '</div>';

// resumo lateral (fixo ao rolar)
$row = fn (string $label, string $key, string $value, string $icon) => "<div class='ch-sum-row'><i class='ti $icon'></i><span>" . $e($label) . "</span><b data-sum='$key'>" . $e($value) . '</b></div>';
$chk = fn (string $key, string $label, bool $optional = false) => "<li data-chk='$key'" . ($optional ? " class='opt'" : '') . "><i class='ti ti-circle'></i><i class='ti ti-circle-check-filled'></i>" . $e($label) . '</li>';
echo "<div class='ch-new-side'><div class='card ch-sum'><div class='card-body'>"
    . "<div class='ch-sum-head'><span class='ch-sum-ic'><i class='ti ti-ticket'></i></span><div><div class='ch-sum-k'>Resumo do chamado</div><div class='ch-sum-t' data-sum='title'>Sem título ainda</div></div></div>"
    . $row('Entidade', 'entity', $entities[$entity] ?? '—', 'ti-building')
    . $row('Tipo', 'type', $type === Ticket::DEMAND_TYPE ? 'Requisição' : 'Incidente', 'ti-category')
    . $row('Categoria', 'cat', '—', 'ti-tag')
    . "<div class='ch-sum-row'><i class='ti ti-flag'></i><span>Prioridade</span><b data-sum='prio'>" . Ui::badge($pl, $pc) . '</b></div>'
    . $row('Requerente', 'req', Ui::userName((int) $v('requester', $me)), 'ti-user')
    . "<div class='ch-sum-sep'></div><div class='ch-sum-k mb-2'>Antes de abrir</div><ul class='ch-chk'>"
    . $chk('title', 'Título') . $chk('desc', 'Descrição') . $chk('cat', 'Categoria', true) . '</ul>'
    . "<button class='btn btn-primary w-100 ch-send' type='submit'><i class='ti ti-send me-2'></i>Abrir chamado</button>"
    . "<div class='ch-sum-foot'><kbd>Ctrl</kbd> + <kbd>Enter</kbd> também envia · SLA e regras do GLPI são aplicados ao abrir</div>"
    . '</div></div>';
if ($ajuda) {
    // a Central de Ajuda responde enquanto a pessoa escreve (mesmo serviço do aviso nos formulários nativos)
    echo "<div class='card ch-help' data-ajuda='" . $e($CFG_GLPI['root_doc'] . '/plugins/ajuda') . "'><div class='card-body'>"
        . "<div class='ch-help-h'><i class='ti ti-bulb'></i><span data-ajuda-title>Talvez já tenha resposta</span></div>"
        . "<div class='small text-secondary' data-ajuda-list>Escolha a categoria ou descreva o problema: mostramos aqui artigos da Central de Ajuda que podem resolver sem chamado.</div>"
        . "<button type='button' class='btn btn-primary btn-sm w-100 mt-2' data-aj-ask-chat='Quero abrir um chamado' data-ajuda-ask><i class='ti ti-message-chatbot me-1'></i>Perguntar ao assistente</button>"
        . "<div class='ch-help-links'><a href='" . $e($CFG_GLPI['root_doc'] . '/plugins/ajuda/front/portal.php') . "' target='_blank' rel='noopener'><i class='ti ti-search'></i>Pesquisar na base</a></div>"
        . '</div></div>';
}
echo '</div></div>';
Html::closeForm();
echo '</div>';
// assistente da Central de Ajuda em janela flutuante (fora do formulário: o chat tem formulário próprio)
if ($ajuda && class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
    echo \GlpiPlugin\Ajuda\Embed::assistant(['inline_ticket' => true]);
}
Menu::footer();
