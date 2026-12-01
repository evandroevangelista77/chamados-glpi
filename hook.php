<?php

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Settings;

/**
 * Os chamados são lidos e gravados pelas classes do GLPI. Tabelas próprias só para os motivos de pendência
 * (glpi_plugin_chamados_pendingreasons) e os períodos em que cada chamado ficou pendente (glpi_plugin_chamados_pendings).
 */
function plugin_chamados_install(): bool
{
    global $DB;

    // assistente da Central de Ajuda: liga uma vez a orientação de uso da ficha ("O assistente conversa com");
    // depois o administrador decide (desmarcar lá fica valendo)
    try {
        if (class_exists(\GlpiPlugin\Ajuda\Settings::class) && \GlpiPlugin\Chamados\Settings::get('guide_assist_on') !== '1') {
            $keys = array_filter(array_map('trim', explode(',', \GlpiPlugin\Ajuda\Settings::get('assist_plugins'))));
            if (!in_array('chamados_guia', $keys, true)) {
                $keys[] = 'chamados_guia';
                \GlpiPlugin\Ajuda\Settings::set(['assist_plugins' => implode(',', $keys)]);
            }
            Config::setConfigurationValues(\GlpiPlugin\Chamados\Settings::CONTEXT, ['guide_assist_on' => '1']);
        }
    } catch (\Throwable $e) {
        // sem a Central de Ajuda, segue sem o assistente
    }

    // direito do plugin: administrador = tudo; demais perfis "central" = só leitura (usar o painel e a ficha)
    $all = READ | Access::CONFIGURE;
    if (!countElementsInTable(ProfileRight::getTable(), ['name' => Access::$rightname])) {
        ProfileRight::addProfileRights([Access::$rightname]);
        foreach ($DB->request(['FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'central']]) as $row) {
            $config = ProfileRight::getProfileRights($row['id'], ['config'])['config'] ?? 0;
            $DB->update(ProfileRight::getTable(), ['rights' => ($config & UPDATE) ? $all : READ], ['profiles_id' => $row['id'], 'name' => Access::$rightname]);
        }
    }
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $current = ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [Access::$rightname]);
        $_SESSION['glpiactiveprofile'][Access::$rightname] = (int) ($current[Access::$rightname] ?? 0);
    }
    Settings::init();
    GlpiPlugin\Chamados\Pending::install();
    GlpiPlugin\Chamados\Pending::migrate();
    return true;
}

function plugin_chamados_uninstall(): bool
{
    ProfileRight::deleteProfileRights([Access::$rightname]);
    Config::deleteConfigurationValues(Settings::CONTEXT);
    GlpiPlugin\Chamados\Pending::uninstall();
    unset($_SESSION['glpimenu']);
    return true;
}

/** Gancho de atualização/criação do chamado: abre ou encerra o período de pendência (qualquer tela, inclusive a nativa). */
function plugin_chamados_ticket_status(CommonDBTM $item): void
{
    try {
        if ($item instanceof Ticket && (!isset($item->updates) || in_array('status', (array) $item->updates, true))) {
            GlpiPlugin\Chamados\Pending::sync($item);
        }
    } catch (\Throwable $e) {
        // o histórico de pendência nunca pode impedir a gravação do chamado
    }
}

/** Chamado excluído de vez: some o histórico de pendências dele. */
function plugin_chamados_ticket_purge(CommonDBTM $item): void
{
    global $DB;
    try {
        if (GlpiPlugin\Chamados\Pending::installed()) {
            $DB->delete(GlpiPlugin\Chamados\Pending::T_PERIODS, ['tickets_id' => (int) $item->getID()]);
        }
    } catch (\Throwable $e) {
    }
}
