<?php

namespace GlpiPlugin\Chamados;

use Config;

/** Configuração do plugin (glpi_configs, contexto plugin:chamados). */
class Settings
{
    public const CONTEXT = 'plugin:chamados';

    public const DEFAULTS = [
        'replace_list'  => '1',   // Assistência → Chamados (lista nativa) abre o painel da Central
        'replace_form'  => '1',   // abrir um chamado (ticket.form.php?id=N) leva à ficha da Central
        'replace_new'   => '1',   // abrir chamado (ticket.form.php sem id) leva ao "Novo chamado" da Central
        'native_banner' => '1',   // faixa "Abrir na Central" no formulário nativo
        'default_group' => 'status',
        'pdf_attach'    => '0',   // ao baixar o PDF do atendimento no fechamento, anexá-lo também ao chamado
        'cols_default'  => '',    // colunas padrão do painel (quem ainda não escolheu): chaves de Columns separadas por vírgula; vazio = padrão do plugin
        // campos adicionais (plugin Fields) sem "header": grupos "Título: campo, campo" (nome do Fields ou rótulo), um por linha
        'xf_groups'     => "Atendimento: indisponibilidadefield, statusdoatendimentofield, primeirocontatofield, chamadoexternofield, datahoracherwellfield\n"
            . "Parceiro: datadeacionamentofield, aceitedoparceirofield, sparefield, responsvelfield\n"
            . "Equipamentos: equipamentosindisponveifield, retiradadeequipamentofield, coletadoequipamentofield, quantidaderetiradafield\n"
            . "Fechamento: chamadoimprodutivofield, motivofield, chamadounificadofield, nmerodochamadounificadofield, datahoraenvioratfield, militarresponsvelfield, observaefield, fechamentofield, fechadoporfield, anexofechamentonocherwellfield, liberadoparafechamentofield",
        // campos que aparecem no resumo do bloco recolhido (até 3)
        'xf_summary'    => 'statusdoatendimentofield, indisponibilidadefield, chamadoexternofield',
    ];

    private static ?array $cache = null;

    public static function init(): void
    {
        $cur = Config::getConfigurationValues(self::CONTEXT);
        $missing = array_diff_key(self::DEFAULTS, $cur);
        if ($missing) {
            Config::setConfigurationValues(self::CONTEXT, $missing);
        }
        self::$cache = null;
    }

    public static function all(): array
    {
        return self::$cache ??= Config::getConfigurationValues(self::CONTEXT) + self::DEFAULTS;
    }

    public static function get(string $key): string
    {
        return (string) (self::all()[$key] ?? '');
    }

    public static function set(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, array_intersect_key($values, self::DEFAULTS));
        self::$cache = null;
    }
}
