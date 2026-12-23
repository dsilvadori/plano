// Banco de questões: filtros, treinamento, criação e realização de simulados.

const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const csrf = () => $('meta[name="csrf-token"]')?.content ?? '';
const formatNumber = (value) => Number(value).toLocaleString('pt-BR');
const normalize = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const debounce = (callback, delay) => {
    let timer;

    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => callback(...args), delay);
    };
};

const post = async (url, body, options = {}) => {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(body),
        ...options,
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw Object.assign(new Error(data.message || 'Não foi possível concluir. Tente novamente.'), { status: response.status });
    }

    return data;
};

/* ---------- Seleção múltipla ---------- */

const MASCULINE = new Set(['assunto', 'subassunto', 'ano', 'cargo', 'concurso']);

let facetsCache;
const facets = () => (facetsCache ??= JSON.parse($('[data-qb-facets]')?.textContent || '{}'));

class MultiSelect {
    constructor(root) {
        this.root = root;
        this.facet = root.dataset.ms;
        this.name = root.dataset.msName;
        this.parentFacet = root.dataset.msParent || null;
        this.selected = new Set(JSON.parse(root.dataset.msSelected || '[]'));
        this.parents = [];
        root.multiSelect = this;

        const labelId = $('.qb-label', root).id;
        this.button = document.createElement('button');
        this.button.type = 'button';
        this.button.className = 'qb-input qb-ms-button';
        this.button.setAttribute('aria-expanded', 'false');
        this.button.setAttribute('aria-describedby', labelId);
        this.panel = document.createElement('div');
        this.panel.className = 'qb-ms-panel';
        this.panel.hidden = true;
        this.inputs = document.createElement('span');
        this.inputs.hidden = true;
        root.append(this.button, this.panel, this.inputs);

        this.button.addEventListener('click', () => this.toggle(this.panel.hidden));
        root.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !this.panel.hidden) {
                event.stopPropagation();
                this.toggle(false);
                this.button.focus();
            }
        });
        document.addEventListener('click', (event) => {
            if (!root.contains(event.target)) {
                this.toggle(false);
            }
        });
        this.sync();
    }

    options() {
        const all = facets()[this.facet] ?? [];

        return this.parentFacet ? all.filter((option) => this.parents.includes(option.parent)) : all;
    }

    setParents(parents) {
        this.parents = parents;
        const available = new Set(this.options().map((option) => option.value));
        this.selected = new Set([...this.selected].filter((value) => available.has(value)));
        this.toggle(false);
        this.sync();
    }

    toggle(open) {
        if (open && !this.button.disabled) {
            this.renderPanel();
        }

        this.panel.hidden = !open;
        this.button.setAttribute('aria-expanded', String(open));

        if (open) {
            $('input', this.panel)?.focus();
        }
    }

    renderPanel() {
        const options = this.options();
        const list = document.createElement('div');
        list.className = 'qb-ms-list';

        const render = (term = '') => {
            const needle = normalize(term);
            // Listas enormes: mostra as primeiras e deixa a busca refinar (as marcadas sempre aparecem).
            const matches = options.filter((option) => normalize(option.label).includes(needle));
            const shown = [...matches.filter((option) => this.selected.has(option.value)), ...matches.filter((option) => !this.selected.has(option.value))].slice(0, 200);

            list.replaceChildren(...shown.map((option) => {
                const label = document.createElement('label');
                const input = document.createElement('input');
                const text = document.createElement('span');
                const count = document.createElement('small');
                input.type = 'checkbox';
                input.checked = this.selected.has(option.value);
                input.addEventListener('change', () => {
                    this.selected[input.checked ? 'add' : 'delete'](option.value);
                    this.sync();
                    this.root.dispatchEvent(new CustomEvent('qb:change', { bubbles: true }));
                });
                text.textContent = option.label;
                count.textContent = formatNumber(option.count);
                label.append(input, text, count);

                return label;
            }));

            if (shown.length < matches.length || shown.length === 0) {
                const note = document.createElement('p');
                note.className = 'qb-muted';
                note.textContent = shown.length === 0 ? 'Nada encontrado.' : 'Digite para ver outras opções.';
                list.append(note);
            }
        };

        this.panel.replaceChildren(list);

        if (options.length > 8) {
            const search = document.createElement('input');
            search.type = 'search';
            search.className = 'qb-input';
            search.placeholder = 'Procurar...';
            search.setAttribute('aria-label', 'Procurar opção');
            search.addEventListener('input', () => render(search.value));
            search.addEventListener('keydown', (event) => event.key === 'Enter' && event.preventDefault());
            this.panel.prepend(search);
        }

        render();
    }

    sync() {
        const options = this.options();
        const labels = options.filter((option) => this.selected.has(option.value)).map((option) => option.label);
        const waiting = this.parentFacet && this.parents.length === 0;

        this.button.disabled = Boolean(waiting) || options.length === 0;
        this.button.textContent = waiting
            ? (this.parentFacet === 'materia' ? 'Escolha a matéria' : 'Escolha o assunto')
            : (labels.length === 0 ? (MASCULINE.has(this.facet) ? 'Todos' : 'Todas') : (labels.length === 1 ? labels[0] : `${labels.length} selecionados`));
        this.button.title = labels.join(', ');
        this.button.classList.toggle('is-active', labels.length > 0);
        this.inputs.replaceChildren(...[...this.selected].map((value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = this.name;
            input.value = value;

            return input;
        }));
    }
}

/** Cria as seleções dentro de root e liga matéria → assunto → subassunto. */
const setupMultiSelects = (root) => {
    const selects = $$('[data-ms]', root).filter((element) => !element.multiSelect).map((element) => new MultiSelect(element));
    const byFacet = Object.fromEntries(selects.map((select) => [select.facet, select]));

    const cascade = (facet) => selects.filter((select) => select.parentFacet === facet).forEach((child) => {
        child.setParents([...(byFacet[facet]?.selected ?? [])]);
        cascade(child.facet);
    });

    ['materia', 'assunto'].forEach((facet) => {
        // Chegou por link só com o assunto: seleciona a matéria dele, senão o filtro se perderia.
        const child = selects.find((select) => select.parentFacet === facet);

        if (child && child.selected.size && byFacet[facet] && byFacet[facet].selected.size === 0) {
            (facets()[child.facet] ?? []).filter((option) => child.selected.has(option.value))
                .forEach((option) => byFacet[facet].selected.add(option.parent));
            byFacet[facet].sync();
        }
    });
    if (byFacet.materia) {
        cascade('materia');
    }
    root.addEventListener('qb:change', (event) => {
        const facet = event.target.dataset?.ms;

        if (facet) {
            cascade(facet);
        }
    });

    return byFacet;
};

const fetchCount = async (url, params, signal) => {
    const response = await fetch(`${url}?${params}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });

    if (!response.ok) {
        throw new Error('count');
    }

    return (await response.json()).count;
};

/** Contagem ao vivo: cancela a consulta anterior quando o filtro muda de novo. */
const liveCount = (url, readParams, show) => {
    let controller;

    return debounce(async () => {
        controller?.abort();
        controller = new AbortController();

        try {
            show(await fetchCount(url, readParams(), controller.signal));
        } catch (error) {
            if (error.name !== 'AbortError') {
                show(null);
            }
        }
    }, 300);
};

/* ---------- Treinamento ---------- */

const setupTraining = (form) => {
    const panel = form.closest('[data-qb-collapse]');

    if (panel?.dataset.qbCollapse === 'mobile' && window.matchMedia('(max-width: 767px)').matches) {
        panel.open = false;
    }

    setupMultiSelects(form);

    const output = $('[data-qb-count]');
    const refresh = liveCount(form.dataset.countUrl, () => new URLSearchParams(new FormData(form)), (count) => {
        output.textContent = count === null ? '—' : formatNumber(count);
    });

    ['change', 'input', 'qb:change'].forEach((type) => form.addEventListener(type, refresh));

    const saveForm = $('[data-qb-save-form]');
    $('[data-qb-save-filter]')?.addEventListener('click', () => {
        saveForm.hidden = !saveForm.hidden;

        if (!saveForm.hidden) {
            $('input[name="name"]', saveForm).focus();
        }
    });
    saveForm?.addEventListener('submit', () => {
        $('[data-qb-save-fields]', saveForm).replaceChildren(...[...new FormData(form)].map(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;

            return input;
        }));
    });
};

const setupQuestion = (article) => {
    const form = $('[data-qb-answer-form]', article);
    const submit = $('button[type="submit"]', form);
    const retry = $('[data-qb-retry]', form);
    const next = $('[data-qb-next]', form);
    const feedback = $('[data-qb-feedback]', article);
    let startedAt = Date.now();

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const choice = form.elements.question_option_id.value;

        if (!choice || submit.disabled) {
            return;
        }

        submit.disabled = true;

        try {
            const result = await post(form.action, {
                question_option_id: Number(choice),
                seconds: Math.round((Date.now() - startedAt) / 1000),
            });
            const correct = new Set(result.correct_option_ids.map(Number));

            $$('[data-option]', form).forEach((option) => {
                const id = Number(option.dataset.option);
                const chosen = id === result.selected_option_id;
                const comment = result.option_commentaries?.[id];
                $('input', option).disabled = true;
                option.classList.toggle('is-correct', correct.has(id));
                option.classList.toggle('is-wrong', chosen && !correct.has(id) && !result.is_annulled);
                $('[data-option-result]', option).textContent = [correct.has(id) ? '✓ Correta' : '', chosen ? 'Sua resposta' : ''].filter(Boolean).join(' · ');
                const box = $('[data-option-comment]', option);
                box.hidden = !comment;
                // HTML já sanitizado no servidor (QuestionTextRenderer).
                box.innerHTML = comment || '';
            });

            const verdict = $('[data-qb-verdict]', feedback);
            const key = result.answer_key ? ` Gabarito: ${result.answer_key}.` : '';
            verdict.textContent = result.is_annulled
                ? 'Questão anulada: não conta no seu desempenho.'
                : (result.is_correct ? `✓ Você acertou!${key}` : `✕ Você errou.${key}`);
            verdict.classList.toggle('is-good', result.is_correct && !result.is_annulled);
            verdict.classList.toggle('is-bad', !result.is_correct && !result.is_annulled);
            $('[data-qb-commentary]', feedback).innerHTML = result.commentary_html;
            $('[data-qb-teacher]', feedback).hidden = !result.teacher_commentary_html;
            $('[data-qb-teacher-text]', feedback).innerHTML = result.teacher_commentary_html || '';
            feedback.hidden = false;
            submit.hidden = true;
            retry.hidden = false;

            if (next) {
                next.hidden = false;
            }
        } catch (error) {
            const banner = error.status === 429 && $('[data-qb-trial-message]');

            if (banner) {
                banner.textContent = error.message;
                banner.scrollIntoView({ behavior: 'smooth', block: 'center' });
            } else {
                window.alert(error.message);
            }
        } finally {
            submit.disabled = false;
        }
    });

    retry.addEventListener('click', () => {
        form.reset();
        $$('[data-option]', form).forEach((option) => {
            option.classList.remove('is-correct', 'is-wrong');
            $('input', option).disabled = false;
            $('[data-option-result]', option).textContent = '';
            $('[data-option-comment]', option).hidden = true;
        });
        feedback.hidden = true;
        submit.hidden = false;
        retry.hidden = true;

        if (next) {
            next.hidden = true;
        }

        startedAt = Date.now();
    });

    $$('[data-qb-toggle]', article).forEach((button) => button.addEventListener('click', async () => {
        const active = button.getAttribute('aria-pressed') !== 'true';
        button.disabled = true;

        try {
            await post(article.dataset.stateUrl, { [button.dataset.qbToggle]: active });
            button.setAttribute('aria-pressed', String(active));
        } catch (error) {
            window.alert(error.message);
        } finally {
            button.disabled = false;
        }
    }));

    const note = $('[data-qb-note]', article);
    const noteStatus = $('[data-qb-note-status]', article);
    let savedNote = note.value;
    const saveNote = async () => {
        if (note.value === savedNote) {
            return;
        }

        const value = note.value;

        try {
            await post(article.dataset.stateUrl, { note: value }, { keepalive: true });
            savedNote = value;
            noteStatus.textContent = 'Anotação salva.';
        } catch {
            noteStatus.textContent = 'Não foi possível salvar. Verifique a conexão.';
        }
    };
    note.addEventListener('input', () => { noteStatus.textContent = 'Salvando...'; });
    note.addEventListener('input', debounce(saveNote, 800));
    window.addEventListener('pagehide', saveNote);

    const notebooks = $('[data-qb-notebooks]', article);
    const list = $('[data-qb-notebook-list]', notebooks);
    const toggleNotebook = (id, add) => post(notebooks.dataset.toggleUrl.replace('NOTEBOOK', id), { add });

    list.addEventListener('change', async ({ target }) => {
        try {
            await toggleNotebook(target.value, target.checked);
        } catch (error) {
            target.checked = !target.checked;
            window.alert(error.message);
        }
    });
    $('[data-qb-notebook-new]', notebooks).addEventListener('submit', async (event) => {
        event.preventDefault();
        const field = event.target.elements.name;

        try {
            const notebook = await post(notebooks.dataset.storeUrl, { name: field.value });
            await toggleNotebook(notebook.id, true);
            const label = document.createElement('label');
            const input = document.createElement('input');
            label.className = 'qb-pop-check';
            input.type = 'checkbox';
            input.value = notebook.id;
            input.checked = true;
            label.append(input, ` ${notebook.name}`);
            list.append(label);
            field.value = '';
        } catch (error) {
            window.alert(error.message);
        }
    });

    $('[data-qb-report]', article).addEventListener('submit', async (event) => {
        event.preventDefault();
        const report = event.target;
        const status = $('[data-qb-report-status]', report);

        try {
            status.textContent = (await post(report.action, { reason: report.elements.reason.value, message: report.elements.message.value })).message;
            report.elements.message.value = '';
        } catch (error) {
            status.textContent = error.message;
        }
    });
};

/* ---------- Criação de simulado ---------- */

const setupSimulationForm = (form) => {
    const countUrl = form.dataset.countUrl;
    const pool = $('[data-qb-pool]', form);
    const poolParam = (params) => {
        if (pool.value === 'errei') {
            params.set('situacao', 'errei');
        } else if (pool.value === 'nao-resolvidas') {
            params.append('excluir[]', 'resolvidas');
            params.append('excluir[]', 'desatualizadas');
        }

        // Anuladas nunca entram em simulado.
        if (params.has('excluir[]')) {
            params.append('excluir[]', 'anuladas');
        }

        return params;
    };

    const quick = $('[data-qb-mode="quick"]', form);
    setupMultiSelects(quick);
    const refreshQuick = liveCount(countUrl, () => {
        const params = new URLSearchParams();
        [...new FormData(form)].forEach(([name, value]) => {
            const match = name.match(/^filters\[(\w+)\](\[\])?$/);

            if (match) {
                params.append(match[1] + (match[2] ?? ''), value);
            }
        });

        return poolParam(params);
    }, (count) => { $('[data-qb-quick-count]', form).textContent = count === null ? '—' : formatNumber(count); });
    ['change', 'qb:change'].forEach((type) => quick.addEventListener(type, refreshQuick));

    const container = $('[data-qb-blocks]', form);
    const template = $('[data-qb-block-template]', form);
    let nextIndex = $$('[data-qb-block]', container).length;
    const blockRefreshers = new Map();

    const updateTotal = () => {
        $('[data-qb-blocks-total]', form).textContent = $$('[data-qb-block-quantity]', container)
            .reduce((total, input) => total + (Number(input.value) || 0), 0);
    };

    const setupBlock = (block) => {
        const selects = setupMultiSelects(block);
        const subject = $('[data-qb-block-subject]', block);
        const count = $('[data-qb-block-count]', block);
        const refresh = liveCount(countUrl, () => {
            const params = new URLSearchParams({ 'materia[]': subject.value });
            Object.values(selects).forEach((select) => select.selected.forEach((value) => params.append(`${select.facet}[]`, value)));

            return poolParam(params);
        }, (total) => { count.textContent = subject.value && total !== null ? `${formatNumber(total)} disponíveis` : ''; });
        const applySubject = () => selects.assunto?.setParents(subject.value ? [subject.value] : []);

        subject.addEventListener('change', () => { applySubject(); refresh(); });
        block.addEventListener('qb:change', refresh);
        $('[data-qb-block-quantity]', block).addEventListener('input', updateTotal);
        $('[data-qb-remove-block]', block).addEventListener('click', () => {
            if ($$('[data-qb-block]', container).length > 1) {
                blockRefreshers.delete(block);
                block.remove();
                updateTotal();
            }
        });
        blockRefreshers.set(block, refresh);
        applySubject();

        if (subject.value) {
            refresh();
        }
    };

    $$('[data-qb-block]', container).forEach(setupBlock);
    updateTotal();

    $('[data-qb-add-block]', form).addEventListener('click', () => {
        const holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.replaceAll('__INDEX__', nextIndex++);
        const block = holder.firstElementChild;
        container.append(block);
        setupBlock(block);
        updateTotal();
        $('select', block).focus();
    });

    const applyMode = () => {
        const mode = form.elements.mode.value;
        $$('[data-qb-mode]', form).forEach((section) => {
            section.hidden = section.dataset.qbMode !== mode;
            // Campos do modelo não escolhido não são validados nem enviados.
            $$('input, select', section).forEach((field) => { field.disabled = section.hidden || field.hasAttribute('data-keep-disabled'); });
        });

        if (mode === 'quick') {
            refreshQuick();
        }
    };
    $$('input:disabled', quick).forEach((field) => field.setAttribute('data-keep-disabled', ''));
    $$('input[name="mode"]', form).forEach((input) => input.addEventListener('change', applyMode));
    applyMode();

    pool.addEventListener('change', () => {
        refreshQuick();
        blockRefreshers.forEach((refresh) => refresh());
    });
    const timed = $('[data-qb-timed]', form);
    const applyTimed = () => $$('[data-qb-duration]', form).forEach((field) => {
        field.hidden = timed.value !== '1';
        $('input', field).disabled = field.hidden;
    });
    timed.addEventListener('change', applyTimed);
    applyTimed();
};

/* ---------- Realização da prova ---------- */

const setupExam = (exam) => {
    const items = $$('[data-qb-item]', exam);
    const jumps = $$('[data-qb-jump]', exam);
    const clock = $('[data-qb-clock]', exam);
    const status = $('[data-qb-save-status]', exam);
    const finishForm = $('[data-qb-finish]', exam);
    const limited = exam.dataset.remaining !== '';
    const dirty = new Set();
    let current = 0;
    let leaving = false;
    let saving = null;
    let base = Number(limited ? exam.dataset.remaining : exam.dataset.used);
    let baseAt = Date.now();
    let shownAt = Date.now();

    const answerOf = (item) => $('input[type="radio"]:checked', item)?.value ?? null;
    const isMarked = (item) => $('[data-qb-mark]', item).getAttribute('aria-pressed') === 'true';
    const time = () => {
        const elapsed = Math.floor((Date.now() - baseAt) / 1000);

        return limited ? Math.max(0, base - elapsed) : base + elapsed;
    };

    const trackTime = () => {
        const item = items[current];
        item.dataset.seconds = Number(item.dataset.seconds) + Math.round((Date.now() - shownAt) / 1000);
        shownAt = Date.now();
        dirty.add(item);
    };

    const render = () => {
        items.forEach((item, index) => {
            item.hidden = index !== current;
            const answered = answerOf(item) !== null;
            const marked = isMarked(item);
            $('[data-qb-mark]', item).textContent = marked ? 'Marcada para revisão' : 'Marcar para revisão';
            jumps[index].classList.toggle('is-answered', answered);
            jumps[index].classList.toggle('is-marked', marked);
            jumps[index].toggleAttribute('aria-current', index === current);
            jumps[index].setAttribute('aria-label', `Questão ${index + 1}, ${answered ? 'respondida' : 'em branco'}${marked ? ', marcada para revisão' : ''}`);
        });
        $('[data-qb-answered]', exam).textContent = items.filter((item) => answerOf(item) !== null).length;
    };

    const payload = (batch) => ({
        items: batch.map((item) => ({
            id: Number(item.dataset.qbItem),
            answer: answerOf(item),
            marked: isMarked(item),
            seconds: Number(item.dataset.seconds),
        })),
    });

    const save = () => {
        // Uma gravação por vez, para uma resposta antiga nunca chegar depois da nova.
        saving = (saving ?? Promise.resolve()).then(async () => {
            const batch = [...dirty];
            batch.forEach((item) => dirty.delete(item));

            try {
                const result = await post(exam.dataset.saveUrl, payload(batch));

                if (result.finished) {
                    leaving = true;
                    window.location.href = result.url;

                    return true;
                }

                if (limited && result.remaining !== null) {
                    base = result.remaining;
                    baseAt = Date.now();
                }

                status.textContent = dirty.size ? 'Salvando...' : 'Salvo';

                return true;
            } catch (error) {
                batch.forEach((item) => dirty.add(item));
                status.textContent = [401, 419].includes(error.status)
                    ? 'Sua sessão expirou. Recarregue a página para continuar.'
                    : 'Sem conexão. Tentando salvar de novo...';

                return false;
            }
        });

        return saving;
    };
    const saveSoon = debounce(save, 400);

    const go = (index) => {
        if (index < 0 || index >= items.length || index === current) {
            return;
        }

        trackTime();
        current = index;
        render();
        saveSoon();
        items[current].scrollIntoView({ block: 'nearest' });
    };

    items.forEach((item) => {
        const touched = () => {
            dirty.add(item);
            status.textContent = 'Salvando...';
            render();
            saveSoon();
        };
        item.addEventListener('change', touched);
        $('[data-qb-mark]', item).addEventListener('click', ({ currentTarget }) => {
            currentTarget.setAttribute('aria-pressed', String(!isMarked(item)));
            touched();
        });
        $('[data-qb-clear]', item).addEventListener('click', () => {
            $$('input[type="radio"]', item).forEach((input) => { input.checked = false; });
            touched();
        });
        $$('[data-qb-go]', item).forEach((button) => button.addEventListener('click', () => go(current + Number(button.dataset.qbGo))));
    });
    jumps.forEach((button, index) => button.addEventListener('click', () => go(index)));

    const submitAfterSave = async (form) => {
        trackTime();

        if (!await save()) {
            window.alert('Não foi possível salvar as últimas respostas. Verifique a conexão e tente de novo.');

            return;
        }

        if (!leaving) {
            leaving = true;
            form.submit();
        }
    };
    finishForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const blank = items.filter((item) => answerOf(item) === null).length;
        const marked = items.filter(isMarked).length;
        const warnings = [blank ? `${blank} em branco` : '', marked ? `${marked} marcada(s) para revisão` : ''].filter(Boolean).join(' e ');

        if (window.confirm(warnings ? `Você tem ${warnings}. Finalizar mesmo assim?` : 'Finalizar o simulado?')) {
            submitAfterSave(finishForm);
        }
    });
    $('[data-qb-leave]', exam).addEventListener('submit', (event) => {
        event.preventDefault();
        submitAfterSave(event.target);
    });

    const tick = () => {
        const seconds = time();
        const parts = [Math.floor(seconds / 3600), Math.floor((seconds % 3600) / 60), seconds % 60].map((part) => String(part).padStart(2, '0'));
        clock.textContent = parts.join(':');
        clock.classList.toggle('is-ending', limited && seconds <= 300);

        if (limited && seconds === 0 && !leaving) {
            // O servidor encerra a prova ao receber qualquer pedido depois do tempo.
            leaving = true;
            finishForm.submit();
        }
    };
    tick();
    setInterval(tick, 1000);

    // Sinal de presença (mantém o cronômetro) e nova tentativa do que não foi salvo.
    setInterval(() => {
        if (document.visibilityState === 'visible' && !leaving) {
            trackTime();
            save();
        }
    }, 30000);

    window.addEventListener('pagehide', () => {
        if (!leaving) {
            trackTime();
            post(exam.dataset.saveUrl, payload([...dirty]), { keepalive: true }).catch(() => {});
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && !leaving) {
            shownAt = Date.now();
            save();
        } else if (!leaving) {
            trackTime();
            save();
        }
    });

    if (window.matchMedia('(max-width: 1023px)').matches) {
        $('.qb-exam-map', exam).open = false;
    }

    render();
};

const boot = () => {
    // No celular as abas rolam na horizontal: mostra a atual.
    $$('.qb-tabs').forEach((tabs) => {
        const active = $('[aria-current]', tabs);

        if (active) {
            tabs.scrollLeft = active.offsetLeft - tabs.offsetLeft - (tabs.clientWidth - active.offsetWidth) / 2;
        }
    });
    $$('[data-qb-filter-form]').forEach(setupTraining);
    $$('[data-qb-question]').forEach(setupQuestion);
    $$('[data-qb-simulation-form]').forEach(setupSimulationForm);
    $$('[data-qb-exam]').forEach(setupExam);
    $$('form[data-confirm]').forEach((form) => form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) {
            event.preventDefault();
        }
    }));
    $$('[data-qb-autosubmit]').forEach((form) => form.addEventListener('change', () => form.submit()));
    // Menus da questão: um aberto por vez.
    $$('.qb-tool').forEach((tool) => tool.addEventListener('toggle', () => {
        if (tool.open) {
            $$('.qb-tool[open]').filter((other) => other !== tool).forEach((other) => { other.open = false; });
        }
    }));
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
