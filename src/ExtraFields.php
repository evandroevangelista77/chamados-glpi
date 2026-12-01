<?php

namespace GlpiPlugin\Chamados;

use Glpi\RichText\RichText;

/**
 * Campos adicionais do plugin "Fields" (Campos adicionais) ligados a Ticket, na ficha e no "Novo chamado".
 *
 * - Leitura: cada bloco (container) que a pessoa pode ver (direito do perfil no bloco + entidade do chamado),
 *   com os valores formatados por tipo (header vira subtítulo, dropdown com o nome, usuário com avatar...).
 * - Edição: o HTML dos campos é o do próprio Fields (PluginFieldsField::prepareHtmlFields) e a gravação passa por
 *   Ticket::update com c_id: os ganchos do Fields validam obrigatórios, direitos e gravam na tabela do bloco.
 * Sem o Fields instalado/ativo, tudo aqui devolve vazio e a ficha segue normal.
 */
class ExtraFields
{
    public static function available(): bool
    {
        return \Plugin::isPluginActive('fields') && class_exists('PluginFieldsContainer') && class_exists('PluginFieldsField') && class_exists('PluginFieldsProfile');
    }

    /** Blocos visíveis para o chamado: [['c' => linha do bloco, 'right' => int, 'fields' => [...], 'values' => linha|[]], ...]. */
    public static function blocks(\Ticket $ticket): array
    {
        global $DB;
        if (!self::available()) {
            return [];
        }
        try {
            $ids = \PluginFieldsContainer::findAllContainers('Ticket') ?: [];
        } catch (\Throwable $e) {
            return [];
        }
        $entity = (int) ($ticket->fields['entities_id'] ?? ($_SESSION['glpiactive_entity'] ?? 0));
        $profile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        $out = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_fields_containers', 'WHERE' => ['id' => $ids ?: [-1], 'is_active' => 1], 'ORDER' => 'id']) as $c) {
            $ents = (int) $c['is_recursive'] ? getSonsOf('glpi_entities', (int) $c['entities_id']) : [(int) $c['entities_id']];
            if (!in_array($entity, array_map('intval', $ents), true)) {
                continue;
            }
            $right = (int) \PluginFieldsProfile::getRightOnContainer($profile, (int) $c['id']);
            if ($right < READ) {
                continue;
            }
            $fields = [];
            foreach ($DB->request(['FROM' => 'glpi_plugin_fields_fields', 'WHERE' => ['plugin_fields_containers_id' => $c['id'], 'is_active' => 1], 'ORDER' => 'ranking']) as $f) {
                if (method_exists('PluginFieldsLabelTranslation', 'getLabelFor')) {
                    $f['label'] = \PluginFieldsLabelTranslation::getLabelFor($f);
                }
                $fields[(int) $f['id']] = $f;
            }
            if (!$fields) {
                continue;
            }
            $values = [];
            if (!$ticket->isNewItem()) {
                $class = \PluginFieldsContainer::getClassname('Ticket', $c['name']);
                $table = getTableForItemType($class);
                if ($DB->tableExists($table)) {
                    $values = $DB->request(['FROM' => $table, 'WHERE' => ['items_id' => $ticket->getID(), 'itemtype' => 'Ticket', 'plugin_fields_containers_id' => $c['id']], 'LIMIT' => 1])->current() ?: [];
                }
            }
            $out[] = ['c' => $c, 'right' => $right, 'fields' => $fields, 'values' => $values];
        }
        return $out;
    }

    /** Valor de um campo já formatado em HTML seguro ('' quando vazio). */
    public static function value(array $f, array $row): string
    {
        $name = (string) $f['name'];
        $type = (string) $f['type'];
        $e = fn ($v) => Ui::e($v);
        if ($type === 'dropdown') {
            $raw = $row['plugin_fields_' . $name . 'dropdowns_id'] ?? null;
            $ids = (int) $f['multiple'] ? (json_decode((string) $raw, true) ?: []) : [(int) $raw];
            $names = array_filter(array_map(fn ($id) => (int) $id ? (string) \Dropdown::getDropdownName('glpi_plugin_fields_' . $name . 'dropdowns', (int) $id) : '', $ids));
            return implode('', array_map(fn ($n) => "<span class='ch-xf-tag'>" . $e($n) . '</span>', $names));
        }
        if (str_starts_with($type, 'dropdown-')) {
            $itemtype = substr($type, 9);
            $raw = $row[$name] ?? null;
            $ids = (int) $f['multiple'] ? (json_decode((string) $raw, true) ?: []) : [(int) $raw];
            $html = '';
            foreach (array_filter(array_map('intval', $ids)) as $id) {
                if ($itemtype === 'User') {
                    $n = Tickets::userName($id);
                    $html .= "<span class='ch-xf-user'>" . Ui::avatar($n) . '<span>' . $e($n) . '</span></span>';
                } elseif (class_exists($itemtype) && is_subclass_of($itemtype, 'CommonDBTM')) {
                    $html .= "<span class='ch-xf-tag'>" . $e(\Dropdown::getDropdownName($itemtype::getTable(), $id)) . '</span>';
                }
            }
            return $html;
        }
        if ($type === 'glpi_item') {
            $it = (string) ($row['itemtype_' . $name] ?? '');
            $iid = (int) ($row['items_id_' . $name] ?? 0);
            if ($it !== '' && $iid && ($obj = getItemForItemtype($it)) && $obj->getFromDB($iid)) {
                return ($obj->can($iid, READ) ? "<a href='" . $e($obj->getLinkURL()) . "'>" . $e($obj->getName()) . '</a>' : $e($obj->getName())) . " <small class='text-secondary'>(" . $e($obj::getTypeName(1)) . ')</small>';
            }
            return '';
        }
        $v = $row[$name] ?? null;
        if ($v === null || $v === '') {
            return '';
        }
        return match ($type) {
            'yesno' => (int) $v ? "<span class='ch-pill' style='--c:#22c55e'><i class='ti ti-check'></i>Sim</span>" : "<span class='ch-pill' style='--c:#94a3b8'><i class='ti ti-x'></i>Não</span>",
            'date' => $e(date('d/m/Y', strtotime((string) $v))),
            'datetime' => $e(date('d/m/Y H:i', strtotime((string) $v))),
            'number' => $e(is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',') : $v),
            'url' => preg_match('#^https?://#i', (string) $v) ? "<a href='" . $e($v) . "' target='_blank' rel='noopener noreferrer'>" . $e($v) . " <i class='ti ti-external-link'></i></a>" : $e($v),
            'richtext' => "<div class='ch-rich'>" . RichText::getSafeHtml((string) $v) . '</div>',
            'textarea' => nl2br($e($v)),
            default => $e($v),
        };
    }

    /**
     * Campos de todos os blocos de chamado que o perfil pode ver (para as colunas do painel e as exportações):
     * id => linha do campo + 'container' (rótulo do bloco), 'c' (linha do bloco). Cabeçalhos ficam de fora.
     */
    public static function listFields(): array
    {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        if (!self::available()) {
            return $cache;
        }
        try {
            $ids = \PluginFieldsContainer::findAllContainers('Ticket') ?: [];
        } catch (\Throwable $e) {
            return $cache;
        }
        $profile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        foreach ($DB->request(['FROM' => 'glpi_plugin_fields_containers', 'WHERE' => ['id' => $ids ?: [-1], 'is_active' => 1], 'ORDER' => 'id']) as $c) {
            if ((int) \PluginFieldsProfile::getRightOnContainer($profile, (int) $c['id']) < READ) {
                continue;
            }
            foreach ($DB->request(['FROM' => 'glpi_plugin_fields_fields', 'WHERE' => ['plugin_fields_containers_id' => $c['id'], 'is_active' => 1, 'NOT' => ['type' => 'header']], 'ORDER' => 'ranking']) as $f) {
                if (method_exists('PluginFieldsLabelTranslation', 'getLabelFor')) {
                    $f['label'] = \PluginFieldsLabelTranslation::getLabelFor($f);
                }
                $f['container'] = (string) $c['label'];
                $f['c'] = $c;
                $cache[(int) $f['id']] = $f;
            }
        }
        return $cache;
    }

    /**
     * Valores formatados (HTML seguro) dos campos pedidos para vários chamados: [chamado => [campo => html]].
     * Respeita a entidade do bloco (chamado de entidade fora do bloco fica sem valor).
     */
    public static function listValues(array $rows, array $fieldIds): array
    {
        global $DB;
        $all = self::listFields();
        $byContainer = [];
        foreach ($fieldIds as $fid) {
            if (isset($all[$fid])) {
                $byContainer[(int) $all[$fid]['plugin_fields_containers_id']][] = $all[$fid];
            }
        }
        $out = [];
        $ids = array_map('intval', array_keys($rows));
        foreach ($byContainer as $cid => $fields) {
            $c = $fields[0]['c'];
            $class = \PluginFieldsContainer::getClassname('Ticket', $c['name']);
            $table = getTableForItemType($class);
            if (!$ids || !$DB->tableExists($table)) {
                continue;
            }
            $ents = array_map('intval', (int) $c['is_recursive'] ? getSonsOf('glpi_entities', (int) $c['entities_id']) : [(int) $c['entities_id']]);
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($DB->request(['FROM' => $table, 'WHERE' => ['items_id' => $chunk, 'itemtype' => 'Ticket', 'plugin_fields_containers_id' => $cid]]) as $v) {
                    $tid = (int) $v['items_id'];
                    if (!in_array((int) ($rows[$tid]['entities_id'] ?? -1), $ents, true)) {
                        continue;
                    }
                    foreach ($fields as $f) {
                        $html = self::value($f, $v);
                        if ($html !== '') {
                            $out[$tid][(int) $f['id']] = $html;
                        }
                    }
                }
            }
        }
        return $out;
    }

    /** Grupos configurados (Configuração → Campos adicionais): [[título, [nome ou rótulo, ...]], ...]. */
    public static function configGroups(): array
    {
        $out = [];
        foreach (preg_split('/\R/', Settings::get('xf_groups')) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$title, $list] = array_map('trim', explode(':', $line, 2));
            $names = array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', $list))));
            if ($title !== '' && $names) {
                $out[] = [$title, $names];
            }
        }
        return $out;
    }

    /** Campo casa com um nome/rótulo da configuração? (aceita o nome do Fields, com ou sem prefixo, ou o rótulo) */
    private static function matches(array $f, string $key): bool
    {
        $name = mb_strtolower((string) $f['name']);
        return $key === $name || $key === mb_strtolower(trim((string) $f['label'])) || $key === 'plugin_fields_' . $name . 'dropdowns_id';
    }

    /**
     * Seções de um bloco: pelos "header" do Fields; sem header, pelos grupos configurados; sem nada, uma seção só.
     * @return array [[título|'', [campo, ...]], ...]
     */
    public static function sections(array $fields): array
    {
        $sections = [];
        $hasHeader = (bool) array_filter($fields, fn ($f) => $f['type'] === 'header');
        if ($hasHeader) {
            $cur = ['', []];
            foreach ($fields as $f) {
                if ($f['type'] === 'header') {
                    if ($cur[1]) {
                        $sections[] = $cur;
                    }
                    $cur = [(string) $f['label'], []];
                } else {
                    $cur[1][] = $f;
                }
            }
            if ($cur[1]) {
                $sections[] = $cur;
            }
            return $sections;
        }
        $left = $fields;
        foreach (self::configGroups() as [$title, $keys]) {
            $in = [];
            foreach ($keys as $k) {
                foreach ($left as $fid => $f) {
                    if (self::matches($f, $k)) {
                        $in[] = $f;
                        unset($left[$fid]);
                    }
                }
            }
            if ($in) {
                $sections[] = [$title, $in];
            }
        }
        if ($left) {
            $sections[] = [$sections ? 'Outros' : '', array_values($left)];
        }
        return $sections;
    }

    /** Resumo de uma linha: os campos configurados em "resumo" (ou status/sim-não/listas preenchidos), até 3. */
    public static function summary(array $blocks): string
    {
        $pick = array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', Settings::get('xf_summary')))));
        $cands = [];
        foreach ($blocks as $b) {
            foreach ($b['fields'] as $f) {
                if ($f['type'] === 'header' || ($v = self::value($f, $b['values'])) === '') {
                    continue;
                }
                $rank = 9;
                foreach ($pick as $i => $k) {
                    if (self::matches($f, $k)) {
                        $rank = $i;
                    }
                }
                if ($rank === 9) {
                    $rank = stripos((string) $f['label'], 'status') !== false ? 5 : (in_array($f['type'], ['yesno', 'dropdown'], true) || str_starts_with((string) $f['type'], 'dropdown-') ? 6 : 99);
                }
                if ($rank < 99) {
                    $cands[] = [$rank, (int) $f['ranking'], "<span class='ch-xf-sum'><span>" . Ui::e($f['label']) . ':</span> ' . strip_tags(preg_replace('#<span class=.ch-av[^>]*>.*?</span>#s', '', $v), '<i>') . '</span>'];
                }
            }
        }
        usort($cands, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return implode("<span class='ch-xf-dot'>·</span>", array_column(array_slice($cands, 0, 3), 2));
    }

    /**
     * Campos adicionais na ficha: um bloco recolhido com resumo; aberto, as seções em grade compacta.
     * A edição (editor do próprio Fields) vai para painéis laterais.
     * @return array [html, [[id do painel, título, html do formulário], ...]]
     */
    public static function render(\Ticket $ticket, bool $canUpdateTicket): array
    {
        $blocks = self::blocks($ticket);
        if (!$blocks) {
            return ['', []];
        }
        $id = (int) $ticket->getID();
        $filled = 0;
        $total = 0;
        $inner = '';
        $sheets = [];
        foreach ($blocks as $b) {
            $cid = (int) $b['c']['id'];
            $body = '';
            foreach (self::sections($b['fields']) as [$title, $fields]) {
                $body .= ($title !== '' ? "<div class='ch-xf-h'>" . Ui::e($title) . '</div>' : '') . "<div class='ch-xf-grid'>";
                foreach ($fields as $f) {
                    $total++;
                    $v = self::value($f, $b['values']);
                    $filled += $v !== '' ? 1 : 0;
                    $wide = in_array($f['type'], ['textarea', 'richtext'], true) && $v !== '' ? ' wide' : '';
                    $body .= "<div class='ch-xf" . ($v === '' ? ' ch-xf-empty' : '') . "$wide'><span>" . Ui::e($f['label']) . ((int) $f['mandatory'] ? " <b class='text-danger' title='Obrigatório'>*</b>" : '') . '</span>'
                        . ($v !== '' ? "<div>$v</div>" : "<div>—</div>") . '</div>';
                }
                $body .= '</div>';
            }
            $edit = '';
            if ($canUpdateTicket && $b['right'] > READ) {
                try {
                    $fieldsHtml = (string) \PluginFieldsField::prepareHtmlFields($b['fields'], $ticket, true, true);
                } catch (\Throwable $e) {
                    $fieldsHtml = '';
                }
                if ($fieldsHtml !== '') {
                    $sid = 'ch-xf-' . $cid;
                    $sheets[] = [$sid, $b['c']['label'], "<form method='post' action='" . Ui::e(Menu::url('/front/action.php')) . "' class='ch-xf-form'>" . Menu::csrf()
                        . "<input type='hidden' name='do' value='xfields'><input type='hidden' name='tickets_id' value='$id'><input type='hidden' name='c_id' value='$cid'>"
                        . $fieldsHtml . "<div class='ch-sheet-foot'><button class='btn btn-primary ms-auto' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>"
                        . \Html::closeForm(false)];
                    $edit = "<button type='button' class='ch-link' data-ch-sheet='$sid'><i class='ti ti-pencil'></i>Editar</button>";
                }
            }
            $inner .= "<div class='ch-xf-card' data-ch-xf='$cid'>" . (count($blocks) > 1 || $edit !== '' ? "<div class='ch-xf-block'><b>" . Ui::e($b['c']['label']) . "</b>$edit</div>" : '') . "$body</div>";
        }
        $sum = self::summary($blocks);
        $html = "<details class='ch-xf-wrap'><summary><span class='ch-xf-title'><i class='ti ti-list-details'></i>Campos adicionais</span>"
            . "<span class='ch-xf-sumline'>" . ($sum !== '' ? $sum : 'nenhum campo preenchido') . "</span><span class='ch-xf-count'>$filled/$total</span><i class='ti ti-chevron-down ch-xf-chev'></i></summary>"
            . "<div class='ch-xf-inner'>$inner</div></details>";
        return [$html, $sheets];
    }

    /** Nomes que os campos do Fields usam no POST (para repassar ao Ticket::add do "Novo chamado"). */
    public static function inputKeys(array $blocks): array
    {
        $keys = [];
        foreach ($blocks as $b) {
            foreach ($b['fields'] as $f) {
                $n = (string) $f['name'];
                array_push($keys, $n, 'plugin_fields_' . $n . 'dropdowns_id', 'itemtype_' . $n, 'items_id_' . $n);
            }
        }
        return array_unique($keys);
    }

    /** HTML de edição dos blocos para o "Novo chamado" (só blocos em que a pessoa pode escrever). */
    public static function newTicketHtml(): string
    {
        $html = '';
        $ticket = new \Ticket();
        $ticket->getEmpty();
        foreach (self::blocks($ticket) as $b) {
            if ($b['right'] <= READ) {
                continue;
            }
            try {
                $f = (string) \PluginFieldsField::prepareHtmlFields($b['fields'], $ticket, true, true);
            } catch (\Throwable $e) {
                $f = '';
            }
            if ($f !== '') {
                $html .= "<div class='ch-xf-new'><div class='ch-xf-h'>" . Ui::e($b['c']['label']) . "</div>$f</div>";
            }
        }
        return $html;
    }
}
