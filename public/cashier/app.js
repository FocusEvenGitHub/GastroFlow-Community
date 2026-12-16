function cashierApp() {
    // Instância do Tom Select da busca de adicionais (spec 070). Fica fora do objeto do
    // Alpine de propósito: no estado reativo ela seria embrulhada num Proxy.
    let addonSearch = null;

    return {
        ...GF.ui(), // toasts, showMessage, tema (spec 056)
        orderNumber: '',
        orderNumberAuto: true, // false once the cashier edits the suggested number by hand
        customerName: '',
        menu: [],               // array vindo da API
        categories: [],         // nomes únicos das categorias
        currentCategory: 'all',
        searchQuery: '',
        selectedItems: [],
        loading: true,
        submitting: false,
        // Modal de confirmação antes de enviar (spec 046): reduz o esquecimento de
        // marcar "para viagem" dando uma última chance de revisar os itens.
        confirmingOrder: false,
        printTicket: true,
        // Pagamento no modal de confirmação (spec 092): [{ uid, method, amountText }].
        payments: [],
        paymentAdding: false,
        paymentRequired: false, // Admin › "Exigir forma de pagamento no caixa"
        // Switch "Nota fiscal" (spec 092): só com o serviço fiscal conectado; começa
        // desligado e lembra a escolha neste computador.
        fiscalAvailable: false,
        fiscalRequested: GF.readSetting('cashierFiscalRequested') === '1',
        PAYMENT_METHODS: [
            { id: 'cash', label: 'Dinheiro' },
            { id: 'credit_card', label: 'Cartão de crédito' },
            { id: 'debit_card', label: 'Cartão de débito' },
            { id: 'food_voucher', label: 'Vale-alimentação' },
            { id: 'meal_voucher', label: 'Vale-refeição' },
            { id: 'pix', label: 'PIX' }
        ],
        // Estado da impressora (spec 039). Bloqueio nunca impede criar pedido — a regra
        // dura do roadmap diz que falha de impressora não invalida pedido.
        printerBlocked: false,
        printerFailures: 0,
        lastPrintFailureSeen: null,
        reactivatingPrinter: false,
        viewMode: localStorage.getItem('cashierViewMode') || 'grid',
        reorderMode: false,
        dragSource: null, // { categoryName, index }
        reordering: false,
        nextUid: 1,             // chave única por linha do pedido (x-for)
        // Monte Seu Prato (spec 030): dish = item do cardápio, quantities = { addonId: qtd },
        // editIndex = índice em selectedItems quando editando uma montagem existente
        builder: { open: false, dish: null, quantities: {}, editIndex: null },
        // Desconto por item (spec 058): teto do Admin em centésimos de % (10000 = 100%) e o
        // modal "Desconto no item". Cada linha guarda item.discount = { type, valueText } ou null.
        maxDiscount: 10000,
        discountModal: { open: false, index: null, type: 'percent', valueText: '' },
        MAX_ADDON_QTY: 10,
        ADDON_CATEGORY: 'Adicionais',
        FOOD_CATEGORY_LABELS: {
            protein: 'Proteínas', grain: 'Grãos', vegetable: 'Vegetais',
            sauce: 'Molhos', side: 'Acompanhamentos', other: 'Outros'
        },

        // Polling em vez de SSE pelo mesmo motivo da cozinha: o worker de impressão roda em
        // outro container e o SSE atual lê um arquivo local, invisível entre eles (spec 039).
        startPrinterWatch() {
            this.refreshPrinterStatus();
            setInterval(() => this.refreshPrinterStatus(), 15000);
        },

        async refreshPrinterStatus() {
            try {
                const status = await GF.api('/api/printer/status');

                if (status.last_failed_order_id && status.last_failed_order_id !== this.lastPrintFailureSeen) {
                    this.lastPrintFailureSeen = status.last_failed_order_id;
                    this.showMessage(`Erro ao imprimir o pedido #${status.last_failed_order_id}`, 'danger');
                }
                if (!status.last_failed_order_id) {
                    this.lastPrintFailureSeen = null;
                }

                this.printerBlocked = status.blocked;
                this.printerFailures = status.consecutive_failures;
            } catch (err) {
                console.error('Erro ao consultar status da impressora:', err);
            }
        },

        async reactivatePrinting() {
            this.reactivatingPrinter = true;
            try {
                await GF.api('/api/printer/reset', { method: 'POST' });
                await this.refreshPrinterStatus();
                this.showMessage('Impressão reativada', 'success');
            } catch (err) {
                this.showMessage(err.message, 'danger');
            } finally {
                this.reactivatingPrinter = false;
            }
        },

        // Cardápio + senha sugerida. Também chamado quando a conexão volta e o caixa
        // abriu sem servidor, com o cardápio vazio (spec 057).
        async loadMenu() {
            // A senha sugerida é opcional: se falhar, o caixa digita à mão.
            const [menu, next, maxDiscount] = await Promise.all([
                GF.api('/api/menu'),
                GF.api('/api/orders/next-number').catch(() => null),
                // Sem o teto, a tela segue com o padrão (100%): o servidor valida de novo.
                GF.api('/api/settings/discount').catch(() => null)
            ]);
            if (maxDiscount !== null) {
                this.maxDiscount = Math.round(Number(maxDiscount.discount_max_percent) * 100);
                this.paymentRequired = maxDiscount.payment_required === true;
            }
            this.categories = this.sortPratoDoDiaFirst([...new Set(menu.map(c => c.category_name))]);
            this.menu = this.sortMenuPratoDoDiaFirst(menu);
            if (next && this.orderNumberAuto) {
                this.orderNumber = String(next.next);
            }
        },

        async init() {
            this.applyTheme();
            this.startConnectionWatch(() => {
                if (!this.menu.length) this.loadMenu().catch(err => this.showMessage(err.message, 'danger'));
            });
            try {
                await this.loadMenu();
            } catch (err) {
                this.showMessage(err.message, 'danger');
            } finally {
                this.startPrinterWatch();
                this.loading = false;
            }
            // Em segundo plano: um serviço fiscal lento só atrasa o switch, nunca o caixa.
            GF.api('/api/fiscal/enabled')
                .then(data => { this.fiscalAvailable = data.enabled === true; })
                .catch(() => { this.fiscalAvailable = false; });
        },

        saveFiscalChoice() {
            try { localStorage.setItem('cashierFiscalRequested', this.fiscalRequested ? '1' : '0'); } catch (_) {}
        },

        // ── Pagamento (spec 092) — mesmas regras do PricingService::paymentChange() ──
        get totalCents() {
            return Math.round(this.total * 100);
        },

        get paidCents() {
            return this.payments.reduce((sum, p) => sum + (GF.discount.parse(p.amountText) ?? 0), 0);
        },

        get paymentNeeded() {
            return this.paymentRequired || (this.fiscalAvailable && this.fiscalRequested);
        },

        // Texto do problema, ou null quando dá para confirmar.
        get paymentError() {
            if (this.payments.length === 0) {
                return this.paymentNeeded ? 'Informe a forma de pagamento.' : null;
            }
            if (this.payments.some(p => !GF.discount.parse(p.amountText))) return 'Informe o valor de cada forma de pagamento.';
            if (this.paidCents < this.totalCents) return 'O pagamento não cobre o total do pedido.';
            const cash = this.payments.filter(p => p.method === 'cash')
                .reduce((sum, p) => sum + GF.discount.parse(p.amountText), 0);
            if (this.paidCents - this.totalCents > cash) return 'Só pagamento em dinheiro pode ter troco.';
            return null;
        },

        paymentLabel(method) {
            return (this.PAYMENT_METHODS.find(m => m.id === method) || {}).label || method;
        },

        // Nova forma já com o que falta pagar.
        addPayment(method) {
            const missing = Math.max(0, this.totalCents - this.paidCents);
            this.payments.push({ uid: this.nextUid++, method, amountText: missing ? GF.discount.money(missing) : '' });
            this.paymentAdding = false;
        },

        removePayment(index) {
            this.payments.splice(index, 1);
        },

        // Menu filtrado pela categoria selecionada e pela busca por nome
        get filteredMenu() {
            let menu = this.currentCategory === 'all'
                ? this.menu
                : this.menu.filter(cat => cat.category_name === this.currentCategory);

            const query = this.searchQuery.trim().toLowerCase();
            if (!query) return menu;

            return menu
                .map(cat => ({ ...cat, items: cat.items.filter(item => item.name.toLowerCase().includes(query)) }))
                .filter(cat => cat.items.length > 0);
        },

        // Adiciona item ao pedido (padrão: Local)
        addItem(item) {
            if (item.available === false) return;
            if (item.is_customizable) {
                this.openBuilder(item);
                return;
            }
            const existing = this.selectedItems.find(i => i.id === item.id && !i.components);
            if (existing) {
                existing.quantity++;
            } else {
                this.selectedItems.push({
                    uid: this.nextUid++,
                    id: item.id,
                    name: item.name,
                    price: parseFloat(item.price),
                    quantity: 1,
                    notes: '',
                    showNotes: false,
                    category_name: item.category_name || '',
                    diningOption: 'local',
                    discount: null
                });
            }
            // Limpa a busca para facilitar a próxima seleção
            this.searchQuery = '';
        },

        // ── Monte Seu Prato (spec 030) ──

        // Adicionais disponíveis, agrupados por food_category
        get addonGroups() {
            const category = this.menu.find(c => c.category_name === this.ADDON_CATEGORY);
            const groups = {};
            for (const addon of (category ? category.items : [])) {
                if (addon.available === false || addon.is_customizable) continue;
                const key = addon.food_category || 'other';
                if (!groups[key]) groups[key] = [];
                groups[key].push(addon);
            }
            const order = Object.keys(this.FOOD_CATEGORY_LABELS);
            return Object.keys(groups)
                .sort((a, b) => (order.indexOf(a) + 1 || 99) - (order.indexOf(b) + 1 || 99))
                .map(key => ({ key, label: this.FOOD_CATEGORY_LABELS[key] || 'Outros', items: groups[key] }));
        },

        // Adicionais escolhidos na montagem atual, na ordem do cardápio
        get builderLines() {
            return this.addonGroups
                .flatMap(g => g.items)
                .filter(a => this.builderQty(a.id) > 0)
                .map(a => ({ id: a.id, name: a.name, price: parseFloat(a.price), quantity: this.builderQty(a.id) }));
        },

        get builderCount() {
            return this.builderLines.reduce((sum, l) => sum + l.quantity, 0);
        },

        // Preço de um prato montado: base + Σ(preço do adicional × qtd), somado em centavos
        get builderUnitPrice() {
            if (!this.builder.dish) return 0;
            const cents = this.builderLines.reduce(
                (sum, l) => sum + Math.round(l.price * 100) * l.quantity,
                Math.round(parseFloat(this.builder.dish.price) * 100)
            );
            return cents / 100;
        },

        builderQty(addonId) {
            return this.builder.quantities[addonId] || 0;
        },

        stepAddon(addonId, delta) {
            const qty = Math.min(this.MAX_ADDON_QTY, Math.max(0, this.builderQty(addonId) + delta));
            this.builder.quantities = { ...this.builder.quantities, [addonId]: qty };
        },

        openBuilder(dish, editIndex = null) {
            const quantities = {};
            if (editIndex !== null) {
                for (const c of this.selectedItems[editIndex].components) quantities[c.id] = c.quantity;
            }
            this.builder = {
                open: true,
                dish: { id: dish.id, name: dish.name, price: parseFloat(dish.price), category_name: dish.category_name },
                quantities,
                editIndex
            };
            this.$nextTick(() => this.initAddonSearch());
        },

        // Busca de adicionais (spec 070): escolher soma +1, como o "+" da grade, e o campo
        // volta vazio para a próxima busca. Recriada a cada abertura com o cardápio do momento.
        initAddonSearch() {
            this.destroyAddonSearch();
            const el = document.getElementById('addon-search');
            if (!el || this.addonGroups.length === 0) return;

            addonSearch = new TomSelect(el, {
                placeholder: 'Buscar adicional…',
                maxItems: 1,
                valueField: 'id',
                labelField: 'name',
                searchField: ['name'],
                optgroupField: 'group',
                optgroups: this.addonGroups.map(g => ({ value: g.key, label: g.label })),
                options: this.addonGroups.flatMap(g => g.items.map(a => ({
                    id: String(a.id), name: a.name, price: parseFloat(a.price), group: g.key
                }))),
                render: {
                    option: (data, escape) => `<div class="d-flex justify-content-between gap-2">
                        <span>${escape(data.name)}</span>
                        <small class="text-success">+ R$ ${data.price.toFixed(2)}</small></div>`,
                    no_results: () => '<div class="no-results">Nenhum adicional encontrado.</div>'
                },
                onItemAdd: (value) => {
                    this.stepAddon(Number(value), 1);
                    addonSearch.clear(true);
                    addonSearch.setTextboxValue('');
                }
            });
        },

        destroyAddonSearch() {
            if (addonSearch) {
                addonSearch.destroy();
                addonSearch = null;
            }
        },

        editBuiltItem(index) {
            const item = this.selectedItems[index];
            this.openBuilder({ id: item.id, name: item.name, price: item.basePrice, category_name: item.category_name }, index);
        },

        closeBuilder() {
            this.destroyAddonSearch();
            this.builder = { open: false, dish: null, quantities: {}, editIndex: null };
            this.searchQuery = '';
        },

        confirmBuilder() {
            if (!this.builder.dish || this.builderCount === 0) return;
            const components = this.builderLines;
            const price = this.builderUnitPrice;
            if (this.builder.editIndex !== null) {
                const item = this.selectedItems[this.builder.editIndex];
                item.components = components;
                item.price = price;
            } else {
                this.selectedItems.push({
                    uid: this.nextUid++,
                    id: this.builder.dish.id,
                    name: this.builder.dish.name,
                    basePrice: this.builder.dish.price,
                    price,
                    quantity: 1,
                    notes: '',
                    showNotes: false,
                    category_name: this.builder.dish.category_name || '',
                    diningOption: 'local',
                    discount: null,
                    components
                });
            }
            this.closeBuilder();
        },

        // Altera a opção de onde comer (local / viagem_simples / viagem_vip)
        setDiningOption(index, option) {
            if (this.selectedItems[index]) {
                this.selectedItems[index].diningOption = option;
            }
        },

        // Preço unitário da embalagem por opção de viagem: o preço do item do cardápio
        // vinculado a ela no Admin (spec 050), com o mesmo fallback do PricingService.
        get packagingFees() {
            const fees = { viagem_simples: 1.0, viagem_vip: 2.0 };
            for (const cat of this.menu) {
                for (const i of cat.items) {
                    if (i.packaging_option in fees) fees[i.packaging_option] = parseFloat(i.price);
                }
            }
            return fees;
        },

        // Custo da embalagem para um item
        packagingCost(item) {
            return this.packagingFees[item.diningOption] || 0;
        },

        // Título do botão de opção de viagem, ex.: "Viagem VIP (+R$ 2,00)"
        packagingTitle(label, option) {
            return `${label} (+R$ ${this.packagingFees[option].toFixed(2).replace('.', ',')})`;
        },

        // Total do item incluindo embalagem, já com o desconto (spec 058). Em centavos
        // por dentro, como o PricingService, para não acumular erro de float.
        itemTotal(index) {
            const item = this.selectedItems[index];
            if (!item) return 0;
            return (this.itemGrossCents(item) - this.discountCents(item)) / 100;
        },

        // Total do item sem desconto (o valor riscado na linha)
        itemGrossTotal(index) {
            const item = this.selectedItems[index];
            return item ? this.itemGrossCents(item) / 100 : 0;
        },

        itemGrossCents(item) {
            return this.lineCents(item) + Math.round(this.packagingCost(item) * 100) * item.quantity;
        },

        // ── Desconto por item (spec 058) ──

        // Valor dos produtos da linha (preço × quantidade, adicionais inclusos); a embalagem fica fora.
        lineCents(item) {
            return Math.round(item.price * 100) * item.quantity;
        },

        // { amount, error } do desconto da linha, recalculado a cada mudança de quantidade.
        discountState(item) {
            if (!item || !item.discount) return null;
            return GF.discount.evaluate(item.discount.type, item.discount.valueText, this.lineCents(item), this.maxDiscount);
        },

        // Desconto válido em centavos; um desconto inválido não entra no total (a linha
        // fica vermelha e o envio é bloqueado até ser revisto).
        discountCents(item) {
            const state = this.discountState(item);
            return state && !state.error ? state.amount : 0;
        },

        hasValidDiscount(item) {
            const state = this.discountState(item);
            return !!state && !state.error;
        },

        hasInvalidDiscount(item) {
            const state = this.discountState(item);
            return !!state && !!state.error;
        },

        discountBadge(item) {
            return item && item.discount ? GF.discount.badge(item.discount.type, item.discount.valueText) : '';
        },

        canDiscount(item) {
            return this.maxDiscount > 0 && this.lineCents(item) > 0;
        },

        get discountsTotal() {
            return this.selectedItems.reduce((sum, item) => sum + this.discountCents(item), 0) / 100;
        },

        get anyInvalidDiscount() {
            return this.selectedItems.some(item => this.hasInvalidDiscount(item));
        },

        get discountItem() {
            return this.discountModal.index === null ? null : this.selectedItems[this.discountModal.index] || null;
        },

        // Prévia do modal: valor da linha, desconto e erro, sem chamar o servidor.
        get discountPreview() {
            const item = this.discountItem;
            if (!item) return { line: 0, amount: 0, error: null, typed: false };
            const line = this.lineCents(item);
            const typed = this.discountModal.valueText.trim() !== '';
            const result = GF.discount.evaluate(this.discountModal.type, this.discountModal.valueText, line, this.maxDiscount);
            return { line, amount: result.error ? 0 : result.amount, error: result.error, typed };
        },

        money(cents) {
            return GF.discount.money(cents);
        },

        openDiscount(index) {
            const item = this.selectedItems[index];
            if (!item || !this.canDiscount(item)) return;
            this.discountModal = {
                open: true,
                index,
                type: item.discount ? item.discount.type : 'percent',
                valueText: item.discount ? item.discount.valueText : ''
            };
            this.$nextTick(() => {
                const input = document.getElementById('discountValue');
                if (input) input.focus();
            });
        },

        // Abre/fecha o modal do Bootstrap. hide() durante a animação de abertura é ignorado
        // pelo Bootstrap — com um operador rápido (toca 20% e Aplicar em seguida) o modal
        // ficava aberto sobre a tela. Então, se ainda estiver abrindo, fecha ao terminar.
        syncDiscountModal(open) {
            const el = document.getElementById('discountModal');
            if (!el) return;
            const modal = bootstrap.Modal.getOrCreateInstance(el);
            if (open) {
                modal.show();
                return;
            }
            modal.hide();
            el.addEventListener('shown.bs.modal', () => {
                if (!this.discountModal.open) modal.hide();
            }, { once: true });
        },

        closeDiscount() {
            this.discountModal = { open: false, index: null, type: 'percent', valueText: '' };
        },

        setDiscountType(type) {
            if (this.discountModal.type === type) return;
            this.discountModal.type = type;
            this.discountModal.valueText = '';
        },

        applyDiscount() {
            const item = this.discountItem;
            if (!item || this.discountPreview.error) return;
            item.discount = { type: this.discountModal.type, valueText: this.discountModal.valueText.trim() };
            this.closeDiscount();
        },

        removeDiscount() {
            const item = this.discountItem;
            if (item) item.discount = null;
            this.closeDiscount();
        },

        // Altera quantidade (mínimo 1)
        changeQuantity(index, delta) {
            const newQty = this.selectedItems[index].quantity + delta;
            if (newQty < 1) {
                this.selectedItems.splice(index, 1);
            } else {
                this.selectedItems[index].quantity = newQty;
            }
        },

        // Remove item
        removeItem(index) {
            this.selectedItems.splice(index, 1);
        },

        // Total do pedido (inclui custo de embalagem, menos os descontos — spec 058)
        get total() {
            const cents = this.selectedItems.reduce(
                (sum, item) => sum + this.itemGrossCents(item) - this.discountCents(item), 0
            );
            return cents / 100;
        },

        // Abre o modal de confirmação (spec 046) em vez de enviar direto.
        openConfirmModal() {
            if (!this.orderNumber || this.selectedItems.length === 0 || this.submitting) return;
            if (this.anyInvalidDiscount) {
                this.showMessage('Revise o desconto marcado em vermelho antes de enviar.', 'warning');
                return;
            }
            this.payments = [];
            this.paymentAdding = false;
            this.confirmingOrder = true;
        },

        closeConfirmModal() {
            this.confirmingOrder = false;
        },

        // Confirma no modal e então envia. submitOrder() esvazia selectedItems só em
        // caso de sucesso, então usamos isso para decidir se o modal fecha ou continua
        // aberto (erro já é mostrado via toast pelo próprio submitOrder()).
        async confirmAndSubmit() {
            await this.submitOrder();
            if (this.selectedItems.length === 0) {
                this.confirmingOrder = false;
            }
        },

        // Envia o pedido para a API
        async submitOrder() {
            if (!this.orderNumber) {
                this.showMessage('Informe o número da senha!', 'warning');
                return;
            }
            this.submitting = true;
            try {
                const payload = {
                    // Omit order_number when the cashier hasn't edited the suggestion,
                    // so the server auto-assigns it atomically (concurrency-safe) instead
                    // of trusting a value that may have gone stale since the page loaded.
                    order_number: this.orderNumberAuto ? undefined : this.orderNumber,
                    customer_name: this.customerName || undefined,
                    print_ticket: this.printTicket,
                    fiscal_requested: this.fiscalAvailable && this.fiscalRequested,
                    payments: this.payments.length
                        ? this.payments.map(p => ({ method: p.method, amount: (GF.discount.parse(p.amountText) / 100).toFixed(2) }))
                        : undefined,
                    items: this.selectedItems.map(i => ({
                        id: i.id,
                        quantity: i.quantity,
                        notes: i.notes,
                        dining_option: i.diningOption,
                        components: i.components
                            ? i.components.map(c => ({ id: c.id, quantity: c.quantity }))
                            : undefined,
                        discount: i.discount ? GF.discount.payload(i.discount.type, i.discount.valueText) : undefined
                    }))
                };
                const data = await GF.api('/api/orders', { method: 'POST', json: payload });
                this.showMessage(`Pedido #${data.id} enviado com sucesso!`, 'success');
                this.selectedItems = [];
                this.customerName = '';
                // Atualiza para o próximo número
                try {
                    const next = await GF.api('/api/orders/next-number');
                    this.orderNumber = String(next.next);
                    this.orderNumberAuto = true;
                } catch (_) {}
            } catch (err) {
                this.showMessage(err.message, 'danger');
            } finally {
                this.submitting = false;
            }
        },

        toggleView(mode) {
            this.viewMode = mode;
            localStorage.setItem('cashierViewMode', mode);
        },

        toggleReorderMode() {
            this.reorderMode = !this.reorderMode;
        },

        dragStart(category, index) {
            this.dragSource = { categoryName: category.category_name, index };
        },

        async dragDrop(category, targetIndex) {
            if (!this.dragSource || this.dragSource.categoryName !== category.category_name) {
                this.dragSource = null;
                return;
            }
            const sourceIndex = this.dragSource.index;
            this.dragSource = null;
            if (sourceIndex === targetIndex) return;

            const items = category.items;
            const [moved] = items.splice(sourceIndex, 1);
            items.splice(targetIndex, 0, moved);

            this.reordering = true;
            try {
                await GF.api('/api/menu/reorder', {
                    method: 'PATCH',
                    json: { category_name: category.category_name, item_ids: items.map(i => i.id) }
                });
                this.showMessage('Ordem do cardápio atualizada!', 'success');
            } catch (err) {
                this.showMessage(err.message, 'danger');
            } finally {
                this.reordering = false;
            }
        },

        // Move "Prato do Dia" para o início do array
        sortPratoDoDiaFirst(arr) {
            const idx = arr.indexOf('Prato do Dia');
            if (idx > 0) { const item = arr.splice(idx, 1)[0]; arr.unshift(item); }
            return arr;
        },

        sortMenuPratoDoDiaFirst(menu) {
            const prato = menu.find(c => c.category_name === 'Prato do Dia');
            const others = menu.filter(c => c.category_name !== 'Prato do Dia');
            return prato ? [prato, ...others] : menu;
        }
    };
}