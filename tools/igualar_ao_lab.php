<?php

/**
 * Deixa a Central de Chamados deste GLPI com os mesmos ajustes do lab (lista, ficha e "novo chamado" abrem a Central).
 * Rode no servidor do GLPI de destino:  sudo -u www-data php plugins/chamados/tools/igualar_ao_lab.php
 */
require __DIR__ . '/cli.php';

use GlpiPlugin\Chamados\Settings;

Settings::set([
    'replace_list'  => '1',
    'replace_form'  => '1',
    'replace_new'   => '1',
    'native_banner' => '1',
    'default_group' => 'status',
    'pdf_attach'    => '0',
]);
\Config::setConfigurationValues(Settings::CONTEXT, ['guide_assist_on' => '1']);
foreach (Settings::all() as $k => $v) {
    if (!in_array($k, ['xf_groups', 'xf_summary'], true)) {
        echo $k, '=', $v, "\n";
    }
}
echo "Pronto. Saia e entre de novo no GLPI e abra Assistência → Chamados.\n";
