<?php

namespace GlpiPlugin\Chamados;

/**
 * Orientação de uso da ficha do chamado: onde fica cada coisa e o que fazer quando algo dá errado.
 *
 * Cada assunto tem o texto (com os dados reais do chamado aberto, quando há um) e os passos de "Mostrar na tela":
 * o seletor do elemento na ficha, o balão explicando e, se preciso, o que abrir antes (a caixa de resposta, uma aba,
 * o menu "⋯"). Serve a três lugares:
 *  - o assistente da Central de Ajuda (gancho ajuda_assist, sem depender dela): "onde está o anexo?" responde e
 *    oferece "Mostrar na tela";
 *  - o botão "Ajuda" da ficha (gaveta com todos os assuntos e busca);
 *  - o endereço ficha.php?id=N#guia=<assunto> (abre a ficha já mostrando o lugar).
 */
class Guide
{
    public const GROUPS = [
        'achar' => ['Encontrar na ficha', 'ti-search'],
        'responder' => ['Responder e anexar', 'ti-message-circle'],
        'status' => ['Status, pendência e SLA', 'ti-alarm'],
        'editar' => ['Pessoas, classificação e campos', 'ti-adjustments'],
        'encerrar' => ['Solucionar, fechar e reabrir', 'ti-circle-check'],
        'erros' => ['Quando algo não funciona', 'ti-alert-triangle'],
        'painel' => ['Lista de chamados', 'ti-layout-list'],
    ];

    /**
     * Assuntos: chave => [grupo, título, palavras (frases que a pessoa usaria), texto, passos [[seletor, balão, preparo]]].
     * Preparo: reply | reply:task | reply:solution | menu | '' . No texto: {status} {sla} {anexos} {tecnico} {pendencia} {upload}.
     */
    public static function topics(): array
    {
        return [
            // ---------------------------------------------------------------- encontrar
            'anexos' => ['achar', 'Onde estão os anexos do chamado', ['anexo', 'anexos', 'arquivo', 'arquivos', 'documento', 'documentos', 'print', 'foto', 'imagem', 'onde vejo o anexo', 'ver o anexo', 'abrir o anexo', 'achar o anexo', 'localizar o anexo', 'cade o anexo', 'nao acho o anexo', 'nao encontro o anexo', 'sumiu o anexo'],
                "Todos os anexos do chamado ficam juntos na faixa \"Anexos do chamado\", logo abaixo da descrição. {anexos}\n\n"
                . "• No topo da ficha, o atalho \"N anexos\" leva direto até eles.\n• Cada arquivo mostra de onde veio (na abertura, num acompanhamento, numa tarefa).\n"
                . "• Clique na imagem para ampliar; em \"Ver\" para abrir PDF, planilha, Word, PowerPoint, texto, e-mail ou ZIP sem baixar; no ícone de seta para baixar.\n"
                . "• Na linha do tempo, cada resposta também mostra os anexos dela.",
                [['.ch-head-att', 'Este atalho mostra quantos anexos o chamado tem e leva até eles.', ''], ['#ch-anexos', 'Aqui ficam todos os anexos. Clique numa imagem para ampliar ou em "Ver" para abrir o arquivo.', '']]],
            'status_onde' => ['achar', 'Onde vejo o status do chamado', ['status', 'situacao', 'estado do chamado', 'em que pe', 'andamento', 'onde vejo o status', 'qual o status'],
                "O status fica no topo da ficha, logo abaixo do título: {status}.\n\nNovo = ninguém começou · Em atendimento = um técnico está trabalhando · Planejado = há tarefa agendada · Pendente = aguardando algo (o motivo aparece ao lado) · Solucionado = solução enviada, aguardando o requerente · Fechado = encerrado.",
                [['.ch-head-meta .ch-pill-status', 'Este é o status atual do chamado.', '']]],
            'sla_onde' => ['achar', 'Onde vejo o prazo (SLA)', ['sla', 'prazo', 'vence', 'vencimento', 'tempo para resolver', 'quando vence', 'prazo de solucao', 'onde vejo o sla', 'horas uteis'],
                "O prazo de solução fica no topo da ficha, ao lado do técnico: {sla}.\n\nClique nele para ver os detalhes: prazo de atendimento e de solução, o calendário (horas úteis) e quanto do prazo já foi usado. Fica laranja quando passa de 75% e vermelho quando estoura.",
                [['.ch-head-due', 'Prazo de solução. Clique para ver os detalhes do SLA.', '']]],
            'tecnico_onde' => ['achar', 'Quem está atendendo o chamado', ['quem esta atendendo', 'tecnico', 'responsavel', 'quem assumiu', 'atribuido', 'atribuir'],
                "O técnico fica no topo da ficha: {tecnico}.\n\nPara ver todos (técnicos, grupos, requerentes e observadores) abra o cartão \"Equipe\", à esquerda.",
                [['.ch-head-who', 'Técnico responsável pelo chamado.', ''], ['#ch-card-team', 'Aqui estão o responsável, o grupo e os observadores do chamado.', '']]],
            'linha_tempo' => ['achar', 'Histórico: o que já foi feito', ['historico', 'linha do tempo', 'o que foi feito', 'quem fez', 'acompanhamentos anteriores', 'respostas anteriores', 'mudancas'],
                "A linha do tempo mostra tudo o que aconteceu, do mais recente ao mais antigo: acompanhamentos, tarefas, soluções, anexos e mudanças de status e de técnico. Use os botões acima dela para filtrar (só acompanhamentos, só tarefas...).",
                [['.ch-tl-head', 'Linha do tempo e os filtros.', '']]],
            'avisos' => ['achar', 'O que são os avisos (sininho)', ['aviso', 'avisos', 'sininho', 'sino', 'alerta'],
                "O botão \"N avisos\" no topo junta o que pede atenção: ninguém respondeu ainda, ninguém assumiu, sem categoria, outros chamados abertos do mesmo requerente, prazo perto de estourar. Clique para ver a lista e resolver cada um.",
                [['[data-drawer="avisos"]', 'Clique para ver os avisos deste chamado.', '']]],
            'detalhes' => ['achar', 'Categoria, prioridade, origem e outros dados', ['categoria', 'prioridade', 'urgencia', 'impacto', 'origem', 'tipo', 'entidade', 'detalhes', 'localizacao'],
                "Ficam no cartão \"Propriedades\", à esquerda da linha do tempo: requerente, categoria, prioridade, origem, tipo, entidade e mais. Para mudar, clique em \"Editar\" no próprio cartão.",
                [['#ch-card-props', 'Cartão Propriedades: categoria, prioridade, origem...', '']]],
            'outros_chamados' => ['achar', 'Outros chamados do mesmo requerente', ['outros chamados', 'chamados do cliente', 'chamados do requerente', 'historico do cliente', 'ja abriu antes'],
                "No menu \"⋯\" (canto superior direito), \"Outros chamados do requerente\" lista os chamados da mesma pessoa. Útil para achar repetições ou um chamado que já trata do mesmo problema.",
                [['.ch-head-actions [data-bs-toggle="dropdown"]', 'Abra este menu e escolha "Outros chamados do requerente".', '']]],
            'pdf' => ['achar', 'PDF / relatório do atendimento', ['pdf', 'relatorio do atendimento', 'imprimir', 'gerar pdf', 'mandar para o cliente'],
                "No menu \"⋯\", \"Gerar PDF do chamado\" baixa o relatório do atendimento (capa, resumo, linha do tempo sem itens privados). Ao solucionar, a ficha oferece o PDF na hora.",
                [['.ch-head-actions [data-bs-toggle="dropdown"]', 'Abra este menu e escolha "Gerar PDF do chamado".', '']]],

            // ---------------------------------------------------------------- responder e anexar
            'responder' => ['responder', 'Como responder ao requerente', ['responder', 'resposta', 'acompanhamento', 'escrever', 'retorno', 'falar com o cliente', 'mandar mensagem', 'como respondo'],
                "Use a caixa \"Escreva um acompanhamento…\", logo abaixo da descrição:\n1. Clique nela (ela se abre).\n2. Deixe \"Acompanhamento\" marcado (o requerente vê).\n3. Escreva, ou use uma das \"Respostas rápidas\".\n4. Clique em \"Enviar\" (ou Ctrl+Enter).",
                [['#ch-reply', 'Escreva aqui a resposta. "Acompanhamento" é o que o requerente vê.', 'reply'], ['.ch-reply-send', 'Depois de escrever, clique em Enviar (ou Ctrl+Enter).', 'reply']]],
            'anexar' => ['responder', 'Como anexar um arquivo ou print', ['anexar', 'como anexo', 'anexo um print', 'anexo um arquivo', 'anexo uma imagem', 'mandar um arquivo', 'enviar um arquivo', 'arquivo para o cliente', 'mandar um print', 'enviar print', 'enviar arquivo', 'mandar arquivo', 'mandar print', 'colar imagem', 'colar print', 'subir arquivo', 'upload', 'incluir anexo', 'adicionar anexo', 'juntar arquivo'],
                "Na caixa de resposta há o campo de anexos (clipe):\n• clique em \"Escolher arquivos\", ou\n• arraste o arquivo para cima da caixa, ou\n• copie um print e cole (Ctrl+V) dentro do texto.\n\nO arquivo aparece na lista; depois clique em \"Enviar\". Só com anexo (sem texto) também vale: grava \"Segue anexo.\". {upload}",
                [['.ch-reply-files', 'Escolha, arraste ou cole o arquivo aqui. Depois clique em Enviar.', 'reply']]],
            'privado' => ['responder', 'Resposta privada (só a equipe vê)', ['privado', 'privada', 'so a equipe', 'interno', 'cliente ve', 'requerente ve', 'esconder do cliente'],
                "Marque \"Privado (só a equipe vê)\" antes de enviar. O requerente não vê acompanhamentos e tarefas privados, e eles não entram no PDF do atendimento. Tarefas são sempre internas.",
                [['.ch-reply input[name="is_private"]', 'Marque para que só a equipe veja.', 'reply']]],
            'tarefa' => ['responder', 'Registrar tarefa e tempo gasto', ['tarefa', 'tempo gasto', 'horas', 'duracao', 'registrar trabalho', 'apontar tempo', 'quanto tempo levou'],
                "Na caixa de resposta, troque para \"Tarefa\": descreva o que foi feito, escolha a duração e se está \"Feita\" ou \"A fazer\". O tempo soma no chamado e nos relatórios.",
                [['label[for="ch-do-task"]', 'Clique em "Tarefa" para registrar o que foi feito e o tempo.', 'reply:task']]],
            'respostas_rapidas' => ['responder', 'Respostas rápidas (modelos)', ['resposta pronta', 'respostas rapidas', 'modelo de resposta', 'texto pronto', 'template'],
                "Acima do texto ficam as \"Respostas rápidas\": clique numa e o texto entra na caixa, já com o primeiro nome do requerente. Os modelos cadastrados no GLPI (acompanhamento, tarefa e solução) aparecem com um ícone de modelo.",
                [['.ch-quick', 'Clique numa resposta rápida para usar o texto.', 'reply']]],

            // ---------------------------------------------------------------- status, pendência, SLA
            'pendente' => ['status', 'Pôr em pendente (aguardando algo)', ['pendente', 'pendencia', 'aguardando', 'aguardar', 'esperando', 'fornecedor', 'aguardando retorno', 'parar o sla', 'pausar'],
                "Dois jeitos:\n• Ao responder: em \"Depois de enviar\", escolha \"Aguardar: <motivo>\" (o chamado fica pendente e o texto vale como justificativa).\n• Pelo menu \"⋯\" → \"Pôr em pendente\": escolha o motivo, escreva a justificativa e, se pedir, a data de retorno.\n\nEnquanto pendente, o prazo (SLA) fica parado. {pendencia}",
                [['.ch-reply select[name="then_pending"]', 'Escolha aqui um motivo para o chamado ficar pendente depois de enviar.', 'reply'], ['.ch-head-actions [data-bs-toggle="dropdown"]', 'Ou abra este menu e escolha "Pôr em pendente".', '']]],
            'retomar' => ['status', 'Tirar de pendente (retomar)', ['retomar', 'tirar de pendente', 'sair de pendente', 'voltar ao atendimento', 'reativar'],
                "Quando o retorno chega, responda o chamado normalmente: com o chamado pendente, a ficha oferece retomar o atendimento. Também dá para clicar no status \"Pendente · motivo\" no topo e trocar o motivo ou retomar.",
                [['.ch-head-meta .ch-pill-status', 'Clique no status para trocar o motivo ou retomar.', '']]],
            'sla_estourado' => ['status', 'O prazo (SLA) estourou ou está perto', ['sla estourou', 'sla estourado', 'atrasado', 'vencido', 'prazo vermelho', 'passou do prazo', 'vai estourar', 'perto de vencer'],
                "Situação deste chamado: {sla}.\n\nO que fazer: responda o requerente dizendo o que falta; se depender de terceiros, ponha em pendente com o motivo (o prazo para de contar); se não for com você, peça para reatribuir (aba Pessoas). Chamados atrasados aparecem no painel em \"Atrasados (SLA)\" e podem ser escalonados.",
                [['.ch-head-due', 'Prazo deste chamado. Clique para ver os detalhes.', '']]],
            'sla_parado' => ['status', 'Por que o prazo não anda / horas úteis', ['sla parado', 'prazo parado', 'nao conta', 'horas uteis', 'fora do expediente', 'calendario', 'fim de semana', 'feriado'],
                "O prazo conta em horas úteis do calendário do SLA (dias e horários de trabalho, sem feriados). Fora do expediente e enquanto o chamado está Pendente, ele não anda. Clique no prazo para ver o calendário e quanto já foi usado.",
                [['.ch-head-due', 'Clique para ver o calendário e o quanto do prazo foi usado.', '']]],
            'status_significado' => ['status', 'O que significa cada status', ['o que significa', 'o que e pendente', 'o que e planejado', 'diferenca entre solucionado e fechado', 'significado do status', 'solucionado ou fechado'],
                "Novo: ninguém começou.\nEm atendimento: há técnico trabalhando.\nPlanejado: tem tarefa agendada.\nPendente: aguardando algo (motivo e retorno previsto ao lado); o SLA para.\nSolucionado: a solução foi enviada e o requerente pode aprovar ou recusar.\nFechado: encerrado de vez (não aceita resposta; abra outro chamado se precisar).",
                [['.ch-head-meta .ch-pill-status', 'Status atual deste chamado.', '']]],

            // ---------------------------------------------------------------- editar
            'categoria' => ['editar', 'Mudar categoria, prioridade ou tipo', ['mudar categoria', 'trocar categoria', 'categoria errada', 'mudar prioridade', 'aumentar prioridade', 'mudar urgencia', 'mudar tipo', 'incidente ou requisicao', 'reclassificar'],
                "Aba \"Detalhes\" → \"Editar\": troque tipo, categoria, urgência e impacto (a prioridade se ajusta sozinha pela matriz do GLPI). Ao salvar, o GLPI reaplica as regras e o SLA da nova categoria.",
                [['#ch-card-props', 'No cartão Propriedades, clique em "Editar".', '']]],
            'pessoas' => ['editar', 'Adicionar observador, trocar técnico ou grupo', ['observador', 'adicionar pessoa', 'incluir pessoa', 'trocar tecnico', 'mudar tecnico', 'reatribuir', 'transferir', 'grupo', 'acompanhar', 'copia', 'requerente errado'],
                "Aba \"Pessoas\" → \"Editar\": retire alguém com o × ao lado do nome ou adicione requerente, observador, técnico ou grupo. Para só acompanhar o chamado, use \"Acompanhar\" (você entra como observador).",
                [['#ch-card-team', 'No cartão Equipe, clique em "Atribuir" para incluir ou trocar responsável, grupo e observadores.', '']]],
            'itens' => ['editar', 'Vincular computador, equipamento ou outro item', ['vincular', 'computador', 'equipamento', 'item', 'ativo', 'maquina', 'notebook', 'impressora vinculada'],
                "Aba \"Itens\" → \"Editar\": escolha o tipo (computador, impressora...), busque pelo nome ou número e clique em \"Vincular\". Ali também dá para anexar documentos direto ao chamado.",
                [['#ch-card-items', 'Cartão Itens vinculados: equipamentos e documentos do chamado.', '']]],
            'campos' => ['editar', 'Campos adicionais (Fields)', ['campos adicionais', 'campo adicional', 'fields', 'campo obrigatorio', 'parceiro', 'spare', 'rat', 'indisponibilidade'],
                "Os campos adicionais ficam no cartão \"Campos adicionais\". Clique em \"Editar\" no bloco para preencher. Campos com * são obrigatórios: sem eles o GLPI não deixa salvar.",
                [['#ch-card-xf', 'Cartão Campos adicionais do chamado.', '']]],
            'titulo' => ['editar', 'Editar título, descrição ou prazos', ['editar titulo', 'mudar titulo', 'editar descricao', 'corrigir descricao', 'mudar prazo', 'alterar prazo', 'data de vencimento'],
                "Menu \"⋯\" → \"Editar título, descrição e prazos\". Grava pelo GLPI: regras, SLA, notificações e histórico continuam valendo.",
                [['.ch-head-actions [data-bs-toggle="dropdown"]', 'Abra este menu e escolha "Editar título, descrição e prazos".', '']]],
            'assumir' => ['editar', 'Assumir o chamado', ['assumir', 'pegar o chamado', 'atender o chamado', 'ficar com o chamado', 'me atribuir'],
                "Clique em \"Assumir\" no topo: você vira o técnico e o chamado passa para Em atendimento.",
                [['.ch-head-actions', 'O botão "Assumir" fica aqui.', '']]],

            // ---------------------------------------------------------------- encerrar
            'solucionar' => ['encerrar', 'Solucionar o chamado', ['solucionar', 'solucao', 'resolver', 'encerrar', 'finalizar', 'concluir', 'terminar o chamado', 'dar baixa'],
                "Clique em \"Solucionar\" no topo (ou troque a caixa de resposta para \"Solução\"), descreva a solução e envie. O chamado vai para Solucionado e o requerente pode aprovar ou recusar. Em seguida a ficha oferece o PDF do atendimento.",
                [['[data-ch-solve]', 'Clique em "Solucionar".', ''], ['label[for="ch-do-solution"]', 'Ou escolha "Solução" na caixa de resposta.', 'reply:solution']]],
            'fechar' => ['encerrar', 'Fechar de vez', ['fechar', 'fechado', 'encerrado', 'arquivar'],
                "Depois de Solucionado, o chamado fecha quando o requerente aprova a solução ou, sem resposta, sozinho depois do prazo configurado no GLPI. Chamado Fechado não aceita mais resposta.",
                [['.ch-head-meta .ch-pill-status', 'Status atual.', '']]],
            'reabrir' => ['encerrar', 'Reabrir ou solução recusada', ['reabrir', 'reabertura', 'voltar a abrir', 'solucao recusada', 'recusou a solucao', 'nao resolveu', 'voltou a acontecer'],
                "Solucionado: se o requerente recusar a solução ou alguém responder, o chamado volta para Em atendimento.\nFechado: não reabre; abra um chamado novo e cite o número antigo (use \"Outros chamados do requerente\" no menu \"⋯\" para achá-lo).",
                [['.ch-head-meta .ch-pill-status', 'Status atual deste chamado.', '']]],

            // ---------------------------------------------------------------- erros
            'erro_enviar' => ['erros', 'Não consigo enviar a resposta', ['nao consigo enviar', 'nao envia', 'botao enviar', 'nao grava', 'nao salva', 'erro ao enviar', 'enviar nao funciona', 'resposta nao vai'],
                "Confira:\n• O texto está vazio? Escreva algo ou anexe um arquivo.\n• O anexo ainda está subindo? Espere a barra terminar.\n• O chamado está Fechado? Fechado não aceita resposta.\n• Para Tarefa e Solução o chamado precisa estar aberto e você precisa da permissão.\n• Apareceu uma mensagem vermelha no topo? Ela diz o motivo (por exemplo, campo obrigatório).",
                [['#ch-reply', 'A caixa de resposta: texto ou anexo, e depois Enviar.', 'reply']]],
            'erro_anexo' => ['erros', 'O anexo não sobe ou não abre', ['anexo nao sobe', 'nao consigo anexar', 'arquivo grande', 'tipo de arquivo', 'nao permitido', 'anexo nao abre', 'nao consigo abrir o anexo', 'arquivo corrompido', 'erro no anexo', 'nao aparece o anexo'],
                "Não sobe: {upload} Arquivos .exe e outros tipos bloqueados no GLPI não são aceitos; compacte em ZIP se precisar.\n"
                . "Não abre: imagem e PDF abrem na própria ficha; planilha, Word, PowerPoint, texto, e-mail e ZIP abrem em \"Ver\" (mostram o conteúdo); outros formatos só baixam. Arquivo com senha também só baixa.\n"
                . "Não aparece: anexo de acompanhamento privado só a equipe vê.",
                [['#ch-anexos', 'Anexos do chamado: "Ver" abre, a seta baixa.', ''], ['.ch-reply-files', 'Para anexar, use este campo e depois Enviar.', 'reply']]],
            'erro_assumir' => ['erros', 'Não consigo assumir / botão não aparece', ['nao consigo assumir', 'nao aparece assumir', 'botao assumir sumiu', 'sem botao assumir'],
                "O botão \"Assumir\" some quando você já é o técnico, quando o chamado está Solucionado ou Fechado, ou quando o seu perfil não pode se atribuir chamados. Peça ao responsável pelo grupo para atribuir pela aba Pessoas.",
                [['.ch-head-actions', 'Botões de ação do chamado.', '']]],
            'erro_solucionar' => ['erros', 'Não consigo solucionar', ['nao consigo solucionar', 'solucionar nao aparece', 'nao deixa solucionar', 'erro ao solucionar'],
                "Solucionar exige o chamado aberto e a permissão de solucionar no seu perfil. Também pode faltar algo obrigatório do modelo de chamado ou dos campos adicionais: a mensagem vermelha diz o quê.",
                [['[data-ch-solve]', 'Botão Solucionar.', '']]],
            'erro_permissao' => ['erros', 'Sem permissão / acesso negado', ['sem permissao', 'acesso negado', 'nao tenho permissao', 'nao posso', 'bloqueado', 'nao consigo editar'],
                "O que cada pessoa pode fazer vem do perfil dela no GLPI (Administração → Perfis) e das entidades em que ela trabalha. Se precisar de uma permissão, peça ao administrador. Confira também a área (entidade) ativa no topo da tela.",
                []],
            'erro_nao_acho' => ['erros', 'Não acho o chamado / sumiu da lista', ['nao acho o chamado', 'sumiu', 'nao aparece na lista', 'chamado desapareceu', 'onde esta o chamado', 'perdi o chamado', 'buscar chamado', 'procurar chamado'],
                "No painel, confira:\n• \"Situação\": o padrão é \"Em aberto\"; solucionados e fechados só aparecem em \"Todos\" ou \"Solucionados/Fechados\".\n• \"Período\" e \"Mais filtros\": algum filtro ligado esconde o chamado (use \"Limpar filtros\").\n• A área (entidade) ativa no topo: o chamado pode estar em outra.\n• Busque pelo número em \"Buscar\" (ex.: 1097).",
                [['.ch-head-crumb, .ch-crumb', 'Volte ao painel pelo menu Assistência → Central de Chamados.', '']]],
            'erro_area' => ['erros', 'Chamado na área (entidade) errada', ['area errada', 'entidade errada', 'cliente errado', 'mudar entidade', 'trocar entidade', 'outra area'],
                "A área (entidade) é do próprio chamado e vem da abertura. Para mudar, use \"Abrir no GLPI\" (menu \"⋯\"): o formulário completo do GLPI permite trocar a entidade, com as regras de SLA e categoria da nova área.",
                [['.ch-head-actions [data-bs-toggle="dropdown"]', 'Menu "⋯" → "Abrir no GLPI".', '']]],
            'erro_obrigatorio' => ['erros', 'Campo obrigatório não deixa salvar', ['campo obrigatorio', 'obrigatorio', 'nao deixa salvar', 'falta preencher', 'mandatory'],
                "Campos com * (do modelo de chamado do GLPI ou dos campos adicionais) precisam estar preenchidos. A mensagem vermelha no topo diz qual. Preencha nos cartões \"Propriedades\" ou \"Campos adicionais\" e tente de novo.",
                [['#ch-card-xf', 'Campos adicionais: os com * são obrigatórios.', '']]],
            'nativo' => ['erros', 'Abrir no formulário do GLPI', ['formulario do glpi', 'abrir no glpi', 'visao antiga', 'tela antiga', 'formulario completo', 'nativo'],
                "Menu \"⋯\" → \"Abrir no GLPI\" abre o formulário original do GLPI (fica valendo 30 minutos para este chamado). Use para o que a ficha não faz, como trocar a entidade.",
                [['.ch-head-actions [data-bs-toggle="dropdown"]', 'Menu "⋯" → "Abrir no GLPI".', '']]],

            // ---------------------------------------------------------------- painel
            'painel_filtros' => ['painel', 'Filtrar e achar chamados no painel', ['filtrar', 'filtro', 'buscar no painel', 'periodo', 'mais filtros', 'por mes', 'mais antigos'],
                "No painel (Assistência → Central de Chamados): busca por número ou título, Situação, Período (mês, últimos meses, mais antigos), técnico, grupo, categoria e \"Mais filtros\" (cliente, requerente, origem, ordem).",
                []],
            'painel_exportar' => ['painel', 'Exportar para Excel ou PDF', ['exportar', 'excel', 'planilha dos chamados', 'relatorio dos chamados', 'extrair', 'xls', 'xlsx'],
                "No painel, \"Extrair relatório\": escolha Excel (colunas da tela ou completo) ou PDF executivo, o período e a situação. Saem todos os chamados do filtro, não só a página.",
                []],
            'painel_colunas' => ['painel', 'Escolher as colunas da lista', ['colunas', 'mais informacoes na lista', 'mostrar campo na lista', 'esconder coluna'],
                "No painel, botão \"Colunas\": marque as informações (inclusive campos adicionais) e a ordem. Vale só para você.",
                []],
        ];
    }

    // ------------------------------------------------------------------ busca

    public static function fold(string $s): string
    {
        $s = mb_strtolower(trim($s));
        return strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    /** Assunto que melhor responde à pergunta, ou ''. Pergunta de status por número ("status do chamado 1097") fica com o assistente. */
    private const STOP = ['a', 'o', 'as', 'os', 'um', 'uma', 'de', 'do', 'da', 'dos', 'das', 'para', 'pra', 'pro', 'no', 'na', 'nos', 'nas', 'meu', 'minha', 'e', 'esse', 'essa', 'este', 'esta', 'ao', 'pelo', 'pela', 'em', 'eu', 'me', 'se', 'que'];

    /** Texto comparável: sem acento, sem pontuação e sem palavras vazias ("mudar a categoria" = "mudar categoria"). */
    private static function norm(string $s): string
    {
        $words = array_filter(preg_split('/[^a-z0-9#]+/', self::fold($s)) ?: [], fn ($w) => $w !== '' && !in_array($w, self::STOP, true));
        return ' ' . implode(' ', $words) . ' ';
    }

    public static function match(string $q): string
    {
        $f = self::norm($q);
        $howto = (bool) preg_match('/\b(onde|como|cade|qual|quais|o que|nao consigo|nao acho|nao aparece|nao abre|nao sobe|nao envia|nao deixa|nao funciona|consigo|posso|preciso|ajuda|duvida|significa|por que|porque|localizar|achar|encontrar|ver|mostrar)\b/', $f);
        if (preg_match('/#?\b\d{3,}\b/', $f) && !$howto) {
            return '';
        }
        $best = '';
        $bestScore = 0;
        foreach (self::topics() as $key => [, $title, $words]) {
            $score = 0;
            foreach ($words as $w) {
                $w = trim(self::norm($w));
                if ($w !== '' && (str_contains($f, ' ' . $w . ' ') || (strlen($w) > 6 && str_contains($f, $w)))) {
                    $score += 1 + substr_count($w, ' ');   // frase vale mais que palavra solta
                }
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$key, $score];
            }
        }
        // palavra solta e genérica ("status", "prazo") só responde quando é pergunta de "como/onde"
        return $bestScore >= 2 || ($bestScore === 1 && $howto) ? $best : '';
    }

    // ------------------------------------------------------------------ dados do chamado aberto

    /** Textos com os dados reais do chamado (o que vai nos {marcadores}). */
    public static function facts(int $ticketId): array
    {
        $upload = 'Tamanho máximo por arquivo: ' . \Document::getMaxUploadSize() . '.';
        $base = ['{status}' => 'abra um chamado para ver', '{sla}' => 'abra um chamado para ver', '{anexos}' => '', '{tecnico}' => 'abra um chamado para ver', '{pendencia}' => '', '{upload}' => $upload];
        $t = new \Ticket();
        if ($ticketId <= 0 || !$t->getFromDB($ticketId) || !$t->can($ticketId, READ)) {
            return $base;
        }
        global $DB;
        $row = $t->fields;
        [$sl] = Tickets::status((int) $row['status']);
        $sla = $row['time_to_resolve'] ? Tickets::dueText($row) . ' (prazo ' . Tickets::dt($row['time_to_resolve']) . ')' : 'este chamado não tem prazo de SLA';
        $actors = Tickets::actors([$ticketId])[$ticketId] ?? [];
        $tech = Tickets::firstActor($actors, 'tech');
        $sub = fn (string $table, array $where) => array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => $where])), 'id') ?: [0];
        $docs = countElementsInTable('glpi_documents_items', ['OR' => [
            ['itemtype' => 'Ticket', 'items_id' => $ticketId],
            ['itemtype' => 'ITILFollowup', 'items_id' => $sub('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $ticketId])],
            ['itemtype' => 'TicketTask', 'items_id' => $sub('glpi_tickettasks', ['tickets_id' => $ticketId])],
            ['itemtype' => 'ITILSolution', 'items_id' => $sub('glpi_itilsolutions', ['itemtype' => 'Ticket', 'items_id' => $ticketId])],
        ]]);
        $pend = '';
        if ((int) $row['status'] === 4) {
            $p = Pending::current([$ticketId])[$ticketId] ?? null;
            $pend = 'Este chamado está pendente: ' . Pending::label((int) ($p['reasons_id'] ?? 0))[0] . ($p && !empty($p['date_report']) ? ', retorno previsto ' . Tickets::dt($p['date_report'], false) : '') . '.';
        }
        return [
            '{status}' => "o chamado #$ticketId está \"" . $sl . '"',
            '{sla}' => $sla,
            '{anexos}' => $docs ? "Este chamado tem $docs anexo" . ($docs > 1 ? 's' : '') . '.' : 'Este chamado ainda não tem anexos.',
            '{tecnico}' => $tech !== '' ? $tech : 'ninguém assumiu ainda',
            '{pendencia}' => $pend,
            '{upload}' => $upload,
        ];
    }

    /** Texto do assunto com os dados do chamado. */
    public static function text(string $key, int $ticketId = 0): string
    {
        $t = self::topics()[$key] ?? null;
        if (!$t) {
            return '';
        }
        $out = strtr($t[3], self::facts($ticketId));
        return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/ +\n/', "\n", $out)));
    }

    /**
     * Resposta para o assistente: [texto, ações]. Com chamado aberto, "Mostrar na tela" destaca o lugar na própria ficha
     * (evento ch:guide); sem, leva à ficha/painel. null quando a pergunta não é sobre usar a ficha.
     */
    public static function answer(string $q, int $ticketId = 0): ?array
    {
        // fora da ficha, só quando a pergunta fala de chamado ("onde abro o Avisos?" é outro sistema)
        if ($ticketId <= 0 && !preg_match('/\b(chamad\w*|ticket\w*|ficha|central de chamados)\b/', self::fold($q))) {
            return null;
        }
        $key = self::match($q);
        if ($key === '') {
            return null;
        }
        $topic = self::topics()[$key];
        $actions = [];
        if ($topic[4]) {
            $url = $ticketId > 0 ? Menu::ticketUrl($ticketId, '#guia=' . $key) : Menu::url('/front/painel.php');
            $actions[] = ['kind' => 'app', 'label' => $ticketId > 0 ? 'Mostrar na tela' : 'Abrir a Central de Chamados', 'icon' => $ticketId > 0 ? 'ti-target-arrow' : 'ti-ticket',
                'url' => $url, 'event' => $ticketId > 0 ? 'ch:guide' : '', 'data' => $key];
        } elseif ($topic[0] === 'painel') {
            $actions[] = ['kind' => 'app', 'label' => 'Abrir o painel de chamados', 'icon' => 'ti-layout-list', 'url' => Menu::url('/front/painel.php')];
        }
        return [$topic[1] . "\n\n" . self::text($key, $ticketId), $actions];
    }

    /** Passos de "Mostrar na tela" de todos os assuntos (vão para a página da ficha em JSON). */
    public static function tours(): array
    {
        $out = [];
        foreach (self::topics() as $k => [, $title, , , $steps]) {
            if ($steps) {
                $out[$k] = ['title' => $title, 'steps' => array_map(fn ($s) => ['sel' => $s[0], 'text' => $s[1], 'prep' => $s[2]], $steps)];
            }
        }
        return $out;
    }

    /** Gaveta "Ajuda nesta tela": todos os assuntos por grupo, com busca e "Mostrar na tela". */
    public static function drawer(int $ticketId): string
    {
        $e = fn ($v) => Ui::e($v);
        $byGroup = [];
        foreach (self::topics() as $k => $t) {
            if ($t[0] !== 'painel') {
                $byGroup[$t[0]][$k] = $t;
            }
        }
        $html = "<input type='search' class='form-control form-control-sm mb-2' placeholder='Procure: anexo, SLA, pendente, não consigo enviar...' data-ch-guide-filter aria-label='Procurar ajuda'>";
        foreach ($byGroup as $g => $list) {
            [$gl, $gi] = self::GROUPS[$g];
            $html .= "<div class='ch-guide-grp' data-ch-guide-grp><div class='ch-dr-sec'><i class='ti $gi me-1'></i>" . $e($gl) . '</div>';
            foreach ($list as $k => [, $title, $words, , $steps]) {
                $html .= "<details class='ch-guide-item' data-search='" . $e(self::fold($title . ' ' . implode(' ', $words))) . "'><summary>" . $e($title) . '</summary>'
                    . "<div class='ch-guide-body'>" . nl2br($e(self::text($k, $ticketId))) . '</div>'
                    . ($steps ? "<button type='button' class='btn btn-sm btn-primary mt-2' data-ch-guide='" . $e($k) . "'><i class='ti ti-target-arrow me-1'></i>Mostrar na tela</button>" : '')
                    . '</details>';
            }
            $html .= '</div>';
        }
        return $html . "<div class='small text-secondary mt-3'><i class='ti ti-message-chatbot me-1'></i>Também pode perguntar ao assistente (botão \"Precisa de ajuda?\"), do seu jeito: \"onde vejo o anexo?\", \"como ponho pendente?\".</div>";
    }
}
