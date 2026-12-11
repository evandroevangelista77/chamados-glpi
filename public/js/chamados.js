/**
 * Central de Chamados: grupos recolhíveis da Tabela principal, envio automático de filtros e confirmação de ações.
 * Sem JavaScript inline nas páginas (CSP do GLPI): tudo por data-atributos.
 */
(() => {
    if (window.CH_LOADED) return;
    window.CH_LOADED = true;

    document.addEventListener('change', (e) => {
        const el = e.target;
        if (el?.matches?.('[data-autosubmit]') && el.form) el.form.submit();
    });
    document.addEventListener('submit', (e) => {
        const f = e.target.closest('form[data-confirm]');
        if (f && !window.confirm(f.dataset.confirm)) e.preventDefault();
    });
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-toggle]');
        const grp = btn?.closest('.ch-grp');
        if (grp) {
            const closed = grp.classList.toggle('closed');
            btn.setAttribute('aria-expanded', closed ? 'false' : 'true');
        }
    });
    // caixa de resposta: o texto de ajuda muda conforme a aba (acompanhamento, tarefa, solução)
    document.addEventListener('change', (e) => {
        const r = e.target;
        if (!r?.matches?.('.ch-reply input[name="do"]')) return;
        const ta = r.form.querySelector('textarea[name="content"]');
        if (ta) ta.placeholder = {followup: 'Escreva o acompanhamento para o requerente...', task: 'Descreva o que foi feito ou o que falta fazer...', solution: 'Descreva a solução aplicada...'}[r.value] || '';
    });

    // ficha: respostas rápidas, filtro da linha do tempo, "Responder agora", Ctrl+Enter e prioridade ao vivo
    document.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-ch-insert]');
        if (chip) {
            const ta = chip.closest('form')?.querySelector('textarea[name="content"]');
            if (!ta) return;
            const add = chip.dataset.chInsert;
            ta.value = ta.value.trim() ? ta.value.replace(/\s+$/, '') + '\n\n' + add : add;
            ta.focus();
            ta.setSelectionRange(ta.value.length, ta.value.length);
            return;
        }
        const f = e.target.closest('[data-ch-tl]');
        if (f) {
            const kind = f.dataset.chTl;
            f.parentElement.querySelectorAll('[data-ch-tl]').forEach((b) => b.classList.toggle('on', b === f));
            const list = document.querySelector('.ch-tl-list');
            let day = null;
            let dayHas = false;
            const closeDay = () => { if (day) day.hidden = !dayHas; };
            for (const el of list?.children || []) {
                if (el.classList.contains('ch-tl-day')) {
                    closeDay();
                    day = el;
                    dayHas = false;
                } else {
                    el.hidden = kind !== 'all' && el.dataset.kind !== kind;
                    if (!el.hidden) dayHas = true;
                }
            }
            closeDay();
            return;
        }
    });
    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && e.target.matches?.('[data-ch-reply] textarea')) {
            e.preventDefault();
            e.target.form.requestSubmit();
        }
    });
    document.addEventListener('submit', (e) => {
        const f = e.target.closest('[data-ch-reply]');
        if (f && !e.defaultPrevented) f.classList.add('sending');
    });
    document.addEventListener('change', (e) => {
        const f = e.target.closest?.('[data-ch-class]');
        if (!f) return;
        f.classList.add('ch-dirty');
        if (!e.target.matches('[name="urgency"], [name="impact"]')) return;
        const box = f.querySelector('.ch-prio');
        const out = f.querySelector('[data-ch-cprio-out]');
        const v = (n) => f.querySelector(`[name="${n}"]:checked`)?.value;
        const p = JSON.parse(box?.dataset.matrix || '{}')[v('urgency')]?.[v('impact')];
        const [label, color] = JSON.parse(box?.dataset.names || '{}')[p] || ['—', '#94a3b8'];
        const b = document.createElement('span');
        b.className = 'badge ch-badge';
        b.style.setProperty('--c', color);
        b.textContent = label;
        out?.replaceChildren(b);
    });

    // painéis laterais de edição (ficam no DOM, então o editor do GLPI e os campos do Fields continuam funcionando)
    let sheetFocus = null;
    let sheetGen = 0;
    const closeSheets = () => {
        document.querySelectorAll('.ch-sheet.on').forEach((sh) => { sh.classList.remove('on'); sh.setAttribute('aria-hidden', 'true'); });
        const bd = document.querySelector('.ch-sheet-backdrop');
        const gen = ++sheetGen;
        if (bd) { bd.classList.remove('on'); setTimeout(() => { if (gen === sheetGen) bd.hidden = true; }, 260); }
        document.body.classList.remove('ch-sheet-open');
        sheetFocus?.focus?.();
    };
    const openSheet = (id) => {
        const sh = document.getElementById(id);
        if (!sh) return false;
        closeSheets();
        window.OakDrawer?.close?.();
        sheetFocus = document.activeElement;
        const bd = document.querySelector('.ch-sheet-backdrop');
        sheetGen++;
        if (bd) { bd.hidden = false; void bd.offsetWidth; bd.classList.add('on'); }
        sh.classList.add('on');
        sh.setAttribute('aria-hidden', 'false');
        document.body.classList.add('ch-sheet-open');
        setTimeout(() => sh.querySelector('input:not([type=hidden]), select, textarea, button')?.focus({preventScroll: true}), 200);
        return true;
    };
    document.addEventListener('click', (e) => {
        const open = e.target.closest('[data-ch-sheet]');
        if (open && openSheet(open.dataset.chSheet)) { e.preventDefault(); return; }
        if (e.target.closest('[data-ch-sheet-close]')) { e.preventDefault(); closeSheets(); return; }
        // caixa de resposta: começa recolhida; abre ao clicar (ou por "Solucionar"/"Responder")
        const reply = document.getElementById('ch-reply');
        const openReply = (kind) => {
            if (!reply) return;
            reply.classList.remove('collapsed');
            const r = kind && document.getElementById('ch-do-' + kind);
            if (r) { r.checked = true; r.dispatchEvent(new Event('change', {bubbles: true})); }
            setTimeout(() => reply.querySelector('textarea')?.focus({preventScroll: true}), 60);
        };
        const opener = e.target.closest('[data-ch-open-reply]');
        if (opener) { e.preventDefault(); openReply(e.target.closest('[data-ch-open-reply="task"]') ? 'task' : 'followup'); return; }
        if (e.target.closest('[data-ch-close-reply]')) {
            const ta = reply?.querySelector('textarea');
            if (!ta?.value.trim() || confirm('Descartar o texto escrito?')) { if (ta) ta.value = ''; reply?.classList.add('collapsed'); }
            return;
        }
        if (e.target.closest('[data-ch-focus]')) { window.OakDrawer?.close?.(); openReply('followup'); reply?.scrollIntoView({behavior: 'smooth', block: 'center'}); return; }
        // abas da lateral
        const tab = e.target.closest('[data-ch-tab]');
        if (tab) {
            const box = tab.closest('.ch-side');
            box.querySelectorAll('[data-ch-tab]').forEach((b) => { const on = b === tab; b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
            box.querySelectorAll('.ch-pane').forEach((p) => { p.hidden = p.id !== 'ch-pane-' + tab.dataset.chTab; });
            return;
        }
        // "Solucionar": vai para a caixa de resposta já na aba Solução
        if (e.target.closest('[data-ch-solve]')) {
            reply?.classList.remove('collapsed');
            const r = document.getElementById('ch-do-solution');
            if (r) { r.checked = true; r.dispatchEvent(new Event('change', {bubbles: true})); }
            setTimeout(() => document.querySelector('#ch-reply textarea')?.focus({preventScroll: true}), 300);
        }
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && document.querySelector('.ch-sheet.on')) closeSheets(); });

    // vincular item: busca os itens do tipo escolhido (até 50) enquanto a pessoa digita
    let itemTimer = null;
    const loadItems = (form) => {
        const type = form.querySelector('[data-ch-itemtype]').value;
        const sel = form.querySelector('[data-ch-itemsel]');
        clearTimeout(itemTimer);
        if (!type) { sel.replaceChildren(new Option('Escolha o tipo e busque...', '')); return; }
        itemTimer = setTimeout(async () => {
            try {
                const q = form.querySelector('[data-ch-itemq]').value.trim();
                const r = await fetch(form.dataset.chItems + '?' + new URLSearchParams({itemtype: type, q}), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
                const d = await r.json();
                const opts = (d.items || []).map((x) => new Option(x.name, x.id));
                sel.replaceChildren(new Option(opts.length ? `${opts.length === 50 ? '50+' : opts.length} encontrado(s): escolha...` : 'Nada encontrado', ''), ...opts);
            } catch (err) { sel.replaceChildren(new Option('Não foi possível buscar', '')); }
        }, 300);
    };
    document.addEventListener('change', (e) => { const f = e.target.closest?.('form[data-ch-items]'); if (f && e.target.matches('[data-ch-itemtype]')) loadItems(f); });
    document.addEventListener('input', (e) => { const f = e.target.closest?.('form[data-ch-items]'); if (f && e.target.matches('[data-ch-itemq]')) loadItems(f); });

    // motivo de pendência: quando o motivo pede justificativa, o texto vira obrigatório
    document.addEventListener('change', (e) => {
        const r = e.target;
        if (!r?.matches?.('.ch-reason input')) return;
        const form = r.closest('form');
        const ta = form?.querySelector('textarea[name="content"], textarea[name="pending_comment"]');
        if (!ta) return;
        if (form.matches('[data-ch-class]')) return;   // na classificação o servidor confere (o status pode mudar)
        const need = !!r.dataset.requireText;
        ta.required = need;
        ta.placeholder = need ? 'Justificativa obrigatória para este motivo...' : 'O que falta, de quem e até quando...';
    });

    // "Novo chamado": categoria filtrada por tipo e entidade, prioridade pela matriz do GLPI, resumo ao vivo,
    // lista do que falta, Ctrl+Enter e artigos da Central de Ajuda enquanto a pessoa escreve
    const initNew = () => {
        const form = document.querySelector('form[data-ch-new]');
        if (!form || form.dataset.ready) return;
        form.dataset.ready = '1';
        const $ = (sel) => form.querySelector(sel);
        const sum = (k) => form.querySelector(`[data-sum="${k}"]`);
        const val = (name) => (form.querySelector(`[name="${name}"]:checked`) || form.querySelector(`[name="${name}"]`))?.value || '';
        const selText = (name, zeroOk = false) => {
            const s = form.querySelector(`select[name="${name}"]`);
            const o = s?.options[s.selectedIndex];
            return o && o.value !== '' && (zeroOk || o.value !== '0') ? o.text.trim() : '';
        };
        const editor = () => {
            const ta = $('textarea[name="content"]');
            return ta && window.tinymce?.get?.(ta.id);
        };
        const descText = () => {
            const ed = editor();
            try { return (ed ? ed.getContent({format: 'text'}) : $('textarea[name="content"]')?.value || '').trim(); } catch (e) { return ''; }
        };

        const cat = $('[data-ch-cat]');
        const filterCats = () => {
            const t = val('type') || '1';
            const ent = $('[data-ch-entity]')?.value || '';
            for (const o of cat.options) {
                if (!o.value || o.value === '0') continue;
                const ok = (o.dataset.types || '').includes(t) && (!ent || (',' + o.dataset.ents + ',').includes(',' + ent + ','));
                o.hidden = !ok;
                o.disabled = !ok;
                if (!ok && o.selected) cat.value = '0';
            }
        };

        const box = $('.ch-prio');
        const badge = (label, color) => {
            const b = document.createElement('span');
            b.className = 'badge ch-badge';
            b.style.setProperty('--c', color);
            b.textContent = label;
            return b;
        };
        const prio = () => {
            if (!box) return;
            const m = JSON.parse(box.dataset.matrix || '{}');
            const names = JSON.parse(box.dataset.names || '{}');
            const [label, color] = names[m[val('urgency')]?.[val('impact')]] || ['—', '#94a3b8'];
            for (const out of [box.querySelector('[data-ch-prio-out]'), sum('prio')]) {
                if (out) out.replaceChildren(badge(label, color));
            }
        };

        const count = $('[data-ch-count]');
        const update = () => {
            const title = $('[data-ch-title]').value.trim();
            if (count) count.textContent = String($('[data-ch-title]').value.length);
            sum('title').textContent = title || 'Sem título ainda';
            sum('title').classList.toggle('empty', !title);
            const ent = $('[data-ch-entity]');
            if (ent?.tagName === 'SELECT') sum('entity').textContent = selText('entities_id', true) || '—';
            sum('type').textContent = val('type') === '2' ? 'Requisição' : 'Incidente';
            sum('cat').textContent = selText('itilcategories_id') || '—';
            sum('req').textContent = selText('requester') || '—';
            const done = {title: !!title, desc: descText().length >= 10, cat: !!selText('itilcategories_id')};
            for (const [k, ok] of Object.entries(done)) form.querySelector(`[data-chk="${k}"]`)?.classList.toggle('ok', ok);
        };

        const onChange = (e) => {
            if (e?.target?.matches?.('[data-ch-type], [data-ch-entity]')) filterCats();
            if (e?.target?.matches?.('[data-ch-prio]')) prio();
            update();
        };
        form.addEventListener('change', onChange);
        form.addEventListener('input', onChange);
        // os seletores do GLPI (select2) avisam a mudança pelo jQuery
        if (window.jQuery) window.jQuery(form).on('change', 'select', () => update());
        if (cat) filterCats();
        update();

        // título e descrição obrigatórios (o editor esconde o textarea, então a validação é aqui)
        form.addEventListener('submit', (e) => {
            editor()?.save?.();
            const missing = [];
            if (!$('[data-ch-title]').value.trim()) missing.push('o título');
            if (descText().length < 3) missing.push('a descrição');
            if (missing.length) {
                e.preventDefault();
                form.querySelector('[data-chk="' + (missing[0] === 'o título' ? 'title' : 'desc') + '"]')?.classList.add('miss');
                window.alert('Preencha ' + missing.join(' e ') + ' antes de abrir o chamado.');
                if (missing[0] === 'o título') $('[data-ch-title]').focus(); else editor()?.focus();
                return;
            }
            const btn = form.querySelector('.ch-send');
            if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Abrindo...'; }
        });
        const ctrlEnter = (e) => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); form.requestSubmit(); } };
        form.addEventListener('keydown', ctrlEnter);

        const help = document.querySelector('[data-ajuda]');
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
        let timer = null;
        let last = '';
        const refresh = () => {
            if (!help) return;
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const title = $('[data-ch-title]').value.trim();
                let q = (title + ' ' + descText()).replace(/\s+/g, ' ').trim().slice(0, 1500);
                if (q.length < 6) q = '';
                const itil = $('[data-ch-cat]')?.value || '0';
                const key = q + '|' + itil;
                if ((!q && itil === '0') || key === last) return;
                last = key;
                try {
                    const r = await fetch(help.dataset.ajuda + '/ajax/search.php?' + new URLSearchParams({q, itil, channel: 'native', limit: 4}), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
                    const d = await r.json();
                    if (!d.ok) return;
                    help.classList.toggle('has', d.results.length > 0);
                    help.querySelector('[data-ajuda-title]').textContent = d.mode === 'cat' && d.category ? `Artigos de ${d.category}` : 'Talvez já tenha resposta';
                    help.querySelector('[data-ajuda-list]').innerHTML = d.results.length
                        ? '<ul class="ch-help-list">' + d.results.map((x) => `<li><a href="${esc(x.url)}&from=native" target="_blank" rel="noopener">${x.ill || '<i class="ti ti-file-text"></i>'}<span><b>${esc(x.title)}</b><small>${esc(x.category)}</small></span></a></li>`).join('') + '</ul>'
                        : (itil !== '0' && !q ? 'Ainda não há artigos desta categoria. Descreva o problema: buscamos em toda a base.' : 'Nenhum artigo parecido ainda. Continue descrevendo, ou siga com o chamado normalmente.');
                    // o assistente abre já com o contexto do chamado
                    const ask = help.querySelector('[data-ajuda-ask]');
                    if (ask) ask.dataset.ajAskChat = title ? `Quero abrir um chamado: ${title}` : (d.category ? `Chamado sobre ${d.category}` : 'Quero abrir um chamado');
                } catch (e) { /* sem rede: não atrapalha a abertura */ }
            }, 500);
        };
        form.addEventListener('input', refresh);
        form.addEventListener('change', (e) => { if (e.target.matches('[data-ch-cat]')) refresh(); });
        if (window.jQuery) window.jQuery(form).on('change', '[data-ch-cat]', refresh);
        if (($('[data-ch-cat]')?.value || '0') !== '0') refresh();
        // o TinyMCE não dispara eventos no formulário: liga quando o editor terminar de carregar
        let tries = 0;
        const hook = setInterval(() => {
            const ed = editor();
            if (ed) {
                ed.on('keyup change', () => { refresh(); update(); });
                ed.on('keydown', ctrlEnter);
                clearInterval(hook);
                update();
            }
            if (++tries > 40) clearInterval(hook);
        }, 250);
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initNew); else initNew();
})();

/**
 * Gaveta "Colunas" do painel: marcar adiciona a coluna no fim da lista "Na tela", desmarcar tira; setas e arrastar
 * mudam a ordem; a busca filtra os campos. A ordem enviada é a dos <input name="cols[]"> da lista.
 */
(() => {
    if (window.CH_COLPICK) return;
    window.CH_COLPICK = true;
    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const item = (key, label) => {
        const li = document.createElement('li');
        li.dataset.key = key;
        li.draggable = true;
        li.innerHTML = `<i class="ti ti-grip-vertical ch-colpick-grip"></i><span>${esc(label)}</span><input type="hidden" name="cols[]" value="${esc(key)}">`
            + '<button type="button" class="ch-link" data-ch-colmove="-1" title="Subir" aria-label="Subir"><i class="ti ti-arrow-up"></i></button>'
            + '<button type="button" class="ch-link" data-ch-colmove="1" title="Descer" aria-label="Descer"><i class="ti ti-arrow-down"></i></button>'
            + '<button type="button" class="ch-link text-danger" data-ch-colmove="0" title="Tirar da tela" aria-label="Tirar da tela"><i class="ti ti-x"></i></button>';
        return li;
    };
    document.addEventListener('change', (e) => {
        const cb = e.target;
        if (!cb?.matches?.('[data-ch-col]')) return;
        const list = cb.closest('form')?.querySelector('[data-ch-colorder]');
        if (!list) return;
        const cur = list.querySelector(`li[data-key="${CSS.escape(cb.dataset.chCol)}"]`);
        if (cb.checked && !cur) {
            const li = item(cb.dataset.chCol, cb.dataset.label);
            list.append(li);
            li.classList.add('ch-colpick-new');
            setTimeout(() => li.classList.remove('ch-colpick-new'), 900);
        } else if (!cb.checked && cur) {
            cur.remove();
        }
    });
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-ch-colmove]');
        if (!btn) return;
        const li = btn.closest('li');
        const dir = Number(btn.dataset.chColmove);
        if (dir === 0) {
            const cb = li.closest('form').querySelector(`[data-ch-col="${CSS.escape(li.dataset.key)}"]`);
            if (cb) cb.checked = false;
            li.remove();
        } else if (dir < 0 && li.previousElementSibling) {
            li.previousElementSibling.before(li);
        } else if (dir > 0 && li.nextElementSibling) {
            li.nextElementSibling.after(li);
        }
    });
    document.addEventListener('input', (e) => {
        const box = e.target;
        if (!box?.matches?.('[data-ch-colfilter]')) return;
        const q = box.value.trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const form = box.closest('form');
        form.querySelectorAll('.ch-colpick-opt').forEach((o) => {
            const hay = o.dataset.search.normalize('NFD').replace(/[̀-ͯ]/g, '');
            o.hidden = q !== '' && !hay.includes(q);
        });
        form.querySelectorAll('.ch-colpick-grp').forEach((g) => { g.hidden = !g.querySelector('.ch-colpick-opt:not([hidden])'); });
    });
    // arrastar para reordenar
    let dragged = null;
    document.addEventListener('dragstart', (e) => {
        const li = e.target.closest?.('[data-ch-colorder] > li');
        if (!li) return;
        dragged = li;
        li.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', li.dataset.key);
    });
    document.addEventListener('dragover', (e) => {
        const over = e.target.closest?.('[data-ch-colorder] > li');
        if (!dragged || !over || over === dragged || over.parentElement !== dragged.parentElement) return;
        e.preventDefault();
        const r = over.getBoundingClientRect();
        if (e.clientY > r.top + r.height / 2) over.after(dragged); else over.before(dragged);
    });
    document.addEventListener('dragend', () => {
        dragged?.classList.remove('dragging');
        dragged = null;
    });
})();

// gaveta "Extrair relatório": atalhos de período preenchem o seletor
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-ch-quick] [data-period]');
    if (!b) return;
    const sel = b.closest('form').querySelector('select[name="period"]');
    if (sel) { sel.value = b.dataset.period; sel.dispatchEvent(new Event('change', {bubbles: true})); }
    b.parentElement.querySelectorAll('[data-period]').forEach((x) => x.classList.toggle('active', x === b));
});

// ficha: anexos na resposta. Com arquivo anexado o texto deixa de ser obrigatório ("Segue anexo."); arrastar um
// arquivo sobre a caixa fechada abre a resposta.
(() => {
    const init = () => {
        const form = document.querySelector('form[data-ch-reply]');
        if (!form || form.dataset.files) return;
        form.dataset.files = '1';
        const ta = form.querySelector('textarea[name="content"]');
        const sync = () => {
            const n = form.querySelectorAll('input[type="hidden"][name^="_filename"]').length;
            if (ta) ta.required = n === 0;
            form.classList.toggle('ch-has-files', n > 0);
        };
        new MutationObserver(sync).observe(form, {childList: true, subtree: true});
        form.addEventListener('dragenter', () => {
            if (form.classList.contains('collapsed')) form.querySelector('[data-ch-open-reply]')?.click();
        });
        sync();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();

// ficha: pré-visualização dos anexos (imagem, PDF, vídeo, áudio e, pelo servidor, planilha, Word, PowerPoint, texto,
// e-mail e zip) numa janela por cima da tela.
// Setas ← → passam entre as imagens do mesmo chamado; Esc ou clique fora fecha; "Baixar" e "Abrir em nova aba".
(() => {
    if (window.CH_PREVIEW) return;
    window.CH_PREVIEW = true;
    let box = null;
    let list = [];
    let pos = 0;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const build = () => {
        box = document.createElement('div');
        box.className = 'ch-pv';
        box.hidden = true;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.innerHTML = '<div class="ch-pv-top"><span class="ch-pv-name"></span><span class="ch-pv-count"></span>'
            + '<a class="btn btn-sm btn-light ch-pv-dl" download><i class="ti ti-download me-1"></i>Baixar</a>'
            + '<a class="btn btn-sm btn-light ch-pv-new" target="_blank" rel="noopener"><i class="ti ti-external-link me-1"></i>Nova aba</a>'
            + '<button type="button" class="btn btn-sm btn-light ch-pv-x" aria-label="Fechar"><i class="ti ti-x"></i></button></div>'
            + '<button type="button" class="ch-pv-nav prev" aria-label="Anterior"><i class="ti ti-chevron-left"></i></button>'
            + '<div class="ch-pv-stage"></div>'
            + '<button type="button" class="ch-pv-nav next" aria-label="Próxima"><i class="ti ti-chevron-right"></i></button>';
        document.body.appendChild(box);
        box.addEventListener('click', (e) => {
            const tab = e.target.closest('[data-ch-sheet]');
            if (tab) {
                const wrap = tab.closest('.ch-pvd');
                wrap.querySelectorAll('[data-ch-sheet]').forEach((b) => b.classList.toggle('on', b === tab));
                wrap.querySelectorAll('[data-ch-pane]').forEach((p) => { p.hidden = p.dataset.chPane !== tab.dataset.chSheet; });
                return;
            }
            if (e.target === box || e.target.closest('.ch-pv-x') || e.target.classList.contains('ch-pv-stage')) close();
            if (e.target.closest('.ch-pv-nav.prev')) go(-1);
            if (e.target.closest('.ch-pv-nav.next')) go(1);
        });
        document.addEventListener('keydown', (e) => {
            if (box.hidden) return;
            if (e.key === 'Escape') close();
            if (e.key === 'ArrowLeft') go(-1);
            if (e.key === 'ArrowRight') go(1);
        });
    };
    const show = () => {
        const a = list[pos];
        const type = a.dataset.chPreview;
        const name = a.dataset.name || '';
        box.querySelector('.ch-pv-name').textContent = name;
        const imgs = list.length;
        box.querySelector('.ch-pv-count').textContent = imgs > 1 ? `${pos + 1} de ${imgs}` : '';
        box.querySelector('.ch-pv-dl').href = a.href;
        box.querySelector('.ch-pv-new').href = a.href;
        box.querySelectorAll('.ch-pv-nav').forEach((b) => { b.hidden = imgs < 2; });
        const stage = box.querySelector('.ch-pv-stage');
        if (type === 'pdf') {
            stage.innerHTML = `<iframe src="${esc(a.href)}" title="${esc(name)}"></iframe>`;
        } else if (type === 'video') {
            stage.innerHTML = `<video src="${esc(a.href)}" controls autoplay playsinline></video>`;
        } else if (type === 'audio') {
            stage.innerHTML = `<div class="ch-pvd-audio"><i class="ti ti-music"></i><b>${esc(name)}</b><audio src="${esc(a.href)}" controls autoplay></audio></div>`;
        } else if (type === 'doc') {
            // planilha, Word, PowerPoint, texto, e-mail, zip: o servidor lê o arquivo e devolve o conteúdo
            stage.innerHTML = '<div class="ch-pvd"><div class="ch-pvd-load"><span class="spinner-border spinner-border-sm me-2"></span>Abrindo o arquivo…</div></div>';
            const root = window.CFG_GLPI?.root_doc || '';
            const token = String(Date.now());
            stage.dataset.token = token;
            fetch(`${root}/plugins/chamados/ajax/preview.php?docid=${encodeURIComponent(a.dataset.doc)}&tickets_id=${encodeURIComponent(a.dataset.ticket)}`, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then((r) => r.json())
                .then((j) => {
                    if (stage.dataset.token !== token) return;
                    const note = j.note ? `<div class="ch-pvd-note">${esc(j.note)}</div>` : '';
                    stage.innerHTML = j.ok
                        ? `<div class="ch-pvd ch-pvd-${esc(j.kind)}">${note}${j.html}</div>`
                        : `<div class="ch-pvd"><div class="ch-pvd-fail"><i class="ti ti-file-off"></i><b>Não dá para mostrar este arquivo aqui.</b><span>${esc(j.note || '')}</span><a class="btn btn-primary" href="${esc(a.href)}" download><i class="ti ti-download me-1"></i>Baixar</a></div></div>`;
                })
                .catch(() => {
                    if (stage.dataset.token === token) stage.innerHTML = `<div class="ch-pvd"><div class="ch-pvd-fail"><i class="ti ti-wifi-off"></i><b>Não consegui abrir o arquivo.</b><a class="btn btn-primary" href="${esc(a.href)}" download><i class="ti ti-download me-1"></i>Baixar</a></div></div>`;
                });
        } else {
            stage.innerHTML = `<img src="${esc(a.href)}" alt="${esc(name)}">`;
        }
    };
    const go = (d) => { if (list.length > 1) { pos = (pos + d + list.length) % list.length; show(); } };
    const close = () => { box.hidden = true; box.querySelector('.ch-pv-stage').innerHTML = ''; document.body.classList.remove('ch-pv-open'); };
    document.addEventListener('click', (e) => {
        const a = e.target.closest('a[data-ch-preview]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        e.stopPropagation();
        if (!box) build();
        // imagens navegam entre si; um PDF abre sozinho
        if (a.dataset.chPreview === 'image') {
            const seen = new Set();
            list = [...document.querySelectorAll('a[data-ch-preview="image"]')].filter((x) => (seen.has(x.href) ? false : seen.add(x.href)));
            pos = Math.max(0, list.findIndex((x) => x.href === a.href));
        } else {
            list = [a];
            pos = 0;
        }
        show();
        box.hidden = false;
        document.body.classList.add('ch-pv-open');
        box.querySelector('.ch-pv-x').focus();
    }, true);
})();

// ficha: "Mostrar na tela" (ajuda e assistente). Escurece a tela, acende o lugar e explica num balão; passos com
// Voltar/Próximo. Antes de cada passo abre o que estiver fechado (caixa de resposta, aba, menu "⋯").
// Abre por: botão [data-ch-guide="assunto"], evento "ch:guide" (assistente da Central de Ajuda) ou #guia=assunto.
(() => {
    if (window.CH_GUIDE) return;
    window.CH_GUIDE = true;
    let tours = null;
    const data = () => {
        if (!tours) {
            try { tours = JSON.parse(document.getElementById('ch-guide-data')?.textContent || '{}'); } catch (e) { tours = {}; }
        }
        return tours;
    };
    let ov = null;
    let cur = null;
    let idx = 0;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const visible = (el) => !!el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
    const prep = (p) => {
        if (!p) return;
        const reply = document.querySelector('form[data-ch-reply]');
        if (p.startsWith('reply')) {
            if (reply?.classList.contains('collapsed')) reply.querySelector('[data-ch-open-reply]')?.click();
            const kind = p.split(':')[1];
            if (kind) document.getElementById('ch-do-' + kind)?.click();
        } else if (p.startsWith('tab:')) {
            document.querySelector(`[data-ch-tab="${p.slice(4)}"]`)?.click();
        } else if (p === 'menu') {
            const b = document.querySelector('.ch-head-actions [data-bs-toggle="dropdown"]');
            if (b && window.bootstrap) window.bootstrap.Dropdown.getOrCreateInstance(b).show();
        }
    };
    const find = (sel) => {
        for (const s of String(sel).split(',')) {
            const el = [...document.querySelectorAll(s.trim())].find(visible);
            if (el) return el.matches('input[type=checkbox], select') ? (el.closest('label, .ch-reply-sel') || el) : el;
        }
        return null;
    };
    const build = () => {
        ov = document.createElement('div');
        ov.className = 'ch-gd';
        ov.innerHTML = '<div class="ch-gd-hole"></div><div class="ch-gd-tip" role="dialog" aria-live="polite"><div class="ch-gd-h"><i class="ti ti-target-arrow"></i><b></b><span class="ch-gd-n"></span></div>'
            + '<div class="ch-gd-t"></div><div class="ch-gd-b"><button type="button" class="btn btn-sm btn-ghost-secondary" data-gd="prev">Voltar</button>'
            + '<button type="button" class="btn btn-sm btn-primary" data-gd="next">Próximo</button><button type="button" class="btn btn-sm btn-ghost-secondary" data-gd="close" aria-label="Fechar"><i class="ti ti-x"></i></button></div></div>';
        document.body.appendChild(ov);
        ov.addEventListener('click', (e) => {
            const a = e.target.closest('[data-gd]')?.dataset.gd;
            if (a === 'prev') step(idx - 1);
            else if (a === 'next') (idx + 1 < cur.steps.length ? step(idx + 1) : close());
            else if (a === 'close' || e.target === ov) close();
        });
        document.addEventListener('keydown', (e) => { if (ov && !ov.hidden && e.key === 'Escape') close(); });
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);
    };
    let target = null;
    const place = () => {
        if (!ov || ov.hidden) return;
        const hole = ov.querySelector('.ch-gd-hole');
        const tip = ov.querySelector('.ch-gd-tip');
        if (!target) {
            hole.style.cssText = 'left:50%;top:40%;width:0;height:0';
            tip.style.cssText = 'left:50%;top:40%;transform:translate(-50%,-50%)';
            return;
        }
        const r = target.getBoundingClientRect();
        const pad = 6;
        hole.style.cssText = `left:${r.left - pad}px;top:${r.top - pad}px;width:${r.width + pad * 2}px;height:${r.height + pad * 2}px`;
        const tw = Math.min(360, innerWidth - 24);
        let left = Math.min(Math.max(12, r.left + r.width / 2 - tw / 2), innerWidth - tw - 12);
        let top = r.bottom + 14;
        tip.style.cssText = `left:${left}px;top:${top}px;width:${tw}px`;
        const th = tip.offsetHeight;
        if (top + th > innerHeight - 12) top = Math.max(12, r.top - th - 14);
        tip.style.top = top + 'px';
    };
    const step = (i) => {
        idx = Math.max(0, Math.min(i, cur.steps.length - 1));
        const s = cur.steps[idx];
        prep(s.prep);
        setTimeout(() => {
            target = find(s.sel);
            const tip = ov.querySelector('.ch-gd-tip');
            tip.querySelector('b').textContent = cur.title;
            tip.querySelector('.ch-gd-n').textContent = cur.steps.length > 1 ? `${idx + 1} de ${cur.steps.length}` : '';
            tip.querySelector('.ch-gd-t').innerHTML = target ? esc(s.text)
                : esc(s.text) + '<div class="ch-gd-miss"><i class="ti ti-info-circle me-1"></i>Este item não aparece neste chamado (pode não existir aqui ou o seu perfil não tem acesso).</div>';
            tip.querySelector('[data-gd="prev"]').hidden = idx === 0;
            tip.querySelector('[data-gd="next"]').textContent = idx + 1 < cur.steps.length ? 'Próximo' : 'Entendi';
            ov.classList.toggle('nohole', !target);
            if (target) target.scrollIntoView({block: 'center', behavior: 'smooth'});
            setTimeout(place, target ? 380 : 0);
            place();
        }, s.prep ? 260 : 0);
    };
    const close = () => {
        if (ov) ov.hidden = true;
        target = null;
        document.body.classList.remove('ch-gd-on');
    };
    const start = (key) => {
        const t = data()[key];
        if (!t) return false;
        window.OakDrawer?.close?.();
        document.querySelector('[data-aj-pop]')?.setAttribute('hidden', '');   // fecha o chat em janela, se aberto
        if (!ov) build();
        cur = t;
        ov.hidden = false;
        document.body.classList.add('ch-gd-on');
        step(0);
        return true;
    };
    window.chGuide = start;
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-ch-guide]');
        if (b) { e.preventDefault(); start(b.dataset.chGuide); }
    });
    // assistente da Central de Ajuda: evento com o assunto (cancela a navegação quando a ficha atende)
    document.addEventListener('ch:guide', (e) => { if (start(e.detail)) e.preventDefault(); });
    // filtro da gaveta "Ajuda nesta tela"
    document.addEventListener('input', (e) => {
        const box = e.target;
        if (!box?.matches?.('[data-ch-guide-filter]')) return;
        const norm = (s) => String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const q = norm(box.value.trim()).split(/\s+/).filter(Boolean);
        const root = box.parentElement;
        root.querySelectorAll('.ch-guide-item').forEach((d) => { d.hidden = q.length > 0 && !q.every((w) => d.dataset.search.includes(w)); if (q.length && !d.hidden) d.open = false; });
        root.querySelectorAll('[data-ch-guide-grp]').forEach((g) => { g.hidden = !g.querySelector('.ch-guide-item:not([hidden])'); });
    });
    const fromHash = () => {
        const m = location.hash.match(/^#guia=([\w-]+)/);
        if (m && document.getElementById('ch-guide-data')) setTimeout(() => start(m[1]), 500);
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fromHash); else fromHash();
    window.addEventListener('hashchange', fromHash);
})();

// ficha: prévia dos anexos dentro da linha do tempo, como no GLPI nativo: rolando o chamado já se vê a imagem grande,
// o PDF aberto e o começo da planilha/Word/texto, sem clicar. Chave "Prévia: Aberta | Compacta" no topo da linha do
// tempo (fica guardada no navegador). Carrega só o que chega perto da tela (IntersectionObserver).
(() => {
    if (window.CH_INLINE) return;
    window.CH_INLINE = true;
    const KEY = 'ch_tl_preview';
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const mode = () => (localStorage.getItem(KEY) || 'aberta');
    const fill = (box) => {
        if (box.dataset.done) return;
        box.dataset.done = '1';
        const a = box.previousElementSibling?.querySelector('a[data-ch-preview]');
        if (!a) return;
        const kind = a.dataset.chPreview;
        if (kind === 'pdf') {
            box.innerHTML = `<iframe src="${esc(a.href)}#view=FitH&toolbar=1" title="${esc(a.dataset.name)}" loading="lazy"></iframe>`;
        } else if (kind === 'video') {
            box.innerHTML = `<video src="${esc(a.href)}" controls preload="metadata"></video>`;
        } else if (kind === 'audio') {
            box.innerHTML = `<audio src="${esc(a.href)}" controls preload="metadata"></audio>`;
        } else {
            box.innerHTML = '<div class="ch-inl-load"><span class="spinner-border spinner-border-sm me-2"></span>Abrindo a prévia…</div>';
            const root = window.CFG_GLPI?.root_doc || '';
            fetch(`${root}/plugins/chamados/ajax/preview.php?docid=${encodeURIComponent(a.dataset.doc)}&tickets_id=${encodeURIComponent(a.dataset.ticket)}`, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then((r) => r.json())
                .then((j) => {
                    box.innerHTML = j.ok
                        ? `<div class="ch-inl-doc ch-pvd-${esc(j.kind)}">${j.note ? `<div class="ch-pvd-note">${esc(j.note)}</div>` : ''}${j.html}</div>`
                          + `<button type="button" class="ch-inl-more" data-ch-inl-more><i class="ti ti-arrows-maximize me-1"></i>Ver inteiro</button>`
                        : `<div class="ch-inl-load">${esc(j.note || 'Sem prévia para este arquivo.')}</div>`;
                })
                .catch(() => { box.innerHTML = '<div class="ch-inl-load">Não consegui abrir a prévia.</div>'; });
        }
    };
    const io = 'IntersectionObserver' in window ? new IntersectionObserver((list) => list.forEach((en) => { if (en.isIntersecting) { io.unobserve(en.target); fill(en.target); } }), {rootMargin: '600px 0px'}) : null;
    const apply = () => {
        const tl = document.querySelector('.ch-tl-list');
        if (!tl) return;
        const open = mode() === 'aberta';
        tl.classList.toggle('ch-inl-on', open);
        document.querySelectorAll('[data-ch-inl-mode]').forEach((b) => b.classList.toggle('on', b.dataset.chInlMode === mode()));
        if (!open) return;
        tl.querySelectorAll('.ch-att-file').forEach((card) => {
            if (card.nextElementSibling?.classList.contains('ch-inl')) return;
            const a = card.querySelector('a[data-ch-preview]');
            if (!a) return;
            const box = document.createElement('div');
            box.className = 'ch-inl ch-inl-' + a.dataset.chPreview;
            card.after(box);
            io ? io.observe(box) : fill(box);
        });
    };
    const init = () => {
        const head = document.querySelector('.ch-tl-head');
        if (!head || !document.querySelector('.ch-tl-list .ch-att')) return;
        const sw = document.createElement('div');
        sw.className = 'ch-inl-switch';
        sw.setAttribute('role', 'group');
        sw.setAttribute('aria-label', 'Prévia dos anexos');
        sw.innerHTML = '<span><i class="ti ti-photo me-1"></i>Prévia dos anexos</span>'
            + '<button type="button" class="ch-chip" data-ch-inl-mode="aberta" title="Imagens grandes, PDF aberto e o começo dos documentos na linha do tempo">Aberta</button>'
            + '<button type="button" class="ch-chip" data-ch-inl-mode="compacta" title="Só miniaturas e cartões; clique em Ver para abrir">Compacta</button>';
        head.querySelector('h3')?.after(sw);
        sw.addEventListener('click', (e) => {
            const b = e.target.closest('[data-ch-inl-mode]');
            if (!b) return;
            localStorage.setItem(KEY, b.dataset.chInlMode);
            apply();
        });
        apply();
    };
    // "Ver inteiro": abre a mesma prévia na janela grande
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-ch-inl-more]');
        if (!b) return;
        b.closest('.ch-inl')?.previousElementSibling?.querySelector('a[data-ch-preview]')?.click();
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();

// ficha: relógios de SLA/OLA ao vivo, artigos sugeridos da Central de Ajuda e motivo de pendência escolhido por atalho
(() => {
    if (window.CH_TIMERS) return;
    window.CH_TIMERS = true;
    const t0 = Date.now();
    const fmt = (s) => {
        const a = Math.abs(Math.round(s));
        const d = Math.floor(a / 86400), h = Math.floor((a % 86400) / 3600), m = Math.floor((a % 3600) / 60), x = a % 60;
        const out = d ? `${d} d ${String(h).padStart(2, '0')} h` : (h ? `${h} h ${String(m).padStart(2, '0')} min` : (m ? `${m} min ${String(x).padStart(2, '0')} s` : `${x} s`));
        return (s < 0 ? '−' : '') + out;
    };
    const ICON = {ok: 'ti-clock-play', warn: 'ti-clock-exclamation', crit: 'ti-alarm', late: 'ti-flame', pause: 'ti-player-pause', off: 'ti-moon', met: 'ti-circle-check', missed: 'ti-alarm-off'};
    const paint = (el) => {
        const state = el.dataset.state;
        const goal = Math.max(60, Number(el.dataset.goal));
        const left0 = Number(el.dataset.left);
        const left = state === 'run' ? left0 - (Date.now() - t0) / 1000 : left0;
        let lv = 'ok';
        if (state === 'met' || state === 'missed' || state === 'pause' || state === 'off') lv = state;
        else if (left < 0) lv = 'late';
        else if (left < 1800 || left / goal < 0.1) lv = 'crit';
        else if (left < 3600 || left / goal < 0.25) lv = 'warn';
        el.dataset.level = lv;
        const c = el.querySelector('[data-clock]');
        c.textContent = lv === 'met' ? 'Cumprido' : (lv === 'missed' ? 'Estourou' : (lv === 'late' ? fmt(left) : fmt(left)));
        el.querySelector('[data-fill]').style.width = (lv === 'met' || lv === 'missed' ? 100 : Math.max(0, Math.min(100, ((goal - left) / goal) * 100))) + '%';
        el.querySelector('[data-ic]').innerHTML = `<i class="ti ${ICON[lv] || ICON.ok}"></i>`;
        if (lv === 'late' && !el.dataset.subSet) { el.dataset.subSet = '1'; const sub = el.querySelector('[data-sub]'); if (sub && !sub.textContent.trim()) sub.textContent = 'Prazo estourado'; }
    };
    const timers = () => document.querySelectorAll('[data-timer]');
    const startTimers = () => { if (timers().length) { timers().forEach(paint); setInterval(() => timers().forEach(paint), 1000); } };

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const startKb = () => {
    const kb = document.querySelector('[data-ch-kb]');
    if (kb) {
        const list = kb.querySelector('[data-ch-kb-list]');
        const itil = kb.dataset.itil || '0';
        fetch(kb.dataset.chKb + '/ajax/search.php?' + new URLSearchParams({q: kb.dataset.q || '', itil, channel: 'native', limit: 4}), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then((r) => r.json())
            .then((d) => {
                if (!d.ok) { list.textContent = 'A Central de Ajuda não respondeu.'; return; }
                kb.classList.toggle('has', d.results.length > 0);
                list.innerHTML = d.results.length
                    ? '<ul class="ch-help-list">' + d.results.map((x) => `<li><a href="${esc(x.url)}&from=native" target="_blank" rel="noopener">${x.ill || '<i class="ti ti-file-text"></i>'}<span><b>${esc(x.title)}</b><small>${esc(x.category)}</small></span></a></li>`).join('') + '</ul>'
                    : 'Nenhum artigo parecido na Central de Ajuda.';
            })
            .catch(() => { list.textContent = 'Sem resposta da Central de Ajuda.'; });
    }
    };
    const go = () => { startTimers(); startKb(); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
    document.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-ch-pend-reason]');
        if (!chip) return;
        const id = chip.dataset.chPendReason;
        // a gaveta abre pelo clique; depois escolhe o motivo clicado
        setTimeout(() => document.querySelector(`.oak-drawer-body input[name="reason_id"][value="${id}"]`)?.click(), 200);
    });
})();

