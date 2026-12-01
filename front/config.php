<?php

/** Configuração: quais telas nativas de chamado passam a abrir a Central e o cadastro dos motivos de pendência. */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Menu;
use GlpiPlugin\Chamados\Pending;
use GlpiPlugin\Chamados\Settings;
use GlpiPlugin\Chamados\Tickets;
use GlpiPlugin\Chamados\Ui;

Menu::guard(Access::canConfigure());
$s = Settings::all();
$check = fn (string $key, string $label, string $help) => "<label class='form-check form-switch mb-3'><input class='form-check-input' type='checkbox' name='$key' value='1'"
    . ($s[$key] === '1' ? ' checked' : '') . "><span class='form-check-label'><b>" . Ui::e($label) . "</b><br><span class='small text-secondary'>" . Ui::e($help) . '</span></span></label>';

Menu::header('Central de Chamados · Configuração');
echo "<div class='ch-dash'>";
echo Ui::title('Configuração', 'Quais telas nativas de chamado passam a abrir a Central. Usuários da interface simplificada não são afetados.',
    Ui::button('Painel', Menu::url('/front/painel.php'), 'ti-arrow-left', 'btn-outline-secondary') . Ui::button('Diagnóstico de SLA', Menu::url('/front/sla.php'), 'ti-stethoscope', 'btn-outline-secondary'), 'Chamados');
echo "<form method='post' action='" . Ui::e(Menu::url('/front/action.php')) . "' class='card'><div class='card-body'>" . Menu::csrf() . "<input type='hidden' name='do' value='config'>"
    . $check('replace_list', 'Lista de chamados abre o painel', 'Assistência → Chamados leva ao painel da Central. A busca nativa continua em "Visão clássica" (e em qualquer busca salva ou link com filtros).')
    . $check('replace_form', 'Abrir um chamado leva à ficha', 'Links para ticket.form.php?id=N (inclusive os dos e-mails) abrem a ficha. "Editar no GLPI" abre o formulário nativo, que fica valendo por 30 minutos para aquele chamado.')
    . $check('replace_new', 'Abrir chamado leva ao "Novo chamado"', 'O botão de criar chamado do GLPI (ticket.form.php sem número) abre a tela da Central. O formulário completo do GLPI continua no botão "Formulário completo". Links com parâmetros (vindos de um computador, de um modelo...) seguem no nativo.')
    . $check('pdf_attach', 'Anexar o PDF do atendimento ao chamado', 'Quando o chamado é solucionado, a ficha oferece "Baixar PDF do atendimento". Ligado, esse PDF também fica como documento no chamado. O botão "Gerar PDF" do menu Mais só baixa.')
    . $check('native_banner', 'Faixa "Voltar à ficha" no formulário nativo', 'Mostra o caminho de volta para a ficha no topo do painel de campos do GLPI.')
    . "<div class='row'>" . Ui::field('Agrupamento padrão do painel', Ui::select('default_group', Tickets::GROUPS, $s['default_group']), 'col-md-4') . '</div>'
    . "<div class='small text-secondary mb-2'><b>Colunas padrão do painel:</b> " . Ui::e(implode(', ', array_map(fn ($k) => \GlpiPlugin\Chamados\Columns::catalog()[$k][0] ?? $k, \GlpiPlugin\Chamados\Columns::defaults())))
    . ". Para mudar, abra o painel → <b>Colunas</b>, escolha e marque \"Usar também como padrão\". Cada pessoa pode ter as suas.</div>"
    . "<hr class='my-3'><h4 class='mb-1'>Campos adicionais (plugin Fields)</h4><div class='small text-secondary mb-2'>Na ficha, os campos adicionais ficam recolhidos com um resumo. Blocos que têm \"cabeçalhos\" no Fields são agrupados por eles; sem cabeçalhos, use os grupos abaixo (um por linha, <code>Título: campo, campo</code>, pelo nome do campo no Fields ou pelo rótulo). Campos fora dos grupos vão para \"Outros\".</div>"
    . "<div class='row g-3'>" . Ui::field('Grupos', "<textarea class='form-control font-monospace' name='xf_groups' rows='5'>" . Ui::e($s['xf_groups']) . '</textarea>', 'col-12')
    . Ui::field('Campos no resumo (até 3, separados por vírgula)', Ui::input('xf_summary', $s['xf_summary']), 'col-md-8') . '</div>'
    . "</div><div class='card-footer text-end'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>";
Html::closeForm();

// ---------------------------------------------------------------- motivos de pendência
global $DB;
$used = [];
if (Pending::installed()) {
    foreach ($DB->request(['SELECT' => ['reasons_id', 'COUNT' => 'id AS n'], 'FROM' => Pending::T_PERIODS, 'GROUPBY' => 'reasons_id']) as $r) {
        $used[(int) $r['reasons_id']] = (int) $r['n'];
    }
}
$icons = ['ti-player-pause', 'ti-user-question', 'ti-truck', 'ti-thumb-up', 'ti-shopping-cart', 'ti-calendar-event', 'ti-clock', 'ti-tool', 'ti-users', 'ti-building',
    'ti-file-certificate', 'ti-cash', 'ti-lock', 'ti-cloud', 'ti-phone', 'ti-mail', 'ti-alert-triangle', 'ti-hourglass'];
$reasonForm = function (array $r) use ($icons): string {
    $id = (int) ($r['id'] ?? 0);
    $html = "<form method='post' action='" . Ui::e(Menu::url('/front/action.php')) . "' class='ch-reason-row" . ($id && !(int) $r['is_active'] ? ' off' : '') . "' style='--c:" . Ui::e($r['color']) . "'>"
        . Menu::csrf() . "<input type='hidden' name='do' value='reason_save'><input type='hidden' name='id' value='$id'>"
        . "<span class='ch-reason-ic'><i class='ti " . Ui::e($r['icon']) . "'></i></span>"
        . "<input class='form-control' name='name' value='" . Ui::e($r['name']) . "' placeholder='Ex.: Aguardando retorno do fornecedor' aria-label='Nome' required>"
        . "<input class='form-control form-control-color' type='color' name='color' value='" . Ui::e($r['color']) . "' title='Cor' aria-label='Cor'>"
        . "<select class='form-select' name='icon' aria-label='Ícone'>" . implode('', array_map(fn ($i) => "<option value='$i'" . ($i === $r['icon'] ? ' selected' : '') . ">" . substr($i, 3) . '</option>', array_unique(array_merge([$r['icon']], $icons)))) . '</select>'
        . "<input class='form-control' type='number' name='rank' value='" . (int) $r['rank'] . "' title='Ordem' aria-label='Ordem'>"
        . "<label class='form-check form-switch m-0' title='Pede justificativa ao escolher'><input class='form-check-input' type='checkbox' name='require_text' value='1'" . ((int) $r['require_text'] ? ' checked' : '') . "><span class='form-check-label'>Justificativa</span></label>"
        . "<label class='form-check form-switch m-0'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . ((int) $r['is_active'] ? ' checked' : '') . "><span class='form-check-label'>Ativo</span></label>"
        . "<button class='btn btn-" . ($id ? 'outline-primary' : 'primary') . "' type='submit'><i class='ti " . ($id ? 'ti-device-floppy' : 'ti-plus') . " me-1'></i>" . ($id ? 'Salvar' : 'Criar') . '</button>';
    $html .= '</form>';
    return $html;
};
echo "<div class='card mt-3' id='motivos'><div class='card-header'><div><h3 class='card-title'><i class='ti ti-player-pause me-1'></i>Motivos de pendência</h3>"
    . "<div class='small text-secondary'>Aparecem ao pôr um chamado em Pendente (gaveta da ficha e classificação). Com \"Justificativa\", o técnico precisa explicar. A pendência vira um acompanhamento no chamado e o tempo em cada motivo fica no histórico. Motivo já usado não é excluído, só desativado.</div></div></div><div class='card-body'>";
if (Pending::moreticket()) {
    echo "<div class='alert alert-info mb-3'><b>O plugin moreticket está ativo com \"espera\" ligada.</b> Os motivos usados na ficha e no painel são os <b>tipos de espera</b> dele "
        . "(Configurar → Listas suspensas → Tipos de espera) e a espera é gravada por ele (motivo, data de retorno). O cadastro abaixo fica guardado, mas não é usado enquanto o moreticket estiver ativo.</div>";
}
if (!Pending::installed()) {
    echo "<div class='alert alert-warning'>As tabelas dos motivos ainda não existem: reinstale o plugin (Configurar → Plug-ins).</div>";
} else {
    echo "<div class='ch-reason-head'><span></span><span>Nome</span><span>Cor</span><span>Ícone</span><span>Ordem</span><span></span><span></span><span></span></div>";
    foreach (Pending::reasons(false) as $id => $r) {
        echo $reasonForm($r) . "<div class='ch-reason-meta'>" . ($used[$id] ?? 0) . ' uso(s)'
            . Menu::actionForm('reason_delete', ['id' => $id], "<button class='ch-link text-danger' type='submit'><i class='ti ti-trash'></i>" . (($used[$id] ?? 0) ? 'Desativar' : 'Excluir') . '</button>', 'd-inline', 'Excluir (ou desativar, se já usado) o motivo "' . $r['name'] . '"?') . '</div>';
    }
    echo "<div class='ch-dr-sec mt-3'>Novo motivo</div>" . $reasonForm(['name' => '', 'color' => '#f59e0b', 'icon' => 'ti-player-pause', 'rank' => (count(Pending::reasons(false)) + 1) * 10, 'is_active' => 1, 'require_text' => 0]);
}
echo '</div></div>';
echo '</div>';
Menu::footer();
