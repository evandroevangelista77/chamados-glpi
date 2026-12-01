<?php

namespace GlpiPlugin\Chamados;

use CommonDBTM;

/**
 * Base das classes do plugin com o direito "plugin_chamados".
 * O GLPI 12 exige propriedades tipadas e o GLPI 11 as declara sem tipo: a base é declarada de um
 * jeito em cada versão (o PHP não aceita subclasse que mude o tipo da propriedade).
 */
if (version_compare(GLPI_VERSION, '12.0.0-dev', '>=')) {
    abstract class Base extends CommonDBTM
    {
        public static string $rightname = 'plugin_chamados';
        public bool $dohistory = false;
    }
} else {
    abstract class Base extends CommonDBTM
    {
        public static $rightname = 'plugin_chamados';
        public $dohistory = false;
    }
}
