<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Caixa – Novo Pedido</title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <!-- Bootstrap 5 -->
    <link href="/vendor/bootstrap-5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="/vendor/fontawesome-free-6.4.0/css/all.min.css">
    <!-- Tom Select: busca de adicionais no Monte Seu Prato (spec 070) -->
    <link href="/vendor/tom-select-2.6.2/css/tom-select.bootstrap5.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= filemtime(dirname(__DIR__) . '/assets/css/style.css') ?>">
    <style>
        .menu-item-card { cursor: pointer; transition: all 0.2s; }
        .menu-item-card:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0,0,0,0.1); }
        .reorder-card { cursor: move; border: 1px dashed #ffc107; -webkit-user-select: none; user-select: none; }
        .selected-item { background: #fff; transition: background 0.2s; }
        .selected-item:hover { background: #f8f9fa; }
        .quantity-btn { min-width: 2rem; }
        .category-tab.active { font-weight: bold; border-bottom: 2px solid #0d6efd; }
        .print-switch { border-radius: 6px; transition: background 0.15s; }
        .print-switch:hover { background: #f8f9fa; }
        /* Alternância grade / lista */
        .view-toggle .btn { border-radius: 4px; padding: 0.25rem 0.5rem; font-size: 0.85rem; }
        .view-list .menu-item-col { width: 100%; flex: 0 0 100%; max-width: 100%; }
        .view-list .menu-item-card { flex-direction: row; align-items: center; }
        .view-list .menu-item-card .card-body { display: flex; align-items: center; justify-content: space-between; padding: 0.5rem 1rem; }
        .view-list .menu-item-card .card-body .item-desc { display: none; }
        .view-list .menu-item-card .card-body .item-footer { margin-left: auto; }
        /* Monte Seu Prato (spec 030) */
        .build-card { border: 2px dashed var(--primary); background: linear-gradient(135deg, var(--primary-light) 0%, var(--surface) 70%); }
        .build-components { list-style: none; padding-left: 0.25rem; margin: 0.25rem 0 0; font-size: 0.8rem; color: var(--text-muted); }
        .builder-group-title { font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-muted); border-bottom: 1px solid var(--border); padding-bottom: 0.35rem; margin-bottom: 0.5rem; }
        .builder-addon { background: var(--surface); transition: border-color 0.15s, background 0.15s; min-height: 3.6rem; }
        .builder-addon .addon-name { cursor: pointer; flex: 1; min-width: 0; }
        .builder-addon.selected { border-color: var(--primary) !important; background: var(--primary-light); }
        .builder-chip { display: inline-block; font-size: 0.8rem; background: var(--primary-light); border: 1px solid var(--primary); border-radius: 999px; padding: 0.1rem 0.55rem; margin: 0 0.25rem 0.25rem 0; }
        [data-theme="dark"] .build-card { background: linear-gradient(135deg, rgba(225,112,85,0.18) 0%, var(--surface) 70%); }
        [data-theme="dark"] .builder-addon.selected,
        [data-theme="dark"] .builder-chip { background: rgba(225,112,85,0.18); }
        /* Desconto por item (spec 058): o preço da linha é o botão */
        .price-tag { border-bottom: 1px dashed currentColor !important; border-radius: 0; line-height: 1.2; color: var(--bs-success); }
        .price-tag:hover, .price-tag:focus { color: var(--bs-success); background: rgba(25,135,84,0.08); }
        .price-old { text-decoration: line-through; color: var(--text-muted); font-size: 0.8rem; margin-right: 0.25rem; }
        .discount-badge { font-size: 0.72rem; cursor: pointer; }
        .discount-ok { background: rgba(25,135,84,0.12); color: var(--bs-success); border: 1px solid rgba(25,135,84,0.35); }
        .discount-type .btn { font-size: 1rem; padding: 0.6rem 0.5rem; }
        .discount-input { font-size: 1.6rem; font-weight: 700; text-align: right; }
        .discount-preview { background: rgba(25,135,84,0.08); border: 1px solid rgba(25,135,84,0.25); border-radius: 8px; }
        [data-theme="dark"] .discount-preview { background: rgba(25,135,84,0.15); }
    </style>
    <script>
        if (localStorage.getItem('gastroflow_darkMode') === 'true') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    </script>
</head>
<body>
<div x-data="cashierApp()">
    <!-- Navbar -->
    <nav class="gastro-nav">
        <a href="/cashier/" class="gastro-nav-brand">
            <i class="fas fa-utensils"></i>
            <span>GastroFlow</span>
        </a>
        <div class="gastro-nav-links">
            <a href="/cashier/" class="active"><i class="fas fa-cash-register"></i>Caixa</a>
            <a href="/kitchen/"><i class="fas fa-fire"></i>Cozinha</a>
            <a href="/admin/"><i class="fas fa-cog"></i>Admin</a>
        </div>
        <?php include dirname(__DIR__) . '/_partials/connection-status.php'; ?>
        <button class="dark-toggle" @click="toggleDarkMode()" title="Alternar tema">
            <i class="fas" :class="darkMode ? 'fa-sun' : 'fa-moon'"></i>
        </button>
    </nav>

    <!-- Conexão perdida (spec 057). x-if pelo mesmo motivo do aviso de impressão abaixo. -->
    <template x-if="connection === 'lost'">
    <div class="alert alert-danger m-3" role="alert">
        <i class="fas fa-plug me-2"></i>
        <strong>Sem conexão com o servidor desde <span x-text="connectionDownTime()"></span>.</strong>
        Pedidos não poderão ser enviados até a conexão voltar.
    </div>
    </template>

    <!-- Atualização incompleta (spec 069): o servidor respondeu, só falta uma migração.
         Texto não técnico de propósito — o passo técnico está em docs/troubleshooting.md. -->
    <template x-if="connection === 'outdated'">
    <div class="alert alert-warning m-3" role="alert">
        <i class="fas fa-exclamation-triangle me-2"></i>
        <strong>Atualização do sistema incompleta.</strong>
        O sistema continua funcionando, mas algumas funções podem falhar. Avise o responsável pelo sistema.
    </div>
    </template>

    <!-- Toast container -->
    <!-- Impressão bloqueada após falhas consecutivas (spec 039). O pedido continua sendo
         criado normalmente — só o ticket deixa de ser enfileirado. -->
    <template x-if="printerBlocked">
    <div class="alert alert-warning d-flex align-items-center justify-content-between m-3">
        <span>
            <i class="fas fa-exclamation-triangle me-2"></i>
            <strong>Impressão bloqueada.</strong>
            As últimas <span x-text="printerFailures"></span> impressões falharam.
            Os pedidos continuam sendo registrados, sem ticket.
        </span>
        <button class="btn btn-sm btn-warning" @click="reactivatePrinting()" :disabled="reactivatingPrinter">
            <span x-show="!reactivatingPrinter">Reativar impressão</span>
            <span x-show="reactivatingPrinter"><span class="spinner-border spinner-border-sm"></span></span>
        </button>
    </div>
    </template>

    <?php include dirname(__DIR__) . '/_partials/toasts.php'; ?>

    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 class="h3 mb-0">Novo Pedido</h1>
            <div class="d-flex align-items-center gap-2">
                <div class="view-toggle btn-group btn-group-sm">
                    <button class="btn btn-outline-secondary" :class="{ 'btn-primary active': viewMode === 'grid' }"
                            @click="toggleView('grid')" title="Visualização em grade">
                        <i class="fas fa-th-large"></i>
                    </button>
                    <button class="btn btn-outline-secondary" :class="{ 'btn-primary active': viewMode === 'list' }"
                            @click="toggleView('list')" title="Visualização em lista">
                        <i class="fas fa-list"></i>
                    </button>
                </div>
                <button class="btn btn-sm" :class="reorderMode ? 'btn-warning' : 'btn-outline-secondary'"
                        @click="toggleReorderMode()" title="Reorganizar itens do cardápio">
                    <span x-show="!reordering"><i class="fas fa-arrows-alt me-1"></i><span x-text="reorderMode ? 'Concluir' : 'Reorganizar'"></span></span>
                    <span x-show="reordering"><span class="spinner-border spinner-border-sm me-1"></span>Salvando ordem...</span>
                </button>
                <div class="form-check form-switch print-switch mb-0"
                     :class="{ 'opacity-50': printerBlocked }"
                     :title="printerBlocked ? 'Impressão bloqueada após falhas consecutivas' : 'Quando ligado, o pedido é enviado para a impressora térmica'">
                    <input class="form-check-input" type="checkbox" id="printToggle" x-model="printTicket" :disabled="printerBlocked" checked>
                    <label class="form-check-label small" for="printToggle">
                        <i class="fas fa-print text-secondary me-1"></i>Imprimir
                        <i class="fas fa-info-circle text-muted ms-1" title="Desligue para não enviar o pedido à impressora"></i>
                    </label>
                </div>
                <!-- Nota fiscal (spec 092): só aparece com o serviço fiscal conectado -->
                <div class="form-check form-switch print-switch mb-0" x-show="fiscalAvailable" style="display: none"
                     title="Quando ligado, o pedido é marcado para nota fiscal e precisa da forma de pagamento">
                    <input class="form-check-input" type="checkbox" id="fiscalToggle" x-model="fiscalRequested" @change="saveFiscalChoice()">
                    <label class="form-check-label small" for="fiscalToggle">
                        <i class="fas fa-file-invoice text-secondary me-1"></i>Nota fiscal
                    </label>
                </div>
            </div>
        </div>

    <div class="row">
        <!-- Lado esquerdo: senha + cardápio -->
        <div class="col-md-8">
            <!-- Senha + Cliente -->
            <div class="row mb-4 g-3">
                <div class="col-md-6">
                    <label for="orderNumber" class="form-label fw-bold">Número da Senha *</label>
                    <input type="text" id="orderNumber" x-model="orderNumber" inputmode="numeric" pattern="[1-9][0-9]{0,6}" maxlength="7"
                           @input="orderNumber = $event.target.value = $event.target.value.replace(/\D/g, ''); orderNumberAuto = false"
                           class="form-control form-control-lg" placeholder="Ex: 42">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold">Nome do Cliente</label>
                    <input type="text" x-model="customerName"
                           class="form-control form-control-lg" placeholder="Ex: João Silva (opcional)">
                </div>
            </div>

            <!-- Busca -->
            <div class="mb-3">
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-search"></i></span>
                    <input type="text" x-model="searchQuery" class="form-control"
                           placeholder="Buscar item pelo nome...">
                    <button class="btn btn-outline-secondary" type="button" x-show="searchQuery"
                            @click="searchQuery = ''" title="Limpar busca">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>

            <!-- Categorias -->
            <ul class="nav nav-tabs mb-3" x-show="categories.length > 0">
                <li class="nav-item" @click="currentCategory='all'">
                    <span class="nav-link category-tab" :class="{ active: currentCategory === 'all' }" role="button">Todos</span>
                </li>
                <template x-for="cat in categories" :key="cat">
                    <li class="nav-item" @click="currentCategory = cat">
                        <span class="nav-link category-tab" :class="{ active: currentCategory === cat }" role="button" x-text="cat"></span>
                    </li>
                </template>
            </ul>

            <!-- Itens do cardápio -->
            <div x-show="loading">Carregando cardápio...</div>
            <div x-show="!loading && filteredMenu.length === 0 && searchQuery" class="text-muted">
                Nenhum item encontrado para "<span x-text="searchQuery"></span>".
            </div>
            <div x-show="!loading && filteredMenu.length === 0 && !searchQuery" class="text-muted">Nenhum item disponível.</div>
            <div class="row" x-show="!loading">
                <template x-for="category in filteredMenu" :key="category.category_name">
                    <div class="col-12 mb-4">
                        <h5 class="text-primary"><i class="fas" :class="category.type === 'food' ? 'fa-utensils' : 'fa-glass-cheers'"></i> <span x-text="category.category_name"></span></h5>
                        <div class="row" :class="viewMode === 'list' ? 'view-list' : ''">
                            <template x-for="(item, index) in category.items" :key="item.id">
                                <div class="menu-item-col col-md-4 col-sm-6 mb-3"
                                     :draggable="reorderMode && !reordering"
                                     @dragstart="dragStart(category, index)"
                                     @dragover.prevent
                                     @drop.prevent="dragDrop(category, index)">
                                    <div class="card menu-item-card h-100" :class="{ 'reorder-card': reorderMode, 'opacity-50': item.available === false, 'build-card': item.is_customizable && !reorderMode }" @click="!reorderMode && item.available !== false && addItem(item)">
                                        <div class="card-body">
                                            <h6 class="card-title">
                                                <i class="fas fa-magic me-1 text-primary" x-show="item.is_customizable"></i>
                                                <span x-text="item.name"></span>
                                            </h6>
                                            <span class="badge bg-secondary" x-show="item.available === false">Indisponível</span>
                                            <template x-if="category.category_name !== 'Pratos Principais'">
                                                <p class="card-text text-muted small item-desc" x-text="item.description || 'Sem descrição'"></p>
                                            </template>
                                            <template x-if="category.category_name === 'Pratos Principais' && !item.is_customizable">
                                                <p class="card-text text-muted small item-desc">
                                                    <i class="fas fa-layer-group me-1 text-primary"></i>
                                                    <span x-text="(item.components || []).map(c => c.name + ' x' + c.quantity).join(', ')"></span>
                                                </p>
                                            </template>
                                            <template x-if="item.is_customizable">
                                                <p class="card-text text-muted small item-desc">
                                                    <i class="fas fa-hand-pointer me-1 text-primary"></i>Escolha os adicionais do prato
                                                </p>
                                            </template>
                                            <div class="d-flex justify-content-between align-items-center item-footer">
                                                <span class="h5 text-success mb-0">
                                                    <small class="text-muted fw-normal" style="font-size:0.7rem" x-show="item.is_customizable">a partir de</small>
                                                    R$ <span x-text="item.price.toFixed(2)"></span>
                                                </span>
                                                <button class="btn btn-sm btn-outline-primary" @click.stop="addItem(item)" x-show="!reorderMode && !item.is_customizable" :disabled="item.available === false">
                                                    <i class="fas fa-plus"></i> Adicionar
                                                </button>
                                                <button class="btn btn-sm btn-primary" @click.stop="addItem(item)" x-show="!reorderMode && item.is_customizable" :disabled="item.available === false">
                                                    <i class="fas fa-utensils"></i> Montar
                                                </button>
                                                <span class="text-muted" x-show="reorderMode" title="Arraste para reorganizar"><i class="fas fa-grip-lines"></i></span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <!-- Lado direito: resumo do pedido -->
        <div class="col-md-4">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">Resumo do Pedido</h5>
                </div>
                <div class="card-body">
                    <div x-show="selectedItems.length === 0" class="text-muted">Nenhum item selecionado</div>

                    <template x-for="(item, index) in selectedItems" :key="item.uid">
                        <div class="selected-item mb-2 p-2 border rounded">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong x-text="item.name"></strong>
                                    <!-- Badge da opção de consumo -->
                                    <template x-if="item.diningOption === 'viagem_simples'">
                                        <span class="badge bg-warning text-dark ms-1">Simples</span>
                                    </template>
                                    <template x-if="item.diningOption === 'viagem_vip'">
                                        <span class="badge bg-danger ms-1">VIP</span>
                                    </template>
                                    <br>
                                    <div class="btn-group btn-group-sm mt-1">
                                        <button class="btn btn-outline-secondary quantity-btn" @click="changeQuantity(index, -1)">−</button>
                                        <span class="mx-2" x-text="item.quantity"></span>
                                        <button class="btn btn-outline-secondary quantity-btn" @click="changeQuantity(index, 1)">+</button>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <div class="d-flex align-items-center justify-content-end">
                                        <!-- Desconto por item (spec 058): tocar no preço abre o modal -->
                                        <template x-if="canDiscount(item)">
                                            <button type="button" class="btn btn-link price-tag p-0 text-decoration-none fw-bold"
                                                    @click="openDiscount(index)" title="Toque para dar desconto" data-testid="price-tag">
                                                <span class="price-old" x-show="hasValidDiscount(item)">R$ <span x-text="itemGrossTotal(index).toFixed(2)"></span></span>
                                                R$ <span x-text="itemTotal(index).toFixed(2)"></span>
                                                <i class="fas fa-tag ms-1 small"></i>
                                            </button>
                                        </template>
                                        <template x-if="!canDiscount(item)">
                                            <span class="text-success fw-bold">R$ <span x-text="itemTotal(index).toFixed(2)"></span></span>
                                        </template>
                                        <button class="btn btn-sm btn-outline-danger ms-2" @click="removeItem(index)"><i class="fas fa-trash"></i></button>
                                    </div>
                                    <template x-if="item.discount">
                                        <span class="badge discount-badge mt-1" role="button" @click="openDiscount(index)"
                                              :class="hasInvalidDiscount(item) ? 'bg-danger' : 'discount-ok'"
                                              x-text="hasInvalidDiscount(item) ? 'Revise o desconto' : discountBadge(item)"></span>
                                    </template>
                                </div>
                            </div>
                            <!-- Adicionais escolhidos (Monte Seu Prato) -->
                            <template x-if="item.components">
                                <div>
                                    <ul class="build-components">
                                        <template x-for="c in item.components" :key="c.id">
                                            <li>+ <span x-text="c.quantity + 'x ' + c.name"></span></li>
                                        </template>
                                    </ul>
                                    <button class="btn btn-link btn-sm p-0" @click="editBuiltItem(index)">
                                        <i class="fas fa-utensils"></i> Editar montagem
                                    </button>
                                </div>
                            </template>
                            <!-- Seletor de onde comer (só para Pratos Principais e Adicionais) -->
                            <div x-show="item.category_name === 'Pratos Principais' || item.category_name === 'Adicionais'"
                                 class="btn-group btn-group-sm mt-1">
                                <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                        :class="item.diningOption === 'local' ? 'btn-success' : 'btn-outline-success'"
                                        @click="setDiningOption(index, 'local')" title="Consumo no local">
                                    Local
                                </button>
                                <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                        :class="item.diningOption === 'viagem_simples' ? 'btn-warning' : 'btn-outline-warning'"
                                        @click="setDiningOption(index, 'viagem_simples')" :title="packagingTitle('Viagem Simples', 'viagem_simples')">
                                    Simples
                                </button>
                                <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                        :class="item.diningOption === 'viagem_vip' ? 'btn-danger' : 'btn-outline-danger'"
                                        @click="setDiningOption(index, 'viagem_vip')" :title="packagingTitle('Viagem VIP', 'viagem_vip')">
                                    VIP
                                </button>
                            </div>
                            <!-- Preço base vs total com embalagem -->
                            <template x-if="item.diningOption !== 'local'">
                                <div class="mt-1">
                                    <small class="text-muted">
                                        R$ <span x-text="((lineCents(item) - discountCents(item)) / 100).toFixed(2)"></span> item
                                        <template x-if="hasValidDiscount(item)">
                                            <span>(−R$ <span x-text="(discountCents(item) / 100).toFixed(2)"></span> desconto)</span>
                                        </template>
                                        + R$ <span x-text="(packagingCost(item) * item.quantity).toFixed(2)"></span> embalagem
                                    </small>
                                </div>
                            </template>
                            <div x-show="item.notes" class="mt-1"><small class="text-muted"><i class="fas fa-sticky-note"></i> <span x-text="item.notes"></span></small></div>
                            <div class="mt-2" x-show="item.showNotes">
                                <textarea class="form-control form-control-sm" placeholder="Observação (ex: sem cebola)" x-model="item.notes" @keyup.enter="item.showNotes = false"></textarea>
                            </div>
                            <button class="btn btn-link btn-sm p-0 mt-1" @click="item.showNotes = !item.showNotes">
                                <i class="fas fa-pencil-alt"></i> <span x-text="item.showNotes ? 'Fechar' : 'Adicionar obs.'"></span>
                            </button>
                        </div>
                    </template>

                    <div x-show="selectedItems.length > 0" class="mt-3 pt-2 border-top">
                        <!-- x-if, não x-show: o display:flex !important do .d-flex venceria o display:none -->
                        <template x-if="discountsTotal > 0">
                            <div class="d-flex justify-content-between text-danger">
                                <span>Descontos:</span>
                                <span data-testid="discounts-total">−R$ <span x-text="discountsTotal.toFixed(2)"></span></span>
                            </div>
                        </template>
                        <div class="d-flex justify-content-between">
                            <strong>Total:</strong>
                            <strong class="h5 text-success">R$ <span x-text="total.toFixed(2)" data-testid="order-total"></span></strong>
                        </div>
                        <div class="small text-danger" x-show="anyInvalidDiscount">
                            <i class="fas fa-exclamation-circle me-1"></i>Revise o desconto marcado em vermelho.
                        </div>
                        <button class="btn btn-success btn-lg w-100 mt-2" @click="openConfirmModal()" data-testid="send-order"
                                :disabled="!orderNumber || selectedItems.length === 0 || submitting || anyInvalidDiscount">
                            <span x-show="!submitting"><i class="fas fa-paper-plane me-2"></i>Enviar Pedido</span>
                            <span x-show="submitting"><span class="spinner-border spinner-border-sm me-2"></span>Enviando...</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div> <!-- /container -->

    <!-- Modal: Monte Seu Prato (spec 030) -->
    <div class="modal fade" id="buildDishModal" tabindex="-1" data-bs-backdrop="static"
         x-effect="(() => { const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('buildDishModal')); builder.open ? modal.show() : modal.hide(); })()">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title mb-0"><i class="fas fa-utensils text-primary me-2"></i><span x-text="builder.dish ? builder.dish.name : ''"></span></h5>
                        <small class="text-muted">
                            Escolha os adicionais do prato
                            <template x-if="builder.dish && builder.dish.price > 0">
                                <span>· base R$ <span x-text="builder.dish.price.toFixed(2)"></span></span>
                            </template>
                        </small>
                    </div>
                    <button type="button" class="btn-close" @click="closeBuilder()"></button>
                </div>
                <div class="modal-body">
                    <div x-show="addonGroups.length === 0" class="text-muted text-center py-4">Nenhum adicional disponível.</div>
                    <!-- Busca de adicionais (spec 070): o Tom Select é criado em initAddonSearch() a cada abertura -->
                    <div class="mb-3" x-show="addonGroups.length > 0">
                        <select id="addon-search" data-testid="addon-search"></select>
                    </div>
                    <template x-for="group in addonGroups" :key="group.key">
                        <div class="mb-3">
                            <div class="builder-group-title" x-text="group.label"></div>
                            <div class="row g-2">
                                <template x-for="addon in group.items" :key="addon.id">
                                    <div class="col-sm-6">
                                        <div class="builder-addon d-flex align-items-center gap-2 p-2 border rounded"
                                             :class="{ 'selected': builderQty(addon.id) > 0 }">
                                            <div class="addon-name" @click="stepAddon(addon.id, 1)">
                                                <div class="fw-semibold text-truncate" x-text="addon.name"></div>
                                                <small class="text-success">+ R$ <span x-text="parseFloat(addon.price).toFixed(2)"></span></small>
                                            </div>
                                            <div class="btn-group btn-group-sm align-items-center">
                                                <button class="btn btn-outline-secondary quantity-btn" @click="stepAddon(addon.id, -1)" :disabled="builderQty(addon.id) === 0">−</button>
                                                <span class="mx-2 fw-bold" style="min-width:1rem; text-align:center" x-text="builderQty(addon.id)"></span>
                                                <button class="btn btn-outline-primary quantity-btn" @click="stepAddon(addon.id, 1)" :disabled="builderQty(addon.id) >= MAX_ADDON_QTY">+</button>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
                <div class="modal-footer d-block">
                    <div class="mb-2" x-show="builderLines.length > 0">
                        <template x-for="line in builderLines" :key="line.id">
                            <span class="builder-chip" x-text="line.quantity + 'x ' + line.name"></span>
                        </template>
                    </div>
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <div>
                            <div class="small text-muted" x-text="builderCount + ' adicional(is)'"></div>
                            <div class="h4 text-success mb-0">R$ <span x-text="builderUnitPrice.toFixed(2)"></span></div>
                        </div>
                        <div>
                            <button class="btn btn-outline-secondary me-2" @click="closeBuilder()">Cancelar</button>
                            <button class="btn btn-success" @click="confirmBuilder()" :disabled="builderCount === 0">
                                <i class="fas fa-check me-1"></i><span x-text="builder.editIndex === null ? 'Adicionar ao pedido' : 'Salvar montagem'"></span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal: Desconto no item (spec 058) -->
    <!-- Esc pelo Alpine, não pelo Bootstrap: fechar só no Bootstrap deixaria discountModal.open
         verdadeiro e o próximo toque no preço não reabriria o modal. -->
    <div class="modal fade" id="discountModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false"
         @keydown.escape="closeDiscount()"
         x-effect="syncDiscountModal(discountModal.open)">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <template x-if="discountItem">
                    <div>
                        <div class="modal-header">
                            <div>
                                <h5 class="modal-title mb-0"><i class="fas fa-tag text-success me-2"></i>Desconto em <span x-text="discountItem.quantity + 'x ' + discountItem.name"></span></h5>
                                <small class="text-muted">Valor do item: R$ <span x-text="money(discountPreview.line)"></span></small>
                                <template x-if="discountItem.diningOption !== 'local'">
                                    <small class="text-muted d-block">A embalagem não entra no desconto.</small>
                                </template>
                            </div>
                            <button type="button" class="btn-close" @click="closeDiscount()"></button>
                        </div>
                        <div class="modal-body">
                            <div class="btn-group w-100 discount-type mb-3" role="group">
                                <button type="button" class="btn" :class="discountModal.type === 'percent' ? 'btn-success' : 'btn-outline-success'"
                                        @click="setDiscountType('percent')" data-testid="discount-type-percent">
                                    <i class="fas fa-percent me-1"></i>Porcentagem
                                </button>
                                <button type="button" class="btn" :class="discountModal.type === 'fixed' ? 'btn-success' : 'btn-outline-success'"
                                        @click="setDiscountType('fixed')" data-testid="discount-type-fixed">
                                    <span class="fw-bold me-1">R$</span>Valor
                                </button>
                            </div>
                            <div class="input-group input-group-lg mb-2">
                                <span class="input-group-text" x-show="discountModal.type === 'fixed'">R$</span>
                                <input type="text" id="discountValue" inputmode="decimal" autocomplete="off" class="form-control discount-input"
                                       :class="{ 'is-invalid': discountPreview.typed && discountPreview.error }"
                                       :placeholder="discountModal.type === 'percent' ? 'Ex.: 10' : 'Ex.: 5,00'"
                                       x-model="discountModal.valueText" @keydown.enter.prevent="applyDiscount()" data-testid="discount-value">
                                <span class="input-group-text" x-show="discountModal.type === 'percent'">%</span>
                            </div>
                            <div class="small text-danger mb-2" x-show="discountPreview.typed && discountPreview.error"
                                 x-text="discountPreview.error" data-testid="discount-error"></div>
                            <div class="discount-preview p-3 text-center" x-show="discountPreview.typed && !discountPreview.error">
                                De <span class="price-old fs-6">R$ <span x-text="money(discountPreview.line)"></span></span>
                                por <strong class="fs-4 text-success">R$ <span x-text="money(discountPreview.line - discountPreview.amount)"></span></strong>
                                <div class="small text-muted">desconto de R$ <span x-text="money(discountPreview.amount)"></span></div>
                            </div>
                            <div class="small text-muted mt-2" x-show="maxDiscount < 10000">
                                Desconto máximo: <span x-text="GF.discount.rate(maxDiscount)"></span>% do item.
                            </div>
                        </div>
                        <div class="modal-footer d-flex justify-content-between">
                            <div>
                                <button type="button" class="btn btn-link text-danger px-0" x-show="discountItem.discount" @click="removeDiscount()">
                                    <i class="fas fa-times me-1"></i>Remover desconto
                                </button>
                            </div>
                            <div>
                                <button type="button" class="btn btn-outline-secondary me-2" @click="closeDiscount()">Cancelar</button>
                                <button type="button" class="btn btn-success" @click="applyDiscount()"
                                        :disabled="!!discountPreview.error" data-testid="discount-apply">
                                    <i class="fas fa-check me-1"></i>Aplicar
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>

    <!-- Modal: Confirmação do pedido antes de enviar (spec 046) -->
    <div class="modal fade" id="confirmOrderModal" tabindex="-1" data-bs-backdrop="static"
         x-effect="(() => { const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmOrderModal')); confirmingOrder ? modal.show() : modal.hide(); })()">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-clipboard-check text-primary me-2"></i>Confirmar pedido</h5>
                    <button type="button" class="btn-close" @click="closeConfirmModal()"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">Confira a opção de consumo de cada item antes de enviar para a cozinha.</p>
                    <template x-for="(item, index) in selectedItems" :key="'confirm-' + item.uid">
                        <div class="d-flex justify-content-between align-items-start border-bottom py-2">
                            <div>
                                <strong x-text="item.quantity + 'x ' + item.name"></strong>
                                <div x-show="item.notes" class="small text-muted"><i class="fas fa-sticky-note"></i> <span x-text="item.notes"></span></div>
                                <!-- Seletor de onde comer, editável direto no modal (spec 046) -->
                                <div x-show="item.category_name === 'Pratos Principais' || item.category_name === 'Adicionais'"
                                     class="btn-group btn-group-sm mt-1">
                                    <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                            :class="item.diningOption === 'local' ? 'btn-success' : 'btn-outline-success'"
                                            @click="setDiningOption(index, 'local')" title="Consumo no local">
                                        Local
                                    </button>
                                    <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                            :class="item.diningOption === 'viagem_simples' ? 'btn-warning' : 'btn-outline-warning'"
                                            @click="setDiningOption(index, 'viagem_simples')" :title="packagingTitle('Viagem Simples', 'viagem_simples')">
                                        Simples
                                    </button>
                                    <button class="btn btn-sm" style="font-size:0.7rem; padding:0.1rem 0.4rem;"
                                            :class="item.diningOption === 'viagem_vip' ? 'btn-danger' : 'btn-outline-danger'"
                                            @click="setDiningOption(index, 'viagem_vip')" :title="packagingTitle('Viagem VIP', 'viagem_vip')">
                                        VIP
                                    </button>
                                </div>
                            </div>
                            <div class="text-end">
                                <span class="price-old" x-show="hasValidDiscount(item)">R$ <span x-text="itemGrossTotal(index).toFixed(2)"></span></span>
                                <span class="text-success fw-bold">R$ <span x-text="itemTotal(index).toFixed(2)"></span></span>
                                <template x-if="hasValidDiscount(item)">
                                    <div><span class="badge discount-badge discount-ok" x-text="discountBadge(item)"></span></div>
                                </template>
                            </div>
                        </div>
                    </template>
                    <template x-if="discountsTotal > 0">
                        <div class="d-flex justify-content-between mt-3 pt-2 border-top text-danger">
                            <span>Descontos:</span>
                            <span>−R$ <span x-text="discountsTotal.toFixed(2)"></span></span>
                        </div>
                    </template>
                    <div class="d-flex justify-content-between mt-3 pt-2 border-top">
                        <strong>Total:</strong>
                        <strong class="h5 text-success">R$ <span x-text="total.toFixed(2)"></span></strong>
                    </div>

                    <!-- Pagamento (spec 092) -->
                    <div class="mt-3 pt-2 border-top" data-testid="payment-section">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <strong><i class="fas fa-money-bill-wave text-secondary me-1"></i>Pagamento</strong>
                            <small class="text-muted" x-show="!paymentNeeded">opcional</small>
                        </div>
                        <template x-for="(payment, pIndex) in payments" :key="payment.uid">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="flex-grow-1" x-text="paymentLabel(payment.method)"></span>
                                <div class="input-group input-group-sm" style="max-width: 11rem">
                                    <span class="input-group-text">R$</span>
                                    <input type="text" inputmode="decimal" class="form-control" x-model="payment.amountText"
                                           :aria-label="payment.method === 'cash' ? 'Valor recebido' : 'Valor'"
                                           :placeholder="payment.method === 'cash' ? 'Valor recebido' : 'Valor'">
                                </div>
                                <button class="btn btn-sm btn-outline-danger" @click="removePayment(pIndex)" title="Tirar esta forma">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        </template>
                        <div x-show="payments.length === 0 || paymentAdding">
                            <div class="small text-muted mb-1" x-show="payments.length > 0">Outra forma:</div>
                            <div class="d-flex flex-wrap gap-1">
                                <template x-for="method in PAYMENT_METHODS" :key="method.id">
                                    <button class="btn btn-sm btn-outline-primary" @click="addPayment(method.id)" x-text="method.label"></button>
                                </template>
                            </div>
                        </div>
                        <button class="btn btn-sm btn-link px-0" x-show="payments.length > 0 && !paymentAdding && payments.length < 10"
                                @click="paymentAdding = true">
                            <i class="fas fa-plus me-1"></i>Adicionar outra forma
                        </button>
                        <div class="d-flex justify-content-between small mt-1" x-show="payments.length > 0">
                            <span>Pago: R$ <span x-text="GF.discount.money(paidCents)"></span></span>
                            <span x-show="paidCents < totalCents" class="text-danger">Falta: R$ <span x-text="GF.discount.money(totalCents - paidCents)"></span></span>
                            <span x-show="paidCents > totalCents" class="fw-bold" data-testid="change">Troco: R$ <span x-text="GF.discount.money(paidCents - totalCents)"></span></span>
                        </div>
                        <div class="small text-danger mt-1" x-show="paymentError" x-text="paymentError"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-outline-secondary" @click="closeConfirmModal()">Voltar</button>
                    <button class="btn btn-success" @click="confirmAndSubmit()" :disabled="submitting || paymentError !== null">
                        <span x-show="!submitting"><i class="fas fa-paper-plane me-2"></i>Confirmar e enviar</span>
                        <span x-show="submitting"><span class="spinner-border spinner-border-sm me-2"></span>Enviando...</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div> <!-- /x-data -->

<!-- Alpine.js -->
<script defer src="/vendor/alpinejs-3.17.4/cdn.min.js"></script>
<!-- Bootstrap JS -->
<script src="/vendor/bootstrap-5.3.0/js/bootstrap.bundle.min.js"></script>
<!-- Tom Select -->
<script src="/vendor/tom-select-2.6.2/js/tom-select.complete.min.js"></script>
<!-- Nosso componente Alpine -->
<script src="/assets/js/gf.js?v=<?= filemtime(dirname(__DIR__) . '/assets/js/gf.js') ?>"></script>
<script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script>
<script src="/assets/js/version-badge.js?v=<?= filemtime(dirname(__DIR__) . '/assets/js/version-badge.js') ?>"></script>
</body>
</html>